<?php

namespace App\Modules\Pricing\Actions;

use RuntimeException;

/** A well-formed VAT rate change that cannot be asked for now, in words. Nothing was saved. */
final class VatChangeRefused extends RuntimeException {}
