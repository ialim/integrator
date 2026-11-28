<?php

namespace App\Modules\Catalogue\Filament;

use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\EditProduct;
use App\Modules\Catalogue\Actions\InvalidProductDetails;
use App\Modules\Catalogue\Actions\ProductAction;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Filament\AuditHistory;
use App\Modules\Shared\Filament\ConsolePageGuard;
use App\Modules\Shared\Filament\GuardedByCapability;
use App\Modules\Shared\Formats\Format;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * One Product's full-page form (FR-12), and the same page for adding one:
 * five sections, Identity, Measures, Returns and compliance, Lifecycle and
 * cost, and Stock and content, each field marked "needed" or "Optional" in
 * words. Saving a draft needs only the SKU, the name and an active range.
 *
 * A failed save keeps every typed value, lists each error at the top in a
 * summary that takes focus and links to its field, and shows the same
 * words beside the field. The fields sit inside the console's main content,
 * so the session-draft hook (resources/console/session.ts) keeps them when a
 * session ends.
 *
 * Lifecycle and cost holds the Supplier Costs table and "Set a cost…", and
 * shows the Platform Markup and the Active Supplier as text with "Admin
 * sets this": no control changes them, and no Product Action takes them.
 * Finance reads every value as text.
 */
#[NeedsCapability(CatalogueCapabilities::VIEW_PRODUCTS)]
final class ProductPage extends Page
{
    use GuardedByCapability;
    use ManagesProducts;

    /** The address that adds a Product: /console/products/new. */
    public const NEW = 'new';

    /** The measures stored to fixed decimal places. */
    private const DECIMAL_FIELDS = ['weight_kg', 'length_cm', 'width_cm', 'height_cm'];

    public const NOT_FOUND = ProductsPage::NOT_FOUND;

    public const ADMIN_SETS_THIS = 'Admin sets this';

    /** The sections, in order: id => heading. */
    public const SECTIONS = [
        'identity' => 'Identity',
        'measures' => 'Measures',
        'returns' => 'Returns and compliance',
        'lifecycle' => 'Lifecycle and cost',
        'content' => 'Stock and content',
    ];

    /** The session-flashed notice a new Product's page opens with. */
    private const CREATED_NOTICE = 'catalogue.product_created_notice';

    protected static ?string $slug = 'products/{product}';

    protected static ?string $navigationLabel = 'Products';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'catalogue::product';

    /** The Product's id from the address; empty while adding one. */
    #[Locked]
    public string $product = '';

    /**
     * The form's values as typed. Nothing here is reset by a failed save.
     *
     * @var array<string, mixed>
     */
    public array $data = [];

    /** How many saves have failed, so the error summary is drawn and focused afresh each time. */
    #[Locked]
    public int $failedSaves = 0;

