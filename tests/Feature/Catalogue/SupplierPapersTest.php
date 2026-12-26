<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\AddSupplierPaper;
use App\Modules\Catalogue\Actions\ApproveSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Actions\CompleteSupplierPaper;
use App\Modules\Catalogue\Actions\EditSupplier;
use App\Modules\Catalogue\Actions\InvalidPaperDetails;
use App\Modules\Catalogue\Actions\InvalidSupplierDetails;
use App\Modules\Catalogue\Actions\SetChecklistItemRequired;
use App\Modules\Catalogue\Actions\SettleSupplierPaper;
use App\Modules\Catalogue\Actions\StopSupplierPaper;
use App\Modules\Catalogue\Actions\SupplierPaperAction;
use App\Modules\Catalogue\Actions\WithdrawSupplierPaper;
use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Fakes\FakeFileScanner;
use App\Modules\Catalogue\Filament\SupplierPage;
use App\Modules\Catalogue\Http\SupplierPapersController;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Catalogue\Papers\CheckedPaper;
use App\Modules\Catalogue\Papers\CheckSupplierPaper;
use App\Modules\Catalogue\Papers\PaperEvidence;
use App\Modules\Catalogue\Papers\PaperRefused;
use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Catalogue\Providers\NoFileScanner;
use App\Modules\Catalogue\Queries\SupplierPapers;
use App\Modules\Catalogue\Queries\SupplierPaperUpload;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Catalogue\StatusTables\SupplierPaperStatus;
use App\Modules\Shared\Actions\CleanUpUploads;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Providers\ScriptedOutcome;
use App\Modules\Shared\Queries\AuditEntry;
use App\Modules\Shared\Queries\AuditTrail;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\StatusTables\Transitions;
use App\Modules\Shared\Support\Id;
use App\Modules\Shared\Uploads\UploadStatus;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\SupplierBankDetailsOnFile;
use Database\Factories\Catalogue\SupplierFactory;
use Database\Factories\Catalogue\SupplierPapersOnFile;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeS3;
use Tests\Support\Photos;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

const PAPER_FILE = 'signed by Mr Okoro.pdf';

beforeEach(function () {
    $this->withoutVite();
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    StaffConsole::useConsole();
    $this->s3 = FakeS3::install();
});

afterEach(fn () => app(Clock::class)->reset());

/**
 * @return array{admin: StaffMember, operations: StaffMember, finance: StaffMember, supplier: string}
 */
function papersSetUp(): array
{
    $admin = StaffConsole::admin();

    return [
        'admin' => $admin,
        'operations' => StaffConsole::active($admin, StaffRole::Operations, 'Chika Operations'),
        'finance' => StaffConsole::active($admin, StaffRole::Finance, 'Bola Finance'),
        'supplier' => app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id,
    ];
}

/** Details each type accepts today. @return array<string, string> */
function paperDetails(PaperType $type, array $overrides = []): array
{
    return [
        'type' => $type->value,
        'name' => $type->needsName() ? 'Hikvision' : '',
        'signed_on' => $type->needsSignedDate() ? '2026-12-01' : '',
        'expires_on' => $type->needsExpiry() ? '2027-06-18' : '',
        ...$overrides,
    ];
}

/** An intent with every part sent, not completed: the paper's id. */
function sendPaper(array $s, PaperType $type = PaperType::Cac, ?string $bytes = null, array $details = [], ?StaffMember $by = null): string
{
    $bytes ??= SupplierPapersOnFile::pdf('A paper');
    $intent = app(AddSupplierPaper::class)->handle($by ?? $s['operations'], $s['supplier'], Id::generate(), PAPER_FILE, max(1, strlen($bytes)), paperDetails($type, $details));

    foreach ($intent->urls as $i => $url) {
        test()->s3->send($url, substr($bytes, $i * $intent->partBytes, $intent->partBytes));
    }

    return $intent->paperId;
}

/** A paper sent and completed; with the sync queue, checked at once. */
function filePaper(array $s, PaperType $type = PaperType::Cac, ?string $bytes = null, array $details = [], ?StaffMember $by = null): string
{
    $id = sendPaper($s, $type, $bytes, $details, $by);
    app(CompleteSupplierPaper::class)->handle($by ?? $s['operations'], $s['supplier'], $id);

    return $id;
}

function paperRecord(string $id): SupplierPaper
{
    return SupplierPaper::query()->findOrFail($id);
}

function paperEvidence(string $id): ?string
{
    return test()->s3->objects[PaperEvidence::key(paperRecord($id)->upload_id)] ?? null;
}

/** @return list<string> each version on file: "CAC certificate 2: Current" */
function papersOnFile(array $s): array
{
    return array_map(fn ($row) => "{$row->label} {$row->version}: {$row->status}", app(SupplierPapers::class)->onFile($s['supplier']));
}

/** The upload's words, as Operations sees them; null when it is not listed. */
function paperWords(array $s, string $id): ?string
{
    foreach (app(SupplierPapers::class)->incoming($s['supplier']) as $row) {
        if ($row->id === $id) {
            return $row->words($s['operations']->id);
        }
    }

    return null;
}

function checklistWords(array $s, PaperType $type): string
{
    foreach (app(Suppliers::class)->find($s['supplier'])->checklist as $item) {
        if ($item->key === $type->value) {
            return $item->words();
        }
    }

    throw new LogicException('No such item.');
}

/** @return list<AuditEntry> the Supplier's entries about papers, oldest first */
function paperAudit(array $s): array
{
    return array_reverse(array_values(array_filter(
        app(AuditTrail::class)->historyOfEach([['suppliers', $s['supplier']]], 200),
        fn (AuditEntry $entry): bool => str_contains($entry->action, 'paper'),
    )));
}

/** @return list<string> */
function paperActions(array $s): array
{
    return array_map(fn (AuditEntry $entry): string => $entry->action, paperAudit($s));
}

/** @return array<string, string> */
function paperErrors(Closure $call): array
{
    try {
        $call();
    } catch (InvalidPaperDetails $e) {
        return $e->errors;
    }

    throw new LogicException('The call was not refused.');
}

function paperScanner(): FakeFileScanner
{
    $scanner = app(FileScanner::class);
    assert($scanner instanceof FakeFileScanner);

    return $scanner;
}

function signInForPapers(TestCase $test, StaffMember $member): void
{
    $test->flushSession();
    auth()->forgetGuards();
    StaffConsole::signIn($test, $member);
}

