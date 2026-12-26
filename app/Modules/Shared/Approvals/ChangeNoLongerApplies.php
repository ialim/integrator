<?php

namespace App\Modules\Shared\Approvals;

use RuntimeException;

/**
 * A waiting change that its module's own guards refuse at the moment it is
 * approved, in words for the screen. Nothing was changed.
 */
final class ChangeNoLongerApplies extends RuntimeException {}
