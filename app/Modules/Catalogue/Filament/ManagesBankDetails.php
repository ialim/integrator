<?php

namespace App\Modules\Catalogue\Filament;

use App\Modules\Catalogue\Actions\ApproveSupplierBankDetails;
use App\Modules\Catalogue\Actions\BankDetailsRefused;
use App\Modules\Catalogue\Actions\InvalidBankDetails;
use App\Modules\Catalogue\Actions\RequestSupplierBankDetails;
use App\Modules\Catalogue\Actions\ShowSupplierBankDetails;
use App\Modules\Catalogue\BankDetails\BankDetails;
use App\Modules\Catalogue\BankDetails\ShowReason;
use App\Modules\Catalogue\Queries\MaskedBankDetails;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Shared\Filament\ConsoleRail;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Queries\Approval;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The Bank details panel of a Supplier's page and its dialogs (FR-53,
 * AD-27). A browser can call any public method here, so each one answers
 * nothing to a member who may not see bank details, and none returns a full
 * account number.
 *
 * "Show full details…" asks for a reason code; the full details are then
 * drawn once, in the dialog that takes its place. They are never a Livewire
 * property, so the next request from the page no longer has them.
 *
 * @mixin SupplierPage
 */
trait ManagesBankDetails
{
    /** The audit rows Operations is not shown in History: it learns only whether details are on file. */
    private const BANK_AUDIT_ACTIONS = [ApproveSupplierBankDetails::AUDIT_ACTION, ShowSupplierBankDetails::AUDIT_ACTION];

    private const REQUEST_FIELDS = ['currency', 'bank_name', 'account_name', 'account_number', 'swift', 'bank_address', 'reason'];

    /** Counts the refused saves, so each new list of refusals is announced afresh. */
    #[Locked]
    public int $failedBankSaves = 0;

    /** The full details for this one response: not public, so Livewire neither stores nor sends it. */
    private ?BankDetails $detailsInFull = null;

    /** Whether the member sees bank details masked and may show them in full. */
    public function canShowBankDetails(): bool
    {
        return self::mayCall(ShowSupplierBankDetails::class);
    }

    public function canRequestBankDetails(): bool
    {
        return self::mayCall(RequestSupplierBankDetails::class);
    }

    /** "Bank details on file": the one line Operations reads. */
    public function bankStandingWords(): string
    {
        return app(SupplierBankAccounts::class)->standing($this->supplier)->words();
    }

    public function bankDetailsInForce(): ?MaskedBankDetails
    {
        return $this->canShowBankDetails() ? app(SupplierBankAccounts::class)->inForce($this->supplier) : null;
    }

    public function waitingBankRequest(): ?Approval
    {
        return $this->canShowBankDetails() ? app(SupplierBankAccounts::class)->request($this->supplier) : null;
    }

    /** The details $request asks for, masked: the request the view already read, which may close meanwhile. */
    protected function waitingBankDetails(Approval $request): MaskedBankDetails
    {
        return app(SupplierBankAccounts::class)->asked($request);
    }

    /** The member's own last request, when it was declined or lapsed. */
    public function refusedBankRequest(): ?Approval
    {
        return $this->canShowBankDetails() ? app(SupplierBankAccounts::class)->lastRefused($this->supplier, $this->viewerId()) : null;
    }

    /** Where a Finance member decides the request; null for anyone else. */
    public function bankApprovalUrl(): ?string
    {
        $request = $this->waitingBankRequest();

        return $request !== null && self::mayCall(ApproveSupplierBankDetails::class) ? route(ConsoleRail::APPROVALS_ROUTE, ['request' => $request->id]) : null;
    }