function runPaperCheck(string $uploadId, int $attempt): CheckSupplierPaper
{
    $job = (new CheckSupplierPaper($uploadId))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

// The I/O matrix.

it('files a first paper: sending, checking, then version 1 Current, its item Clear, audited without the file\'s name', function () {
    $s = papersSetUp();
    Queue::fake();
    $id = sendPaper($s, PaperType::Agreement);
    expect(paperWords($s, $id))->toBe(SupplierPaperUpload::NOT_SENT)
        ->and(checklistWords($s, PaperType::Agreement))->toBe('Needs action: not on file');

    expect(app(CompleteSupplierPaper::class)->handle($s['operations'], $s['supplier'], $id))->toBe(UploadStatus::Checking)
        ->and(paperWords($s, $id))->toBe('Checking')
        ->and(papersOnFile($s))->toBe([]);
    Queue::assertPushed(CheckSupplierPaper::class, 1);

    runPaperCheck(paperRecord($id)->upload_id, 1);
    $paper = paperRecord($id);
    $bytes = SupplierPapersOnFile::pdf('A paper');

    expect(papersOnFile($s))->toBe(['Signed supplier agreement 1: Current'])
        ->and(paperWords($s, $id))->toBeNull()
        // A PDF is kept byte for byte.
        ->and(paperEvidence($id))->toBe($bytes)
        ->and([$paper->sha256, $paper->bytes, $paper->content_type])->toBe([hash('sha256', $bytes), strlen($bytes), 'application/pdf'])
        ->and($this->s3->keys('quarantine/'))->toBe([])
        ->and(checklistWords($s, PaperType::Agreement))->toBe('Clear · signed 1 Dec 2026')
        ->and(paperActions($s))->toBe([AddSupplierPaper::AUDIT_ACTION, SettleSupplierPaper::AUDIT_FILED])
        ->and(paperAudit($s)[0]->changes)->toMatchArray(['paper' => 'Signed supplier agreement', 'signed_on' => '2026-12-01'])
        ->and(paperAudit($s)[1]->changes['version'])->toBe(1)
        ->and(json_encode(DB::table('audit_entries')->get()))->not->toContain('Okoro');
});

it('makes a second upload version 2 and replaces version 1, with who and when; until its checks pass, version 1 stays Current', function () {
    $s = papersSetUp();
    $first = filePaper($s);
    $kept = paperEvidence($first);
    app(Clock::class)->set('2026-12-27T10:00:00Z');
    Queue::fake();
    $second = filePaper($s, by: $s['admin'], bytes: SupplierPapersOnFile::pdf('Second'));
    expect(papersOnFile($s))->toBe(['CAC certificate 1: Current']);

    runPaperCheck(paperRecord($second)->upload_id, 1);

    expect(papersOnFile($s))->toBe(['CAC certificate 2: Current', 'CAC certificate 1: Replaced by Ada Founder on Sun 27 Dec, 11:00 am'])
        ->and(paperEvidence($first))->toBe($kept)
        ->and(paperAudit($s)[3]->changes)->toMatchArray(['version' => 2, 'replaced_version' => 1]);
});

it('keeps several letters, each by its name ignoring case, and one valid is enough', function () {
    $s = papersSetUp();
    filePaper($s, PaperType::DistributorLetter);
    expect(checklistWords($s, PaperType::DistributorLetter))->toBe('Clear · expires 18 Jun 2027');
    filePaper($s, PaperType::DistributorLetter, details: ['name' => 'Dahua', 'expires_on' => '2026-12-26']);
    expect(checklistWords($s, PaperType::DistributorLetter))->toBe('Clear · 2 on file');
    filePaper($s, PaperType::DistributorLetter, details: ['name' => '  HIKVISION ']);

    expect(papersOnFile($s))->toBe([
        'Authorised-distributor letter: Dahua 1: Current',
        'Authorised-distributor letter: HIKVISION 2: Current',
        'Authorised-distributor letter: Hikvision 1: Replaced by Chika Operations on Sat 26 Dec, 10:00 am',
    ]);

    // The day after Dahua's expiry, Hikvision's is still valid.
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    expect(checklistWords($s, PaperType::DistributorLetter))->toBe('Clear · expires 18 Jun 2027');
});

it('refuses missing or wrong details beside their fields, every one at once, and sends nothing', function (array $details, array $errors) {
    $s = papersSetUp();
    $refused = paperErrors(fn () => app(AddSupplierPaper::class)->handle($s['operations'], $s['supplier'], Id::generate(), PAPER_FILE, 1000, $details));

    expect($refused)->toBe($errors)
        ->and($this->s3->calls)->toBe([])
        ->and(Upload::query()->count())->toBe(0)
        ->and(SupplierPaper::query()->count())->toBe(0);
})->with([
    'no type' => [['type' => ''], ['type' => AddSupplierPaper::TYPE_NEEDED]],
    'a type there is not' => [['type' => 'passport'], ['type' => AddSupplierPaper::TYPE_NEEDED]],
    'SON without name or expiry' => [['type' => 'son_ncc_certificate'], ['name' => AddSupplierPaper::NAME_NEEDED, 'expires_on' => AddSupplierPaper::EXPIRY_NEEDED]],
    'a letter without a name' => [['type' => 'distributor_letter', 'name' => " \u{A0} ", 'expires_on' => '2027-01-01'], ['name' => AddSupplierPaper::NAME_NEEDED]],
    'Other without a name' => [['type' => 'other'], ['name' => AddSupplierPaper::NAME_NEEDED]],
    'a name too long' => [['type' => 'other', 'name' => str_repeat('n', 121)], ['name' => 'Keep the name to 120 characters or fewer.']],
    'an agreement without its signed date' => [['type' => 'signed_agreement'], ['signed_on' => AddSupplierPaper::SIGNED_NEEDED]],
    'an agreement signed tomorrow' => [['type' => 'signed_agreement', 'signed_on' => '2026-12-27'], ['signed_on' => AddSupplierPaper::SIGNED_LATER]],
    'a date there is not' => [['type' => 'cac_certificate', 'expires_on' => '2027-02-30'], ['expires_on' => AddSupplierPaper::BAD_DATE]],
    'a year typed as 26' => [['type' => 'signed_agreement', 'signed_on' => '0026-12-01'], ['signed_on' => AddSupplierPaper::BAD_DATE]],
    'an expiry before 2000' => [['type' => 'cac_certificate', 'expires_on' => '1999-12-31'], ['expires_on' => AddSupplierPaper::BAD_DATE]],
    'an expiry after 2100' => [['type' => 'cac_certificate', 'expires_on' => '2101-01-01'], ['expires_on' => AddSupplierPaper::BAD_DATE]],
    'expired yesterday' => [['type' => 'cac_certificate', 'expires_on' => '2026-12-25'], ['expires_on' => 'This paper has already expired.']],
]);

it('refuses a file missing, empty or over 20 MB before anything is sent, and takes exactly 20 MB', function () {
    $s = papersSetUp();
    $add = fn (string $name, int $size) => app(AddSupplierPaper::class)->handle($s['operations'], $s['supplier'], Id::generate(), $name, $size, paperDetails(PaperType::Cac));

    expect(paperErrors(fn () => $add('', 0)))->toBe(['paper' => AddSupplierPaper::FILE_NEEDED])
        ->and(paperErrors(fn () => $add('a.pdf', 0)))->toBe(['paper' => PaperRefused::BLANK])
        ->and(paperErrors(fn () => $add('a.pdf', SupplierPaperAction::MAX_BYTES + 1)))->toBe(['paper' => PaperRefused::TOO_BIG])
        ->and($this->s3->calls)->toBe([])
        ->and($add('a.pdf', SupplierPaperAction::MAX_BYTES)->urls)->toHaveCount(4);
});

it('reads a date as a Lagos day: the day begins an hour before UTC\'s', function () {
    $s = papersSetUp();
    // 27 December in Lagos, still the 26th in UTC.
    app(Clock::class)->set('2026-12-26T23:30:00Z');

    expect(paperErrors(fn () => sendPaper($s, details: ['expires_on' => '2026-12-26'])))->toBe(['expires_on' => AddSupplierPaper::EXPIRED]);
    filePaper($s, PaperType::Agreement, details: ['signed_on' => '2026-12-27', 'expires_on' => '2026-12-27']);
    expect(checklistWords($s, PaperType::Agreement))->toBe('Clear · signed 27 Dec 2026 · expires 27 Dec 2026');

    app(Clock::class)->set('2026-12-27T22:59:59Z');
    expect(papersOnFile($s))->toBe(['Signed supplier agreement 1: Current']);
    app(Clock::class)->set('2026-12-27T23:00:00Z');
    expect(papersOnFile($s))->toBe(['Signed supplier agreement 1: Expired'])
        ->and(checklistWords($s, PaperType::Agreement))->toBe('Needs action: expired on 27 Dec 2026');
});

it('refuses a bad file in one sentence: the current version stays and nothing of it is kept', function (Closure $bytes, string $words) {
    $s = papersSetUp();
    $current = filePaper($s);
    $kept = paperEvidence($current);
    $id = filePaper($s, bytes: $bytes());

    expect(paperWords($s, $id))->toBe($words)
        ->and(papersOnFile($s))->toBe(['CAC certificate 1: Current'])
        ->and(array_keys($this->s3->objects))->toBe([PaperEvidence::key(paperRecord($current)->upload_id)])
        ->and(paperEvidence($current))->toBe($kept)
        ->and($this->s3->uploads)->toBe([])
        ->and(array_slice(paperActions($s), 2))->toBe([AddSupplierPaper::AUDIT_ACTION, SettleSupplierPaper::AUDIT_REFUSED])
        ->and(paperAudit($s)[3]->changes['reason'])->toBe($words);
})->with([
    'a WebP' => [fn () => Photos::make('webp', 80, 60), PaperRefused::NOT_A_PAPER],
    'a Word file' => [fn () => "PK\x03\x04".str_repeat('x', 100), PaperRefused::NOT_A_PAPER],
    'HTML named .pdf' => [fn () => '<html>%PDF-1.7 %%EOF</html>', PaperRefused::NOT_A_PAPER],
    'a PDF cut short' => [fn () => substr(SupplierPapersOnFile::pdf('A'), 0, 300), PaperRefused::DAMAGED],
    'a PDF with a password, by reference' => [fn () => str_replace('/Root 1 0 R', '/Root 1 0 R /Encrypt 9 0 R', SupplierPapersOnFile::pdf('A')), PaperRefused::PASSWORD],
    'a PDF with a password, in place' => [fn () => str_replace('/Root 1 0 R', '/Root 1 0 R/Encrypt<</Filter/Standard>>', SupplierPapersOnFile::pdf('A')), PaperRefused::PASSWORD],
    'a truncated JPEG' => [fn () => substr($j = Photos::make('jpeg'), 0, intdiv(strlen($j), 2)), PaperRefused::DAMAGED],
    'a truncated PNG' => [fn () => substr($p = Photos::make('png'), 0, intdiv(strlen($p), 2)), PaperRefused::DAMAGED],
    'a blank image' => [fn () => Photos::flat(), PaperRefused::BLANK],
    'zero bytes' => [fn () => '', PaperRefused::BLANK],
    'too many pixels' => [fn () => Photos::claiming(10_000, 6_000), PaperRefused::TOO_MANY_PIXELS],
]);

it('takes a PDF that only mentions the word Encrypt', function () {
    $s = papersSetUp();
    $id = filePaper($s, bytes: str_replace('Helvetica', 'Helvetica /EncryptMetadata false', SupplierPapersOnFile::pdf('A')));
    expect(paperRecord($id)->status)->toBe(SupplierPaperStatus::Current);
});

it('refuses what the scan finds', function (string $format) {
    $s = papersSetUp();
    paperScanner()->findInNext();
    $id = filePaper($s, bytes: $format === 'pdf' ? null : Photos::make($format));

    expect(paperWords($s, $id))->toBe(PaperRefused::UNSAFE)->and($this->s3->objects)->toBe([]);
})->with(['pdf', 'jpeg']);

it('judges the size in storage, not the declared one, at completion and again in the check', function () {
    $s = papersSetUp();
    $intent = app(AddSupplierPaper::class)->handle($s['operations'], $s['supplier'], Id::generate(), 'a.pdf', 1000, paperDetails(PaperType::Cac));
    $this->s3->send($intent->urls[0], str_repeat('x', SupplierPaperAction::MAX_BYTES + 1));

    expect(app(CompleteSupplierPaper::class)->handle($s['operations'], $s['supplier'], $intent->paperId))->toBe(UploadStatus::Refused)
        ->and($this->s3->calls)->not->toContain('CompleteMultipartUpload')
        ->and(paperWords($s, $intent->paperId))->toBe(PaperRefused::TOO_BIG);

    Queue::fake();
    $id = filePaper($s);
    $upload = Upload::query()->findOrFail(paperRecord($id)->upload_id);
    $this->s3->objects[$upload->storage_key] = str_repeat('x', SupplierPaperAction::MAX_BYTES + 1);
    runPaperCheck($upload->id, 1);
    expect(paperWords($s, $id))->toBe(PaperRefused::TOO_BIG)->and(paperScanner()->calls())->toBe([]);
});

it('keeps an image upright at full size without its metadata, a HEIC as a JPEG', function (string $format, string $contentType, string $kept) {
    $s = papersSetUp();
    $id = filePaper($s, bytes: $format === 'sideways' ? Photos::sideways() : Photos::make($format, 900, 700));
    $bytes = (string) paperEvidence($id);
    $image = Photos::read($bytes);
    [$width, $height] = $format === 'sideways' ? [2000, 3000] : [900, 700];

    expect([$image->getImageWidth(), $image->getImageHeight()])->toBe([$width, $height])
        ->and($image->getImageFormat())->toBe($kept)
        ->and(paperRecord($id)->content_type)->toBe($contentType)
        ->and(paperRecord($id)->sha256)->toBe(hash('sha256', $bytes))
        ->and(Photos::isRed($image, $format === 'sideways' ? 0.95 : 0.05, 0.05))->toBeTrue();

    foreach (['SECRET-PLACE', 'Exif', 'A comment', 'tEXt', 'tIME'] as $trace) {
        expect($bytes)->not->toContain($trace);
    }
})->with([
    ['sideways', 'image/jpeg', 'JPEG'],
    ['jpeg', 'image/jpeg', 'JPEG'],
    ['png', 'image/png', 'PNG'],
    ['heic', 'image/jpeg', 'JPEG'],
]);

it('keeps a scan over 20 megapixels at its full size, well inside the check\'s time', function () {
    $s = papersSetUp();
    $started = hrtime(true);
    $id = filePaper($s, bytes: Photos::make('jpeg', 7000, 5000));
    $image = Photos::read((string) paperEvidence($id));

    expect([$image->getImageWidth(), $image->getImageHeight()])->toBe([7000, 5000])
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(60.0);
});

it('tries a scanner that is down 3 times, then says so, puts nothing on file, and the paper can be uploaded again', function () {
    $s = papersSetUp();
    Queue::fake();
    $id = filePaper($s);
    $upload = paperRecord($id)->upload_id;
    paperScanner()->script(ScriptedOutcome::Error, ScriptedOutcome::Timeout, ScriptedOutcome::Error);

    runPaperCheck($upload, 1)->assertReleased(10);
    runPaperCheck($upload, 2)->assertReleased(30);
    expect(paperWords($s, $id))->toBe('Checking');
    runPaperCheck($upload, 3)->assertNotReleased();

    expect(paperWords($s, $id))->toBe(SupplierPaperUpload::UNCHECKED)
        ->and(papersOnFile($s))->toBe([])
        ->and($this->s3->objects)->toBe([])
        ->and(paperActions($s))->toBe([AddSupplierPaper::AUDIT_ACTION, SettleSupplierPaper::AUDIT_UNCHECKED]);

    $again = filePaper($s);
    runPaperCheck(paperRecord($again)->upload_id, 1);
    expect(papersOnFile($s))->toBe(['CAC certificate 1: Current']);
});

it('puts nothing on file in production until a scanner is chosen', function () {
    $s = papersSetUp();
    app()->instance(FileScanner::class, new NoFileScanner);
    Queue::fake();
    $id = filePaper($s);
    runPaperCheck(paperRecord($id)->upload_id, 3);

    expect(paperWords($s, $id))->toBe(SupplierPaperUpload::UNCHECKED)->and($this->s3->objects)->toBe([]);
});

it('records a check that timed out after storing the paper as unchecked, and takes the stored bytes back', function () {
    $s = papersSetUp();
    Queue::fake();
    $id = filePaper($s);
    $upload = paperRecord($id)->upload_id;
    app(PaperEvidence::class)->store($upload, 'stored before the worker died', 'application/pdf');
    (new CheckSupplierPaper($upload))->failed(null);

    expect(paperWords($s, $id))->toBe(SupplierPaperUpload::UNCHECKED)->and($this->s3->objects)->toBe([]);
});

it('gives two uploads that pass together two numbers and one Current, the later to pass', function () {
    $s = papersSetUp();
    Queue::fake();
    $first = filePaper($s);
    $second = filePaper($s, by: $s['admin']);
    runPaperCheck(paperRecord($second)->upload_id, 1);
    runPaperCheck(paperRecord($first)->upload_id, 1);

    expect(paperRecord($second)->version)->toBe(1)
        ->and(paperRecord($second)->status)->toBe(SupplierPaperStatus::Replaced)
        ->and(paperRecord($first)->version)->toBe(2)
        ->and(paperRecord($first)->status)->toBe(SupplierPaperStatus::Current);

    // And the database allows one Current of a paper, and no second version of the same number.
    expect(fn () => DB::transaction(fn () => DB::table('supplier_papers')->where('id', $second)->update(['status' => 'current', 'replaced_by' => null, 'replaced_at' => null])))
        ->toThrow(QueryException::class, 'supplier_papers_one_current')
        ->and(fn () => DB::transaction(fn () => DB::table('supplier_papers')->where('id', $second)->update(['version' => 2])))
        ->toThrow(QueryException::class);
});

it('records the hash of what is stored, also when a run cut off since had stored it', function () {
    $s = papersSetUp();
    Queue::fake();
    $id = filePaper($s);
    app(PaperEvidence::class)->store(paperRecord($id)->upload_id, 'stored by an earlier run', 'application/pdf');
    runPaperCheck(paperRecord($id)->upload_id, 2);

    expect(paperEvidence($id))->toBe('stored by an earlier run')
        ->and(paperRecord($id)->sha256)->toBe(hash('sha256', 'stored by an earlier run'));
});

it('is safe to check twice', function () {
    $s = papersSetUp();
    $id = filePaper($s);
    $written = $this->s3->written;
    runPaperCheck(paperRecord($id)->upload_id, 1);

    expect($this->s3->written)->toBe($written)
        ->and(paperEvidence($id))->not->toBeNull()
        ->and(paperActions($s))->toHaveCount(2);
});

it('reads Expired from the next day; the item needs action and the approval is unchanged', function () {
    $s = papersSetUp();
    filePaper($s, PaperType::Agreement);
    filePaper($s, details: ['expires_on' => '2026-12-31']);
    filePaper($s, PaperType::Tin);
    SupplierBankDetailsOnFile::required($s['admin'], $s['supplier']);
    app(ApproveSupplier::class)->handle($s['admin'], $s['supplier']);
    app(Clock::class)->set('2027-01-01T09:00:00Z');
    $supplier = app(Suppliers::class)->find($s['supplier']);

    expect(papersOnFile($s))->toContain('CAC certificate 1: Expired')
        ->and(checklistWords($s, PaperType::Cac))->toBe('Needs action: expired on 31 Dec 2026')
        ->and($supplier->isApproved)->toBeTrue()
        ->and($supplier->progressWords())->toBe('8 of 9 clear')
        ->and(app(Suppliers::class)->list(Suppliers::NEEDS_ATTENTION))->toHaveCount(1);
});

it('holds back approval while a required paper is expired, naming it, but not approval with a reason', function () {
    $s = papersSetUp();
    filePaper($s, PaperType::Agreement);
    filePaper($s, details: ['expires_on' => '2026-12-31']);
    filePaper($s, PaperType::Tin);
    app(Clock::class)->set('2027-01-01T09:00:00Z');

    SupplierBankDetailsOnFile::required($s['admin'], $s['supplier']);
    expect(fn () => app(ApproveSupplier::class)->handle($s['admin'], $s['supplier']))
        ->toThrow(TransitionRefused::class, '1 required item needs action: CAC certificate')
        ->and(app(Suppliers::class)->find($s['supplier'])->isApproved)->toBeFalse()
        ->and(app(ApproveSupplierWithReason::class)->handle($s['admin'], $s['supplier'], 'A new one is on its way')->isApproved)->toBeTrue();
});

it('withdraws the current version with a reason: kept, openable, the item needs action, and no older one comes back', function () {
    $s = papersSetUp();
    filePaper($s);
    $id = filePaper($s);
    $withdraw = fn (string $reason, ?StaffMember $by = null) => app(WithdrawSupplierPaper::class)->handle($by ?? $s['operations'], $s['supplier'], $id, $reason);

    expect(fn () => $withdraw('  '))->toThrow(InvalidSupplierDetails::class)
        ->and(paperRecord($id)->status)->toBe(SupplierPaperStatus::Current);
    $withdraw('Wrong company');
    $row = app(SupplierPapers::class)->find($s['supplier'], $id);

    expect($row->status)->toBe('Withdrawn by Chika Operations on Sat 26 Dec, 10:00 am')
        ->and($row->withdrawnReason)->toBe('Wrong company')
        ->and(papersOnFile($s)[1])->toStartWith('CAC certificate 1: Replaced')
        ->and(checklistWords($s, PaperType::Cac))->toBe('Needs action: not on file')
        ->and(paperEvidence($id))->not->toBeNull()
        ->and(last(paperAudit($s))->changes)->toMatchArray(['paper' => 'CAC certificate', 'version' => 2, 'reason' => 'Wrong company'])
        ->and(fn () => $withdraw('Again'))->toThrow(TransitionRefused::class, WithdrawSupplierPaper::NOT_CURRENT);

    // The next one goes on from the last number.
    expect(paperRecord(filePaper($s))->version)->toBe(3);
});

it('never touches a stored paper again, whatever Action runs', function () {
    $s = papersSetUp();
    $ids = [filePaper($s, PaperType::Agreement), filePaper($s), filePaper($s, bytes: Photos::make('png')), filePaper($s, PaperType::Tin)];
    $stored = $this->s3->objects;
    $written = count($this->s3->written);

    app(WithdrawSupplierPaper::class)->handle($s['operations'], $s['supplier'], $ids[2], 'Wrong one');
    app(ApproveSupplierWithReason::class)->handle($s['admin'], $s['supplier'], 'Agreed');
    app(EditSupplier::class)->handle($s['operations'], $s['supplier'], ['tin' => null], 'Asking again');
    app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $ids[0]);
    app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $ids[1]);
    app(Clock::class)->set('2027-06-01T09:00:00Z');
    app(CleanUpUploads::class)->handle();
    app(PaperEvidence::class)->takeBackUnlessOnFile(paperRecord($ids[0])->upload_id);

    expect($this->s3->objects)->toBe($stored)->and($this->s3->written)->toHaveCount($written);
});

