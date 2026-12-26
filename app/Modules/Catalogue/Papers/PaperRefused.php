<?php

namespace App\Modules\Catalogue\Papers;

use App\Modules\Catalogue\Images\PhotoRefused;
use RuntimeException;

/**
 * A verdict on a paper's file: it is refused, with the one plain sentence
 * its row keeps. A check that could not be made is not a verdict: that is a
 * ProviderFailure, or any other exception, and is tried again.
 */
final class PaperRefused extends RuntimeException
{
    public const NOT_A_PAPER = 'This file cannot be kept as a paper. Use a PDF, JPEG, PNG or HEIC.';

    public const DAMAGED = 'This file is damaged and cannot be opened.';

    public const PASSWORD = 'This PDF is locked with a password or against changes. Upload a copy without the lock.';

    public const BLANK = 'This file is blank.';

    public const UNSAFE = 'This file did not pass the safety check.';

    public const TOO_BIG = 'This file is larger than 20 MB. Use a smaller one.';

    public const TOO_MANY_PIXELS = 'This picture is larger than 50 million pixels, or 16,000 pixels on one side. Use a smaller one.';

    /** The photo checks' verdict on a scanned paper, in this one's words. */
    public static function from(PhotoRefused $refused): self
    {
        return new self(match ($refused->getMessage()) {
            PhotoRefused::NOT_A_PHOTO => self::NOT_A_PAPER,
            PhotoRefused::BLANK => self::BLANK,
            default => self::DAMAGED,
        });
    }
}
