<?php

use App\Modules\Catalogue\Actions\AddProductImage;
use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Actions\CompleteProductImage;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\CreateProductRange;
use App\Modules\Catalogue\Actions\DiscontinueProduct;
use App\Modules\Catalogue\Actions\InvalidProductDetails;
use App\Modules\Catalogue\Actions\MakeMainProductImage;
use App\Modules\Catalogue\Actions\MakeProductActive;
use App\Modules\Catalogue\Actions\ProductImageAction;
use App\Modules\Catalogue\Actions\RemoveProductImage;
use App\Modules\Catalogue\Actions\SetFirstActiveSupplier;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Actions\SettleProductImage;
use App\Modules\Catalogue\Actions\StopProductImage;
use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Fakes\FakeFileScanner;
use App\Modules\Catalogue\Http\ProductPhotosController;
use App\Modules\Catalogue\Images\CheckProductPhoto;
use App\Modules\Catalogue\Images\PhotoChecker;
use App\Modules\Catalogue\Images\PhotoProcessor;
use App\Modules\Catalogue\Images\PhotoRefused;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Catalogue\Providers\CatalogueServiceProvider;
use App\Modules\Catalogue\Providers\NoFileScanner;
use App\Modules\Catalogue\Queries\ProductImageRow;
use App\Modules\Catalogue\Queries\ProductImages;
use App\Modules\Shared\Actions\CleanUpUploads;
use App\Modules\Shared\Actions\SettleUpload;
use App\Modules\Shared\Actions\StartUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Providers\ProviderErrored;
use App\Modules\Shared\Providers\ScriptedOutcome;
use App\Modules\Shared\Queries\AuditEntry;
use App\Modules\Shared\Queries\AuditTrail;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\StatusTables\Transitions;
use App\Modules\Shared\Support\Id;
use App\Modules\Shared\Uploads\UploadStatus;
use App\Modules\Shared\Uploads\UploadStorage;
use App\Modules\Staff\Actions\DeactivateStaffAccount;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Http\StaffSession;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\ProductFactory;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeS3;
use Tests\Support\IccProfile;
use Tests\Support\Photos;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

const FILE_NAME = 'front view of unit 7.jpg';

beforeEach(function () {
    $this->withoutVite();
    app(Clock::class)->set('2026-11-30T09:00:00Z');
    StaffConsole::useConsole();
    $this->s3 = FakeS3::install();
});

afterEach(fn () => app(Clock::class)->reset());

/**
 * The founder's Admin, Operations, Finance, and a draft NVR-0208.
 *
 * @return array{admin: mixed, operations: mixed, finance: mixed, northgate: string, product: string}
 */
function photosSetUp(): array
{
    $admin = StaffConsole::admin();
    $operations = StaffConsole::active($admin, StaffRole::Operations, 'Chika Operations');
    $finance = StaffConsole::active($admin, StaffRole::Finance, 'Bola Finance');
    $range = app(CreateProductRange::class)->handle($admin, 'Recorders', 'none')->id;
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    app(ApproveSupplierWithReason::class)->handle($admin, $northgate, 'Its papers are on their way');
    $product = app(CreateProduct::class)->handle($operations, [...ProductFactory::COMPLETE, 'product_range_id' => $range])->id;

    return compact('admin', 'operations', 'finance', 'northgate', 'product');
}

function goLive(array $s): void
{
    app(SetSupplierCost::class)->handle($s['operations'], $s['product'], $s['northgate'], '55.00');
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $s['product'], $s['northgate']);
    app(MakeProductActive::class)->handle($s['operations'], $s['product']);
}

/** An intent, with every part sent to storage but the upload not completed: the photo's id. */
function sendPhoto(array $s, string $bytes, ?string $reason = null, ?string $key = null, string $name = FILE_NAME): string
{
    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], $key ?? Id::generate(), $name, max(1, strlen($bytes)), $reason);

    foreach ($intent->urls as $i => $url) {
        test()->s3->send($url, substr($bytes, $i * $intent->partBytes, $intent->partBytes));
    }

    return $intent->photoId;
}

/** A photo sent and completed; with the sync queue, checked at once. */
function addPhoto(array $s, string $bytes, ?string $reason = null): string
{
    $id = sendPhoto($s, $bytes, $reason);
    app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $id);

    return $id;
}

function photoRow(array $s, string $id): ?ProductImageRow
{
    return app(ProductImages::class)->find($s['product'], $id);
}

function uploadOf(string $photoId): Upload
{
    return Upload::query()->findOrFail(ProductImage::query()->findOrFail($photoId)->upload_id);
}

/** @return list<string> the actions in the Product's History about photos, oldest first */
function photoActions(array $s): array
{
    $entries = array_filter(app(AuditTrail::class)->historyOfEach([['products', $s['product']]], 200), fn (AuditEntry $e): bool => str_contains($e->action, 'photo'));

    return array_reverse(array_values(array_map(fn (AuditEntry $e): string => $e->action, $entries)));
}

function photoRefusal(Closure $call): Throwable
{
    try {
        $call();
    } catch (InvalidProductDetails|TransitionRefused|CapabilityRefused|ModelNotFoundException $e) {
        return $e;
    }

    throw new LogicException('The call was not refused.');
}

function scanner(): FakeFileScanner
{
    $scanner = app(FileScanner::class);
    assert($scanner instanceof FakeFileScanner);

    return $scanner;
}

/** Signs in, and no one else is: a second member's session starts afresh. */
function signInOnlyAs(TestCase $test, StaffMember $member): void
{
    $test->flushSession();
    auth()->forgetGuards();
    StaffConsole::signIn($test, $member);
}