it('lets go of an upload at once when stopped while sent or checked, and leaves nothing', function (bool $completed) {
    $s = papersSetUp();
    Queue::fake();
    $id = $completed ? filePaper($s) : sendPaper($s);
    $upload = paperRecord($id)->upload_id;

    expect(app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $id))->toBeTrue()
        ->and(app(SupplierPapers::class)->incoming($s['supplier']))->toBe([])
        ->and($this->s3->objects)->toBe([])
        ->and($this->s3->uploads)->toBe([])
        ->and(paperActions($s))->toBe([AddSupplierPaper::AUDIT_ACTION, StopSupplierPaper::AUDIT_STOPPED])
        ->and(app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $id))->toBeFalse();

    runPaperCheck($upload, 1);
    expect(papersOnFile($s))->toBe([])->and($this->s3->objects)->toBe([]);
})->with([false, true]);

it('puts nothing on file, and leaves nothing, when stopped while its check runs', function (string $during) {
    $s = papersSetUp();
    Queue::fake();
    $id = filePaper($s);
    $upload = paperRecord($id)->upload_id;
    $this->s3->before = function (string $operation) use ($during, $s, $id) {
        if ($operation === $during) {
            $this->s3->before = null;
            app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $id);
        }
    };
    runPaperCheck($upload, 3);

    expect(SupplierPaper::query()->count())->toBe(0)->and($this->s3->objects)->toBe([]);
})->with(['GetObject', 'PutObject']);

