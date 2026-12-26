<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Platform Rate somebody asked a second person to approve, as asked.
 * Inserted only by RequestPlatformRateChange; a database trigger refuses any
 * edit or delete. Who asked, why, and how it ended are Staff's.
 *
 * @property string $id
 * @property string $against_version_id the version in force when it was asked
 * @property string $rate
 * @property string $source
 * @property string $spread
 * @property string $why_two the size of the change in words, as it was judged when asked
 * @property-read PlatformRateVersion $againstVersion
 */
final class PlatformRateRequest extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'platform_rate_requests';

    /**
     * @return BelongsTo<PlatformRateVersion, $this>
     */
    public function againstVersion(): BelongsTo
    {
        return $this->belongsTo(PlatformRateVersion::class, 'against_version_id');
    }
}
