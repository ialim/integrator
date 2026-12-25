<?php

namespace App\Modules\Catalogue\Http;

use App\Modules\Catalogue\Actions\AddProductImage;
use App\Modules\Catalogue\Actions\CompleteProductImage;
use App\Modules\Catalogue\Actions\InvalidProductDetails;
use App\Modules\Catalogue\Actions\StopProductImage;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Queries\ProductImageRow;
use App\Modules\Catalogue\Queries\ProductImages;
use App\Modules\Shared\Filament\ConsolePageGuard;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The photos panel's JSON endpoints, behind the console's sign-in: how the
 * photos stand, a photo's upload intent and its completion. The Actions
 * check the capability and whose upload it is; each refusal is answered in
 * words. Nothing here logs a file's name.
 */
final class ProductPhotosController
{
    public const NOT_FOUND = 'There is no such photo here.';

    public const NO_STORAGE = 'The photo could not be taken just now. Try again in a few minutes.';

    public function index(string $product, ConsolePageGuard $guard, ProductImages $images): JsonResponse
    {
        if (! $guard->allows(CatalogueCapabilities::VIEW_PRODUCTS)) {
            return self::refused($guard->refusal('Product', CatalogueCapabilities::VIEW_PRODUCTS), 403);
        }

        $rows = $guard->allows(CatalogueCapabilities::RECORD_PRODUCTS) ? $images->of($product) : $images->readyOf($product);

        return new JsonResponse(['photos' => array_map(fn (ProductImageRow $row): array => [
            'id' => $row->id,
            'name' => $row->fileName,
            'state' => $row->status->value,
            'words' => $row->words(),
        ], $rows)]);
    }

    public function start(Request $request, string $product, AddProductImage $add): JsonResponse
    {
        return $this->answer(function (Model $actor) use ($request, $product, $add): JsonResponse {
            $reason = $request->input('reason');
            $name = $request->input('name');
            $key = $request->input('key');
            $size = $request->input('size');
            $intent = $add->handle($actor, $product, is_string($key) ? $key : '', is_string($name) ? $name : '', is_int($size) ? $size : 0, is_string($reason) ? $reason : null);

            return new JsonResponse([
                'photo' => $intent->photoId,
                'state' => $intent->status->value,
                'urls' => $intent->urls,
                'part_bytes' => $intent->partBytes,
            ]);
        });
    }

    public function complete(string $product, string $photo, CompleteProductImage $complete): JsonResponse
    {
        return $this->answer(fn (Model $actor): JsonResponse => new JsonResponse(['state' => $complete->handle($actor, $product, $photo)->value]));
    }

    public function stop(string $product, string $photo, StopProductImage $stop): JsonResponse
    {
        return $this->answer(fn (Model $actor): JsonResponse => new JsonResponse(['stopped' => $stop->handle($actor, $product, $photo)]));
    }

    /**
     * @param  Closure(Model): JsonResponse  $work
     */
    private function answer(Closure $work): JsonResponse
    {
        $actor = Filament::auth()->user();

        if (! $actor instanceof Model) {
            return self::refused('You need to sign in.', 401);
        }

        try {
            return $work($actor);
        } catch (InvalidProductDetails $e) {
            return new JsonResponse(['message' => $e->getMessage(), 'errors' => $e->errors], 422);
        } catch (TransitionRefused $e) {
            return self::refused($e->reason ?? 'This changed before your request arrived. Reload the page and try again.', 409);
        } catch (AuthorizationException $e) {
            return self::refused($e->getMessage(), 403);
        } catch (ModelNotFoundException) {
            return self::refused(self::NOT_FOUND, 404);
        } catch (ProviderFailure $e) {
            Log::warning('catalogue.photo_storage_failed', ['error' => $e->getMessage()]);

            return self::refused(self::NO_STORAGE, 503);
        }
    }

    private static function refused(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
