<?php

namespace App\Modules\Pricing\Filament;

use App\Modules\Pricing\Actions\InvalidVatDetails;
use App\Modules\Pricing\Actions\RequestVatRateChange;
use App\Modules\Pricing\Actions\VatChangeRefused;
use App\Modules\Pricing\Approvals\VatRateChange;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Queries\PricingRules;
use App\Modules\Pricing\Queries\RulePercent;
use App\Modules\Shared\Approvals\ChangeWords;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Filament\AuditHistory;
use App\Modules\Shared\Filament\ConsolePageGuard;
use App\Modules\Shared\Filament\ConsoleRail;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The VAT rate on the Pricing and rules page (FR-19, AD-23): the rate, the
 * change that waits for a second person, the person's own last one when it
 * was declined or lapsed, and its History. An Admin asks for a change in a
 * dialog and can withdraw it; it is decided on Staff's Approvals page. Each
 * dialog is one Action call, which checks everything again.
 *
 * @mixin PricingAndRules
 */
trait ManagesVatRate
{
    /** How long a declined or lapsed request still shows to whoever asked. */
    private const REFUSED_SHOWS_FOR_DAYS = 30;

    /** Counts the refused saves, so each new list of refusals is announced afresh. */
    #[Locked]
    public int $failedVatSaves = 0;

    public function getVatRate(): RulePercent
    {
        return app(PricingRules::class)->vatRate();
    }

    /** Whether the signed-in member may ask for another VAT rate. */
    public function canRequestVat(): bool
    {
        return app(ConsolePageGuard::class)->allows(PricingCapabilities::REQUEST_VAT);
    }

    public function canDecideVat(): bool
    {
        return app(ConsolePageGuard::class)->allows(PricingCapabilities::APPROVE_VAT);
    }

    /** The VAT rate change that waits for a second person, if one does. */
    public function waitingVatRequest(): ?Approval
    {
        return app(PendingApprovals::class)->waitingAbout(VatRateChange::KIND, $this->getVatRate()->id);
    }

    /**
     * The person's own last request, when it was declined or lapsed in the
     * last 30 days and the VAT rate has not changed since.
     */
    public function refusedVatRequest(): ?Approval
    {
        $last = app(PendingApprovals::class)->lastAskedBy((string) $this->actor()->getKey(), VatRateChange::KIND, $this->getVatRate()->id);

        if ($last === null || ! ($last->isDeclined() || $last->isLapsed())) {
            return null;
        }

        if ($last->closedAt?->addDays(self::REFUSED_SHOWS_FOR_DAYS)->lessThanOrEqualTo(app(Clock::class)->now())) {
            return null;
        }

        $changedAt = app(PricingRules::class)->vatRateChangedAt();

        return $changedAt === null || $last->closedAt?->greaterThanOrEqualTo($changedAt) ? $last : null;
    }

    public function vatRequestWords(Approval $request): ChangeWords
    {
        return app(VatRateChange::class)->describe($request->changeId);
    }

    public function isOwnVatRequest(Approval $request): bool
    {
        return $request->requestedBy === $this->actor()->getKey();
    }

    public function vatApprovalUrl(Approval $request): string
    {
        return route(ConsoleRail::APPROVALS_ROUTE, ['request' => $request->id]);
    }