    /** The Product holding a SKU that was refused as taken, to link to it. */
    #[Locked]
    public ?string $skuTakenBy = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'products.record';
    }

    public function mount(string $product): void
    {
        if ($product === self::NEW) {
            // Livewire fills the property from the address too; adding a Product has no id.
            $this->product = '';

            if (self::canAccess() && ! $this->canRecord()) {
                $this->refusal = app(ConsolePageGuard::class)->refusal('Add a product', CatalogueCapabilities::RECORD_PRODUCTS);
                app(ConsolePageGuard::class)->markRefused();
            }

            $this->data = self::blankValues();

            return;
        }

        abort_unless(Str::isUuid($product), 404, self::NOT_FOUND);
        $this->product = Str::lower($product);

        // A member without the capability sees the refusal, not whether the Product exists.
        if (self::canAccess()) {
            $record = $this->record() ?? abort(404, self::NOT_FOUND);
            $this->data = self::formValues($record);
            $notice = session()->pull(self::CREATED_NOTICE);

            if (is_string($notice)) {
                $this->say($notice);
            }
        }
    }

    public function isNew(): bool
    {
        return $this->product === '';
    }

    public function getTitle(): string
    {
        if ($this->refusal !== null) {
            return $this->isNew() ? 'Add a product' : 'Product';
        }

        return $this->isNew() ? 'Add a product' : ($this->record()?->heading() ?? 'Product');
    }

    public function getSubheading(): string
    {
        if ($this->refusal !== null) {
            return '';
        }

        return $this->isNew()
            ? 'It is saved as a draft. Only the SKU, the name and the range are needed to save it; fill in the rest now or later.'
            : ($this->record()->statusLabel ?? 'Draft').' · Not on sale.';
    }

    public function record(): ?ProductRecord
    {
        return $this->isNew() ? null : app(Products::class)->find($this->product);
    }

    /** "Thu 19 Nov", for the Set on column. */
    public function dateWords(\DateTimeInterface $date): string
    {
        return Format::date($date, app(Clock::class)->now());
    }

    protected function getHeaderActions(): array
    {
        return [$this->historyAction()];
    }

    // The form, in four schemas around Lifecycle and cost, which holds no fields of its own.

    public function identityForm(Schema $schema): Schema
    {
        $isNew = $this->isNew();

        return $schema->statePath('data')->components([
            $this->line('sku', 'SKU', 'needed to save')
                ->readOnly(! $isNew)
                ->helperText($isNew ? 'Letters, digits, and - . _ or /, like CAM-0415. It can never change once saved, and no other Product may use it, whatever its case.' : 'A SKU never changes once saved.'),
            $this->line('name', 'Name', 'needed to save'),
            $this->line('brand', 'Brand', 'needed'),
            $this->line('model', 'Model', 'needed'),
            Select::make('product_range_id')->id('product-product_range_id')
                ->label(self::label('Product Range', 'needed to save'))
                ->options(fn (): array => $this->rangeOptions())
                ->placeholder('Choose a range')
                ->native()
                ->live()
                ->helperText('Its Platform Markup comes from the range, and so does whether it needs a compliance reference.'),
        ]);
    }

    public function measuresForm(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Select::make('unit_of_measure')->id('product-unit_of_measure')
                ->label(self::label('Unit of measure', 'needed'))
                ->options(Products::units())
                ->placeholder('Not given')
                ->native(),
            $this->number('pack_size', 'Pack size', 'needed', 'A whole number, 1 or more: how many units one sale holds, like 1, or 305 for a 305 m box.'),
            $this->number('weight_kg', 'Weight, in kg', 'needed', 'Above zero, to at most 3 decimal places, like 0.85.', decimal: true),
            $this->number('length_cm', 'Length, in cm', 'Optional', 'Above zero, to at most 1 decimal place, like 21.5.', decimal: true),
            $this->number('width_cm', 'Width, in cm', 'Optional', 'Above zero, to at most 1 decimal place.', decimal: true),
            $this->number('height_cm', 'Height, in cm', 'Optional', 'Above zero, to at most 1 decimal place.', decimal: true),
        ]);
    }

    public function returnsForm(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            $this->yesNo('is_serialised', 'Is it serialised?'),
            $this->line('serial_format', 'Serial format', 'Optional')
                ->helperText('How its serial numbers look, like NG-########. Leave it blank if they vary.'),
            $this->number('warranty_months', 'Warranty Period, in months', 'needed, or None', 'A whole number of months, 1 or more. Or tick None below, not both.'),
            Checkbox::make('warranty_none')->id('product-warranty_none')->label('None: it has no warranty'),
            $this->number('doa_window_days', 'Dead-on-arrival window, in days', 'Optional', '30 days usual. A whole number of days, 1 or more. The Supplier\'s window applies when it is shorter.'),
            $this->line('compliance_reference', 'Compliance reference', 'Optional')
                ->label(fn (Get $get): Htmlable => self::label('Compliance reference', $this->complianceNeed($get('product_range_id'))))
                ->helperText(fn (Get $get): string => $this->complianceHint($get('product_range_id'))),
            $this->yesNo('is_special_order', 'Is it a special order?'),
            $this->yesNo('is_end_of_life', 'Is it end-of-life?'),
            $this->yesNo('is_refurbished_or_demo', 'Is it refurbished or a demonstration unit?'),
            $this->yesNo('is_software_or_licence', 'Is it software or a licence?'),
        ]);
    }

    public function contentForm(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Textarea::make('description')->id('product-description')
                ->label(self::label('Description', 'Optional'))
                ->rows(4)
                ->maxLength(ProductAction::DETAILS['description'][2]),
            $this->number('lead_time_days', 'Lead Time, in days', 'Optional', 'A whole number of days, 0 or more: 0 when it ships from stock.'),
        ]);
    }

    /** Saves the draft: creates it when new, otherwise edits it. */
    public function save(): void
    {
        $this->resetErrorBag();
        $this->skuTakenBy = null;
        $details = self::detailsFrom($this->data);

        $this->attemptSave(function () use ($details): void {
            if ($this->isNew()) {
                $product = app(CreateProduct::class)->handle($this->actor(), $details);
                session()->flash(self::CREATED_NOTICE, "Saved {$product->sku} as a draft. Fill in the rest now or later, and set its Supplier Costs below.");
                $this->redirect(self::getUrl(['product' => $product->id]));

                return;
            }

            $product = app(EditProduct::class)->handle($this->actor(), $this->product, $details);
            $this->data = self::formValues($product);
            $this->say("Saved the draft of {$product->sku}.");
        });
    }

    /**
     * Each error of the last save for the summary, in the form's order, each
     * linked to its field, and a taken SKU linked to the Product holding it.
     *
     * @return list<array{target: string, message: string, link?: array{url: string, label: string}}>
     */
    public function errorSummary(): array
    {
        $bag = $this->getErrorBag();
        $summary = [];

        foreach (Products::detailFields() as $field) {
            $message = $bag->first('data.'.$field);

            if ($message === '') {
                continue;
            }

            $item = ['target' => self::target($field), 'message' => $message];

            if ($field === 'sku' && $this->skuTakenBy !== null && ($holder = app(Products::class)->find($this->skuTakenBy)) !== null) {
                $item['link'] = ['url' => self::getUrl(['product' => $holder->id]), 'label' => "Open {$holder->sku}"];
            }

            $summary[] = $item;
        }

        return $summary;
    }

    public function setCostAction(): Action
    {
        return Action::make('setCost')
            ->label('Set a cost…')
            ->color('gray')
            ->visible(fn (): bool => $this->canRecord() && ! $this->isNew())
            ->modalHeading(fn (): string => 'Set a Supplier Cost for '.($this->record()->sku ?? 'the Product'))
            ->modalDescription(new HtmlString('<p>What will happen:</p><ul class="console-dialog-list">'
                .'<li>The cost is stored in US dollars, to four decimal places, with today\'s date.</li>'
                .'<li>A Supplier\'s first cost needs no reason. Changing it needs one, kept on record and shown in History.</li>'
                .'<li>It does not make the Supplier the Active Supplier. An Admin chooses that.</li></ul>'))
            ->modalWidth(Width::Large)
            ->schema(fn (): array => [
                Select::make('supplier_id')
                    ->label('Supplier')
                    ->options(fn (): array => app(Products::class)->suppliers())
                    ->placeholder('Choose a Supplier')
                    ->native(),
                TextInput::make('cost_usd')
                    ->label('Cost, in US dollars')
                    ->prefix('USD')
                    ->inputMode('decimal')
                    ->autocomplete('off')
                    ->helperText('Above zero, to at most four decimal places, like 55.00.'),
                Textarea::make('reason')
                    ->label('Reason, needed to change a cost already set')
                    ->helperText('Kept on record with the change, and shown in History to every staff member who opens this Product.')
                    ->rows(3),
            ])
            ->modalSubmitActionLabel('Set the cost')
            ->modalCancelActionLabel('Cancel')
            ->action(function (array $data): void {
                $this->attempt(function () use ($data): void {
                    $product = app(SetSupplierCost::class)->handle(
                        $this->actor(),
                        $this->product,
                        (string) ($data['supplier_id'] ?? ''),
                        (string) ($data['cost_usd'] ?? ''),
                        is_string($data['reason'] ?? null) ? $data['reason'] : null,
                    );
                    $cost = $product->costFrom(Str::lower((string) $data['supplier_id']));
                    $this->say('Set the cost from '.($cost->supplierName ?? 'the Supplier').' to '.($cost?->words() ?? '').'.');
                });
            });
    }

    /** The Product's History, its Supplier Costs' included, read-only. */
    public function historyAction(): Action
    {
        return Action::make('history')
            ->label('History')
            ->color('gray')
            ->visible(fn (): bool => ! $this->isNew())
            ->modal()
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading(fn (): string => 'History of '.($this->record()->sku ?? 'the Product'))
            ->modalDescription('Who changed what and when, newest first, with any reason given, from the audit trail. Read-only: it cannot be edited.')
            ->modalContent(function (): View {
                $product = $this->record() ?? abort(404, self::NOT_FOUND);

                return app(AuditHistory::class)->view($product->auditSubjects(), 'Nothing has been recorded for this Product yet.');
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * Every value in words, by section, for a member who reads but does not edit.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public function facts(?ProductRecord $product): array
    {
        if ($product === null) {
            return [];
        }

        $given = fn (string $field, string $suffix = ''): string => ($value = self::shown($field, $product->detail($field))) === null || $value === '' ? 'Not given' : $value.$suffix;
        $yesNo = fn (string $field): string => match ($product->detail($field)) {
            true => 'Yes',
            false => 'No',
            default => 'Not answered',
        };
        $warranty = match (true) {
            (bool) $product->detail('warranty_none') => 'None',
            $product->detail('warranty_months') !== null => $product->detail('warranty_months').' months',
            default => 'Not given',
        };
        $unit = $product->detail('unit_of_measure');

        return [
            'identity' => [['SKU', $product->sku], ['Name', $product->name], ['Brand', $given('brand')], ['Model', $given('model')], ['Product Range', $product->rangeName]],
            'measures' => [
                ['Unit of measure', is_string($unit) ? (Products::units()[$unit] ?? $unit) : 'Not given'],
                ['Pack size', $given('pack_size')],
                ['Weight', $given('weight_kg', ' kg')],
                ['Length', $given('length_cm', ' cm')],
                ['Width', $given('width_cm', ' cm')],
                ['Height', $given('height_cm', ' cm')],
            ],
            'returns' => [
                ['Is it serialised?', $yesNo('is_serialised')],
                ['Serial format', $given('serial_format')],
                ['Warranty Period', $warranty],
                ['Dead-on-arrival window', $given('doa_window_days', ' days')],
                ['Compliance reference', $given('compliance_reference')],
                ['Is it a special order?', $yesNo('is_special_order')],
                ['Is it end-of-life?', $yesNo('is_end_of_life')],
                ['Is it refurbished or a demonstration unit?', $yesNo('is_refurbished_or_demo')],
                ['Is it software or a licence?', $yesNo('is_software_or_licence')],
            ],
            'content' => [['Description', $given('description')], ['Lead Time', $given('lead_time_days', ' days')]],
        ];
    }

    /**
     * Runs a save. Every refused detail is listed at the top and shown beside
     * its field, and the typed values stay; a refused change (a role that
     * cannot, a value that is Admin's) is said in words above the page.
     */
    private function attemptSave(Closure $change): void
    {
        try {
            $change();
        } catch (InvalidProductDetails $e) {
            $this->refusedDetails($e);
        } catch (TransitionRefused $e) {
            $this->say($e->reason ?? $e->getMessage(), refusal: true);
        } catch (AuthorizationException $e) {
            $this->say($e->getMessage(), refusal: true);
        } catch (ModelNotFoundException) {
            abort(404, self::NOT_FOUND);
        }
    }

    private function refusedDetails(InvalidProductDetails $e): void
    {
        if ($e->field === InvalidProductDetails::NOTHING) {
            $this->say($e->getMessage());

            return;
        }

        $this->notice = null;
        $this->skuTakenBy = $e->takenBy;
        $onForm = array_intersect_key($e->errors, ProductAction::DETAILS);

        foreach ($onForm as $field => $message) {
            $this->addError('data.'.$field, $message);
        }

        // A value no field offers, such as a markup: said in words, never silently dropped.
        $offForm = array_diff_key($e->errors, ProductAction::DETAILS);

        if ($offForm !== []) {
            $this->say(implode(' ', $offForm), refusal: true);
        }

        if ($onForm !== []) {
            $this->failedSaves++;
        }
    }

    /**
     * Runs a dialog's change: a refused value beside its field in the dialog,
     * a refused change in words above the page.
     */
    private function attempt(Closure $change): void
    {
        try {
            $change();
        } catch (InvalidProductDetails $e) {
            throw ValidationException::withMessages(['mountedActions.0.data.'.$e->field => $e->getMessage()]);
        } catch (TransitionRefused $e) {
            $this->say($e->reason ?? $e->getMessage(), refusal: true);
        } catch (AuthorizationException $e) {
            $this->say($e->getMessage(), refusal: true);
        } catch (ModelNotFoundException) {
            abort(404, self::NOT_FOUND);
        }
    }

    /**
     * The ranges a Product can be in: every active one, and its own range
     * even if that has since been retired.
     *
     * @return array<string, string>
     */
    private function rangeOptions(): array
    {
        $options = app(Products::class)->activeRanges();
        $record = $this->record();

        if ($record !== null && ! array_key_exists($record->rangeId, $options)) {
            $options[$record->rangeId] = "{$record->rangeName} (retired)";
        }

        return $options;
    }

    private function complianceNeed(mixed $rangeId): string
    {
        $compliance = is_string($rangeId) ? (app(Products::class)->rangeCompliance()[$rangeId] ?? null) : null;

        return $compliance === null || $compliance === 'none' ? 'Optional' : 'needed for this range';
    }

    private function complianceHint(mixed $rangeId): string
    {
        $compliance = is_string($rangeId) ? (app(Products::class)->rangeCompliance()[$rangeId] ?? null) : null;

        return match ($compliance) {
            'ncc_type_approval' => 'The NCC type approval number.',
            'soncap' => 'The SONCAP certificate number.',
            null => 'Choose the range first: it says whether one is needed.',
            default => 'Its range needs none. Add one if the Product has it.',
        };
    }

    private function line(string $field, string $label, string $need): TextInput
    {
        return TextInput::make($field)->id('product-'.$field)
            ->label(self::label($label, $need))
            ->maxLength(ProductAction::DETAILS[$field][2])
            ->autocomplete('off');
    }

    private function number(string $field, string $label, string $need, string $hint, bool $decimal = false): TextInput
    {
        return TextInput::make($field)->id('product-'.$field)
            ->label(self::label($label, $need))
            ->inputMode($decimal ? 'decimal' : 'numeric')
            ->autocomplete('off')
            ->helperText($hint);
    }

    /** Yes or No, with nothing chosen until someone answers. */
    private function yesNo(string $field, string $question): Radio
    {
        return Radio::make($field)->id('product-'.$field)
            ->label(self::label($question, 'needed'))
            ->options(['yes' => 'Yes', 'no' => 'No'])
            ->inline();
    }

    /** "Brand needed": the label with the word saying whether it is needed. */
    private static function label(string $label, string $need): Htmlable
    {
        return new HtmlString(e($label).' <span class="console-field-need">'.e($need).'</span>');
    }

    /** The element an error links to: the field, or a Yes or No question's first answer. */
    private static function target(string $field): string
    {
        return in_array($field, ProductAction::YES_NO_FIELDS, true) ? "product-{$field}-yes" : "product-{$field}";
    }

    /**
     * An empty form: nothing chosen, nothing ticked.
     *
     * @return array<string, mixed>
     */
    private static function blankValues(): array
    {
        $values = array_fill_keys(Products::detailFields(), null);
        $values['warranty_none'] = false;

        return $values;
    }

    /**
     * A Product's details as the form shows them.
     *
     * @return array<string, mixed>
     */
    private static function formValues(ProductRecord $product): array
    {
        $values = [];

        foreach (Products::detailFields() as $field) {
            $value = $product->detail($field);
            $values[$field] = match (true) {
                $field === 'warranty_none' => (bool) $value,
                in_array($field, ProductAction::YES_NO_FIELDS, true) => $value === null ? null : ($value ? 'yes' : 'no'),
                $value === null => null,
                default => (string) self::shown($field, $value),
            };
        }

        return $values;
    }

    /** A measure as typed, without the zeros the database pads it with: "1.850" is shown "1.85". */
    private static function shown(string $field, mixed $value): mixed
    {
        if (! in_array($field, self::DECIMAL_FIELDS, true) || ! is_string($value) || ! str_contains($value, '.')) {
            return $value;
        }

        return rtrim(rtrim($value, '0'), '.');
    }

    /**
     * The form's values as the Action takes them: every detail, and any value
     * that is Admin's, such as a markup, so the Action refuses it in words
     * rather than the page dropping it unseen.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function detailsFrom(array $data): array
    {
        $details = [];

        foreach (Products::detailFields() as $field) {
            $value = $data[$field] ?? null;
            $details[$field] = match (true) {
                $field === 'warranty_none' => (bool) $value,
                is_int($value) || is_float($value) => (string) $value,
                default => $value,
            };
        }

        return [...$details, ...array_intersect_key($data, ProductAction::ADMINS)];
    }
}
