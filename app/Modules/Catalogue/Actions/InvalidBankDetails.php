<?php

namespace App\Modules\Catalogue\Actions;

use InvalidArgumentException;

/**
 * Supplier bank details, or the reason for asking or showing them, that
 * cannot be accepted as typed: every refusal and the field it belongs to, in
 * the form's order. No message repeats what was typed.
 */
final class InvalidBankDetails extends InvalidArgumentException
{
    /**
     * @param  non-empty-array<string, string>  $errors  field => words
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct($errors[array_key_first($errors)]);
    }
}
