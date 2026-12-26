<?php

namespace App\Modules\Pricing\Actions;

use InvalidArgumentException;

/**
 * A Platform Rate that cannot be read or saved as typed, with every refusal
 * and the field it belongs to, in the form's order, so the screen lists them
 * at the top of the form and beside each field. The message is the first.
 */
final class InvalidRateDetails extends InvalidArgumentException
{
    /**
     * @param  non-empty-array<string, string>  $errors  field => words
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct($errors[array_key_first($errors)]);
    }
}
