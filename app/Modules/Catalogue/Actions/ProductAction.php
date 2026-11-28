<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductRange;
use App\Modules\Catalogue\StatusTables\ProductRangeStatus;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Actions\Action;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Audit\AuditChanges;
use App\Modules\Shared\Audit\PersonalFields;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Locks\LockStaffMember;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * What the Product Actions share: locking the acting staff member (through
 * Staff's public Lock action) before any range or Product, in the fixed lock
 * order; the capability check on the actor as read under the lock; the rules
 * for each detail, every refusal collected so the form lists them all; the
 * refusal of the values that are Admin's (the Platform Markup and the Active
 * Supplier); and the SKU's uniqueness, whatever its case. Each concrete
 * Action declares its capability with #[NeedsCapability].
 */
abstract class ProductAction extends Action
{
    /** The unique index on the SKU, ignoring case. */
    public const SKU_INDEX = 'products_sku_unique';

    private const SKU = 'sku';

    private const LINE = 'line';

    private const TEXT = 'text';

    private const RANGE = 'range';

    private const UNIT = 'unit';

    private const WHOLE = 'whole';

    private const DECIMAL = 'decimal';

    private const YES_NO = 'yes_no';

    private const TICK = 'tick';

    /** The details answered Yes or No, unanswered until someone answers. */
    public const YES_NO_FIELDS = ['is_serialised', 'is_special_order', 'is_end_of_life', 'is_refurbished_or_demo', 'is_software_or_licence'];

    /** The units a Product is sold in, value => words, in the order the form offers them. */
    public const UNITS = [
        'each' => 'Each',
        'metre' => 'Metre',
        'box' => 'Box',
        'pack' => 'Pack',
        'roll' => 'Roll',
        'pair' => 'Pair',
        'set' => 'Set',
    ];

    /**
     * Each detail staff record, in the order the form asks for them: its
     * name in words for a refusal, its kind, and its limits (the longest
     * length; the lowest and highest whole number; or the decimal places and
     * whole digits).
     *
     * @var array<string, array{0: string, 1: string, 2: int, 3?: int}>
     */
    public const DETAILS = [
        // Identity
        'sku' => ['SKU', self::SKU, 64],
        'name' => ['name', self::LINE, 200],
        'brand' => ['brand', self::LINE, 120],
        'model' => ['model', self::LINE, 120],
        'product_range_id' => ['Product Range', self::RANGE, 36],
        // Measures
        'unit_of_measure' => ['unit of measure', self::UNIT, 16],
        'pack_size' => ['pack size', self::WHOLE, 1, 99999],
        'weight_kg' => ['weight in kg', self::DECIMAL, 3, 7],
        'length_cm' => ['length in cm', self::DECIMAL, 1, 7],
        'width_cm' => ['width in cm', self::DECIMAL, 1, 7],
        'height_cm' => ['height in cm', self::DECIMAL, 1, 7],
        // Returns and compliance
        'is_serialised' => ['whether it is serialised', self::YES_NO, 0],
        'serial_format' => ['serial format', self::LINE, 120],
        'warranty_months' => ['Warranty Period', self::WHOLE, 1, 999],
        'warranty_none' => ['no warranty', self::TICK, 0],
        'doa_window_days' => ['dead-on-arrival window', self::WHOLE, 1, 9999],
        'compliance_reference' => ['compliance reference', self::LINE, 120],
        'is_special_order' => ['whether it is a special order', self::YES_NO, 0],
        'is_end_of_life' => ['whether it is end-of-life', self::YES_NO, 0],
        'is_refurbished_or_demo' => ['whether it is refurbished or demonstration', self::YES_NO, 0],
        'is_software_or_licence' => ['whether it is software or a licence', self::YES_NO, 0],
        // Stock and content
        'description' => ['description', self::TEXT, 5000],
        'lead_time_days' => ['Lead Time', self::WHOLE, 0, 9999],
    ];

    /** Every whole-number detail's refusal, in words. */
    private const WHOLE_WORDS = [
        'pack_size' => 'Enter the pack size as a whole number, 1 or more.',
        'warranty_months' => 'Enter the Warranty Period as a whole number of months, 1 or more, or tick None.',
        'doa_window_days' => 'Enter the dead-on-arrival window as a whole number of days, 1 or more.',
        'lead_time_days' => 'Enter the Lead Time as a whole number of days, 0 or more.',
    ];

