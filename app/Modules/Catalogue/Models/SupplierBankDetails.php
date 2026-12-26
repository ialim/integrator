<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A Supplier's bank details as an Admin asked for them, sealed under the
 * bank-details key (AD-27). Inserted only by RequestSupplierBankDetails; a
 * database trigger refuses any edit or delete. In force only once a
 * {@see SupplierBankApproval} names it.
 *
 * @property string $id
 * @property string $supplier_id
 * @property string $sealed
 * @property string $asked_by
 * @property CarbonImmutable $asked_at
 */
final class SupplierBankDetails extends Model
{
    use HasUuidV7;

    /** Audited only as "changed" (AD-21), should it ever reach an audit row. */
    public const PERSONAL_FIELDS = ['sealed'];

    public $timestamps = false;

    protected $table = 'supplier_bank_details';

    protected $hidden = ['sealed'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['asked_at' => 'immutable_datetime'];
    }
}