/** The job as the worker runs it on its $attempt-th try. */
function runCheck(string $uploadId, int $attempt): CheckProductPhoto
{
    $job = (new CheckProductPhoto($uploadId))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

// The I/O matrix.

it('takes a sideways 3000 px JPEG with GPS: upright, three WebP sizes, no metadata, each keyed by its hash, audited', function () {
    $s = photosSetUp();
    $original = Photos::sideways();
    expect($original)->toContain('SECRET-PLACE');
    $id = addPhoto($s, $original);

    $row = photoRow($s, $id);
    expect($row->status)->toBe(UploadStatus::Ready)
        ->and($row->words())->toBe('Ready')
        ->and($row->isMain)->toBeTrue()
        ->and($row->bytes)->toBe(strlen($original));

    foreach ([320 => 480, 640 => 960, 1280 => 1920] as $width => $height) {
        $bytes = $this->s3->objects[PhotoChecker::mediaKey($row->media[$width])];
        $photo = Photos::read($bytes);

        expect(hash('sha256', $bytes))->toBe($row->media[$width])
            ->and([$photo->getImageWidth(), $photo->getImageHeight()])->toBe([$width, $height])
            ->and(array_diff(Photos::webpChunks($bytes), ['VP8 ', 'VP8L', 'VP8X', 'ALPH']))->toBe([])
            ->and($bytes)->not->toContain('SECRET-PLACE')
            ->and($bytes)->not->toContain('Exif')
            ->and($bytes)->not->toContain('A comment')
            // Turned a quarter to the right: what was top left is top right.
            ->and(Photos::isRed($photo, 0.95, 0.05))->toBeTrue()
            ->and(Photos::isRed($photo, 0.05, 0.05))->toBeFalse();
    }

    expect($this->s3->keys('quarantine/'))->toBe([])
        ->and($this->s3->keys('media/'))->toHaveCount(3)
        ->and(photoActions($s))->toBe([AddProductImage::AUDIT_ACTION, SettleProductImage::AUDIT_READY]);
});

it('never enlarges a small photo: 320, and 500 for both larger sizes', function () {
    $s = photosSetUp();
    $row = photoRow($s, addPhoto($s, Photos::make('jpeg', 500, 400)));
    $width = fn (int $size): int => Photos::read($this->s3->objects[PhotoChecker::mediaKey($row->media[$size])])->getImageWidth();

    expect([$width(320), $width(640), $width(1280)])->toBe([320, 500, 500])
        ->and($row->media[640])->toBe($row->media[1280])
        ->and($this->s3->keys('media/'))->toHaveCount(2);
});

it('converts a photo of every type it takes', function (string $format) {
    $s = photosSetUp();
    $row = photoRow($s, addPhoto($s, Photos::make($format)));

    expect($row->words())->toBe('Ready')
        ->and(Photos::read($this->s3->objects[PhotoChecker::mediaKey($row->media[320])])->getImageWidth())->toBe(320);
})->with(['jpeg', 'png', 'webp', 'heic']);

it('refuses, in one plain sentence, deletes it from quarantine and serves nothing of it', function (Closure $bytes, string $words) {
    $s = photosSetUp();
    $id = addPhoto($s, $bytes());

    expect(photoRow($s, $id)->words())->toBe($words)
        ->and(photoRow($s, $id)->status)->toBe(UploadStatus::Refused)
        ->and(photoRow($s, $id)->media)->toBe([])
        ->and($this->s3->objects)->toBe([])
        ->and($this->s3->uploads)->toBe([])
        ->and(photoActions($s))->toBe([AddProductImage::AUDIT_ACTION, SettleProductImage::AUDIT_REFUSED])
        ->and(uploadOf($id)->object_cleared_at)->not->toBeNull();
})->with([
    'a PDF named photo.jpg' => [fn () => "%PDF-1.7\n".str_repeat('x', 500), PhotoRefused::NOT_A_PHOTO],
    'an SVG' => [fn () => '<svg xmlns="http://www.w3.org/2000/svg"/>', PhotoRefused::NOT_A_PHOTO],
    'a GIF' => [fn () => Photos::make('gif', 50, 50), PhotoRefused::NOT_A_PHOTO],
    'an AVIF' => [fn () => "\0\0\0\x1cftypavif\0\0\0\0mif1miaf".str_repeat('x', 50), PhotoRefused::NOT_A_PHOTO],
    'a truncated JPEG' => [fn () => substr($j = Photos::make('jpeg'), 0, intdiv(strlen($j), 2)), PhotoRefused::DAMAGED],
    'a JPEG cut in its header' => [fn () => substr(Photos::make('jpeg'), 0, 100), PhotoRefused::DAMAGED],
    'a truncated PNG' => [fn () => substr($p = Photos::make('png'), 0, intdiv(strlen($p), 2)), PhotoRefused::DAMAGED],
    'a truncated WebP' => [fn () => substr($w = Photos::make('webp'), 0, intdiv(strlen($w), 2)), PhotoRefused::DAMAGED],
    'a truncated HEIC' => [fn () => substr($h = Photos::make('heic'), 0, (int) (strlen($h) * .8)), PhotoRefused::DAMAGED],
    'three bytes of a JPEG' => [fn () => "\xFF\xD8\xFF", PhotoRefused::DAMAGED],
    'one flat colour' => [fn () => Photos::flat(), PhotoRefused::BLANK],
    'zero bytes' => [fn () => '', PhotoRefused::BLANK],
    'more pixels than the limit' => [fn () => Photos::claiming(10_000, 6_000), PhotoRefused::TOO_MANY_PIXELS],
    'a side over the limit' => [fn () => Photos::claiming(16_001, 10), PhotoRefused::TOO_MANY_PIXELS],
]);

it('judges the size in storage, not the declared one, at completion and again in the check', function () {
    $s = photosSetUp();
    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], Id::generate(), 'a.jpg', 1000);
    $this->s3->send($intent->urls[0], str_repeat('x', ProductImageAction::MAX_BYTES + 1));

    expect(app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $intent->photoId))->toBe(UploadStatus::Refused)
        // Never put together, and never scanned.
        ->and($this->s3->calls)->not->toContain('CompleteMultipartUpload')
        ->and(scanner()->calls())->toBe([]);

    Queue::fake();
    $id = sendPhoto($s, Photos::make('jpeg'));
    app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $id);
    $upload = uploadOf($id);
    $this->s3->objects[$upload->storage_key] = str_repeat('x', ProductImageAction::MAX_BYTES + 1);
    runCheck($upload->id, 1);

    expect(photoRow($s, $id)->words())->toBe(PhotoRefused::TOO_BIG)->and(scanner()->calls())->toBe([]);
});

it('refuses a photo too large, or empty, before anything is sent', function (int $size, string $words) {
    $s = photosSetUp();
    $refusal = photoRefusal(fn () => app(AddProductImage::class)->handle($s['operations'], $s['product'], Id::generate(), 'a.jpg', $size));

    expect($refusal->errors)->toBe(['photo' => $words])
        ->and($this->s3->calls)->toBe([])
        ->and(Upload::query()->count())->toBe(0);
})->with([[ProductImageAction::MAX_BYTES + 1, PhotoRefused::TOO_BIG], [0, PhotoRefused::BLANK], [-1, PhotoRefused::BLANK]]);

it('takes exactly 10 MB', function () {
    $s = photosSetUp();
    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], Id::generate(), 'a.jpg', ProductImageAction::MAX_BYTES);

    expect($intent->urls)->toHaveCount(2)->and(array_sum([$intent->partBytes, $intent->partBytes]))->toBe(ProductImageAction::MAX_BYTES);
});

it('refuses what the scan finds, before decoding it, and deletes it', function () {
    $s = photosSetUp();
    scanner()->findInNext();
    // Truncated too: the scan's refusal comes first.
    $id = addPhoto($s, substr($j = Photos::make('jpeg'), 0, intdiv(strlen($j), 2)));

    expect(photoRow($s, $id)->words())->toBe(PhotoRefused::UNSAFE)->and($this->s3->objects)->toBe([]);
});

it('checks type and pixel dimensions before the scan', function () {
    $s = photosSetUp();
    addPhoto($s, '%PDF-1.7');
    addPhoto($s, Photos::claiming(10_000, 6_000));
    expect(scanner()->calls())->toBe([]);
});

