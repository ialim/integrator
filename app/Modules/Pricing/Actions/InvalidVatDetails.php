<?php

namespace App\Modules\Pricing\Actions;

use InvalidArgumentException;

/**
 * A VAT rate change that cannot be asked for as typed, with every refusal
 * and the field it belongs to, in the form's order. The message is the first.
 */
final class InvalidVatDetails extends InvalidArgumentException
{
    /**
     * @param  non-empty-array<string, string>  $errors  field => words
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct($errors[array_key_first($errors)]);
    }
}
