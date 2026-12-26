<?php

namespace App\Modules\Shared\Uploads;

use App\Modules\Shared\Locks\LockRegistry;
use App\Modules\Shared\Providers\ProviderErrored;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Closure;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Throwable;

/**
 * The private bucket as uploads use it (AD-14): presigned multipart parts a
 * browser sends straight to storage, and the server's own reads and writes.
 * It is a concrete class, not a provider interface: staging would bind a
 * fake and store nothing. Tests give the `s3` disk a fake handler.
 *
 * No call runs inside an Action's transaction: it refuses. Every failure is
 * {@see ProviderErrored}, whose message names no key and no file.
 */
final class UploadStorage
{
    /** Every part but the last is this big: the smallest S3 allows. */
    public const PART_BYTES = 5 * 1024 * 1024;

    /** Where every upload waits until it is checked. Nothing under it is served. */
    public const QUARANTINE = 'quarantine/';

    /** How long a part's presigned URL works. */
    private const URL_LIFETIME = '+60 minutes';

    /** How long an address that opens a private file works. */
    private const READ_LIFETIME = '+5 minutes';

    public function __construct(private readonly LockRegistry $locks) {}

    /** Starts a multipart upload; returns its id. */
    public function startMultipart(string $key): string
    {
        return $this->call('start an upload', fn (S3Client $s3, string $bucket): string => (string) $s3->createMultipartUpload(['Bucket' => $bucket, 'Key' => $key])['UploadId']);
    }

    /**
     * A presigned URL for each part, in order, at the endpoint a browser can
     * reach. Signing is local: nothing is sent.
     *
     * @return list<string>
     */
    public function partUrls(string $key, string $multipartId, int $parts): array
    {
        return $this->call('sign an upload', function (S3Client $s3, string $bucket) use ($key, $multipartId, $parts): array {
            $signer = self::signer($s3);
            $urls = [];

            for ($number = 1; $number <= $parts; $number++) {
                $command = $signer->getCommand('UploadPart', ['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $multipartId, 'PartNumber' => $number]);
                $urls[] = (string) $signer->createPresignedRequest($command, self::URL_LIFETIME)->getUri();
            }

            return $urls;
        });
    }

    /**
     * A presigned address that opens one private object for 5 minutes, at the
     * endpoint a browser can reach. The server fixes the content type and the
     * file name storage answers with. Whoever holds it can open the file, so
     * it is redirected to, never logged or put on a page.
     */
    public function readUrl(string $key, string $contentType, string $fileName): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $fileName), '.-');

