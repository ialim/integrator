<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Catalogue\StatusTables\SupplierPaperStatus;
use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Normalizer;

/**
 * One version of one of a Supplier's papers (FR-81, AD-14): private evidence.
 * A paper is its Supplier, type and name, ignoring case (`name_key`); each
 * upload that passes its checks is its next version. Dates are Lagos calendar
 * days. Written only by the Catalogue paper Actions. A row is deleted only
 * while Incoming, before anything of it is on file.
 *
 * @property string $id
 * @property string $supplier_id
 * @property string $upload_id
 * @property PaperType $type
 * @property ?string $name
 * @property string $name_key
 * @property ?int $version
 * @property SupplierPaperStatus $status
 * @property ?CarbonImmutable $signed_on
 * @property ?CarbonImmutable $expires_on
 * @property ?string $sha256
 * @property ?int $bytes
 * @property ?string $content_type
 * @property string $added_by
 * @property CarbonImmutable $created_at
 * @property ?CarbonImmutable $filed_at
 * @property ?string $replaced_by
 * @property ?CarbonImmutable $replaced_at
 * @property ?string $withdrawn_by
 * @property ?CarbonImmutable $withdrawn_at
 * @property ?string $withdrawn_reason
 */
final class SupplierPaper extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'supplier_papers';

    /** The name as two spellings of the same paper share it; empty for a paper with no name. */
    public static function nameKey(?string $name): string
    {
        return mb_strtolower((string) Normalizer::normalize((string) $name, Normalizer::NFC));
    }

    /** "CAC certificate", "Authorised-distributor letter: Hikvision". */
    public function label(): string
    {
        return $this->type->label().($this->name === null ? '' : ': '.$this->name);
    }

    /** Whether its expiry day is over; $today is the Lagos day. */
    public function isExpired(string $today): bool
    {
        return $this->expires_on !== null && $this->expires_on->toDateString() < $today;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PaperType::class,
            'version' => 'integer',
            'status' => SupplierPaperStatus::class,
            'signed_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'bytes' => 'integer',
            'created_at' => 'immutable_datetime',
            'filed_at' => 'immutable_datetime',
            'replaced_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
        ];
    }
}
