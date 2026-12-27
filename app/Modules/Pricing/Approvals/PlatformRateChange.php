<?php

namespace App\Modules\Pricing\Approvals;

use App\Modules\Pricing\Actions\ApprovePlatformRateChange;
use App\Modules\Pricing\Actions\Naira;
use App\Modules\Pricing\Actions\RateCheck;
use App\Modules\Pricing\Actions\RateMove;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Models\PlatformRateRequest;
use App\Modules\Pricing\Queries\PricePreview;
use App\Modules\Shared\Approvals\BeforeAndAfter;
use App\Modules\Shared\Approvals\ChangeWords;
use App\Modules\Shared\Approvals\TwoPersonChange;
use App\Modules\Shared\Formats\Format;
use Illuminate\Database\Eloquent\Model;

/**
 * A Platform Rate change above 3% and up to 10% (FR-20), the first kind of
 * change that waits on Staff's Approvals page.
 */
final class PlatformRateChange implements TwoPersonChange
{
    public const KIND = 'pricing.platform_rate';

    public function capability(): string
    {
        return PricingCapabilities::APPROVE_RATE;
    }

    public function describe(string $changeId): ChangeWords
    {
        $request = PlatformRateRequest::query()->with('againstVersion')->findOrFail($changeId);
        $move = new RateMove(Naira::kobo($request->againstVersion->rate), Naira::kobo($request->rate));

        return new ChangeWords(
            name: "Platform Rate {$move->percentWords()}",
            title: 'Platform Rate: '.Naira::words($move->from).' to '.Naira::words($move->to),
            rule: 'Above '.RateCheck::SECOND_PERSON_ABOVE.'%'.($move->isAbove(RateCheck::SECOND_PERSON_ABOVE) ? '' : ' on the day').' needs two',
            why: "{$request->why_two} Above ".RateCheck::SECOND_PERSON_ABOVE.'%, a second person decides, so that nobody moves prices alone.',
            effects: [
                'The rate goes from '.Naira::words($move->from).' to '.Format::rate($move->to).", a change of {$move->words()}. It is in force at once.",
                'It counts as today\'s reconfirmation.',
                'The history and the audit trail name both of you.',
            ],
            facts: ['Source' => $request->source, 'Spread' => Naira::words(Naira::kobo($request->spread))],
            beforeAndAfter: fn (): BeforeAndAfter => app(PricePreview::class)->atRate($request->rate),
        );
    }

    public function approve(Model $actor, string $approvalId, string $note): string
    {
        // Resolved here, not in the constructor: the Action needs the registry this class is declared in.
        return 'Approved. The Platform Rate is now '.app(ApprovePlatformRateChange::class)->handle($actor, $approvalId, $note)->words().'.';
    }
}