it('answers one upload and one row to the same key from the same person, with the parts\' addresses again', function () {
    $s = photosSetUp();
    $key = Id::generate();
    $add = fn (string $product) => app(AddProductImage::class)->handle($s['operations'], $product, $key, 'a.jpg', 1000);
    $first = $add($s['product']);
    $second = $add($s['product']);

    expect($second->photoId)->toBe($first->photoId)
        ->and($second->urls)->toHaveCount(1)
        ->and(array_count_values($this->s3->calls)['CreateMultipartUpload'])->toBe(1)
        ->and(Upload::query()->count())->toBe(1)
        ->and(ProductImage::query()->count())->toBe(1)
        ->and(photoActions($s))->toBe([AddProductImage::AUDIT_ACTION]);

    // Another person's same key is another upload.
    expect(app(AddProductImage::class)->handle($s['admin'], $s['product'], $key, 'a.jpg', 1000)->photoId)->not->toBe($first->photoId);

    // The same key for another Product is refused, not answered.
    $other = app(CreateProduct::class)->handle($s['operations'], ['sku' => 'NVR-2', 'name' => 'Other', 'product_range_id' => DB::table('product_ranges')->value('id')])->id;
    expect(photoRefusal(fn () => $add($other))->getMessage())->toBe(AddProductImage::BAD_KEY);

    // A removed photo's key starts nothing.
    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $first->photoId);
    expect(photoRefusal(fn () => $add($s['product']))->getMessage())->toBe(AddProductImage::REMOVED);
});

it('stamps the upload by the Clock, under quarantine/ with the server\'s own key, and presigns for the public endpoint', function () {
    $s = photosSetUp();
    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], Id::generate(), '../../media/x.webp', 1000);
    $upload = uploadOf($intent->photoId);

    expect($upload->upload_started_at->toIso8601ZuluString())->toBe('2026-11-30T09:00:00Z')
        ->and($upload->storage_key)->toBe('quarantine/'.$upload->id)
        ->and($upload->file_name)->toBe('x.webp')
        ->and($intent->urls[0])->toStartWith('http://storage.public.test:9000/test-bucket/quarantine/'.$upload->id.'?')
        ->and($intent->urls[0])->toContain('X-Amz-Signature=')
        ->and($intent->urls[0])->not->toContain('checksum')
        ->and($intent->urls[0])->not->toContain('x.webp');
});

it('keeps a name on one line, without control or text-direction characters', function (string $name, string $kept) {
    $upload = app(StartUpload::class)->handle(Actor::staff(Id::generate()), 'test', Id::generate(), $name, 1);
    expect($upload->fileName)->toBe($kept);
})->with([
    ["a\nb\u{202E}gpj.exe", 'a b gpj.exe'],
    ['C:\\fakepath\\front.jpg', 'front.jpg'],
    ["\xFF\xFE", '??'],
    ['   ', 'file'],
    [str_repeat('é', 300), str_repeat('é', 255)],
]);

it('resumes an intent whose storage call failed, with the same key', function () {
    $s = photosSetUp();
    $key = Id::generate();
    $this->s3->down = ['CreateMultipartUpload'];
    expect(fn () => app(AddProductImage::class)->handle($s['operations'], $s['product'], $key, 'a.jpg', 1000))->toThrow(ProviderErrored::class);

    $this->s3->down = [];
    expect(app(AddProductImage::class)->handle($s['operations'], $s['product'], $key, 'a.jpg', 1000)->urls)->toHaveCount(1)
        ->and(ProductImage::query()->count())->toBe(1);
});

it('completes once: a retry answers how it stands, and one cut off after storage put it together carries on', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = sendPhoto($s, Photos::make('jpeg'));
    $complete = fn () => app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $id);
    expect($complete())->toBe(UploadStatus::Checking)->and($complete())->toBe(UploadStatus::Checking);
    Queue::assertPushed(CheckProductPhoto::class, 1);

    $second = sendPhoto($s, Photos::make('jpeg'));
    $upload = uploadOf($second);
    app(UploadStorage::class)->complete($upload->storage_key, $upload->multipart_id, app(UploadStorage::class)->parts($upload->storage_key, $upload->multipart_id));
    expect(app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $second))->toBe(UploadStatus::Checking);
});

it('dispatches the check only once the completion has committed', function () {
    Queue::fake();
    $s = photosSetUp();
    addPhoto($s, Photos::make('jpeg'));
    Queue::assertPushed(CheckProductPhoto::class, fn (CheckProductPhoto $job): bool => $job->afterCommit === true);
    expect((new CheckProductPhoto('x'))->timeout)->toBeLessThan((int) config('queue.connections.database.retry_after'));
});

it('refuses to complete what never arrived', function () {
    $s = photosSetUp();
    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], Id::generate(), 'a.jpg', 1000);
    $refusal = fn () => photoRefusal(fn () => app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $intent->photoId))->getMessage();
    expect($refusal())->toBe(CompleteProductImage::NOT_ARRIVED);

    $this->s3->uploads = [];
    expect($refusal())->toBe(CompleteProductImage::NOT_ARRIVED);
});

it('retries a scanner that errors, then says the photo is unchecked and never shows it', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = addPhoto($s, Photos::make('jpeg'));
    $upload = uploadOf($id);
    scanner()->script(ScriptedOutcome::Error, ScriptedOutcome::Timeout, ScriptedOutcome::Refused);

    runCheck($upload->id, 1)->assertReleased(10);
    expect(photoRow($s, $id)->words())->toBe('Checking');
    runCheck($upload->id, 2)->assertReleased(30);
    expect(photoRow($s, $id)->words())->toBe('Checking');
    runCheck($upload->id, 3)->assertNotReleased();

    expect(photoRow($s, $id)->words())->toBe('We could not check this photo. Remove it and try again.')
        ->and($this->s3->objects)->toBe([])
        ->and(photoActions($s))->toBe([AddProductImage::AUDIT_ACTION, SettleProductImage::AUDIT_UNCHECKED]);

    // Nothing brings it back.
    runCheck($upload->id, 1);
    expect(photoRow($s, $id)->status)->toBe(UploadStatus::Unchecked);
});

it('retries a storage failure, which is not a verdict', function (string $operation) {
    Queue::fake();
    $s = photosSetUp();
    $id = addPhoto($s, Photos::make('jpeg'));
    $this->s3->down = [$operation];
    runCheck(uploadOf($id)->id, 1)->assertReleased();
    $this->s3->down = [];
    runCheck(uploadOf($id)->id, 2);
    expect(photoRow($s, $id)->words())->toBe('Ready');
})->with(['HeadObject', 'GetObject', 'PutObject']);

it('records a check that timed out, or whose worker died, as unchecked', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = addPhoto($s, Photos::make('jpeg'));
    (new CheckProductPhoto(uploadOf($id)->id))->failed(new RuntimeException('timed out'));
    expect(photoRow($s, $id)->status)->toBe(UploadStatus::Unchecked);
});