it('takes the stored bytes back later when storage would not delete them at once', function () {
    $s = papersSetUp();
    Queue::fake();
    $id = filePaper($s);
    $upload = paperRecord($id)->upload_id;
    app(PaperEvidence::class)->store($upload, 'stored', 'application/pdf');
    $this->s3->down = ['DeleteObject'];
    app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $id);
    Queue::assertPushed(CheckSupplierPaper::class, 2);

    runPaperCheck($upload, 1)->assertReleased(10);
    $this->s3->down = [];
    runPaperCheck($upload, 2)->assertNotReleased();
    expect($this->s3->keys('evidence/'))->toBe([]);
});

it('takes the stored bytes back in the hourly clean-up when every try failed, and leaves a paper on file alone', function (bool $stopped) {
    $s = papersSetUp();
    $kept = filePaper($s);
    Queue::fake();
    $id = filePaper($s, PaperType::Tin);
    $upload = paperRecord($id)->upload_id;
    app(PaperEvidence::class)->store($upload, 'stored by a run cut off since', 'application/pdf');
    $this->s3->down = ['DeleteObject'];

    if ($stopped) {
        app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $id);
    } else {
        paperScanner()->script(ScriptedOutcome::Error, ScriptedOutcome::Error, ScriptedOutcome::Error);
    }

    foreach ([1, 2, 3] as $attempt) {
        runPaperCheck($upload, $attempt);
    }

    // The clean-up fails too while storage does, also once a stopped upload's row could go.
    app(Clock::class)->advance('61 minutes');
    app(CleanUpUploads::class)->handle();
    expect($this->s3->objects)->toHaveKey(PaperEvidence::key($upload))
        ->and(Upload::query()->whereKey($upload)->exists())->toBeTrue();

    $this->s3->down = [];
    app(CleanUpUploads::class)->handle();
    expect(array_keys($this->s3->objects))->toBe([PaperEvidence::key(paperRecord($kept)->upload_id)])
        ->and(Upload::query()->whereKey($upload)->exists())->toBe(! $stopped)
        ->and(papersOnFile($s))->toBe(['CAC certificate 1: Current']);
})->with(['stopped' => true, 'not checked' => false]);

