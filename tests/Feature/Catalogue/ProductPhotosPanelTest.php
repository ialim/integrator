<?php

use App\Modules\Catalogue\Actions\AddProductImage;
use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Actions\CompleteProductImage;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\CreateProductRange;
use App\Modules\Catalogue\Actions\DiscontinueProduct;
use App\Modules\Catalogue\Actions\MakeProductActive;
use App\Modules\Catalogue\Actions\RemoveProductImage;
use App\Modules\Catalogue\Actions\SetFirstActiveSupplier;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Filament\ProductPage;
use App\Modules\Catalogue\Queries\ProductImages;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\ProductFactory;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakeS3;
use Tests\Support\Photos;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    app(Clock::class)->set('2026-11-30T09:00:00Z');
    StaffConsole::useConsole();
    $this->s3 = FakeS3::install();
    $this->admin = StaffConsole::admin();
    $this->operations = StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Operations');
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Bola Finance');
    $range = app(CreateProductRange::class)->handle($this->admin, 'Recorders', 'none')->id;
    $this->product = app(CreateProduct::class)->handle($this->operations, [...ProductFactory::COMPLETE, 'product_range_id' => $range])->id;
    $this->add = function (string $name, string $bytes): string {
        $intent = app(AddProductImage::class)->handle($this->operations, $this->product, Id::generate(), $name, strlen($bytes), 'For the test');
        $this->s3->send($intent->urls[0], $bytes);
        app(CompleteProductImage::class)->handle($this->operations, $this->product, $intent->photoId);

        return $intent->photoId;
    };
});

afterEach(fn () => app(Clock::class)->reset());

/** Takes the Product through go-live. */
function photosPanelLive(object $test): void
{
    $supplier = app(AddSupplier::class)->handle($test->admin, SupplierFactory::COMPLETE)->id;
    app(ApproveSupplierWithReason::class)->handle($test->admin, $supplier, 'Its papers are on their way');
    app(SetSupplierCost::class)->handle($test->operations, $test->product, $supplier, '55.00');
    app(SetFirstActiveSupplier::class)->handle($test->admin, $test->product, $supplier);
    app(MakeProductActive::class)->handle($test->operations, $test->product);
}

it('says each photo\'s name, size and state, with the Product\'s name as the alt text and its file named by each button', function () {
    ($this->add)('front.jpg', Photos::make('jpeg'));
    ($this->add)('back.png', Photos::make('png'));
    ($this->add)('contract.jpg', '%PDF-1.7');
    $this->actingAs($this->operations, 'staff');

    $page = Livewire::test(ProductPage::class, ['product' => $this->product])
        ->assertSee('Main photo')
        ->assertSee('This is not a photo. Use a JPEG, PNG, WebP or HEIC.')
        ->assertSee('Up to 8 photos, each up to 10 MB. JPEG, PNG, WebP or HEIC. The first is the main photo.')
        ->assertSeeHtml('Remove<span class="sr-only"> front.jpg</span>')
        ->assertSeeHtml('Make main<span class="sr-only"> back.png</span>')
        ->assertDontSeeHtml('Make main<span class="sr-only"> front.jpg</span>')
        ->assertDontSeeHtml('Make main<span class="sr-only"> contract.jpg</span>')
        ->assertSeeHtml('type="file"')
        ->assertDontSeeHtml('capture')
        // A draft needs no reason.
        ->assertDontSeeHtml('data-photo-reason');
    expect(substr_count($page->html(), 'alt="'.ProductFactory::COMPLETE['name'].'"'))->toBe(2);
});

it('removes a photo and makes one main from dialogs that name the file', function () {
    $front = ($this->add)('front.jpg', Photos::make('jpeg'));
    $back = ($this->add)('back.png', Photos::make('png'));
    $this->actingAs($this->operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $this->product])
        ->callAction('makeMainPhoto', arguments: ['photo' => $back])
        ->assertSet('notice', 'back.png is now the main photo.')
        ->callAction('makeMainPhoto', arguments: ['photo' => $back])
        ->assertSet('notice', 'This is the main photo already.')
        ->assertSet('noticeIsRefusal', true)
        ->mountAction('removePhoto', arguments: ['photo' => $front])
        ->assertMountedActionModalSee('Remove front.jpg?')
        ->callMountedAction()
        ->assertSet('notice', 'Removed front.jpg.')
        ->assertDispatched('photo-removed')
        ->callAction('removePhoto', arguments: ['photo' => $front])
        ->assertSet('notice', 'That photo is no longer on this Product. Nothing was changed.');

    expect(app(ProductImages::class)->of($this->product))->toHaveCount(1);
});

