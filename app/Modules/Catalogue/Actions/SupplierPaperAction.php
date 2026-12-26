<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Shared\Actions\DiscardUpload;
use App\Modules\Shared\Audit\Actor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * What the Supplier paper Actions share (FR-81): the actor and then the
 * Supplier locked in the fixed order, with the upload after it; the paper
 * found on its own Supplier only; and every change audited on the Supplier,
 * naming the paper and never its file. None of them touches the Supplier's
 * approval.
 */
abstract class SupplierPaperAction extends SupplierAction
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** The field a refused file is shown beside. */
    public const FIELD = 'paper';

    /**
     * Locks the actor, checked on the capability, and the Supplier.
     *
     * @throws ModelNotFoundException when the Supplier does not exist
     */
    protected function lockSupplier(Model $actor, string $supplierId): Supplier
    {
        // An id that is none reads as not found, but only to someone who may ask.
        return $this->lockActorAndSupplier($actor, Str::isUuid($supplierId) ? Str::lower($supplierId) : '00000000-0000-0000-0000-000000000000')[1];
    }

    /**
     * This Supplier's paper, read under its lock.
     *
     * @throws ModelNotFoundException
     */
    protected static function paper(Supplier $supplier, string $paperId): SupplierPaper
    {
        return Str::isUuid($paperId)
            ? SupplierPaper::query()->where('supplier_id', $supplier->id)->findOrFail(Str::lower($paperId))
            : throw new ModelNotFoundException;
    }

    /**
     * Removes a paper still on its way, inside the Action's transaction with
     * the upload locked: the row goes, and the upload is let go of, so a
     * check still running puts nothing on file. The caller clears storage
     * once this commits.
     */
    protected function letGo(DiscardUpload $discard, Actor $actor, string $action, Supplier $supplier, SupplierPaper $paper, ?string $reason = null): void
    {
        $paper->delete();
        $discard->handle($paper->upload_id);
        $this->auditPaper($actor, $action, $supplier, $paper, $reason === null ? [] : ['reason' => $reason]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function auditPaper(Actor $actor, string $action, Supplier $supplier, SupplierPaper $paper, array $extra = []): void
    {
        $this->audit($actor, $action, $supplier, ['paper' => $paper->label(), 'paper_id' => $paper->id, ...$extra]);
    }
}
