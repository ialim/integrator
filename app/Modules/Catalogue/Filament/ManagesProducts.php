<?php

namespace App\Modules\Catalogue\Filament;

use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Filament\ConsolePageGuard;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use ReflectionClass;

/**
 * What the Products list and a Product's page share: who may create and
 * edit (each Action says which capability it needs), the acting member, and
 * the notice above the page. The Actions refuse anyone out of role on the
 * server, whatever the screen shows.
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
        $attributes = (new ReflectionClass(CreateProduct::class))->getAttributes(NeedsCapability::class);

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
}
