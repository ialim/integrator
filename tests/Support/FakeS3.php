<?php

namespace Tests\Support;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A bucket in memory, as the handler behind the real S3 client (the AWS
 * SDK's own seam), so the storage wrapper runs whole and nothing leaves the
 * test. Presigning needs no network, and a test sends parts with
 * {@see self::send()} as the browser would.
 */
final class FakeS3
{
    /** @var array<string, string> key => bytes */
    public array $objects = [];

    /** @var array<string, array{key: string, parts: array<int, string>}> */
    public array $uploads = [];

    /** @var list<string> every operation, in order */
    public array $calls = [];

    /** @var list<string> every key written, in order */
    public array $written = [];

    /** @var list<string> operations that fail, as an outage would */
    public array $down = [];

    /** Runs before each operation. @var ?\Closure(string): void */
    public ?\Closure $before = null;

    private int $transactions;

    public static function install(): self
    {
        $fake = new self;
        $fake->transactions = DB::transactionLevel();
        config(['filesystems.disks.s3' => [
            ...config('filesystems.disks.s3'),
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-value',
            'region' => 'us-east-1',
            'bucket' => 'test-bucket',
            'endpoint' => 'http://storage.internal:9000',
            'public_endpoint' => 'http://storage.public.test:9000',
            'use_path_style_endpoint' => true,
            'handler' => $fake,
            'retries' => 0,
        ]]);
        Storage::forgetDisk('s3');

        return $fake;
    }

    /** What the browser does with the presigned addresses: every byte, cut into the server's parts. */
    public function send(string $url, string $bytes): void
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->uploads[(string) $query['uploadId']]['parts'][(int) $query['partNumber']] = $bytes;
    }

    public function __invoke(CommandInterface $command, mixed $request = null): PromiseInterface
    {
        $name = $command->getName();
        $this->calls[] = $name;

        // No storage call inside a database transaction (the test's own aside).
        expect(DB::transactionLevel())->toBe($this->transactions, "{$name} ran inside a transaction");

        if ($this->before !== null) {
            ($this->before)($name);
        }

        if (in_array($name, $this->down, true)) {
            return Create::rejectionFor(self::error($command, 'ServiceUnavailable', 503));
        }

        $key = (string) ($command['Key'] ?? '');

        return match ($name) {
            'CreateMultipartUpload' => Create::promiseFor(new Result(['UploadId' => $this->begin($key)])),
            'UploadPart' => $this->part($command),
            'ListParts' => isset($this->uploads[$command['UploadId']])
                ? Create::promiseFor(new Result(['IsTruncated' => false, 'Parts' => $this->parts((string) $command['UploadId'])]))
                : Create::rejectionFor(self::error($command, 'NoSuchUpload', 404)),
            'CompleteMultipartUpload' => $this->complete($command, $key),
            'AbortMultipartUpload' => $this->abort($command),
            'HeadObject' => isset($this->objects[$key])
                ? Create::promiseFor(new Result(['ContentLength' => strlen($this->objects[$key])]))
                : Create::rejectionFor(self::error($command, 'NotFound', 404)),
            'GetObject' => $this->get($command, $key),
            'PutObject' => $this->put($command, $key),
            'DeleteObject' => $this->delete($key),
            default => throw new \LogicException("The fake bucket does not know {$name}."),
        };
    }

    /** @return list<string> */
    public function keys(string $prefix): array
    {
        return array_values(array_filter(array_keys($this->objects), fn (string $key): bool => str_starts_with($key, $prefix)));
    }

    /** A part sent through the client, as the seeding does. */
    private function part(CommandInterface $command): PromiseInterface
    {
        $this->uploads[(string) $command['UploadId']]['parts'][(int) $command['PartNumber']] = (string) $command['Body'];

        return Create::promiseFor(new Result(['ETag' => md5((string) $command['Body'])]));
    }

    private function begin(string $key): string
    {
        $id = 'multipart-'.(count($this->calls));
        $this->uploads[$id] = ['key' => $key, 'parts' => []];

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function parts(string $id): array
    {
        $parts = $this->uploads[$id]['parts'];
        ksort($parts);

        return array_map(fn (int $number, string $bytes): array => ['PartNumber' => $number, 'ETag' => md5($bytes), 'Size' => strlen($bytes)], array_keys($parts), $parts);
    }

    private function complete(CommandInterface $command, string $key): PromiseInterface
    {
        $id = (string) $command['UploadId'];

        if (! isset($this->uploads[$id])) {
            return Create::rejectionFor(self::error($command, 'NoSuchUpload', 404));
        }

        $bytes = '';

        foreach ($command['MultipartUpload']['Parts'] as $part) {
            $sent = $this->uploads[$id]['parts'][$part['PartNumber']];
            expect($part['ETag'])->toBe(md5($sent));
            $bytes .= $sent;
        }

        $this->objects[$key] = $bytes;
        $this->written[] = $key;
        unset($this->uploads[$id]);

        return Create::promiseFor(new Result([]));
    }

    private function abort(CommandInterface $command): PromiseInterface
    {
        if (! isset($this->uploads[$command['UploadId']])) {
            return Create::rejectionFor(self::error($command, 'NoSuchUpload', 404));
        }

        unset($this->uploads[$command['UploadId']]);

        return Create::promiseFor(new Result([]));
    }

    private function get(CommandInterface $command, string $key): PromiseInterface
    {
        if (! isset($this->objects[$key])) {
            return Create::rejectionFor(self::error($command, 'NoSuchKey', 404));
        }

        $sink = $command['@http']['sink'] ?? $command['SaveAs'] ?? null;

        if ($sink !== null) {
            file_put_contents((string) $sink, $this->objects[$key]);
        }

        return Create::promiseFor(new Result(['Body' => Utils::streamFor($this->objects[$key])]));
    }

    private function put(CommandInterface $command, string $key): PromiseInterface
    {
        $this->objects[$key] = (string) $command['Body'];
        $this->written[] = $key;

        return Create::promiseFor(new Result([]));
    }

    private function delete(string $key): PromiseInterface
    {
        unset($this->objects[$key]);

        return Create::promiseFor(new Result([]));
    }

    private static function error(CommandInterface $command, string $code, int $status): S3Exception
    {
        return new S3Exception($code, $command, ['code' => $code, 'response' => new Response($status)]);
    }
}
