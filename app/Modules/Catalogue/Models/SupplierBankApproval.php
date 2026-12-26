<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Finance member's approval of a Supplier's bank details, which puts them
 * in force; the Supplier's highest version is the one in force now. Inserted
 * only by ApproveSupplierBankDetails; a database trigger refuses any edit or
 * delete, and a check the same person as asker and approver.
 *
 * @property string $id
 * @property string $details_id
 * @property string $supplier_id
 * @property int $version
 * @property string $asked_by
 * @property string $approved_by
 * @property CarbonImmutable $approved_at
 * @property-read SupplierBankDetails $details
 */
final class SupplierBankApproval extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'supplier_bank_approvals';

    /** What is in force for the Supplier now; null when nothing is. */
    public static function inForceFor(string $supplierId): ?self
    {
        return self::query()->with('details')->where('supplier_id', $supplierId)->orderByDesc('version')->first();
    }

    /**
     * @return BelongsTo<SupplierBankDetails, $this>
     */
    public function details(): BelongsTo
    {
        return $this->belongsTo(SupplierBankDetails::class, 'details_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer', 'approved_at' => 'immutable_datetime'];
    }
}