        return $this->call('sign a file', function (S3Client $s3, string $bucket) use ($key, $contentType, $name): string {
            $signer = self::signer($s3);
            $command = $signer->getCommand('GetObject', [
                'Bucket' => $bucket,
                'Key' => $key,
                'ResponseContentType' => $contentType,
                'ResponseContentDisposition' => 'inline; filename="'.($name === '' ? 'file' : $name).'"',
                'ResponseCacheControl' => 'private, no-store',
            ]);

            return (string) $signer->createPresignedRequest($command, self::READ_LIFETIME)->getUri();
        });
    }

    /**
     * The parts storage holds, whatever the browser says it sent; null when
     * storage knows no such multipart upload (it was completed or aborted).
     *
     * @return ?list<array{number: int, etag: string, size: int}>
     */
    public function parts(string $key, string $multipartId): ?array
    {
        return $this->call('list the parts', function (S3Client $s3, string $bucket) use ($key, $multipartId): ?array {
            $parts = [];
            $marker = null;

            try {
                do {
                    $page = $s3->listParts(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $multipartId, ...($marker === null ? [] : ['PartNumberMarker' => $marker])]);

                    foreach ($page['Parts'] ?? [] as $part) {
                        $parts[] = ['number' => (int) $part['PartNumber'], 'etag' => (string) $part['ETag'], 'size' => (int) $part['Size']];
                    }

                    $marker = ($page['IsTruncated'] ?? false) ? (int) $page['NextPartNumberMarker'] : null;
                } while ($marker !== null);
            } catch (AwsException $e) {
                return $e->getAwsErrorCode() === 'NoSuchUpload' ? null : throw $e;
            }

            return $parts;
        });
    }

    /**
     * @param  list<array{number: int, etag: string, size: int}>  $parts
     */
    public function complete(string $key, string $multipartId, array $parts): void
    {
        $this->call('complete an upload', function (S3Client $s3, string $bucket) use ($key, $multipartId, $parts): void {
            try {
                $s3->completeMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $multipartId, 'MultipartUpload' => [
                    'Parts' => array_map(fn (array $part): array => ['PartNumber' => $part['number'], 'ETag' => $part['etag']], $parts),
                ]]);
            } catch (AwsException $e) {
                // Another completion of the same upload got there first.
                if ($e->getAwsErrorCode() !== 'NoSuchUpload' || ! $s3->doesObjectExistV2($bucket, $key)) {
                    throw $e;
                }
            }
        });
    }

    /** The object's size in storage, or null when there is none. */
    public function size(string $key): ?int
    {
        return $this->call('read a size', function (S3Client $s3, string $bucket) use ($key): ?int {
            try {
                return (int) $s3->headObject(['Bucket' => $bucket, 'Key' => $key])['ContentLength'];
            } catch (AwsException $e) {
                return $e->getStatusCode() === 404 ? null : throw $e;
            }
        });
    }

    /** Copies the object into a local file. */
    public function download(string $key, string $path): void
    {
        $this->call('read a file', function (S3Client $s3, string $bucket) use ($key, $path): void {
            $s3->getObject(['Bucket' => $bucket, 'Key' => $key, 'SaveAs' => $path]);
        });
    }

    /** The object's bytes, or null when there is none. */
    public function read(string $key): ?string
    {
        return $this->call('read a file', function (S3Client $s3, string $bucket) use ($key): ?string {
            try {
                return (string) $s3->getObject(['Bucket' => $bucket, 'Key' => $key])['Body'];
            } catch (AwsException $e) {
                return $e->getStatusCode() === 404 ? null : throw $e;
            }
        });
    }

    /** Stores an object under a key used for it alone, unless it is there already: such an object is never overwritten. */
    public function putOnce(string $key, string $bytes, string $contentType): void
    {
        $this->call('store a file', function (S3Client $s3, string $bucket) use ($key, $bytes, $contentType): void {
            if (! $s3->doesObjectExistV2($bucket, $key)) {
                $s3->putObject(['Bucket' => $bucket, 'Key' => $key, 'Body' => $bytes, 'ContentType' => $contentType]);
            }
        });
    }

    /** Takes back an object stored for a record that never came to hold it. The caller makes sure none does. */
    public function takeBack(string $key): void
    {
        $this->call('take back a file', function (S3Client $s3, string $bucket) use ($key): void {
            $s3->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
        });
    }

    /** Aborts one multipart upload, and only it: whatever else is under its key stays. */
    public function abort(string $key, string $multipartId): void
    {
        $this->call('abort an upload', function (S3Client $s3, string $bucket) use ($key, $multipartId): void {
            try {
                $s3->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $multipartId]);
            } catch (AwsException $e) {
                // Already completed or aborted.
                if ($e->getAwsErrorCode() !== 'NoSuchUpload' && $e->getStatusCode() !== 404) {
                    throw $e;
                }
            }
        });
    }

    /** Leaves nothing of a quarantined upload in storage: neither unfinished parts nor an object. */
    public function clear(string $key, ?string $multipartId): void
    {
        if (! str_starts_with($key, self::QUARANTINE)) {
            throw new LogicException('Only a quarantined upload is cleared from storage.');
        }

        $this->call('clear an upload', function (S3Client $s3, string $bucket) use ($key, $multipartId): void {
            if ($multipartId !== null) {
                try {
                    $s3->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $multipartId]);
                } catch (AwsException $e) {
                    // Already completed or aborted.
                    if ($e->getAwsErrorCode() !== 'NoSuchUpload' && $e->getStatusCode() !== 404) {
                        throw $e;
                    }
                }
            }

            $s3->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
        });
    }

    /** A client that only signs, for the endpoint a browser can reach. */
    private static function signer(S3Client $s3): S3Client
    {
        $config = (array) config('filesystems.disks.s3');
        $endpoint = ($config['public_endpoint'] ?? null) ?: ($config['endpoint'] ?? null);

        return new S3Client([
            'version' => 'latest',
            'region' => $s3->getRegion(),
            'credentials' => $s3->getCredentials()->wait(),
            'use_path_style_endpoint' => (bool) ($config['use_path_style_endpoint'] ?? false),
            // A checksum signed here would be the empty body's, not the part's.
            'request_checksum_calculation' => 'when_required',
            ...(is_string($endpoint) && $endpoint !== '' ? ['endpoint' => $endpoint] : []),
        ]);
    }

    /**
     * @template TResult
     *
     * @param  Closure(S3Client, string): TResult  $work
     * @return TResult
     */
    private function call(string $what, Closure $work): mixed
    {
        if ($this->locks->isInsideAction()) {
            throw new LogicException('Object storage is never called inside an Action\'s transaction.');
        }

        $bucket = config('filesystems.disks.s3.bucket');

        if (! is_string($bucket) || $bucket === '') {
            throw new ProviderErrored('Object storage is not set up.');
        }

        try {
            $disk = Storage::disk('s3');

            return $work($disk instanceof AwsS3V3Adapter ? $disk->getClient() : throw new LogicException('The s3 disk is not an S3 bucket.'), $bucket);
        } catch (AwsException $e) {
            // Neither its message nor the exception itself: both can carry the key and a signed address.
            throw new ProviderErrored("Object storage could not {$what} (".($e->getAwsErrorCode() ?? 'no answer').').');
        } catch (Throwable $e) {
            throw new ProviderErrored("Object storage could not {$what} (".$e::class.').');
        }
    }
}