it('promotes nothing in production until a scanner is chosen', function () {
    $s = photosSetUp();
    app()->instance(FileScanner::class, new NoFileScanner);
    Queue::fake();
    $id = addPhoto($s, Photos::make('jpeg'));
    runCheck(uploadOf($id)->id, 3);

    expect(photoRow($s, $id)->status)->toBe(UploadStatus::Unchecked)
        ->and($this->s3->keys('media/'))->toBe([]);
});

it('binds the fake scanner outside testing and staging only in local, with no provider named', function (string $environment, mixed $provider, string $bound) {
    expect(CatalogueServiceProvider::scannerFor($environment, $provider))->toBe($bound);
})->with([
    ['local', null, FakeFileScanner::class],
    ['local', '', FakeFileScanner::class],
    ['local', 'some-provider', NoFileScanner::class],
    ['production', null, NoFileScanner::class],
    ['production', '', NoFileScanner::class],
    ['prod', null, NoFileScanner::class],
]);

it('is safe to run twice: the second run changes nothing and overwrites nothing', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = addPhoto($s, Photos::make('jpeg'));
    runCheck(uploadOf($id)->id, 1);
    $before = photoRow($s, $id);
    $written = $this->s3->written;
    runCheck(uploadOf($id)->id, 1);

    expect(photoRow($s, $id))->toEqual($before)->and($this->s3->written)->toBe($written)
        ->and(app(SettleProductImage::class)->handle(uploadOf($id)->id, UploadStatus::REFUSE, 'No.'))->toBeFalse();

    // The same photo again: its derivatives are there already, and stay as they were.
    $again = addPhoto($s, Photos::make('jpeg'));
    runCheck(uploadOf($again)->id, 1);
    expect(array_filter($this->s3->written, fn (string $key): bool => str_starts_with($key, 'media/')))->toHaveCount(3);
});

it('refuses Finance, and someone else\'s upload reads as not found, with nothing saved', function () {
    Queue::fake();
    $s = photosSetUp();
    $add = fn ($who) => app(AddProductImage::class)->handle($who, $s['product'], Id::generate(), 'a.jpg', 1000);
    expect(photoRefusal(fn () => $add($s['finance'])))->toBeInstanceOf(CapabilityRefused::class)
        ->and(Upload::query()->count())->toBe(0);

    $id = sendPhoto($s, Photos::make('jpeg'));

    foreach ([CompleteProductImage::class, RemoveProductImage::class, MakeMainProductImage::class] as $action) {
        expect(photoRefusal(fn () => app($action)->handle($s['finance'], $s['product'], $id)))->toBeInstanceOf(CapabilityRefused::class);
    }

    expect(photoRefusal(fn () => app(CompleteProductImage::class)->handle($s['admin'], $s['product'], $id)))->toBeInstanceOf(ModelNotFoundException::class)
        ->and(uploadOf($id)->status)->toBe(UploadStatus::Uploading)
        ->and($this->s3->objects)->toBe([]);

    // A photo is found on its own Product only.
    $other = app(CreateProduct::class)->handle($s['operations'], ['sku' => 'NVR-2', 'name' => 'Other', 'product_range_id' => DB::table('product_ranges')->value('id')])->id;
    expect(photoRefusal(fn () => app(RemoveProductImage::class)->handle($s['operations'], $other, $id)))->toBeInstanceOf(ModelNotFoundException::class);
});

it('refuses a ninth photo, counting every one not refused, and takes it once there is room', function () {
    Queue::fake();
    $s = photosSetUp();
    $ids = [];

    for ($i = 0; $i < 8; $i++) {
        $ids[] = sendPhoto($s, Photos::make('jpeg', 40, 30));
    }

    expect(photoRefusal(fn () => sendPhoto($s, 'x'))->getMessage())->toBe('A Product has at most 8 photos.')
        ->and(ProductImage::query()->count())->toBe(8);

    // A refused one no longer counts.
    app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $ids[0]);
    app(SettleProductImage::class)->handle(uploadOf($ids[0])->id, UploadStatus::REFUSE, PhotoRefused::BLANK);
    sendPhoto($s, 'x');
    expect(ProductImage::query()->count())->toBe(9);

    // A removed one does not either; its key, asked for again at the limit, is still answered.
    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $ids[1]);
    $key = Id::generate();
    $last = sendPhoto($s, 'x', key: $key);
    expect(sendPhoto($s, 'x', key: $key))->toBe($last);
});

it('locks the actor, the Product and then the upload', function () {
    $s = photosSetUp();
    DB::enableQueryLog();
    $id = addPhoto($s, Photos::make('jpeg'));
    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $id);
    $locks = array_values(array_map(
        fn (array $q): string => (string) preg_replace('/^.* from "(\w+)".*$/s', '$1', $q['query']),
        array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'for update') && ! str_contains($q['query'], '"jobs"')),
    ));

    expect(array_slice($locks, -4, 3))->toBe(['staff_members', 'products', 'uploads'])
        ->and(array_slice($locks, 0, 2))->toBe(['staff_members', 'products']);
});

it('needs a reason on an active Product to add, remove and make main, beside the field, and a draft needs none', function () {
    $s = photosSetUp();
    $first = addPhoto($s, Photos::make('jpeg'));
    $second = addPhoto($s, Photos::make('png'));
    goLive($s);

    foreach ([
        [AddProductImage::REASON_NEEDED, fn () => sendPhoto($s, 'x', '  ')],
        [RemoveProductImage::REASON_NEEDED, fn () => app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $first)],
        [MakeMainProductImage::REASON_NEEDED, fn () => app(MakeMainProductImage::class)->handle($s['operations'], $s['product'], $second, '')],
    ] as [$words, $call]) {
        $refusal = photoRefusal($call);
        expect($refusal->errors)->toBe(['reason' => $words]);
    }

    expect(app(ProductImages::class)->of($s['product']))->toHaveCount(2);

    addPhoto($s, Photos::make('webp'), 'New pack shot');
    app(MakeMainProductImage::class)->handle($s['operations'], $s['product'], $second, 'Shows the ports');
    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $first, 'Old box');
    $reasons = array_map(fn (AuditEntry $e) => $e->changes['reason'] ?? null, app(AuditTrail::class)->historyOfEach([['products', $s['product']]], 5));
    expect($reasons)->toContain('New pack shot')->toContain('Shows the ports')->toContain('Old box');
});

it('refuses to finish a photo begun with no reason once the Product has gone live', function () {
    $s = photosSetUp();
    $id = sendPhoto($s, Photos::make('jpeg'));
    goLive($s);
    expect(photoRefusal(fn () => app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $id))->errors)->toBe(['reason' => CompleteProductImage::NOW_ACTIVE]);
});

