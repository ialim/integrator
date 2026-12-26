<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One time a staff member showed a Supplier's bank details in full: what an
 * approval checks before it lets that person agree. Inserted only by
 * ShowSupplierBankDetails, beside the audit row that names the reason code.
 *
 * @property string $id
 * @property string $details_id
 * @property string $shown_to
 * @property CarbonImmutable $shown_at
 */
final class SupplierBankShowing extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'supplier_bank_showings';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['shown_at' => 'immutable_datetime'];
    }
}
