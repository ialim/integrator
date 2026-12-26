<?php

namespace App\Modules\Catalogue\Providers;

use App\Modules\Catalogue\Approvals\SupplierBankDetailsChange;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Console\CheckBankDetailsCommand;
use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Fakes\FakeFileScanner;
use App\Modules\Catalogue\Filament\ProductPage;
use App\Modules\Catalogue\Filament\ProductsPage;
use App\Modules\Catalogue\Filament\SupplierPage;
use App\Modules\Catalogue\Filament\SuppliersPage;
use App\Modules\Catalogue\Http\ProductMediaController;
use App\Modules\Catalogue\Http\ProductPhotosController;
use App\Modules\Catalogue\Http\SupplierPapersController;
use App\Modules\Catalogue\Images\ProductPhotoUploads;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierBankDetails;
use App\Modules\Catalogue\Papers\SupplierPaperUploads;
use App\Modules\Shared\Approvals\TwoPersonChanges;
use App\Modules\Shared\Audit\PersonalFields;
use App\Modules\Shared\Capabilities\CapabilityDeclarations;
use App\Modules\Shared\Filament\ConsoleRail;
use App\Modules\Shared\Uploads\UploadPurposes;
use Filament\Panel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CatalogueServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(CapabilityDeclarations::class, function (CapabilityDeclarations $declarations): void {
            CatalogueCapabilities::declareIn($declarations);
        });

        // A Supplier's contact names, phones and emails are audited only as "changed" (AD-21).
        $this->callAfterResolving(PersonalFields::class, function (PersonalFields $fields): void {
            $fields->declare((new Supplier)->getTable(), Supplier::PERSONAL_FIELDS);
            $fields->declare((new SupplierBankDetails)->getTable(), SupplierBankDetails::PERSONAL_FIELDS);
        });

        $this->callAfterResolving(TwoPersonChanges::class, function (TwoPersonChanges $changes): void {
            $changes->declare(SupplierBankDetailsChange::KIND, SupplierBankDetailsChange::class);
        });

        // The Products and Suppliers pages join the staff console only; Filament appends them to Staff's own pages.
        Panel::configureUsing(function (Panel $panel): void {
            if ($panel->getId() === ConsoleRail::PANEL) {
                $panel->pages([ProductsPage::class, ProductPage::class, SuppliersPage::class, SupplierPage::class]);
                // Under /console and behind its sign-in: the service worker never answers that path.
                $panel->authenticatedRoutes(function (): void {
                    Route::get('products/{product}/photos', [ProductPhotosController::class, 'index'])->whereUuid('product')->name('products.photos');
                    Route::post('products/{product}/photos', [ProductPhotosController::class, 'start'])->whereUuid('product')->name('products.photos.start');
                    Route::post('products/{product}/photos/{photo}/complete', [ProductPhotosController::class, 'complete'])->whereUuid(['product', 'photo'])->name('products.photos.complete');
                    Route::post('products/{product}/photos/{photo}/stop', [ProductPhotosController::class, 'stop'])->whereUuid(['product', 'photo'])->name('products.photos.stop');
                    Route::get('suppliers/{supplier}/papers', [SupplierPapersController::class, 'index'])->whereUuid('supplier')->name('suppliers.papers');
                    Route::post('suppliers/{supplier}/papers', [SupplierPapersController::class, 'start'])->whereUuid('supplier')->name('suppliers.papers.start');
                    Route::post('suppliers/{supplier}/papers/{paper}/complete', [SupplierPapersController::class, 'complete'])->whereUuid(['supplier', 'paper'])->name('suppliers.papers.complete');
                    Route::post('suppliers/{supplier}/papers/{paper}/stop', [SupplierPapersController::class, 'stop'])->whereUuid(['supplier', 'paper'])->name('suppliers.papers.stop');
                    Route::get('suppliers/{supplier}/papers/{paper}/open', [SupplierPapersController::class, 'open'])->whereUuid(['supplier', 'paper'])->name('suppliers.papers.open');
                    Route::get('media/{sha256}.webp', ProductMediaController::class)->where('sha256', '[0-9a-f]{64}')->name('media');
                });
            }
        });

        // No scan provider is chosen yet: production fails every scan. Testing and staging
        // replace this with the fake (see ModuleServiceProvider); a local run has it too.
        $this->app->singleton(FileScanner::class, self::scannerFor($this->app->environment(), config('services.file_scanner.provider')));

        $this->callAfterResolving(UploadPurposes::class, function (UploadPurposes $purposes): void {
            $purposes->declare(ProductPhotoUploads::PURPOSE, ProductPhotoUploads::class);
            $purposes->declare(SupplierPaperUploads::PURPOSE, SupplierPaperUploads::class);
        });
    }

    /**
     * The scanner bound here: the fake only in the local environment with no
     * provider named, and otherwise the one that fails closed.
     *
     * @return class-string<FileScanner>
     */
    public static function scannerFor(string $environment, mixed $provider): string
    {
        return $environment === 'local' && blank($provider) ? FakeFileScanner::class : NoFileScanner::class;
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Filament/views', 'catalogue');

        if ($this->app->runningInConsole()) {
            $this->commands([CheckBankDetailsCommand::class]);
        }
    }
}
