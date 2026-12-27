<?php

namespace App\Modules\Pricing\Capabilities;

use App\Modules\Shared\Capabilities\CapabilityDeclarations;
use App\Modules\Shared\Capabilities\CapabilityGroup;

/**
 * The Pricing module's capabilities, declared into the shared
 * {@see CapabilityDeclarations} from its service provider (ADR 0002). Admin
 * holds every capability without being listed.
 */
final class PricingCapabilities
{
    /** Changing a Product Range's Platform Markup and the margin floor: Admins only. */
    public const MANAGE_RULES = 'pricing.rules.manage';

    /** Opening the Pricing and rules page, read-only: Finance and Operations see what Admin set. */
    public const VIEW_RULES = 'pricing.rules.view';

    /** Asking for a VAT rate change: Admins only. */
    public const REQUEST_VAT = 'pricing.vat_rate.request';

    /** Approving or declining a VAT rate change somebody else asked for: Finance and Admins. */
    public const APPROVE_VAT = 'pricing.vat_rate.approve';

    /** Setting the Platform Rate and reconfirming it each day: Finance and Admins. */
    public const SET_RATE = 'pricing.platform_rate.set';

    /** Approving or declining a Platform Rate change somebody else asked for: Finance and Admins. */
    public const APPROVE_RATE = 'pricing.platform_rate.approve';

    /** Setting a Platform Rate that moves more than 10%, with a reason: Admins only. */
    public const OVERRIDE_RATE = 'pricing.platform_rate.override';

    /** Opening the Platform Rate page: Finance, and Operations read-only. */
    public const VIEW_RATE = 'pricing.platform_rate.view';

    public static function declareIn(CapabilityDeclarations $declarations): void
    {
        $declarations->declare(self::MANAGE_RULES, 'Changing markups and the margin floor');
        $declarations->declare(self::VIEW_RULES, 'The Pricing and rules page', CapabilityGroup::Finance, CapabilityGroup::Operations);
        $declarations->declare(self::REQUEST_VAT, 'Asking for a VAT rate change');
        $declarations->declare(self::APPROVE_VAT, 'Approving or declining a VAT rate change', CapabilityGroup::Finance);
        $declarations->declare(self::SET_RATE, 'Setting and reconfirming the Platform Rate', CapabilityGroup::Finance);
        $declarations->declare(self::APPROVE_RATE, 'Approving or declining a Platform Rate change', CapabilityGroup::Finance);
        $declarations->declare(self::OVERRIDE_RATE, 'Overriding the 10% check on the Platform Rate');
        $declarations->declare(self::VIEW_RATE, 'The Platform Rate page', CapabilityGroup::Finance, CapabilityGroup::Operations);
    }
}
