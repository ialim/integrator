<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One Platform Rate as it was set (FR-20): naira to one US dollar. Inserted
 * only by the rate Actions; a database trigger refuses any edit or delete.
 *
 * @property string $id
 * @property int $version
 * @property ?string $previous_rate
 * @property string $rate
 * @property string $source
 * @property string $spread
 * @property string $reason
 * @property bool $is_override
 * @property string $set_by who set it, or who asked for it when a second person approved it
 * @property ?string $approved_by the second person, for a change that needed one
 * @property CarbonImmutable $set_at
 */
final class PlatformRateVersion extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'platform_rate_versions';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer', 'is_override' => 'boolean', 'set_at' => 'immutable_datetime'];
    }
}
