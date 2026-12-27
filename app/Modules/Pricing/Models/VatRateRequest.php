<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Illuminate\Database\Eloquent\Model;

/**
 * A VAT rate an Admin asked a second person to approve, as asked. Inserted
 * only by RequestVatRateChange; a database trigger refuses any edit or
 * delete. Who asked, why, and how it ended are Staff's.
 *
 * @property string $id
 * @property string $against_percent the rate in force when it was asked
 * @property string $percent
 */
final class VatRateRequest extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'vat_rate_requests';
}