    /** The values that are Admin's: never taken by a Product detail Action, whoever passes them. */
    public const ADMINS = [
        'markup' => 'The Platform Markup is set by an Admin on Pricing and rules, not on a Product. Nothing was saved.',
        'markup_percent' => 'The Platform Markup is set by an Admin on Pricing and rules, not on a Product. Nothing was saved.',
        'platform_markup' => 'The Platform Markup is set by an Admin on Pricing and rules, not on a Product. Nothing was saved.',
        'active_supplier' => 'The Active Supplier is set by an Admin with "Set the Active Supplier…", not here. Nothing was saved.',
        'active_supplier_id' => 'The Active Supplier is set by an Admin with "Set the Active Supplier…", not here. Nothing was saved.',
    ];

    /** What saving a draft needs, with the words when it is missing. */
    protected const NEEDED_TO_SAVE = [
        'sku' => 'Enter the SKU, like CAM-0415.',
        'name' => 'Enter the Product\'s name.',
        'product_range_id' => 'Choose the Product Range.',
    ];

    /**
     * Locks the acting staff member and checks the Action's capability on
     * them as read under the lock.
     *
     * @throws AuthorizationException
     */
    protected function lockActor(Model $actor): Model
    {
        $id = (string) $actor->getKey();
        $locked = app(LockStaffMember::class)->handle($id);
        $current = $locked[$id] ?? throw new AuthorizationException('Only an active staff member can change Products. Nothing was changed.');
        $this->authorizeCapability($current);

        return $current;
    }

    /**
     * The edit move for the Product's state; a discontinued Product takes no
     * changes, refused in words.
     *
     * @throws TransitionRefused
     */
    protected function editMoveFor(Product $product): string
    {
        return $product->status->editMove()
            ?? throw $this->refuse($product, 'status', ProductStatus::EDIT, "{$product->sku} is discontinued, so it takes no changes. A replacement is a new Product with a new SKU. Nothing was saved.");
    }

    /**
     * The reason as kept, or the refusal beside the reason field.
     *
     * @throws InvalidProductDetails
     */
    protected static function reasonFor(?string $reason, string $refusal): string
    {
        $reason = SupplierAction::trimmed((string) $reason);

        return $reason === '' ? throw new InvalidProductDetails('reason', $refusal) : $reason;
    }

    /**
     * Saves $product and audits its field differences, with the reason when one is given.
     *
     * @param  array<string, mixed>  $extra  more for the audit row, such as the Supplier's name
     * @param  list<string>  $unaudited  fields whose difference the row leaves out, as the reason already says it
     */
    protected function saveWithReason(Actor $actor, string $action, Product $product, ?string $reason, array $extra = [], array $unaudited = []): void
    {
        $changes = array_diff_key(AuditChanges::pending($product, app(PersonalFields::class)), array_flip($unaudited));
        $product->save();
        $this->audit($actor, $action, $product, [...$changes, ...$extra, ...($reason === null ? [] : ['reason' => $reason])]);
    }

    /**
     * Refuses a value that is Admin's, before anything else is read.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws InvalidProductDetails
     */
    protected static function refuseAdminsValues(array $details): void
    {
        foreach (self::ADMINS as $field => $words) {
            if (array_key_exists($field, $details)) {
                throw new InvalidProductDetails($field, $words);
            }
        }
    }

    /**
     * The details as saved, and every refusal, in the form's order. Each
     * detail is trimmed, a single-line one with its runs of whitespace made
     * one space; an empty one is missing (null). Only the details given are
     * returned. A detail named in NEEDED_TO_SAVE that is given empty is
     * refused.
     *
     * @param  array<string, mixed>  $details
     * @return array{0: array<string, string|int|bool|null>, 1: array<string, string>}
     */
    protected function details(array $details): array
    {
        self::refuseAdminsValues($details);
        $clean = [];
        $errors = [];

        foreach ($details as $field => $value) {
            $rule = self::DETAILS[$field] ?? throw new LogicException("A Product has no detail [{$field}].");

            try {
                $clean[$field] = $this->detail($field, $rule, $value);
            } catch (InvalidProductDetails $e) {
                $errors[$field] = $e->getMessage();

                continue;
            }

            if ($clean[$field] === null && isset(self::NEEDED_TO_SAVE[$field])) {
                $errors[$field] = self::NEEDED_TO_SAVE[$field];
            }
        }

        return [$clean, $errors];
    }

