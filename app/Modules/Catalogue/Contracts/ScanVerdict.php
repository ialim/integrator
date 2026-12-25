<?php

namespace App\Modules\Catalogue\Contracts;

/** What a scanner said of a file. No verdict at all is a ProviderFailure. */
enum ScanVerdict
{
    case Clean;
    case Infected;
}