it('leaves a paper on file alone when the clean-up clears its quarantine', function () {
    $s = papersSetUp();
    $this->s3->down = ['DeleteObject'];
    $id = filePaper($s);
    expect($this->s3->keys('quarantine/'))->toHaveCount(1);
    $this->s3->down = [];
    app(CleanUpUploads::class)->handle();

    expect(array_keys($this->s3->objects))->toBe([PaperEvidence::key(paperRecord($id)->upload_id)]);
});

it('reads someone else\'s upload as not found, and lets anyone who records dismiss a refused one', function () {
    $s = papersSetUp();
    $id = sendPaper($s);

    expect(fn () => app(StopSupplierPaper::class)->handle($s['admin'], $s['supplier'], $id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(CompleteSupplierPaper::class)->handle($s['admin'], $s['supplier'], $id))->toThrow(ModelNotFoundException::class);

    $refused = filePaper($s, bytes: 'not a paper');
    expect(app(StopSupplierPaper::class)->handle($s['admin'], $s['supplier'], $refused))->toBeTrue()
        ->and(SupplierPaper::query()->whereKey($refused)->exists())->toBeFalse()
        ->and(last(paperActions($s)))->toBe(StopSupplierPaper::AUDIT_DISMISSED);
});

it('answers one upload to the same key, and refuses it for another Supplier', function () {
    $s = papersSetUp();
    $key = Id::generate();
    $add = fn (string $supplier) => app(AddSupplierPaper::class)->handle($s['operations'], $supplier, $key, 'a.pdf', 1000, paperDetails(PaperType::Cac));
    $first = $add($s['supplier']);

    expect($add($s['supplier'])->paperId)->toBe($first->paperId)
        ->and(SupplierPaper::query()->count())->toBe(1)
        ->and(paperActions($s))->toHaveCount(1);

    $other = app(AddSupplier::class)->handle($s['admin'], ['legal_name' => 'Other Ltd'])->id;
    expect(paperErrors(fn () => $add($other)))->toBe(['paper' => AddSupplierPaper::BAD_KEY]);
    app(StopSupplierPaper::class)->handle($s['operations'], $s['supplier'], $first->paperId);
    expect(paperErrors(fn () => $add($s['supplier'])))->toBe(['paper' => AddSupplierPaper::STOPPED]);
});

it('says what did not arrive did not arrive, and refuses to finish a paper that expired while it was sent', function () {
    $s = papersSetUp();
    $id = app(AddSupplierPaper::class)->handle($s['operations'], $s['supplier'], Id::generate(), 'a.pdf', 1000, paperDetails(PaperType::Cac, ['expires_on' => '2026-12-26']))->paperId;
    $complete = fn () => app(CompleteSupplierPaper::class)->handle($s['operations'], $s['supplier'], $id);

    expect(paperErrors($complete))->toBe(['paper' => CompleteSupplierPaper::NOT_ARRIVED]);
    app(Clock::class)->set('2026-12-27T08:00:00Z');
    expect(paperErrors($complete))->toBe(['expires_on' => AddSupplierPaper::EXPIRED]);
});

it('removes an upload not completed for 24 hours, and forgets it an hour later', function () {
    $s = papersSetUp();
    $id = sendPaper($s);
    app(Clock::class)->set('2026-12-27T08:59:59Z');
    app(CleanUpUploads::class)->handle();
    expect(SupplierPaper::query()->count())->toBe(1);

    app(Clock::class)->set('2026-12-27T09:00:00Z');
    app(CleanUpUploads::class)->handle();
    expect(SupplierPaper::query()->count())->toBe(0)
        ->and($this->s3->uploads)->toBe([])
        ->and(last(paperAudit($s))->changes['reason'])->toBe('It was not sent within 24 hours.');

    app(Clock::class)->set('2026-12-27T11:00:00Z');
    app(CleanUpUploads::class)->handle();
    expect(Upload::query()->count())->toBe(0)->and($id)->not->toBe('');
});

it('queues a check that never finished again, an hour later', function () {
    $s = papersSetUp();
    Queue::fake();
    filePaper($s);
    app(Clock::class)->advance('59 minutes');
    app(CleanUpUploads::class)->handle();
    Queue::assertPushed(CheckSupplierPaper::class, 1);
    app(Clock::class)->advance('1 minute');
    app(CleanUpUploads::class)->handle();
    Queue::assertPushed(CheckSupplierPaper::class, 2);
});

it('refuses Finance every change in words naming who can, and saves nothing', function () {
    $s = papersSetUp();
    $id = filePaper($s);
    $before = DB::table('audit_entries')->count();

    foreach ([
        fn () => sendPaper($s, by: $s['finance']),
        fn () => app(CompleteSupplierPaper::class)->handle($s['finance'], $s['supplier'], $id),
        fn () => app(StopSupplierPaper::class)->handle($s['finance'], $s['supplier'], $id),
        fn () => app(WithdrawSupplierPaper::class)->handle($s['finance'], $s['supplier'], $id, 'Because'),
    ] as $call) {
        expect($call)->toThrow(CapabilityRefused::class, 'Operations');
    }

    expect(DB::table('audit_entries')->count())->toBe($before)->and(papersOnFile($s))->toBe(['CAC certificate 1: Current']);
});

it('leaves a Supplier approved before its papers approved, its new items at Needs action', function () {
    $s = papersSetUp();
    app(ApproveSupplierWithReason::class)->handle($s['admin'], $s['supplier'], 'Agreed');
    $supplier = app(Suppliers::class)->find($s['supplier']);

    expect($supplier->isApproved)->toBeTrue()->and($supplier->progressWords())->toBe('5 of 9 clear');

    foreach ([PaperType::Agreement, PaperType::Cac, PaperType::Tin, PaperType::SonNcc, PaperType::DistributorLetter] as $type) {
        expect(checklistWords($s, $type))->toBe('Needs action: not on file');
    }

    filePaper($s);
    expect(app(Suppliers::class)->find($s['supplier'])->isApproved)->toBeTrue();
});

it('lets Admin change whether each document item is required', function (PaperType $type, bool $startsRequired) {
    $s = papersSetUp();
    expect(app(Suppliers::class)->checklistSetting($type->value)->required)->toBe($startsRequired);
    app(SetChecklistItemRequired::class)->handle($s['admin'], $type->value, ! $startsRequired, 'Our rule now');
    expect(app(Suppliers::class)->checklistSetting($type->value)->required)->toBe(! $startsRequired);
})->with([
    [PaperType::Agreement, true], [PaperType::Cac, true], [PaperType::Tin, true],
    [PaperType::SonNcc, false], [PaperType::DistributorLetter, false],
]);

it('reads the current papers of all Suppliers in one query', function () {
    $s = papersSetUp();
    filePaper($s);
    app(AddSupplier::class)->handle($s['admin'], ['legal_name' => 'Other Ltd']);
    DB::enableQueryLog();
    app(Suppliers::class)->list();
    $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'supplier_papers'));
    DB::disableQueryLog();

    expect($reads)->toHaveCount(1);
});

