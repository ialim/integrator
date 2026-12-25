<?php

namespace App\Modules\Shared\Actions;

use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Support\Id;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\UploadStatus;
use App\Modules\Shared\Uploads\UploadStorage;
use LogicException;

/**
 * Records an upload intent (AD-14), nested in the Action that takes it: the
 * server's own key under quarantine/, and `upload_started_at` by the Clock.
 * The multipart upload is started afterwards, outside the transaction, and
 * kept by {@see AttachMultipartUpload}.
 */
#[NeedsNoCapability('Nested inside the module\'s intent Action, which has already checked its actor')]
final class StartUpload extends Action
{
    private const NAME_MAX = 255;

    public function __construct(private readonly Clock $clock) {}

    public function handle(Actor $owner, string $purpose, string $idempotencyKey, string $fileName, int $declaredSize): UploadRecord
    {
        return $this->transaction(function () use ($owner, $purpose, $idempotencyKey, $fileName, $declaredSize): UploadRecord {
            $id = Id::generate();
            $upload = (new Upload)->forceFill([
                'id' => $id,
                'purpose' => $purpose,
                'owner_type' => $owner->type,
                'owner_id' => $owner->id ?? throw new LogicException('An upload belongs to a person.'),
                'idempotency_key' => $idempotencyKey,
                'storage_key' => UploadStorage::QUARANTINE.$id,
                'file_name' => self::cleanName($fileName),
                'declared_size' => $declaredSize,
                'status' => UploadStatus::Uploading,
                'upload_started_at' => $this->clock->now(),
            ]);
            $upload->save();

            return UploadRecord::of($upload);
        });
    }

    /** The name as shown: its last part only, on one line, without control or text-direction characters. */
    private static function cleanName(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $last = substr((string) strrchr('/'.str_replace('\\', '/', $name), '/'), 1);
        $line = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $last));

        return $line === '' ? 'photo' : mb_substr($line, 0, self::NAME_MAX);
    }
}
