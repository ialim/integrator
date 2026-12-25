<?php

namespace App\Modules\Catalogue\Images;

use RuntimeException;

/**
 * A verdict on a photo: it is refused, with the one plain sentence its row
 * keeps. A check that could not be made is not a verdict: that is a
 * ProviderFailure, or any other exception, and is tried again.
 */
final class PhotoRefused extends RuntimeException
{
    public const NOT_A_PHOTO = 'This is not a photo. Use a JPEG, PNG, WebP or HEIC.';

    public const DAMAGED = 'This photo is damaged and cannot be opened.';

    public const BLANK = 'This photo is blank.';

    public const UNSAFE = 'This photo did not pass the safety check.';

    public const TOO_BIG = 'This photo is larger than 10 MB. Use a smaller one.';

    public const TOO_MANY_PIXELS = 'This photo is larger than 50 million pixels, or 16,000 pixels on one side. Use a smaller one.';
}