it('declares every move and no other', function () {
    foreach (SupplierPaperStatus::cases() as $from) {
        foreach (SupplierPaperStatus::moves() as $name => $move) {
            expect(Transitions::target($from, $name) !== null)->toBe($from === ($name === SupplierPaperStatus::PROMOTE ? SupplierPaperStatus::Incoming : SupplierPaperStatus::Current));
        }
    }
});

it('holds its rules in the database too', function (array $change) {
    $s = papersSetUp();
    $id = filePaper($s, PaperType::SonNcc);

    expect(fn () => DB::transaction(fn () => DB::table('supplier_papers')->where('id', $id)->update($change)))->toThrow(QueryException::class);
})->with([
    'a type there is not' => [['type' => 'passport']],
    'a status there is not' => [['status' => 'expired']],
    'no expiry' => [['expires_on' => null]],
    'no name' => [['name' => null]],
    'a blank name' => [['name' => '']],
    'an agreement with no signed date' => [['type' => 'signed_agreement', 'name' => null, 'name_key' => '']],
    'a signed date on another type' => [['signed_on' => '2026-12-01']],
    'on file without its hash' => [['sha256' => null]],
    'back to incoming' => [['status' => 'incoming']],
    'replaced by no one' => [['status' => 'replaced']],
    'withdrawn with no reason' => [['status' => 'withdrawn', 'withdrawn_at' => '2026-12-26 09:00:00']],
]);