    public function changeBankDetailsAction(): Action
    {
        $dollarsOnly = '$get(\'currency\') === \''.BankDetails::USD.'\'';

        return Action::make('changeBankDetails')
            ->label(fn (): string => $this->bankDetailsInForce() === null ? 'Add bank details…' : 'Change bank details…')
            ->color('gray')
            ->visible(fn (): bool => $this->canRequestBankDetails())
            ->modalHeading(fn (): string => 'Bank details of '.($this->record()->legalName ?? 'the Supplier'))
            ->modalDescription($this->willHappen([
                'They wait on the Approvals page for a Finance member. You cannot approve them, and no other Admin can.',
                'Nothing changes until Finance agrees. The details in force, if any, stay in force.',
                'Type every detail. Nothing is filled in from the details on file.',
                'The request lapses after '.RequestSupplierBankDetails::LAPSES_AFTER_DAYS.' days. You can withdraw it while it waits.',
            ]))
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                View::make('catalogue::bank-details-refusals'),
                $this->bankField(Select::make('currency'))->label('Currency of the account')->options(BankDetails::CURRENCIES)->placeholder('Choose one')->native(),
                $this->bankField(TextInput::make('bank_name'))->label('Bank'),
                $this->bankField(TextInput::make('account_name'))->label('Account name')->helperText('As the bank writes it.'),
                $this->bankField(TextInput::make('account_number'))->label('Account number')->helperText('A naira account number has 10 digits.'),
                $this->bankField(TextInput::make('swift'))->label('SWIFT or BIC code')->helperText('8 or 11 letters and digits.')->visibleJs($dollarsOnly),
                $this->bankField(Textarea::make('bank_address'))->label('Bank\'s address')->rows(2)->visibleJs($dollarsOnly),
                $this->bankField(Textarea::make('reason'))->label('Reason')->rows(3)
                    ->helperText('Finance reads it, and it is kept on record. Do not write any of the bank details here.'),
            ])
            ->modalSubmitActionLabel('Ask Finance to agree')
            ->modalCancelActionLabel('Cancel')
            ->action(function (array $data): void {
                $done = $this->attemptBank(function () use ($data): void {
                    $request = app(RequestSupplierBankDetails::class)->handle($this->actor(), $this->supplier, $data, self::bankText($data, 'reason'));
                    $this->say("Asked Finance to agree to these bank details. Nothing changes until they do. The request lapses {$request->lapsesWhen()}.");
                });

                if ($done) {
                    $this->dispatch('refresh-sidebar');
                }

                // The button that opened this dialog is off now, so focus goes to the section it is in.
                $this->dispatch('console-focus', id: 'supplier-bank-heading');
            });
    }

    /** Opened with the id of the details, those in force or those waiting. */
    public function showBankDetailsAction(): Action
    {
        return Action::make('showBankDetails')
            ->label('Show full details…')
            ->color('gray')
            ->visible(fn (): bool => $this->canShowBankDetails())
            ->modalHeading('Show the full bank details?')
            ->modalDescription($this->willHappen([
                'The full account number is shown in this dialog, until you close it.',
                'The audit trail records your name, the time and your reason, and none of the details.',
            ]))
            ->modalWidth(Width::Large)
            ->schema([
                View::make('catalogue::bank-details-refusals'),
                $this->bankField(Select::make('reason_code'))->label('Why you need them')->options(ShowReason::options())->placeholder('Choose one')->native(),
                $this->bankField(Textarea::make('note'))->label('Note')->rows(2)
                    ->helperText('Kept on record. Do not write any of the bank details here.')
                    ->visibleJs('$get(\'reason_code\') === \''.ShowReason::Other->value.'\''),
            ])
            ->modalSubmitActionLabel('Show the details')
            ->modalCancelActionLabel('Cancel')
            ->action(function (array $data, array $arguments): void {
                $shown = $this->attemptBank(function () use ($data, $arguments): void {
                    $this->detailsInFull = app(ShowSupplierBankDetails::class)->handle(
                        $this->actor(),
                        $this->supplier,
                        self::bankText($arguments, 'details'),
                        self::bankText($data, 'reason_code'),
                        self::bankText($data, 'note'),
                    );
                });

                if ($shown) {
                    $this->replaceMountedAction('bankDetailsInFull');
                } else {
                    // The dialog closes, and the refusal is above the page.
                    $this->dispatch('console-focus', id: 'supplier-bank-heading');
                }
            });
    }

    /** What takes the place of the question once it is answered. Opened any other way it holds nothing. */
    public function bankDetailsInFullAction(): Action
    {
        return Action::make('bankDetailsInFull')
            ->visible(fn (): bool => $this->canShowBankDetails())
            ->modal()
            ->modalHeading(fn (): string => 'Bank details of '.($this->record()->legalName ?? 'the Supplier'))
            ->modalWidth(Width::Large)
            ->modalContent(fn (): ViewContract => view('catalogue::bank-details-in-full', ['details' => $this->detailsInFull]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /** The Admin who asked takes the request back. */
    public function withdrawBankDetailsAction(): Action
    {
        return Action::make('withdrawBankDetails')
            ->label('Withdraw the request…')
            ->color('gray')
            ->visible(fn (): bool => $this->canRequestBankDetails())
            ->modalHeading('Withdraw your request?')
            ->modalDescription($this->willHappen([
                'It no longer waits for Finance. The details in force, if any, stay in force.',
                'It is kept on record as withdrawn. You can ask again.',
            ]))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Withdraw the request')
            ->modalCancelActionLabel('Keep it waiting')
            ->action(function (array $arguments): void {
                $this->attempt(function () use ($arguments): void {
                    app(WithdrawApproval::class)->handle($this->actor(), self::bankText($arguments, 'approval'));
                    $this->say('Withdrew the request. The bank details have not changed.');
                });
                $this->dispatch('console-focus', id: 'supplier-bank-heading');
            });
    }

    /**
     * What an open bank details dialog's list of refusals shows.
     *
     * @return list<array{target: string, message: string}>
     */
    public function bankRefusals(): array
    {
        $refusals = [];

        foreach ([...self::REQUEST_FIELDS, 'reason_code', 'note'] as $field) {
            $message = $this->getErrorBag()->first("mountedActions.0.data.{$field}");

            if ($message !== '') {
                $refusals[] = ['target' => "bank-details-{$field}", 'message' => $message];
            }
        }

        return $refusals;
    }

    /**
     * Runs a bank details change: refused fields beside each field and at the
     * dialog's top, anything else above the page. True when it was done.
     */
    private function attemptBank(callable $change): bool
    {
        $done = false;

        try {
            $this->attempt(function () use ($change, &$done): void {
                $change();
                $done = true;
            });
        } catch (InvalidBankDetails $e) {
            $this->failedBankSaves++;
            $messages = [];

            foreach ($e->errors as $field => $message) {
                $messages["mountedActions.0.data.{$field}"] = $message;
            }

            throw ValidationException::withMessages($messages);
        } catch (BankDetailsRefused $e) {
            $this->say($e->getMessage(), refusal: true);
        }

        return $done;
    }

    /**
     * A field the Action checks, not the browser, so every refusal comes back
     * at once. Never kept as a draft in the browser when a session ends.
     *
     * @template TField of TextInput|Textarea|Select
     *
     * @param  TField  $field
     * @return TField
     */
    private function bankField(TextInput|Textarea|Select $field): TextInput|Textarea|Select
    {
        $field->id('bank-details-'.$field->getName())->markAsRequired()->extraInputAttributes(['aria-required' => 'true', 'data-no-draft' => 'true']);

        return $field instanceof Select ? $field : $field->autocomplete('off');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function bankText(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
