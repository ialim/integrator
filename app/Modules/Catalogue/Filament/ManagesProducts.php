<?php

namespace App\Modules\Catalogue\Filament;

use App\Modules\Catalogue\Actions\AddProductImage;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\MakeProductActive;
use App\Modules\Catalogue\Actions\SetFirstActiveSupplier;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Filament\ConsolePageGuard;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use ReflectionClass;

/**
 * What the Products list and a Product's page share: who may press which
 * button (each Action says which capability it needs), the acting member,
 * and the notice above the page. The Actions refuse anyone out of role on
 * the server, whatever the screen shows.
 */
trait ManagesProducts
{
    /** What the last change did, or why it was refused, in words. */
    #[Locked]
    public ?string $notice = null;

    #[Locked]
    public bool $noticeIsRefusal = false;

    /** Whether the signed-in member may create and edit Products and set their Supplier Costs. */
    public function canRecord(): bool
    {
        return self::mayCall(CreateProduct::class);
    }

    /** Whether the signed-in member may add, remove and choose a Product's photos. */
    public function canChangePhotos(): bool
    {
        return self::mayCall(AddProductImage::class);
    }

    /** Whether the signed-in member may make Products active, discontinue and quarantine them. */
    public function canChangeLifecycle(): bool
    {
        return self::mayCall(MakeProductActive::class);
    }

    /** Whether the signed-in member may set a draft's first Active Supplier. */
    public function canSetActiveSupplier(): bool
    {
        return self::mayCall(SetFirstActiveSupplier::class);
    }

    /**
     * Whether the signed-in member holds the capability $action declares.
     *
     * @param  class-string  $action
     */
    private static function mayCall(string $action): bool
    {
        $attributes = (new ReflectionClass($action))->getAttributes(NeedsCapability::class);

        return $attributes !== [] && app(ConsolePageGuard::class)->allows($attributes[0]->newInstance()->capability);
    }

    private function actor(): Model
    {
        $member = Filament::auth()->user();
        abort_unless($member instanceof Model, 403, self::refusalWords());

        return $member;
    }

    private function say(string $notice, bool $refusal = false): void
    {
        $this->notice = $notice;
        $this->noticeIsRefusal = $refusal;
    }

    /**
     * @param  list<string>  $lines
     */
    private function willHappen(array $lines): Htmlable
    {
        $items = implode('', array_map(fn (string $line) => '<li>'.e($line).'</li>', $lines));

        return new HtmlString('<p>What will happen:</p><ul class="console-dialog-list">'.$items.'</ul>');
    }
}
