<?php

namespace App\Modules\Shared\Uploads;

use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Models\Upload;

/** Reads uploads for the modules that own them. Read-only. */
final class Uploads
{
    public function find(string $id): ?UploadRecord
    {
        return $this->findMany([$id])[$id] ?? null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, UploadRecord> id => upload
     */
    public function findMany(array $ids): array
    {
        $found = [];

        foreach (Upload::query()->whereKey($ids)->get() as $upload) {
            $found[$upload->id] = UploadRecord::of($upload);
        }

        return $found;
    }

    /** The upload this person already started with this idempotency key. */
    public function startedBy(Actor $owner, string $idempotencyKey): ?UploadRecord
    {
        $upload = Upload::query()
            ->where('owner_type', $owner->type)
            ->where('owner_id', $owner->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        return $upload === null ? null : UploadRecord::of($upload);
    }
}