it('takes no photo changes on a discontinued Product, which still shows its ready photos', function () {
    $s = photosSetUp();
    $id = addPhoto($s, Photos::make('jpeg'));
    goLive($s);
    $sending = sendPhoto($s, Photos::make('jpeg'), 'More');
    app(DiscontinueProduct::class)->handle($s['operations'], $s['product'], 'Gone');

    foreach ([
        fn () => sendPhoto($s, 'x', 'Why'),
        fn () => app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $sending),
        fn () => app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $id, 'Why'),
        fn () => app(MakeMainProductImage::class)->handle($s['operations'], $s['product'], $id, 'Why'),
    ] as $call) {
        expect(photoRefusal($call))->toBeInstanceOf(TransitionRefused::class);
    }

    expect(app(ProductImages::class)->readyOf($s['product']))->toHaveCount(1);
});

it('makes the next photo main when the main one is removed, and "Make main" changes it, audited', function () {
    $s = photosSetUp();
    $refused = addPhoto($s, Photos::flat());
    $first = addPhoto($s, Photos::make('jpeg'));
    $second = addPhoto($s, Photos::make('png'));
    $third = addPhoto($s, Photos::make('webp'));
    $main = fn (): ?string => collect(app(ProductImages::class)->of($s['product']))->firstWhere('isMain', true)?->id;
    expect($main())->toBe($first);

    app(MakeMainProductImage::class)->handle($s['operations'], $s['product'], $third);
    expect($main())->toBe($third)
        ->and(array_map(fn (ProductImageRow $row): string => $row->id, app(ProductImages::class)->of($s['product'])))->toBe([$third, $refused, $first, $second])
        ->and(photoRefusal(fn () => app(MakeMainProductImage::class)->handle($s['operations'], $s['product'], $third))->getMessage())->toBe('This is the main photo already.')
        ->and(photoRefusal(fn () => app(MakeMainProductImage::class)->handle($s['operations'], $s['product'], $refused))->getMessage())->toBe('Only a photo that is ready can be the main photo.');

    $audit = app(AuditTrail::class)->latestFor('products', $s['product']);
    expect($audit->action)->toBe(MakeMainProductImage::AUDIT_ACTION)
        ->and($audit->changes)->toEqual(['photo' => $third, 'main_photo' => ['from' => $first, 'to' => $third]]);

    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $third);
    expect($main())->toBe($first)
        ->and(app(AuditTrail::class)->latestFor('products', $s['product'])->changes['was_main'])->toBeTrue();
});

it('promotes nothing when the photo is removed before its check runs, or while it does', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = addPhoto($s, Photos::make('jpeg'));
    $upload = uploadOf($id);
    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $id);
    expect($this->s3->objects)->toBe([]);
    runCheck($upload->id, 1);
    expect(ProductImage::query()->count())->toBe(0)->and($this->s3->keys('media/'))->toBe([]);

    $second = addPhoto($s, Photos::make('jpeg'));
    $upload = uploadOf($second);
    $removed = false;
    $this->s3->before = function (string $operation) use ($s, $second, &$removed): void {
        if ($operation === 'PutObject' && ! $removed) {
            $removed = true;
            app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $second);
        }
    };
    runCheck($upload->id, 1);
    $sha = substr($this->s3->keys('media/')[0], 6, 64);

    expect($removed)->toBeTrue()
        ->and(ProductImage::query()->count())->toBe(0)
        ->and(Upload::query()->find($upload->id)->status)->toBe(UploadStatus::Checking)
        ->and(app(ProductImages::class)->serves($sha))->toBeFalse();
});

it('leaves nothing behind when the photo is removed while storage puts it together', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = sendPhoto($s, Photos::make('jpeg'));
    $this->s3->before = function (string $operation) use ($s, $id): void {
        if ($operation === 'CompleteMultipartUpload') {
            app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $id);
        }
    };
    // The removal aborts the parts under the completion's feet: it fails, and nothing stays.
    expect(fn () => app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $id))->toThrow(ProviderErrored::class)
        ->and($this->s3->objects)->toBe([])
        ->and($this->s3->uploads)->toBe([]);
    Queue::assertNothingPushed();
});

// The scheduled clean-up.

it('removes an upload not completed for 24 hours: before, at and after its deadline, and twice', function (string $at, bool $removed) {
    Queue::fake();
    $s = photosSetUp();
    $id = sendPhoto($s, Photos::make('jpeg'));
    $completed = addPhoto($s, Photos::make('png'));
    app(Clock::class)->set($at);

    foreach ([1, 2] as $run) {
        $this->artisan('uploads:clean-up')->assertSuccessful();
        expect(ProductImage::query()->whereKey($id)->exists())->toBe(! $removed)
            ->and(ProductImage::query()->whereKey($completed)->exists())->toBeTrue()
            ->and(count($this->s3->uploads))->toBe($removed ? 0 : 1)
            ->and(Upload::query()->count())->toBe($removed ? 1 : 2);
    }

    expect(array_count_values(photoActions($s))[RemoveProductImage::AUDIT_ACTION] ?? 0)->toBe($removed ? 1 : 0);
})->with([
    'before' => ['2026-12-01T08:59:59Z', false],
    'at' => ['2026-12-01T09:00:00Z', true],
    'after' => ['2026-12-02T09:00:00Z', true],
]);

it('lets an abandoned upload go on a discontinued Product too', function () {
    $s = photosSetUp();
    sendPhoto($s, Photos::make('jpeg'));
    goLive($s);
    app(DiscontinueProduct::class)->handle($s['operations'], $s['product'], 'Gone');
    app(Clock::class)->advance('25 hours');
    app(CleanUpUploads::class)->handle();
    expect(Upload::query()->count())->toBe(0);
});

it('forgets a removed upload an hour later, clearing storage again', function () {
    $s = photosSetUp();
    $id = sendPhoto($s, Photos::make('jpeg'));
    $upload = uploadOf($id);
    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], $id);
    // A completion that landed as it was removed.
    $this->s3->objects[$upload->storage_key] = 'late';
    app(Clock::class)->advance('59 minutes');
    app(CleanUpUploads::class)->handle();
    expect(Upload::query()->count())->toBe(1);
    app(Clock::class)->advance('1 minute');
    app(CleanUpUploads::class)->handle();
    expect(Upload::query()->count())->toBe(0)->and($this->s3->objects)->toBe([]);
});

it('tries again to delete a refused photo that storage would not', function () {
    $s = photosSetUp();
    $this->s3->down = ['DeleteObject'];
    $id = addPhoto($s, '%PDF-1.7');
    expect(photoRow($s, $id)->words())->toBe(PhotoRefused::NOT_A_PHOTO)->and($this->s3->keys('quarantine/'))->toHaveCount(1);
    $this->s3->down = [];
    app(CleanUpUploads::class)->handle();
    expect($this->s3->objects)->toBe([])->and(photoRow($s, $id)->words())->toBe(PhotoRefused::NOT_A_PHOTO);
});

it('queues a check that never finished again, an hour later', function () {
    Queue::fake();
    $s = photosSetUp();
    addPhoto($s, Photos::make('jpeg'));
    app(Clock::class)->advance('59 minutes');
    app(CleanUpUploads::class)->handle();
    Queue::assertPushed(CheckProductPhoto::class, 1);
    app(Clock::class)->advance('1 minute');
    app(CleanUpUploads::class)->handle();
    Queue::assertPushed(CheckProductPhoto::class, 2);
});