    /**
     * Adds the refusal of a Warranty Period given in months with None ticked
     * too, as the Product would be saved.
     *
     * @param  array<string, string>  $errors
     * @return array<string, string>
     */
    protected static function checkWarranty(Product $product, array $errors): array
    {
        if ($product->warranty_none && $product->warranty_months !== null && ! isset($errors['warranty_months'])) {
            $errors['warranty_months'] = 'Give the Warranty Period in months or tick None, not both.';
        }

        return $errors;
    }

    /**
     * The refusal for a range a Product cannot join: missing, or retired.
     * Read under the range's lock.
     */
    protected static function rangeRefusal(?ProductRange $range): ?string
    {
        return match (true) {
            $range === null => self::NEEDED_TO_SAVE['product_range_id'],
            $range->status === ProductRangeStatus::Retired => "{$range->name} is retired, so it takes no new Products. Choose an active range.",
            default => null,
        };
    }

    /** The Product already holding $sku in any case, other than $exceptId. */
    protected static function holderOf(string $sku, ?string $exceptId = null): ?Product
    {
        return Product::query()
            ->whereRaw('upper(sku) = upper(?)', [$sku])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->first();
    }

    /**
     * Throws every refusal at once, in the form's order.
     *
     * @param  array<string, string>  $errors
     *
     * @throws InvalidProductDetails
     */
    protected static function refuseIfAny(array $errors, ?string $takenBy = null): void
    {
        if ($errors === []) {
            return;
        }

        $ordered = [];

        foreach ([...array_keys(self::ADMINS), ...array_keys(self::DETAILS)] as $field) {
            if (isset($errors[$field])) {
                $ordered[$field] = $errors[$field];
            }
        }

        throw InvalidProductDetails::all([...$ordered, ...$errors], $takenBy);
    }

    /**
     * Runs $work; a second Product given the same SKU at the same moment is
     * refused by the database's unique index, in the same words. Any other
     * unique violation is rethrown.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    protected function guardingSku(string $sku, Closure $work): mixed
    {
        try {
            return $work();
        } catch (UniqueConstraintViolationException $e) {
            // By the index's name only, never by the words around it.
            if ($e->index !== self::SKU_INDEX) {
                throw $e;
            }

            $holder = self::holderOf(self::cleanLine($sku));

            throw $holder === null
                ? new InvalidProductDetails('sku', self::cleanLine($sku).' is already used by another Product.')
                : InvalidProductDetails::skuTaken($holder->sku, $holder->name, $holder->id);
        }
    }

    /** A single line as saved: Unicode-aware trim, runs of whitespace made one space. */
    public static function cleanLine(string $value): string
    {
        return SupplierAction::trimmed((string) preg_replace('/[\s\p{Z}]+/u', ' ', $value));
    }

    /**
     * @param  array{0: string, 1: string, 2: int, 3?: int}  $rule
     *
     * @throws InvalidProductDetails
     */
    private function detail(string $field, array $rule, mixed $value): string|int|bool|null
    {
        [$words, $kind] = $rule;

        if ($kind === self::TICK) {
            return $this->tick($field, $value);
        }

        if ($value === null || (is_string($value) && SupplierAction::trimmed($value) === '')) {
            return null;
        }

        return match ($kind) {
            self::YES_NO => $this->yesNo($field, $value),
            self::WHOLE => $this->whole($field, $value, $rule[2], $rule[3] ?? PHP_INT_MAX),
            self::DECIMAL => $this->decimal($field, $words, $value, $rule[2], $rule[3] ?? 7),
            default => $this->text($field, $words, $kind, $rule[2], $value),
        };
    }

