<?php

namespace App\Modules\Catalogue\Capabilities;

use App\Modules\Shared\Capabilities\CapabilityDeclarations;
use App\Modules\Shared\Capabilities\CapabilityGroup;

/**
 * The Catalogue module's capabilities, declared into the shared
 * {@see CapabilityDeclarations} from its service provider (ADR 0002). Admin
 * holds every capability without being listed, except agreeing to a
 * Supplier's bank details, which is Finance's alone (AD-27).
 */
final class CatalogueCapabilities
{
    /** Creating, renaming, flagging and retiring Product Ranges: Admins only. */
    public const MANAGE_RANGES = 'catalogue.ranges.manage';

    /** Opening the Suppliers list and a Supplier's page: Finance and Operations, read-only for Finance. */
    public const VIEW_SUPPLIERS = 'catalogue.suppliers.view';

    /** Adding a Supplier and editing its details: Operations. */
    public const RECORD_SUPPLIERS = 'catalogue.suppliers.record';

    /** Approving a Supplier, against the checklist or with a reason: Admins only. */
    public const APPROVE_SUPPLIERS = 'catalogue.suppliers.approve';

    /** Choosing which onboarding checklist items approval needs: Admins only. */
    public const CONFIGURE_ONBOARDING = 'catalogue.onboarding.configure';

    /** Entering a Supplier's bank details, for Finance to agree to: Admins only. */
    public const REQUEST_BANK_DETAILS = 'catalogue.supplier_bank_details.request';

    /** Agreeing to a Supplier's bank details, or declining them: Finance only, never an Admin. */
    public const APPROVE_BANK_DETAILS = 'catalogue.supplier_bank_details.approve';

    /** Seeing a Supplier's bank details masked, and showing them in full with a reason code: Finance. */
    public const SHOW_BANK_DETAILS = 'catalogue.supplier_bank_details.show';

    /** Opening the Products list and a Product's page: Finance and Operations, read-only for Finance. */
    public const VIEW_PRODUCTS = 'catalogue.products.view';

    /** Creating and editing Products and entering their Supplier Costs: Operations. */
    public const RECORD_PRODUCTS = 'catalogue.products.record';

    /** Making a Product active, discontinuing it, and setting or clearing its quarantine: Operations. */
    public const PRODUCT_LIFECYCLE = 'catalogue.products.lifecycle';

    /** Setting a draft's first Active Supplier: Admins only (Story 2.16 adds switching it). */
    public const SET_ACTIVE_SUPPLIER = 'catalogue.products.active_supplier';

    public static function declareIn(CapabilityDeclarations $declarations): void
    {
        $declarations->declare(self::MANAGE_RANGES, 'Setting up Product Ranges');
        $declarations->declare(self::VIEW_SUPPLIERS, 'The Suppliers pages', CapabilityGroup::Finance, CapabilityGroup::Operations);
        $declarations->declare(self::RECORD_SUPPLIERS, 'Recording and editing Suppliers', CapabilityGroup::Operations);
        $declarations->declare(self::APPROVE_SUPPLIERS, 'Approving Suppliers');
        $declarations->declare(self::CONFIGURE_ONBOARDING, 'Changing the Supplier onboarding checklist');
        $declarations->declare(self::REQUEST_BANK_DETAILS, 'Entering a Supplier\'s bank details');
        $declarations->declareWithoutAdmin(self::APPROVE_BANK_DETAILS, 'Agreeing to a Supplier\'s bank details', CapabilityGroup::Finance);
        $declarations->declare(self::SHOW_BANK_DETAILS, 'Showing a Supplier\'s bank details', CapabilityGroup::Finance);
        $declarations->declare(self::VIEW_PRODUCTS, 'The Products pages', CapabilityGroup::Finance, CapabilityGroup::Operations);
        $declarations->declare(self::RECORD_PRODUCTS, 'Creating and editing Products and their Supplier Costs', CapabilityGroup::Operations);
        $declarations->declare(self::PRODUCT_LIFECYCLE, 'Making Products active, discontinuing and quarantining them', CapabilityGroup::Operations);
        $declarations->declare(self::SET_ACTIVE_SUPPLIER, 'Setting a Product\'s first Active Supplier');
    }
}
