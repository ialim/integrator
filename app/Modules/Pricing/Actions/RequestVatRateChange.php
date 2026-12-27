<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Approvals\VatRateChange;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Models\PricingSetting;
use App\Modules\Pricing\Models\VatRateRequest;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Actions\OpenApproval;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * An Admin asks a Finance member or another Admin to agree to a new VAT rate
 * (FR-19, AD-23), from 0 to 100, with a reason. Nothing changes but the
 * request: the rate moves only inside {@see ApproveVatRateChange}. One
 * request waits at a time, for 7 days.
 */
#[NeedsCapability(PricingCapabilities::REQUEST_VAT)]
final class RequestVatRateChange extends VatRateAction
{
    public const LAPSES_AFTER_DAYS = 7;

    /** The highest VAT rate, itself allowed. A database check holds it too. */
    public const AT_MOST = 100;

    public function __construct(
        private readonly Clock $clock,
        private readonly PendingApprovals $approvals,
        private readonly OpenApproval $open,
    ) {}

    /**
     * @throws InvalidVatDetails when the rate or the reason is refused, or the rate is the one in force
     * @throws VatChangeRefused when a request already waits
     * @throws AuthorizationException when $actor does not hold the capability
     */
    public function handle(Model $actor, string $vat, string $reason): Approval
    {
        return $this->transaction(function () use ($actor, $vat, $reason): Approval {
            $current = $this->lockActor($actor);
            $row = $this->lockVatRate();
            app(LockPendingApproval::class)->waitingAbout(VatRateChange::KIND, $row->id);
            $waiting = $this->approvals->waitingAbout(VatRateChange::KIND, $row->id);

            if ($waiting !== null) {
                throw new VatChangeRefused("Nothing was asked: {$waiting->requestedByName} already asked for a change of the VAT rate {$waiting->askedWhen()}, and it still waits. Only one waits at a time.");
            }

            [$percent, $reason] = $this->read($row, $vat, $reason);
            $request = new VatRateRequest;
            $request->forceFill(['against_percent' => $row->percent, 'percent' => $percent])->save();

            return $this->open->handle($current, VatRateChange::KIND, $row->id, $request->id, $reason, $this->clock->now()->addDays(self::LAPSES_AFTER_DAYS));
        });
    }

    /**
     * The typed rate as stored, and the reason, tidied.
     *
     * @return array{string, string}
     *
     * @throws InvalidVatDetails with every refusal, in the form's order
     */
    private function read(PricingSetting $row, string $vat, string $reason): array
    {
        $errors = [];
        $percent = '';

        try {
            $percent = Percentage::parse(self::trimmed($vat), 'vat', 'The VAT rate', self::AT_MOST);

            if ($percent === $row->percent) {
                $errors['vat'] = 'The VAT rate is already '.Percentage::words($percent).'. Enter a new rate, or cancel.';
            }
        } catch (InvalidPricingInput $e) {
            $errors[$e->field] = $e->getMessage();
        }

        try {
            $reason = $this->reason($reason);
        } catch (InvalidPricingInput $e) {
            $errors[$e->field] = $e->getMessage();
        }

        return $errors === [] ? [$percent, $reason] : throw new InvalidVatDetails($errors);
    }
}
