<?php

namespace App\Modules\Catalogue\Http;

use App\Modules\Catalogue\Actions\AddSupplierPaper;
use App\Modules\Catalogue\Actions\CompleteSupplierPaper;
use App\Modules\Catalogue\Actions\InvalidPaperDetails;
use App\Modules\Catalogue\Actions\StopSupplierPaper;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Papers\PaperEvidence;
use App\Modules\Catalogue\Queries\SupplierPaperRow;
use App\Modules\Catalogue\Queries\SupplierPapers;
use App\Modules\Catalogue\Queries\SupplierPaperUpload;
use App\Modules\Shared\Filament\ConsolePageGuard;
use App\Modules\Shared\Providers\ProviderFailure;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * The Papers panel's endpoints, behind the console's sign-in: how the papers
 * stand, a paper's upload intent, its completion and its stop, and opening a
 * version on file. The Actions check the capability and whose upload it is;
 * opening checks its capability here, on every request, and only then is an
 * address signed. Nothing here logs a file's name or an address.
 */
final class SupplierPapersController
{
    public const NOT_FOUND = 'There is no such paper here.';

    public const NO_STORAGE = 'The paper could not be taken just now. Try again in a few minutes.';

    public const CANNOT_OPEN = 'The paper could not be opened just now. Try again in a few minutes.';

    public function index(string $supplier, ConsolePageGuard $guard, SupplierPapers $papers): JsonResponse
    {
        if (! $guard->allows(CatalogueCapabilities::VIEW_SUPPLIERS)) {
            return self::refused($guard->refusal('Supplier', CatalogueCapabilities::VIEW_SUPPLIERS), 403);
        }

        $viewer = (string) Filament::auth()->id();
        $onFile = array_map(fn (SupplierPaperRow $row): array => [
            'id' => $row->id,
            'name' => $row->label,
            'state' => 'on_file',
            'words' => $row->isCurrent ? "Checked. Version {$row->version} is on file." : "{$row->status}.",
        ], $papers->onFile($supplier));
        $incoming = $guard->allows(CatalogueCapabilities::RECORD_SUPPLIERS) ? array_map(fn (SupplierPaperUpload $row): array => [
            'id' => $row->id,
            'name' => $row->label,
            'state' => $row->status->value,
            'words' => $row->words($viewer),
        ], $papers->incoming($supplier)) : [];

        return new JsonResponse(['papers' => [...$onFile, ...$incoming]]);
    }

    public function start(Request $request, string $supplier, AddSupplierPaper $add): JsonResponse
    {
        return $this->answer(function (Model $actor) use ($request, $supplier, $add): JsonResponse {
            $name = $request->input('file');
            $key = $request->input('key');
            $size = $request->input('size');
            $intent = $add->handle($actor, $supplier, is_string($key) ? $key : '', is_string($name) ? $name : '', is_int($size) ? $size : 0, [
                'type' => $request->input('type'),
                'name' => $request->input('name'),
                'signed_on' => $request->input('signed_on'),
                'expires_on' => $request->input('expires_on'),
            ]);

            return new JsonResponse([
                'paper' => $intent->paperId,
                'label' => $intent->label,
                'state' => $intent->status->value,
                'urls' => $intent->urls,
                'part_bytes' => $intent->partBytes,
            ]);
        });
    }

    public function complete(string $supplier, string $paper, CompleteSupplierPaper $complete): JsonResponse
    {
        return $this->answer(fn (Model $actor): JsonResponse => new JsonResponse(['state' => $complete->handle($actor, $supplier, $paper)->value]));
    }

    public function stop(string $supplier, string $paper, StopSupplierPaper $stop): JsonResponse
    {
        return $this->answer(fn (Model $actor): JsonResponse => new JsonResponse(['stopped' => $stop->handle($actor, $supplier, $paper)]));
    }

    /**
     * Redirects to an address that works for 5 minutes. The answer has no
     * body, so the address is only ever in its Location, and it is not kept.
     */
    public function open(string $supplier, string $paper, ConsolePageGuard $guard, SupplierPapers $papers, PaperEvidence $evidence): Response
    {
        abort_unless($guard->allows(CatalogueCapabilities::VIEW_SUPPLIERS), 403, $guard->refusal('Supplier', CatalogueCapabilities::VIEW_SUPPLIERS));
        $row = $papers->find($supplier, $paper) ?? abort(404, self::NOT_FOUND);

        try {
            $url = $evidence->openUrl($row->uploadId, $row->contentType, $row->openName());
        } catch (ProviderFailure $e) {
            Log::warning('catalogue.paper_open_failed', ['error' => $e->getMessage()]);
            abort(503, self::CANNOT_OPEN);
        }

        return new Response('', 302, ['Location' => $url, 'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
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
        } catch (InvalidPaperDetails $e) {
            return new JsonResponse(['message' => $e->getMessage(), 'errors' => $e->errors], 422);
        } catch (AuthorizationException $e) {
            return self::refused($e->getMessage(), 403);
        } catch (ModelNotFoundException) {
            return self::refused(self::NOT_FOUND, 404);
        } catch (ProviderFailure $e) {
            Log::warning('catalogue.paper_storage_failed', ['error' => $e->getMessage()]);

            return self::refused(self::NO_STORAGE, 503);
        }
    }

    private static function refused(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
