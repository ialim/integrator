<?php

namespace App\Modules\Catalogue\Actions;

use RuntimeException;

/** Asking for or showing Supplier bank details was refused for a reason other than what was typed, in words for the screen. */
final class BankDetailsRefused extends RuntimeException {}