it('runs the clean-up on a schedule, on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'uploads:clean-up'));
    expect($event)->not->toBeNull()->and($event->onOneServer)->toBeTrue()->and($event->expression)->toBe('0 * * * *');
});

// The pipeline's own rules.

it('declares every move and no other', function () {
    foreach (UploadStatus::cases() as $from) {
        foreach (UploadStatus::moves() as $name => $move) {
            $allowed = match ($name) {
                UploadStatus::CHECK => $from === UploadStatus::Uploading,
                default => $from === UploadStatus::Checking,
            };
            expect(Transitions::target($from, $name) !== null)->toBe($allowed);
        }
    }
});

it('settles an upload only inside an Action that holds its lock', function () {
    $s = photosSetUp();
    $id = sendPhoto($s, 'x');
    expect(fn () => app(SettleUpload::class)->handle(uploadOf($id)->id, UploadStatus::PROMOTE))->toThrow(LogicException::class);
});

it('holds its rules in the database too', function (Closure $write) {
    $s = photosSetUp();
    $id = sendPhoto($s, 'x');
    expect(fn () => DB::transaction(fn () => $write($id, uploadOf($id)->id)))->toThrow(QueryException::class);
})->with([
    'a key outside quarantine' => [fn ($id, $upload) => DB::table('uploads')->where('id', $upload)->update(['storage_key' => 'media/x'])],
    'an unknown status' => [fn ($id, $upload) => DB::table('uploads')->where('id', $upload)->update(['status' => 'served', 'checking_at' => now()])],
    'a refusal without its sentence' => [fn ($id, $upload) => DB::table('uploads')->where('id', $upload)->update(['status' => 'refused', 'checking_at' => now(), 'settled_at' => now()])],
    'one derivative of three' => [fn ($id) => DB::table('product_images')->where('id', $id)->update(['media_320' => str_repeat('a', 64)])],
    'a derivative that is not a hash' => [fn ($id) => DB::table('product_images')->where('id', $id)->update(['media_320' => str_repeat('Z', 64), 'media_640' => str_repeat('a', 64), 'media_1280' => str_repeat('a', 64)])],
    'an upload deleted under its photo' => [fn ($id, $upload) => DB::table('uploads')->where('id', $upload)->delete()],
]);

it('never logs a file\'s name, whatever goes wrong', function () {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$lines): void {
        $lines[] = $log->message.' '.json_encode($log->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    $s = photosSetUp();
    signInOnlyAs($this, $s['operations']);
    $this->s3->down = ['CreateMultipartUpload'];
    $this->postJson("/console/products/{$s['product']}/photos", ['key' => Id::generate(), 'name' => FILE_NAME, 'size' => 10])
        ->assertStatus(503)->assertJson(['message' => ProductPhotosController::NO_STORAGE]);
    $this->s3->down = [];
    scanner()->script(ScriptedOutcome::Error);
    addPhoto($s, Photos::make('jpeg'));
    $this->s3->down = ['DeleteObject'];
    addPhoto($s, '%PDF');

    expect($lines)->not->toBeEmpty()
        ->and(implode("\n", $lines))->not->toContain('front view')
        ->and(implode("\n", $lines))->toContain('catalogue.photo_check_failed');
});

it('keeps file names out of the audit trail and the queue', function () {
    $s = photosSetUp();
    addPhoto($s, Photos::make('jpeg'));
    expect(DB::table('audit_entries')->where('changes', 'like', '%front view%')->exists())->toBeFalse()
        ->and(serialize(new CheckProductPhoto('x')))->not->toContain('front view');
});

// The endpoints.

it('takes a photo end to end through the console: the intent, the parts, the completion, how it stands, and the picture', function () {
    $s = photosSetUp();
    signInOnlyAs($this, $s['operations']);
    $bytes = Photos::make('jpeg', 1600, 1200);
    $url = "/console/products/{$s['product']}/photos";
    $intent = $this->postJson($url, ['key' => Id::generate(), 'name' => FILE_NAME, 'size' => strlen($bytes), 'reason' => null])->assertOk()->json();
    $this->s3->send($intent['urls'][0], $bytes);
    $this->postJson("{$url}/{$intent['photo']}/complete")->assertOk()->assertJson(['state' => 'ready']);
    $this->getJson($url)->assertOk()->assertExactJson(['photos' => [['id' => $intent['photo'], 'name' => FILE_NAME, 'state' => 'ready', 'words' => 'Ready']]]);

    $sha = photoRow($s, $intent['photo'])->media[640];
    $picture = $this->get("/console/media/{$sha}.webp")->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($picture->headers->get('Cache-Control'))->toContain('max-age=31536000')->toContain('immutable')->toContain('private')
        ->and(hash('sha256', $picture->getContent()))->toBe($sha);
});

it('answers each refusal in words with its own status', function () {
    $s = photosSetUp();
    $url = "/console/products/{$s['product']}/photos";
    $intent = ['key' => Id::generate(), 'name' => 'a.jpg', 'size' => 10];
    $id = sendPhoto($s, 'x');

    signInOnlyAs($this, $s['finance']);
    $this->postJson($url, $intent)->assertForbidden();
    $this->postJson("{$url}/{$id}/complete")->assertForbidden();
    // Finance is shown ready photos only.
    $this->getJson($url)->assertOk()->assertExactJson(['photos' => []]);

    signInOnlyAs($this, $s['admin']);
    $this->postJson("{$url}/{$id}/complete")->assertNotFound()->assertJson(['message' => ProductPhotosController::NOT_FOUND]);
    $this->postJson($url, [...$intent, 'size' => ProductImageAction::MAX_BYTES + 1])->assertUnprocessable()->assertJson(['errors' => ['photo' => PhotoRefused::TOO_BIG]]);
    $this->postJson($url, ['key' => ['x'], 'name' => 5, 'size' => '10'])->assertUnprocessable();
    $this->postJson('/console/products/'.Id::generate().'/photos', $intent)->assertNotFound();
    $this->postJson('/console/products/not-an-id/photos', $intent)->assertNotFound();

    goLive($s);
    $this->postJson($url, $intent)->assertUnprocessable()->assertJson(['errors' => ['reason' => AddProductImage::REASON_NEEDED]]);
    app(DiscontinueProduct::class)->handle($s['operations'], $s['product'], 'Gone');
    $this->postJson($url, [...$intent, 'reason' => 'Why'])->assertConflict();
});

it('lets each role see a ready photo\'s picture and nothing else', function () {
    $s = photosSetUp();
    $ready = photoRow($s, addPhoto($s, Photos::make('jpeg')))->media[320];
    Queue::fake();
    $waiting = uploadOf(addPhoto($s, Photos::make('png')));

    foreach (['operations', 'finance', 'admin'] as $role) {
        signInOnlyAs($this, $s[$role]);
        $this->get("/console/media/{$ready}.webp")->assertOk();
        $this->get('/console/media/'.str_repeat('a', 64).'.webp')->assertNotFound();
        $this->get('/console/media/../'.$waiting->storage_key)->assertNotFound();
        $this->get("/console/media/{$waiting->id}.webp")->assertNotFound();
    }

    // Removed: no longer served, though its derivative stays in storage.
    app(RemoveProductImage::class)->handle($s['operations'], $s['product'], app(ProductImages::class)->readyOf($s['product'])[0]->id);
    $this->get("/console/media/{$ready}.webp")->assertNotFound();
    expect($this->s3->keys('media/'))->not->toBeEmpty();
});

it('answers 503 when storage does not answer for a picture', function () {
    $s = photosSetUp();
    $sha = photoRow($s, addPhoto($s, Photos::make('jpeg')))->media[320];
    $this->s3->down = ['GetObject'];
    signInOnlyAs($this, $s['operations']);
    $this->get("/console/media/{$sha}.webp")->assertStatus(503);
});

it('answers no endpoint to someone signed out, expired or deactivated', function () {
    $s = photosSetUp();
    $sha = photoRow($s, addPhoto($s, Photos::make('jpeg')))->media[320];
    $id = app(ProductImages::class)->readyOf($s['product'])[0]->id;
    $url = "/console/products/{$s['product']}/photos";
    $all = function () use ($url, $sha, $id): array {
        return [
            $this->getJson($url)->status(),
            $this->postJson($url, ['key' => Id::generate(), 'name' => 'a.jpg', 'size' => 10])->status(),
            $this->postJson("{$url}/{$id}/complete")->status(),
            $this->getJson("/console/media/{$sha}.webp")->status(),
        ];
    };

    expect($all())->toBe([401, 401, 401, 401]);

    foreach ([
        fn () => $this->getJson($url),
        fn () => $this->postJson($url, ['key' => Id::generate(), 'name' => 'a.jpg', 'size' => 10]),
        fn () => $this->postJson("{$url}/{$id}/complete"),
        fn () => $this->getJson("/console/media/{$sha}.webp"),
    ] as $call) {
        $this->actingAs($s['operations'], 'staff')->withSession([StaffSession::KEY => app(Clock::class)->now()->subHours(13)->getTimestamp()]);
        $call()->assertUnauthorized()->assertHeader('X-Staff-Session', 'ended');
    }

    app(DeactivateStaffAccount::class)->handle($s['admin'], $s['operations']->id);

    foreach ([fn () => $this->getJson($url), fn () => $this->getJson("/console/media/{$sha}.webp")] as $call) {
        signInOnlyAs($this, $s['operations']->refresh());
        $call()->assertUnauthorized()->assertHeader('X-Staff-Session', 'ended');
    }

    expect(ProductImage::query()->count())->toBe(1);
});

// Review fixes.

it('sends a photo of about 6 MB in two parts, which arrive byte for byte, and makes it Ready', function () {
    Queue::fake();
    $s = photosSetUp();
    $bytes = Photos::padded(6 * 1024 * 1024);
    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], Id::generate(), 'big.jpg', strlen($bytes));
    expect($intent->urls)->toHaveCount(2);

    foreach ($intent->urls as $i => $url) {
        $this->s3->send($url, substr($bytes, $i * $intent->partBytes, $intent->partBytes));
    }

    app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $intent->photoId);
    expect($this->s3->objects[uploadOf($intent->photoId)->storage_key])->toBe($bytes);
    runCheck(uploadOf($intent->photoId)->id, 1);
    expect(photoRow($s, $intent->photoId)->words())->toBe('Ready');
});

