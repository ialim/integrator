<?php

namespace App\Modules\Catalogue\Papers;

use App\Modules\Catalogue\Models\OnboardingChecklistItem;

/**
 * The papers kept for a Supplier (FR-81), in the order they are listed. A
 * Supplier has one signed agreement, one CAC and one TIN certificate; it may
 * have several of the others, each with a name, such as its brand. Every
 * type but Other is an item of the onboarding checklist, by the same key.
 */
enum PaperType: string
{
    case Agreement = OnboardingChecklistItem::SIGNED_AGREEMENT;
    case Cac = OnboardingChecklistItem::CAC_CERTIFICATE;
    case Tin = OnboardingChecklistItem::TIN_CERTIFICATE;
    case SonNcc = OnboardingChecklistItem::SON_NCC_CERTIFICATE;
    case DistributorLetter = OnboardingChecklistItem::DISTRIBUTOR_LETTER;
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Agreement => 'Signed supplier agreement',
            self::Cac => 'CAC certificate',
            self::Tin => 'TIN certificate',
            self::SonNcc => 'SON or NCC certificate',
            self::DistributorLetter => 'Authorised-distributor letter',
            self::Other => 'Other',
        };
    }

    public function needsName(): bool
    {
        return in_array($this, [self::SonNcc, self::DistributorLetter, self::Other], true);
    }

    public function needsExpiry(): bool
    {
        return in_array($this, [self::SonNcc, self::DistributorLetter], true);
    }

    public function needsSignedDate(): bool
    {
        return $this === self::Agreement;
    }
}
