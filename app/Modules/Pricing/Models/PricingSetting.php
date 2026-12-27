<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A staff-tunable Pricing setting, one row per key: the margin floor, a
 * percentage over Supplier Cost, and the VAT rate, from 0 to 100. Changed
 * only through an Action, never an `.env` entry.
 *
 * @property string $id
 * @property string $key
 * @property string $percent
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at when it was last changed; the same as created_at until then
 */
final class PricingSetting extends Model
{
    use HasUuidV7;

    public const MARGIN_FLOOR = 'margin_floor';

    public const VAT_RATE = 'vat_rate';

    protected $table = 'pricing_settings';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
