<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Platform Rate's one row, inserted by its migration: it points at the
 * version in force, null until the first rate is set. Every rate Action locks
 * it before it reads or adds a version.
 *
 * @property string $id
 * @property ?string $version_in_force_id
 * @property-read ?PlatformRateVersion $versionInForce
 */
final class PlatformRate extends Model
{
    use HasUuidV7;

    protected $table = 'platform_rates';

    /**
     * @return BelongsTo<PlatformRateVersion, $this>
     */
    public function versionInForce(): BelongsTo
    {
        return $this->belongsTo(PlatformRateVersion::class, 'version_in_force_id');
    }
}
