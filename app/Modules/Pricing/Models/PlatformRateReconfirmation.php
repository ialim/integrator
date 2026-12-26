<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One day's reconfirmation of the Platform Rate, unchanged. Inserted only by
 * ReconfirmPlatformRate; a database trigger refuses any edit or delete.
 *
 * @property string $id
 * @property string $version_id
 * @property string $lagos_day
 * @property string $reconfirmed_by
 * @property CarbonImmutable $reconfirmed_at
 * @property-read PlatformRateVersion $version
 */
final class PlatformRateReconfirmation extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'platform_rate_reconfirmations';

    /**
     * @return BelongsTo<PlatformRateVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PlatformRateVersion::class, 'version_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['reconfirmed_at' => 'immutable_datetime'];
    }
}
