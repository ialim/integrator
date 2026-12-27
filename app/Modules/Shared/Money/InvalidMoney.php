<?php

namespace App\Modules\Shared\Money;

use InvalidArgumentException;

/** An amount that is not a decimal its currency holds, or two currencies put together. */
final class InvalidMoney extends InvalidArgumentException {}
