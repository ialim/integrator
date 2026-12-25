<?php

namespace App\Modules\Catalogue\Http;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Images\PhotoChecker;
use App\Modules\Catalogue\Queries\ProductImages;
use App\Modules\Shared\Filament\ConsolePageGuard;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\UploadStorage;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Serves a checked photo's derivative to signed-in staff who may see
 * Products. Its address is its content's hash, so a browser keeps it for
 * good; `private`, so no shared cache does. Only a derivative of a photo that
 * is ready and not removed is answered, never anything in quarantine.
 */
final class ProductMediaController
{
    public function __invoke(string $sha256, ConsolePageGuard $guard, ProductImages $images, UploadStorage $storage): Response
    {
        abort_unless($guard->allows(CatalogueCapabilities::VIEW_PRODUCTS), 403);
        abort_unless($images->serves($sha256), 404);

        try {
            $bytes = $storage->read(PhotoChecker::mediaKey($sha256));
        } catch (ProviderFailure $e) {
            Log::warning('catalogue.photo_storage_failed', ['error' => $e->getMessage()]);
            abort(503);
        }

        abort_if($bytes === null, 404);

        return new Response($bytes, 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }
}
