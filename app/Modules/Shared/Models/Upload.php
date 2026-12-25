<?php

namespace App\Modules\Shared\Models;

use App\Modules\Shared\Support\HasUuidV7;
use App\Modules\Shared\Uploads\UploadStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One file on its way in (AD-14): whose it is, where it waits in quarantine,
 * and where it stands. Written only by the Shared upload Actions; modules
 * read it through the Uploads query.
 *
 * @property string $id
 * @property string $purpose
 * @property string $owner_type
 * @property string $owner_id
 * @property string $idempotency_key
 * @property string $storage_key
 * @property ?string $multipart_id
 * @property string $file_name
 * @property int $declared_size
 * @property ?int $size
 * @property UploadStatus $status
 * @property ?string $refusal
 * @property CarbonImmutable $upload_started_at
 * @property ?CarbonImmutable $checking_at
 * @property ?CarbonImmutable $settled_at
 * @property ?CarbonImmutable $discarded_at
 * @property ?CarbonImmutable $object_cleared_at
 */
final class Upload extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'uploads';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => UploadStatus::class,
            'declared_size' => 'integer',
            'size' => 'integer',
            'upload_started_at' => 'immutable_datetime',
            'checking_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'discarded_at' => 'immutable_datetime',
            'object_cleared_at' => 'immutable_datetime',
        ];
    }
}
