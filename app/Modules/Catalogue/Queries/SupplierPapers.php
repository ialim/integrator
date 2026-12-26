<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Catalogue\Papers\PaperDates;
use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Catalogue\StatusTables\SupplierPaperStatus;
use App\Modules\Shared\Audit\ActorNames;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Formats\Format;
use App\Modules\Shared\Uploads\Uploads;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Reads Suppliers' papers for the console: the versions on file, the uploads
 * on their way, and the current versions the onboarding checklist reads.
 * Read-only. Staff-only: no Integrator surface or API reads it.
 */
final class SupplierPapers
{
    public function __construct(private readonly Clock $clock, private readonly Uploads $uploads, private readonly ActorNames $names) {}

    /**
     * Every version on file: the types in their order, then each paper by
     * name, newest version first.
     *
     * @return list<SupplierPaperRow>
     */
    public function onFile(string $supplierId): array
    {
        $papers = $this->papers($supplierId, incoming: false);
        $order = array_flip(array_map(fn (PaperType $type): string => $type->value, PaperType::cases()));
        usort($papers, fn (SupplierPaper $a, SupplierPaper $b): int => [$order[$a->type->value], $a->name_key, -$a->version] <=> [$order[$b->type->value], $b->name_key, -$b->version]);

        return $this->rows($papers);
    }

    /** One version on this Supplier's file; null when there is none, or it is another Supplier's. */
    public function find(string $supplierId, string $paperId): ?SupplierPaperRow
    {
        foreach ($this->papers($supplierId, incoming: false, paperId: $paperId) as $paper) {
            return $this->rows([$paper])[0];
        }

        return null;
    }

    /**
     * The uploads on their way, and those refused or not checked, oldest first.
     *
     * @return list<SupplierPaperUpload>
     */
    public function incoming(string $supplierId): array
    {
        $papers = $this->papers($supplierId, incoming: true);
        $uploads = $this->uploads->findMany(array_map(fn (SupplierPaper $paper): string => $paper->upload_id, $papers));
        $names = $this->names->namesOf(array_values(array_unique(array_map(fn (SupplierPaper $paper): string => $paper->added_by, $papers))));
        $rows = [];

        foreach ($papers as $paper) {
            $upload = $uploads[$paper->upload_id] ?? null;

            if ($upload !== null) {
                $rows[] = new SupplierPaperUpload(
                    $paper->id,
                    $paper->label(),
                    $upload->fileName,
                    $upload->size ?? $upload->declaredSize,
                    $upload->status,
                    $upload->refusal,
                    $paper->added_by,
                    $names[$paper->added_by] ?? 'a staff member',
                );
            }
        }

        return $rows;
    }

    /**
     * Each Supplier's current versions, expired ones included, in one query.
     *
     * @param  list<string>  $supplierIds
     * @return array<string, list<SupplierPaper>> Supplier id => versions; a Supplier with none is left out
     */
    public static function currentOf(array $supplierIds): array
    {
        $current = [];

        foreach (SupplierPaper::query()->whereIn('supplier_id', $supplierIds)->where('status', SupplierPaperStatus::Current->value)->orderBy('id')->get() as $paper) {
            $current[$paper->supplier_id][] = $paper;
        }

        return $current;
    }

    /**
     * @return list<SupplierPaper>
     */
    private function papers(string $supplierId, bool $incoming, ?string $paperId = null): array
    {
        if (! Str::isUuid($supplierId) || ($paperId !== null && ! Str::isUuid($paperId))) {
            return [];
        }

        return array_values(SupplierPaper::query()
            ->where('supplier_id', $supplierId)
            ->where('status', $incoming ? '=' : '<>', SupplierPaperStatus::Incoming->value)
            ->when($paperId !== null, fn ($query) => $query->whereKey($paperId))
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * @param  list<SupplierPaper>  $papers  on file
     * @return list<SupplierPaperRow>
     */
    private function rows(array $papers): array
    {
        $now = $this->clock->now();
        $today = PaperDates::current($this->clock);
        $names = $this->names->namesOf(array_values(array_unique(array_filter(array_merge(...array_map(
            fn (SupplierPaper $paper): array => [$paper->added_by, $paper->replaced_by, $paper->withdrawn_by],
            $papers,
        ))))));
        $who = fn (?string $id, ?CarbonImmutable $at): string => ($names[$id ?? ''] ?? 'a staff member').($at === null ? '' : ' on '.Format::dateTime($at, $now));

        return array_map(function (SupplierPaper $paper) use ($today, $who): SupplierPaperRow {
            $isCurrent = $paper->status === SupplierPaperStatus::Current;
            $isExpired = $isCurrent && $paper->isExpired($today);

            return new SupplierPaperRow(
                $paper->id,
                $paper->upload_id,
                $paper->type,
                $paper->name,
                $paper->label(),
                (int) $paper->version,
                $isCurrent,
                $isExpired,
                match ($paper->status) {
                    SupplierPaperStatus::Replaced => 'Replaced by '.$who($paper->replaced_by, $paper->replaced_at),
                    SupplierPaperStatus::Withdrawn => 'Withdrawn by '.$who($paper->withdrawn_by, $paper->withdrawn_at),
                    default => $isExpired ? 'Expired' : $paper->status->label(),
                },
                $paper->withdrawn_reason,
                $paper->signed_on === null ? null : PaperDates::words($paper->signed_on),
                $paper->expires_on === null ? null : PaperDates::words($paper->expires_on),
                'Added by '.$who($paper->added_by, $paper->created_at),
                (string) $paper->content_type,
                (int) $paper->bytes,
            );
        }, $papers);
    }
}
