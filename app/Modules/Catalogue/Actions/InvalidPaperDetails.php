<?php

namespace App\Modules\Catalogue\Actions;

use InvalidArgumentException;

/**
 * A Supplier paper that cannot be taken, with every refusal and the field it
 * belongs to, in the form's order, so the screen lists them at the top of
 * the form and beside each field. The message is the first.
 */
final class InvalidPaperDetails extends InvalidArgumentException
{
    /**
     * @param  non-empty-array<string, string>  $errors  field => words
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct($errors[array_key_first($errors)]);
    }
}
