<?php

namespace App\Modules\Staff\Actions;

use InvalidArgumentException;

/**
 * An approver's note, or a reason for declining, that the change's own module
 * does not allow to be kept. The message never repeats it. Nothing was saved.
 */
final class NoteRefused extends InvalidArgumentException {}