it('refuses to put a paper on file without what was stored', function () {
    $s = papersSetUp();
    Queue::fake();
    $upload = paperRecord(filePaper($s))->upload_id;

    expect(fn () => app(SettleSupplierPaper::class)->handle($upload, UploadStatus::PROMOTE))->toThrow(LogicException::class);
    expect(app(SettleSupplierPaper::class)->handle($upload, UploadStatus::PROMOTE, checked: new CheckedPaper(str_repeat('a', 64), 1, 'application/pdf')))->toBeTrue()
        ->and(app(SettleSupplierPaper::class)->handle($upload, UploadStatus::GIVE_UP))->toBeFalse()
        ->and(app(SettleSupplierPaper::class)->handle(Id::generate(), UploadStatus::GIVE_UP))->toBeFalse();
});

// The console.

it('takes a paper end to end through the console, and opens it by a redirect to a 5-minute address', function () {
    $s = papersSetUp();
    signInForPapers($this, $s['operations']);
    $base = "/console/suppliers/{$s['supplier']}/papers";
    $bytes = SupplierPapersOnFile::pdf('A paper');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });

    $intent = $this->postJson($base, ['key' => Id::generate(), 'file' => PAPER_FILE, 'size' => strlen($bytes), ...paperDetails(PaperType::DistributorLetter)])->assertOk()
        ->assertJson(['state' => 'uploading', 'label' => 'Authorised-distributor letter: Hikvision']);
    $id = $intent->json('paper');
    $this->getJson($base)->assertOk()->assertJsonPath('papers.0.state', 'uploading');
    $this->s3->send($intent->json('urls.0'), $bytes);
    $this->postJson("{$base}/{$id}/complete")->assertOk()->assertJson(['state' => 'ready']);
    $this->getJson($base)->assertOk()->assertExactJson(['papers' => [[
        'id' => $id, 'name' => 'Authorised-distributor letter: Hikvision', 'state' => 'on_file', 'words' => 'Checked. Version 1 is on file.',
    ]]]);

    $answer = $this->get("{$base}/{$id}/open")->assertStatus(302);
    $url = (string) $answer->headers->get('Location');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('http://storage.public.test:9000/test-bucket/evidence/supplier-papers/')
        ->and($query['X-Amz-Expires'])->toBe('300')
        ->and($query['response-content-type'])->toBe('application/pdf')
        ->and($query['response-content-disposition'])->toBe('inline; filename="authorised-distributor-letter-hikvision-v1.pdf"')
        ->and($answer->getContent())->toBe('')
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and(implode($logged))->not->toContain('X-Amz')
        ->and(implode($logged))->not->toContain('Okoro')
        ->and($this->get("/console/suppliers/{$s['supplier']}")->assertOk()->getContent())->not->toContain('X-Amz');
});

it('answers each endpoint per role', function (string $role, bool $changes) {
    $s = papersSetUp();
    $id = filePaper($s);
    $sent = sendPaper($s, by: $s[$role] === $s['finance'] ? $s['operations'] : $s[$role]);
    signInForPapers($this, $s[$role]);
    $base = "/console/suppliers/{$s['supplier']}/papers";
    $status = $changes ? 200 : 403;

    $this->get("{$base}/{$id}/open")->assertStatus(302);
    $this->getJson($base)->assertOk()->assertJsonCount($changes ? 2 : 1, 'papers');
    $this->postJson($base, ['key' => Id::generate(), 'file' => 'a.pdf', 'size' => 1000, ...paperDetails(PaperType::Tin)])->assertStatus($status);
    $this->postJson("{$base}/{$sent}/complete")->assertStatus($status);
    $third = sendPaper($s, by: $changes ? $s[$role] : $s['operations']);
    $this->postJson("{$base}/{$third}/stop")->assertStatus($status);

    if (! $changes) {
        expect($this->postJson("{$base}/{$third}/stop")->json('message'))->toContain('Operations');
    }
})->with([['admin', true], ['operations', true], ['finance', false]]);

it('answers refusals in words with their own status, and storage down as 503', function () {
    $s = papersSetUp();
    signInForPapers($this, $s['operations']);
    $base = "/console/suppliers/{$s['supplier']}/papers";
    $this->postJson($base, ['key' => Id::generate(), 'file' => 'a.pdf', 'size' => 1000, 'type' => 'other'])->assertStatus(422)
        ->assertJson(['message' => AddSupplierPaper::NAME_NEEDED, 'errors' => ['name' => AddSupplierPaper::NAME_NEEDED]]);
    $this->postJson($base, ['type' => ['x'], 'size' => 'big'])->assertStatus(422);
    $this->postJson($base.'/'.Id::generate().'/complete')->assertStatus(404)->assertJson(['message' => SupplierPapersController::NOT_FOUND]);
    $this->postJson('/console/suppliers/'.Id::generate().'/papers', ['key' => Id::generate()])->assertStatus(404);
    $this->s3->down = ['CreateMultipartUpload'];
    $this->postJson($base, ['key' => Id::generate(), 'file' => 'a.pdf', 'size' => 1000, ...paperDetails(PaperType::Tin)])->assertStatus(503)
        ->assertJson(['message' => SupplierPapersController::NO_STORAGE]);

    $id = tap(Id::generate(), fn () => $this->s3->down = []);
    $this->get("{$base}/{$id}/open")->assertNotFound();
    $id = filePaper($s);
    config(['filesystems.disks.s3.bucket' => '']);
    $this->get("{$base}/{$id}/open")->assertStatus(503);
});

