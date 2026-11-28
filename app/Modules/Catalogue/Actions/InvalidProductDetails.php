<?php

namespace App\Modules\Catalogue\Actions;

use InvalidArgumentException;

/**
 * One or more Product details, or a Supplier Cost, refused, each with the
 * field it belongs to so the screen can list them at the top of the form
 * and show the same words beside each field. `$field` and the message are
 * the first refusal; `$errors` holds them all, in the form's order. When a
 * SKU is already in use, `$takenBy` names the Product that holds it, so the
 * screen can link to it.
 */
final class InvalidProductDetails extends InvalidArgumentException
{
    /** The field for a save that would change nothing: not a field on the form. */
    public const NOTHING = 'nothing';

    /** @var array<string, string> field => words */
    public readonly array $errors;

    /**
     * @param  array<string, string>  $errors  every refusal, field => words; just this one when empty
     */
    public function __construct(public readonly string $field, string $message, public readonly ?string $takenBy = null, array $errors = [])
    {
        parent::__construct($message);
        $this->errors = $errors === [] ? [$field => $message] : $errors;
    }

    /**
     * @param  non-empty-array<string, string>  $errors  field => words, in the form's order
     */
    public static function all(array $errors, ?string $takenBy = null): self
    {
        $field = (string) array_key_first($errors);

        return new self($field, $errors[$field], $takenBy, $errors);
    }

    /** "CAM-0415 is already used by 8MP PoE bullet camera." */
    public static function skuTaken(string $sku, string $name, string $productId): self
    {
        return new self('sku', "{$sku} is already used by {$name}.", $productId);
    }

    public static function skuUnchangeable(): self
    {
        return new self('sku', 'A SKU cannot change once saved.');
    }

    public static function nothingChanged(): self
    {
        return new self(self::NOTHING, 'Nothing was changed: every field is as it was.');
    }
}
