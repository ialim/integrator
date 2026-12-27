<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Locks\LockPricingSetting;
use App\Modules\Pricing\Models\PricingSetting;

/** What asking for and approving a VAT rate change share: the lock on the setting's row. */
abstract class VatRateAction extends PricingRuleAction
{
    /** The VAT rate's row, locked; call it after lockActor(). */
    protected function lockVatRate(): PricingSetting
    {
        $row = PricingSetting::query()->where('key', PricingSetting::VAT_RATE)->firstOrFail();
        app(LockPricingSetting::class)->handle($row->id);

        // Read again: another change may have finished while this one waited.
        return $row->refresh();
    }
}