    public function vatAction(): Action
    {
        return Action::make('vat')
            ->label('Change the VAT rate…')
            ->color('gray')
            ->visible(fn (): bool => $this->canRequestVat())
            ->modalWidth(Width::Large)
            ->modalHeading('Ask for another VAT rate')
            ->modalDescription(fn (): Htmlable => $this->willHappen([
                "The VAT rate is {$this->getVatRate()->words()} now. It does not change until somebody else agrees.",
                'It waits on the Approvals page for a Finance member or another Admin. You cannot approve it yourself.',
                'Once approved it is in force at once, and every Selling Price follows. Orders already made are not changed.',
                'It lapses after '.RequestVatRateChange::LAPSES_AFTER_DAYS.' days. You can withdraw it while it waits.',
            ]))
            ->schema([
                SchemaView::make('pricing::vat-rate-refusals'),
                $this->vatField(TextInput::make('vat'))->label('New VAT rate, as a percentage')->suffix('%')->inputMode('decimal')
                    ->helperText('From 0 to '.RequestVatRateChange::AT_MOST.', like 7.5. At most four decimal places.'),
                $this->vatField(Textarea::make('reason'))->label('Reason')->rows(3)
                    ->helperText('The person who decides reads it. It is kept on record with the change, and shown in History to every staff member who opens this page.'),
            ])
            ->modalSubmitActionLabel('Ask a second person')
            ->modalCancelActionLabel('Cancel')
            ->action(function (array $data): void {
                try {
                    $request = app(RequestVatRateChange::class)->handle($this->actor(), self::typedText($data, 'vat'), self::typedText($data, 'reason'));
                    $this->say("Asked a second person to approve this change. {$this->vatRequestWords($request)->title}. The VAT rate has not changed.");
                } catch (InvalidVatDetails $e) {
                    $this->failedVatSaves++;

                    throw ValidationException::withMessages(array_combine(
                        array_map(fn (string $field): string => "mountedActions.0.data.{$field}", array_keys($e->errors)),
                        array_values($e->errors),
                    ));
                } catch (VatChangeRefused|AuthorizationException $e) {
                    $this->say($e->getMessage(), refusal: true);
                }

                // The button that opened this dialog is off or gone, so focus goes to its section.
                $this->dispatch('console-focus', id: 'pricing-vat-heading');
            });
    }

    /** Whoever asked takes it back. Opened with the request's id. */
    public function withdrawVatAction(): Action
    {
        return Action::make('withdrawVat')
            ->label('Withdraw the request…')
            ->color('gray')
            ->visible(fn (): bool => $this->canRequestVat())
            ->modalHeading('Withdraw your request?')
            ->modalDescription(fn (): Htmlable => $this->willHappen([
                'It no longer waits for a second person. The VAT rate stays as it is.',
                'It is kept on record as withdrawn. You can ask again.',
            ]))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Withdraw the request')
            ->modalCancelActionLabel('Keep it waiting')
            ->action(function (array $arguments): void {
                try {
                    app(WithdrawApproval::class)->handle($this->actor(), self::typedText($arguments, 'approval'));
                    $this->say('Withdrew the request. The VAT rate has not changed.');
                } catch (TransitionRefused $e) {
                    $this->say($e->reason ?? $e->getMessage(), refusal: true);
                } catch (AuthorizationException $e) {
                    $this->say($e->getMessage(), refusal: true);
                } catch (ModelNotFoundException) {
                    $this->say('Nothing was changed: that request was not found.', refusal: true);
                }

                $this->dispatch('console-focus', id: 'pricing-vat-heading');
            });
    }

    /** The VAT rate's History, read-only. */
    public function vatHistoryAction(): Action
    {
        return $this->history('vatHistory')
            ->label('History of the VAT rate')
            ->modalHeading('History of the VAT rate')
            ->modalContent(fn (): View => app(AuditHistory::class)->view([$this->getVatRate()->auditSubject()], 'The VAT rate has not been changed since it was set at 7.5%.'));
    }

    /**
     * What the VAT rate dialog's list of refusals shows.
     *
     * @return list<array{target: string, message: string}>
     */
    public function vatRefusals(): array
    {
        $refusals = [];

        foreach (['vat', 'reason'] as $field) {
            $message = $this->getErrorBag()->first("mountedActions.0.data.{$field}");

            if ($message !== '') {
                $refusals[] = ['target' => "pricing-vat-{$field}", 'message' => $message];
            }
        }

        return $refusals;
    }

    /**
     * A field the Action checks, not the browser: marked as required, but
     * sent as it is, so every refusal comes back at once.
     *
     * @template TField of TextInput|Textarea
     *
     * @param  TField  $field
     * @return TField
     */
    private function vatField(TextInput|Textarea $field): TextInput|Textarea
    {
        return $field->id('pricing-vat-'.$field->getName())->markAsRequired()->autocomplete('off')->extraInputAttributes(['aria-required' => 'true']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function typedText(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