it('gives no address to someone signed out, for another Supplier\'s paper, or for one not on file', function () {
    $s = papersSetUp();
    $id = filePaper($s);
    $incoming = sendPaper($s);
    $other = app(AddSupplier::class)->handle($s['admin'], ['legal_name' => 'Other Ltd'])->id;
    $base = "/console/suppliers/{$s['supplier']}/papers";

    $signedOut = $this->get("{$base}/{$id}/open")->assertRedirect();
    expect($signedOut->headers->get('Location'))->toContain('/console/login');
    $this->getJson($base)->assertUnauthorized();
    $this->postJson($base)->assertUnauthorized();
    $this->postJson("{$base}/{$incoming}/complete")->assertUnauthorized();
    $this->postJson("{$base}/{$incoming}/stop")->assertUnauthorized();

    signInForPapers($this, $s['operations']);

    foreach (["{$base}/{$incoming}/open", "/console/suppliers/{$other}/papers/{$id}/open"] as $address) {
        expect($this->get($address)->assertNotFound()->headers->has('Location'))->toBeFalse();
    }

    $this->postJson("/console/suppliers/{$other}/papers/{$incoming}/stop")->assertNotFound();
});

it('opens Replaced and Withdrawn versions too', function () {
    $s = papersSetUp();
    $ids = [filePaper($s), filePaper($s)];
    app(WithdrawSupplierPaper::class)->handle($s['operations'], $s['supplier'], $ids[1], 'Wrong one');
    signInForPapers($this, $s['finance']);

    foreach ($ids as $id) {
        $this->get("/console/suppliers/{$s['supplier']}/papers/{$id}/open")->assertStatus(302);
    }
});

it('opens a paper kept as a picture as what it is kept as', function (string $format, string $contentType, string $extension) {
    $s = papersSetUp();
    $id = filePaper($s, bytes: Photos::make($format, 900, 700));
    signInForPapers($this, $s['finance']);
    $url = (string) $this->get("/console/suppliers/{$s['supplier']}/papers/{$id}/open")->assertStatus(302)->headers->get('Location');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($query['response-content-type'])->toBe($contentType)
        ->and($query['response-content-disposition'])->toBe("inline; filename=\"cac-certificate-v1.{$extension}\"")
        ->and(app(SupplierPapers::class)->find($s['supplier'], $id)->fileWords())->toStartWith(strtoupper($extension).', ');
})->with([['png', 'image/png', 'png'], ['heic', 'image/jpeg', 'jpg']]);

it('says who is sending an upload, and offers Stop only to them', function () {
    $s = papersSetUp();
    $id = sendPaper($s);
    $address = "/console/suppliers/{$s['supplier']}";
    signInForPapers($this, $s['admin']);
    $this->get($address)->assertOk()->assertSee('Being sent by Chika Operations')->assertDontSee("stopPaper('{$id}')", false);
    signInForPapers($this, $s['operations']);
    $this->get($address)->assertOk()->assertSee(SupplierPaperUpload::NOT_SENT)->assertSee("stopPaper('{$id}')", false);
});

it('shows the panel after Agreement terms: every version in words, and the buttons for those who may record', function () {
    $s = papersSetUp();
    filePaper($s, PaperType::SonNcc);
    $id = filePaper($s, PaperType::SonNcc);
    filePaper($s, bytes: 'not a paper');
    $address = "/console/suppliers/{$s['supplier']}";
    signInForPapers($this, $s['operations']);
    $this->get($address)->assertOk()
        ->assertSeeInOrder(['Agreement terms', 'Papers', 'SON or NCC certificate: Hikvision', 'Version 2', 'Current', '18 Jun 2027', 'PDF, 1 KB', 'Added by Chika Operations',
            'Version 1', 'Replaced by Chika Operations', PaperRefused::NOT_A_PAPER, 'Dismiss', 'Add a paper…', 'Onboarding checklist'])
        ->assertSee('Withdraw…')->assertSee('New version…');

    signInForPapers($this, $s['finance']);
    $this->get($address)->assertOk()->assertSee('Version 2')->assertSee("papers/{$id}/open")
        ->assertDontSee('Withdraw…')->assertDontSee('New version…')->assertDontSee('Add a paper…')
        ->assertDontSee(PaperRefused::NOT_A_PAPER)->assertDontSee('data-paper-dialog', false);
});

it('withdraws from the page with a reason, and stops or dismisses an upload', function () {
    $s = papersSetUp();
    $id = filePaper($s);
    $refused = filePaper($s, bytes: 'not a paper');
    $this->actingAs($s['operations'], 'staff');
    $page = fn () => Livewire::test(SupplierPage::class, ['supplier' => $s['supplier']]);

    $page()->callAction('withdrawPaper', data: ['reason' => ''], arguments: ['paper' => $id])->assertHasActionErrors(['reason']);
    $page()->callAction('withdrawPaper', data: ['reason' => 'Wrong company'], arguments: ['paper' => $id])->assertHasNoActionErrors()
        ->assertSet('notice', 'Withdrew CAC certificate, version 1.')->assertSee('Reason: Wrong company')->assertDispatched('paper-removed');
    $page()->call('stopPaper', $refused)->assertSet('notice', 'CAC certificate: this upload is gone. Nothing on file was changed.')->assertDispatched('paper-removed');

    $this->actingAs($s['finance'], 'staff');
    $page()->assertActionHidden('withdrawPaper')->call('stopPaper', $refused)->assertSet('noticeIsRefusal', true);
});

it('says so when the check finished before the stop', function () {
    $s = papersSetUp();
    $id = filePaper($s);
    $this->actingAs($s['operations'], 'staff');

    Livewire::test(SupplierPage::class, ['supplier' => $s['supplier']])->call('stopPaper', $id)
        ->assertSet('notice', 'This paper: it was already checked or removed. See the list of papers.');
    expect(papersOnFile($s))->toBe(['CAC certificate 1: Current']);
});

it('never logs a file\'s name, whatever goes wrong', function () {
    $s = papersSetUp();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });
    Queue::fake();
    $id = filePaper($s);
    $upload = paperRecord($id)->upload_id;

    foreach (['GetObject', 'PutObject', 'HeadObject'] as $attempt => $operation) {
        $this->s3->down = [$operation];
        runPaperCheck($upload, $attempt + 1);
    }

    expect($logged)->not->toBe([])->and(implode($logged))->not->toContain('Okoro')->and(implode($logged))->not->toContain('X-Amz')
        ->and(serialize(new CheckSupplierPaper($upload)))->not->toContain('Okoro');
});
