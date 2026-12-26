<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Catalogue\Papers\PaperDates;
use App\Modules\Catalogue\Papers\PaperRefused;
use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Catalogue\Papers\SupplierPaperUploads;
use App\Modules\Catalogue\StatusTables\SupplierPaperStatus;
use App\Modules\Catalogue\Uploads\StagedUploads;
use App\Modules\Shared\Actions\StartUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Support\Id;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStorage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Operations or an Admin starts adding a paper to a Supplier (FR-81, AD-14):
 * the upload's intent, with the paper's type, name and dates. Nothing on
 * file changes until its checks pass; then a paper of the same type and name
 * gets a new version. The multipart upload is started outside the
 * transaction. The same key from the same person answers the same upload, so
 * a lost answer is asked for again. It asks for no reason: the paper and who
 * added it are the record. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_SUPPLIERS)]
final class AddSupplierPaper extends SupplierPaperAction
{
    public const AUDIT_ACTION = 'catalogue.supplier_paper_added';

    public const NAME_MAX = 120;

    public const TYPE_NEEDED = 'Choose which paper this is.';

    public const NAME_NEEDED = 'Give this paper a name, such as its brand.';

    public const SIGNED_NEEDED = 'Enter the date the agreement was signed.';

    public const SIGNED_LATER = 'The signed date cannot be after today.';

    public const EXPIRY_NEEDED = 'Enter the date this paper expires.';

    public const EXPIRED = 'This paper has already expired.';

    public const BAD_DATE = 'Enter a real date.';

    public const FILE_NEEDED = 'Choose the file.';

    public const STOPPED = 'This upload was stopped. Choose the file again to add it.';

    public const BAD_KEY = 'This upload could not be started. Reload the page and choose the file again.';

    public function __construct(
        private readonly Clock $clock,
        private readonly Uploads $uploads,
        private readonly StartUpload $start,
        private readonly StagedUploads $staged,
    ) {}

    /**
     * @param  string  $key  the browser's idempotency key for this file
     * @param  int  $size  the size the browser says it has: a first check only
     * @param  array<string, mixed>  $details  type, name, signed_on and expires_on, as the form sends them; dates as "2026-12-26"
     *
     * @throws InvalidPaperDetails when a detail or the file is refused
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Supplier does not exist
     * @throws ProviderFailure when storage gives no answer; the same key tries again
     */
    public function handle(Model $actor, string $supplierId, string $key, string $fileName, int $size, array $details): PaperUploadIntent
    {
        [$paper, $upload] = $this->transaction(fn (): array => $this->record($actor, $supplierId, $key, $fileName, $size, $details));
        $upload = $this->staged->open($upload) ?? throw new InvalidPaperDetails([self::FIELD => self::STOPPED]);

        return new PaperUploadIntent($paper->id, $paper->label(), $upload->status, $this->staged->partUrls($upload), UploadStorage::PART_BYTES);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array{0: SupplierPaper, 1: UploadRecord}
     */
    private function record(Model $actor, string $supplierId, string $key, string $fileName, int $size, array $details): array
    {
        $supplier = $this->lockSupplier($actor, $supplierId);
        $staffId = (string) $actor->getKey();
        $owner = Actor::staff($staffId);

        if (! Str::isUuid($key)) {
            throw new InvalidPaperDetails([self::FIELD => self::BAD_KEY]);
        }

        $key = Str::lower($key);
        $existing = $this->uploads->startedBy($owner, $key);

        if ($existing !== null) {
            $paper = SupplierPaper::query()->where('upload_id', $existing->id)->first();

            if ($existing->discarded || $paper === null) {
                throw new InvalidPaperDetails([self::FIELD => self::STOPPED]);
            }

            return $paper->supplier_id === $supplier->id ? [$paper, $existing] : throw new InvalidPaperDetails([self::FIELD => self::BAD_KEY]);
        }

        [$clean, $errors] = $this->read($details);

        if ($fileName === '') {
            $errors[self::FIELD] = self::FILE_NEEDED;
        } elseif ($size > self::MAX_BYTES) {
            $errors[self::FIELD] = PaperRefused::TOO_BIG;
        } elseif ($size <= 0) {
            $errors[self::FIELD] = PaperRefused::BLANK;
        }

        if ($errors !== []) {
            throw new InvalidPaperDetails($errors);
        }

        $upload = $this->start->handle($owner, SupplierPaperUploads::PURPOSE, $key, $fileName, $size);
        $paper = (new SupplierPaper)->forceFill([
            'id' => Id::generate(),
            'supplier_id' => $supplier->id,
            'upload_id' => $upload->id,
            ...$clean,
            'name_key' => SupplierPaper::nameKey($clean['name']),
            'status' => SupplierPaperStatus::Incoming,
            'added_by' => $staffId,
            'created_at' => $this->clock->now(),
        ]);
        $paper->save();
        $this->auditPaper($owner, self::AUDIT_ACTION, $supplier, $paper, array_filter(['signed_on' => $clean['signed_on'], 'expires_on' => $clean['expires_on']]));

        return [$paper, $upload];
    }

    /**
     * The details as saved, and each refusal. A detail its type does not have is left out.
     *
     * @param  array<string, mixed>  $details
     * @return array{0: array{type: ?PaperType, name: ?string, signed_on: ?string, expires_on: ?string}, 1: array<string, string>}
     */
    private function read(array $details): array
    {
        $given = fn (string $field): mixed => is_string($details[$field] ?? null) && trim($details[$field]) === '' ? null : ($details[$field] ?? null);
        $type = is_string($given('type')) ? PaperType::tryFrom($given('type')) : null;
        $clean = ['type' => $type, 'name' => null, 'signed_on' => null, 'expires_on' => PaperDates::read($given('expires_on'))];
        $today = PaperDates::current($this->clock);
        $errors = [];

        if ($type === null) {
            $errors['type'] = self::TYPE_NEEDED;
        }

        if ($type?->needsName()) {
            $name = is_string($given('name')) ? self::trimmed((string) preg_replace('/[\s\p{Z}\p{C}]+/u', ' ', $given('name'))) : '';
            $clean['name'] = $name;

            if ($name === '') {
                $errors['name'] = self::NAME_NEEDED;
            } elseif (mb_strlen($name) > self::NAME_MAX) {
                $errors['name'] = 'Keep the name to '.self::NAME_MAX.' characters or fewer.';
            }
        }

        if ($type?->needsSignedDate()) {
            $clean['signed_on'] = PaperDates::read($given('signed_on'));

            if ($given('signed_on') === null) {
                $errors['signed_on'] = self::SIGNED_NEEDED;
            } elseif ($clean['signed_on'] === null) {
                $errors['signed_on'] = self::BAD_DATE;
            } elseif ($clean['signed_on'] > $today) {
                $errors['signed_on'] = self::SIGNED_LATER;
            }
        }

        if ($given('expires_on') === null) {
            if ($type?->needsExpiry()) {
                $errors['expires_on'] = self::EXPIRY_NEEDED;
            }
        } elseif ($clean['expires_on'] === null) {
            $errors['expires_on'] = self::BAD_DATE;
        } elseif ($clean['expires_on'] < $today) {
            $errors['expires_on'] = self::EXPIRED;
        }

        return [$clean, $errors];
    }
}