it('refuses an animated PNG or WebP as not a photo', function (Closure $bytes) {
    $s = photosSetUp();
    expect(photoRow($s, addPhoto($s, $bytes()))->words())->toBe(PhotoRefused::NOT_A_PHOTO);
})->with([
    'an animated PNG' => [fn () => Photos::animatedPng()],
    'an animated WebP' => [fn () => Photos::animatedWebp()],
]);

it('refuses a photo transparent throughout as blank, and takes a black shape on a clear background', function () {
    $s = photosSetUp();
    expect(photoRow($s, addPhoto($s, Photos::clearWithHiddenColour()))->words())->toBe(PhotoRefused::BLANK)
        ->and(photoRow($s, addPhoto($s, Photos::blackOnClear()))->words())->toBe('Ready');
});

it('makes all three sizes of a JPEG over 20 megapixels', function () {
    $s = photosSetUp();
    $row = photoRow($s, addPhoto($s, Photos::make('jpeg', 5600, 4000)));
    $width = fn (int $size): int => Photos::read($this->s3->objects[PhotoChecker::mediaKey($row->media[$size])])->getImageWidth();

    expect($row->words())->toBe('Ready')->and([$width(320), $width(640), $width(1280)])->toBe([320, 640, 1280]);
});

it('tries again, refusing nothing, when ImageMagick runs out of resources while decoding', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = addPhoto($s, Photos::make('jpeg'));
    $types = [Imagick::RESOURCETYPE_MEMORY, Imagick::RESOURCETYPE_MAP, Imagick::RESOURCETYPE_DISK];
    $before = array_combine($types, array_map(Imagick::getResourceLimit(...), $types));
    app()->instance(PhotoProcessor::class, new PhotoProcessor(array_fill_keys($types, 1)));

    try {
        runCheck(uploadOf($id)->id, 1)->assertReleased();
    } finally {
        // The limits are the process's: the rest of the suite gets them back.
        foreach ($before as $type => $limit) {
            Imagick::setResourceLimit($type, $limit);
        }
    }

    expect(photoRow($s, $id)->status)->toBe(UploadStatus::Checking)
        ->and(uploadOf($id)->refusal)->toBeNull();
});

it('converts a Display P3 photo to sRGB through its profile, and keeps no profile', function () {
    $s = photosSetUp();
    $row = photoRow($s, addPhoto($s, Photos::displayP3('rgb(200,60,40)')));
    $photo = Photos::read($this->s3->objects[PhotoChecker::mediaKey($row->media[320])]);
    $colour = $photo->getImagePixelColor(200, 150)->getColor();

    // P3 (200, 60, 40) is sRGB (217.5, 41.6, 22.7); kept as numbers it would stay (200, 60, 40).
    expect(abs($colour['r'] - 217.5))->toBeLessThan(4)
        ->and(abs($colour['g'] - 41.6))->toBeLessThan(4)
        ->and(abs($colour['b'] - 22.7))->toBeLessThan(4)
        ->and($photo->getImageProfiles('*', false))->toBe([]);
});

it('takes a CMYK photo in black ink only, and one with a broken colour profile', function () {
    $s = photosSetUp();
    expect(photoRow($s, addPhoto($s, Photos::cmykBlackOnly()))->words())->toBe('Ready')
        ->and(photoRow($s, addPhoto($s, Photos::brokenProfile()))->words())->toBe('Ready');
});