it('asks for a reason on an active Product, beside its field', function () {
    $front = ($this->add)('front.jpg', Photos::make('jpeg'));
    photosPanelLive($this);
    $this->actingAs($this->operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $this->product])
        ->assertSeeHtml('data-photo-reason')
        ->callAction('removePhoto', data: ['reason' => ''], arguments: ['photo' => $front])
        ->assertHasActionErrors(['reason'])
        ->assertMountedActionModalSee(RemoveProductImage::REASON_NEEDED)
        ->setActionData(['reason' => 'Old box'])
        ->callMountedAction()
        ->assertSet('notice', 'Removed front.jpg.');
});

it('shows Finance the ready photos only, with no controls, and refuses the buttons on the server', function () {
    $front = ($this->add)('front.jpg', Photos::make('jpeg'));
    ($this->add)('contract.jpg', '%PDF-1.7');
    $this->actingAs($this->finance, 'staff');

    Livewire::test(ProductPage::class, ['product' => $this->product])
        ->assertSee('front.jpg')
        ->assertDontSee('contract.jpg')
        ->assertDontSeeHtml('data-photo-input')
        ->assertDontSeeHtml('mountAction(&#039;removePhoto')
        ->assertDontSeeHtml("mountAction('removePhoto'")
        ->assertActionHidden('removePhoto')
        ->assertActionHidden('makeMainPhoto');

    expect(app(ProductImages::class)->find($this->product, $front))->not->toBeNull();
});

it('offers no photo changes on a discontinued Product, nor before a draft is saved', function () {
    ($this->add)('front.jpg', Photos::make('jpeg'));
    photosPanelLive($this);
    app(DiscontinueProduct::class)->handle($this->operations, $this->product, 'Gone');
    $this->actingAs($this->operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $this->product])
        ->assertSee('front.jpg')
        ->assertDontSeeHtml('data-photo-input')
        ->assertActionHidden('removePhoto');

    Livewire::test(ProductPage::class, ['product' => ProductPage::NEW])
        ->assertSee('Save the draft first. Its photos are added here once it is saved.');
});

it('shows no photo in the Products list', function () {
    ($this->add)('front.jpg', Photos::make('jpeg'));
    StaffConsole::signIn($this, $this->operations);
    $this->get('/console/products')->assertOk()->assertDontSee('/console/media/', false)->assertDontSee('front.jpg');
});

it('escapes a file\'s name everywhere it is shown', function () {
    $id = ($this->add)('<img src=x onerror=alert(1)>.jpg', Photos::make('jpeg'));
    $this->actingAs($this->operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $this->product])
        ->assertDontSeeHtml('<img src=x')
        ->mountAction('removePhoto', arguments: ['photo' => $id])
        ->assertMountedActionModalDontSeeHtml('<img src=x');
});

it('keeps the rows being sent when the Product goes live: only the reason field is drawn again', function () {
    $this->actingAs($this->operations, 'staff');
    $block = function (string $html, string $marker): string {
        $start = strpos($html, $marker);
        expect($start)->not->toBeFalse();
        $end = strpos($html, '</div>', $start);

        return substr($html, $start, $end - $start);
    };

    $draft = Livewire::test(ProductPage::class, ['product' => $this->product])->html();
    photosPanelLive($this);
    $active = Livewire::test(ProductPage::class, ['product' => $this->product])->html();

    foreach ([$draft, $active] as $html) {
        $adding = $block($html, 'wire:ignore wire:key="photo-add"');
        expect($adding)->toContain('data-photo-input')->toContain('data-photo-sending')->toContain('data-photo-status');
    }

    expect($block($active, 'wire:ignore wire:key="photo-reason-active"'))->toContain('data-photo-reason')->not->toContain('data-photo-sending')
        ->and($draft)->toContain('wire:key="photo-reason-draft"');
});
