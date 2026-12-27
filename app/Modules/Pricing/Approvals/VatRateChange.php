<?php

namespace App\Modules\Pricing\Approvals;

use App\Modules\Pricing\Actions\ApproveVatRateChange;
use App\Modules\Pricing\Actions\Percentage;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Models\VatRateRequest;
use App\Modules\Pricing\Queries\PricePreview;
use App\Modules\Shared\Approvals\BeforeAndAfter;
use App\Modules\Shared\Approvals\ChangeWords;
use App\Modules\Shared\Approvals\TwoPersonChange;
use Illuminate\Database\Eloquent\Model;

/** A change of the VAT rate (FR-19, AD-23), waiting for a Finance member or another Admin. */
final class VatRateChange implements TwoPersonChange
{
    public const KIND = 'pricing.vat_rate';

    public function capability(): string
    {
        return PricingCapabilities::APPROVE_VAT;
    }

    public function describe(string $changeId): ChangeWords
    {
        $request = VatRateRequest::query()->findOrFail($changeId);
        $move = Percentage::words($request->against_percent).' to '.Percentage::words($request->percent);

        return new ChangeWords(
            name: "VAT rate {$move}",
            title: "VAT rate: {$move}",
            rule: 'A VAT change always needs two',
            why: 'VAT is part of every Selling Price. An Admin asks and somebody else agrees, so that nobody changes every price alone.',
            effects: [
                "The VAT rate goes from {$move}. It is in force at once, and every Selling Price follows.",
                'Orders already made are not changed.',
                'The audit trail names both of you.',
            ],
            facts: [],
            beforeAndAfter: fn (): BeforeAndAfter => app(PricePreview::class)->atVat($request->percent),
        );
    }

    public function approve(Model $actor, string $approvalId, string $note): string
    {
        // Resolved here, not in the constructor: the Action needs the registry this class is declared in.
        return 'Approved. The VAT rate is now '.app(ApproveVatRateChange::class)->handle($actor, $approvalId, $note)->words().'.';
    }
}