it('keeps the sRGB profile it converts to as the standard one this repository builds', function () {
    expect(file_get_contents(base_path('app/Modules/Catalogue/Images/Profiles/sRGB.icc')))->toBe(IccProfile::build('sRGB', IccProfile::SRGB));
});

it('lets a timed-out check be tried again like any failure', function () {
    expect((new CheckProductPhoto('x'))->failOnTimeout ?? false)->toBeFalse();
});

it('assembles nothing when a part is missing or numbered out of order, and says it did not arrive', function (array $sent) {
    Queue::fake();
    $s = photosSetUp();
    $bytes = Photos::padded(6 * 1024 * 1024);
    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], Id::generate(), 'big.jpg', strlen($bytes));
    $upload = uploadOf($intent->photoId);

    foreach ($sent as $number) {
        $this->s3->uploads[$upload->multipart_id]['parts'][$number] = substr($bytes, ($number - 1) * $intent->partBytes, $intent->partBytes);
    }

    expect(photoRefusal(fn () => app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $intent->photoId))->getMessage())->toBe(CompleteProductImage::NOT_ARRIVED)
        ->and($this->s3->calls)->not->toContain('CompleteMultipartUpload')
        ->and(uploadOf($intent->photoId)->status)->toBe(UploadStatus::Uploading);
})->with([
    'the second missing' => [[1]],
    'the first missing' => [[2]],
    'numbered 1 and 3' => [[1, 3]],
]);

it('lets the loser of a same-key race abort only its own parts, and answers how the winner stands', function () {
    Queue::fake();
    $s = photosSetUp();
    $key = Id::generate();
    $bytes = Photos::make('jpeg');
    $raced = false;
    $this->s3->before = function (string $operation) use ($s, $key, $bytes, &$raced): void {
        if ($operation !== 'CreateMultipartUpload' || $raced) {
            return;
        }

        // The same intent again, which wins, sends every part and completes.
        $raced = true;
        $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], $key, 'a.jpg', strlen($bytes));
        test()->s3->send($intent->urls[0], $bytes);
        app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $intent->photoId);
    };

    $intent = app(AddProductImage::class)->handle($s['operations'], $s['product'], $key, 'a.jpg', strlen($bytes));

    expect($intent->status)->toBe(UploadStatus::Checking)
        ->and($intent->urls)->toBe([])
        ->and($this->s3->objects[uploadOf($intent->photoId)->storage_key])->toBe($bytes)
        ->and($this->s3->uploads)->toBe([])
        ->and($this->s3->calls)->toContain('AbortMultipartUpload')
        ->and($this->s3->calls)->not->toContain('DeleteObject');
});

it('answers that the photo was removed when it went while its parts were being set up', function () {
    $s = photosSetUp();
    $key = Id::generate();
    $removed = false;
    $this->s3->before = function (string $operation) use ($s, &$removed): void {
        if ($operation === 'CreateMultipartUpload' && ! $removed) {
            $removed = true;
            app(RemoveProductImage::class)->handle($s['operations'], $s['product'], ProductImage::query()->sole()->id);
        }
    };

    expect(photoRefusal(fn () => app(AddProductImage::class)->handle($s['operations'], $s['product'], $key, 'a.jpg', 1000))->getMessage())->toBe(AddProductImage::REMOVED)
        ->and($this->s3->uploads)->toBe([]);
});

// "Stop sending", and "Dismiss" on a photo that failed to send.

it('lets go of a photo at once while it is sent or checked, with no reason, audited, freeing its place', function (bool $completed) {
    Queue::fake();
    $s = photosSetUp();
    goLive($s);
    $id = sendPhoto($s, Photos::make('jpeg'), 'More');

    if ($completed) {
        app(CompleteProductImage::class)->handle($s['operations'], $s['product'], $id);
    }

    $upload = uploadOf($id);
    expect(app(StopProductImage::class)->handle($s['operations'], $s['product'], $id))->toBeTrue()
        ->and(ProductImage::query()->count())->toBe(0)
        ->and(Upload::query()->find($upload->id)->discarded_at)->not->toBeNull()
        ->and($this->s3->objects)->toBe([])
        ->and($this->s3->uploads)->toBe([])
        ->and(app(AuditTrail::class)->latestFor('products', $s['product'])->action)->toBe(StopProductImage::AUDIT_ACTION)
        // Twice is no change.
        ->and(app(StopProductImage::class)->handle($s['operations'], $s['product'], $id))->toBeFalse();

    runCheck($upload->id, 1);
    expect($this->s3->keys('media/'))->toBe([]);
})->with(['while it is sent' => [false], 'while it is checked' => [true]]);

it('leaves a photo already ready, refused or unchecked for Remove', function () {
    $s = photosSetUp();
    $ready = addPhoto($s, Photos::make('jpeg'));
    $refused = addPhoto($s, '%PDF-1.7');

    foreach ([$ready, $refused] as $id) {
        expect(app(StopProductImage::class)->handle($s['operations'], $s['product'], $id))->toBeFalse();
    }

    expect(ProductImage::query()->count())->toBe(2);
});

it('answers someone else\'s photo as not found, refuses Finance, and still lets go on a discontinued Product', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = sendPhoto($s, Photos::make('jpeg'));

    expect(photoRefusal(fn () => app(StopProductImage::class)->handle($s['admin'], $s['product'], $id)))->toBeInstanceOf(ModelNotFoundException::class)
        ->and(photoRefusal(fn () => app(StopProductImage::class)->handle($s['finance'], $s['product'], $id)))->toBeInstanceOf(CapabilityRefused::class)
        ->and(ProductImage::query()->count())->toBe(1);

    goLive($s);
    app(DiscontinueProduct::class)->handle($s['operations'], $s['product'], 'Gone');
    expect(app(StopProductImage::class)->handle($s['operations'], $s['product'], $id))->toBeTrue();
});

it('frees a place in a full 8', function () {
    Queue::fake();
    $s = photosSetUp();
    $ids = [];

    for ($i = 0; $i < 8; $i++) {
        $ids[] = sendPhoto($s, 'x');
    }

    expect(photoRefusal(fn () => sendPhoto($s, 'x'))->getMessage())->toBe(AddProductImage::TOO_MANY);
    app(StopProductImage::class)->handle($s['operations'], $s['product'], $ids[3]);
    expect(sendPhoto($s, 'x'))->toBeString();
});

it('answers "Stop sending" through the console per role', function () {
    Queue::fake();
    $s = photosSetUp();
    $id = sendPhoto($s, Photos::make('jpeg'));
    $url = "/console/products/{$s['product']}/photos/{$id}/stop";

    signInOnlyAs($this, $s['finance']);
    $this->postJson($url)->assertForbidden();
    signInOnlyAs($this, $s['admin']);
    $this->postJson($url)->assertNotFound();
    signInOnlyAs($this, $s['operations']);
    $this->postJson($url)->assertOk()->assertExactJson(['stopped' => true]);
    $this->postJson($url)->assertOk()->assertExactJson(['stopped' => false]);
});