    /**
     * @throws InvalidProductDetails
     */
    private function text(string $field, string $words, string $kind, int $max, mixed $value): string
    {
        if (! is_string($value)) {
            throw new InvalidProductDetails($field, "Enter the {$words} as words.");
        }

        $value = $kind === self::TEXT ? SupplierAction::trimmed($value) : self::cleanLine($value);

        if (mb_strlen($value) > $max) {
            throw new InvalidProductDetails($field, "Keep the {$words} to {$max} characters or fewer.");
        }

        return match ($kind) {
            self::SKU => preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $value) === 1
                ? $value
                : throw new InvalidProductDetails($field, 'Enter the SKU as letters, digits, and - . _ or /, with no spaces, like CAM-0415.'),
            self::RANGE => Str::isUuid($value) ? Str::lower($value) : throw new InvalidProductDetails($field, self::NEEDED_TO_SAVE['product_range_id']),
            self::UNIT => array_key_exists(strtolower($value), self::UNITS)
                ? strtolower($value)
                : throw new InvalidProductDetails($field, 'Choose the unit of measure: '.implode(', ', array_map('strtolower', self::UNITS)).'.'),
            default => $value,
        };
    }

    /**
     * Yes, No, or unanswered: true, false, "yes", "no", "1", "0".
     *
     * @throws InvalidProductDetails
     */
    private function yesNo(string $field, mixed $value): bool
    {
        $answer = is_string($value) ? strtolower(SupplierAction::trimmed($value)) : $value;

        return match ($answer) {
            true, 1, 'yes', '1' => true,
            false, 0, 'no', '0' => false,
            default => throw new InvalidProductDetails($field, 'Answer Yes or No.'),
        };
    }

    /**
     * A tick box: ticked or not; missing reads as not ticked.
     *
     * @throws InvalidProductDetails
     */
    private function tick(string $field, mixed $value): bool
    {
        return match ($value) {
            true, 1, '1', 'yes', 'on' => true,
            false, 0, '0', 'no', '', null => false,
            default => throw new InvalidProductDetails($field, 'Tick the box, or leave it clear.'),
        };
    }

    /**
     * @throws InvalidProductDetails
     */
    private function whole(string $field, mixed $value, int $min, int $max): int
    {
        $text = is_int($value) ? (string) $value : (is_string($value) ? SupplierAction::trimmed($value) : '');
        $refusal = self::WHOLE_WORDS[$field] ?? "Enter a whole number, {$min} or more.";

        if (preg_match('/^-?\d+$/', $text) !== 1 || (int) $text < $min) {
            throw new InvalidProductDetails($field, $refusal);
        }

        if (strlen(ltrim($text, '0')) > strlen((string) $max) || (int) $text > $max) {
            throw new InvalidProductDetails($field, 'Enter '.number_format($max).' or fewer.');
        }

        return (int) $text;
    }

    /**
     * A measure above zero, to $scale decimal places, as a string: no float
     * touches it. "1.25" with 3 places is "1.250".
     *
     * @throws InvalidProductDetails
     */
    private function decimal(string $field, string $words, mixed $value, int $scale, int $wholeDigits): string
    {
        $text = is_int($value) ? (string) $value : (is_string($value) ? SupplierAction::trimmed($value) : '');
        $places = $scale === 1 ? 'one decimal place' : "{$scale} decimal places";

        if (preg_match('/^-?\d*(\.\d*)?$/', $text) !== 1 || preg_match('/\d/', $text) !== 1) {
            throw new InvalidProductDetails($field, "Enter the {$words} as a number above zero, like 1.5.");
        }

        if (str_starts_with($text, '-') || preg_match('/[1-9]/', $text) !== 1) {
            throw new InvalidProductDetails($field, "The {$words} must be above zero.");
        }

        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        $whole = ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0');

        if (strlen($whole) > $wholeDigits) {
            throw new InvalidProductDetails($field, "Enter the {$words} with at most {$wholeDigits} digits before the point.");
        }

        if (strlen(rtrim($fraction, '0')) > $scale) {
            throw new InvalidProductDetails($field, "Give the {$words} to at most {$places}.");
        }

        return $whole.'.'.str_pad(substr($fraction, 0, $scale), $scale, '0');
    }
}
