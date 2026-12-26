<?php

namespace App\Modules\Pricing\Filament;

use App\Modules\Pricing\Actions\InvalidPricingInput;
use App\Modules\Pricing\Actions\InvalidRateDetails;
use App\Modules\Pricing\Actions\Naira;
use App\Modules\Pricing\Actions\OverridePlatformRate;
use App\Modules\Pricing\Actions\PlatformRateAction;
use App\Modules\Pricing\Actions\RateChangeRefused;
use App\Modules\Pricing\Actions\RateCheck;
use App\Modules\Pricing\Actions\RateRefusal;
use App\Modules\Pricing\Actions\RequestPlatformRateChange;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Formats\Format;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\WithdrawApproval;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The Platform Rate page's dialogs. "Change the rate" takes the figures; the
 * Action refuses them all at once, and the dialog lists the refusals at its
 * top, where focus goes, and beside each field. Three answers open a second
 * dialog over it: the first rate, shown back in words, a change above 3%,
 * which asks a second person, and, for an Admin, a change above 10%. "Go
 * back" returns to the figures as typed. Whoever asked a second person can
 * withdraw that while it waits.
 *
 * Nothing here decides anything: each dialog is one Action call, which checks
 * everything again.
 *
 * @mixin PlatformRatePage
 */
trait ManagesPlatformRate
{
    /** Counts the refused saves, so each new list of refusals is announced afresh. */
    #[Locked]
    public int $failedSaves = 0;

    public function changeAction(): Action
    {
        $isFirst = fn (): bool => app(PlatformRates::class)->inForce() === null;

        return Action::make('change')
            ->label(fn (): string => $isFirst() ? 'Set the first rate…' : 'Change the rate…')
            ->color(fn (): string => $isFirst() ? 'primary' : 'gray')
            ->visible(fn (): bool => $this->canSetRate())
            ->modalHeading(fn (): string => $isFirst() ? 'Set the first Platform Rate' : 'Change the Platform Rate')
            ->modalDescription(function (): Htmlable {
                $rate = app(PlatformRates::class)->inForce();

                return $this->willHappen([
                    $rate === null ? 'No rate is set yet. You are shown this one back in words before it is saved.' : "The rate is {$rate->words()} now. The new one is in force at once.",
                    'It counts as today\'s reconfirmation.',
                    ...$this->lapseWarning(),
                ]);
            })
            ->modalWidth(Width::Large)
            ->schema([
                View::make('pricing::platform-rate-refusals')->viewData(['dialog' => 0]),
                $this->typed(TextInput::make('rate'))->label('New rate, naira to one US dollar')->prefix('₦')->inputMode('decimal')
                    ->helperText('The final rate, like 1,368.00. The spread is not added to it.'),
                $this->typed(TextInput::make('source'))->label('Where it comes from')
                    ->helperText('Say which quote and at what time, like “Our bank\'s dollar rate at 8:40 am”. At most '.PlatformRateAction::SOURCE_MAX.' characters.'),
                $this->typed(TextInput::make('spread'))->label('Spread, in naira')->prefix('₦')->inputMode('decimal')
                    ->helperText('The difference between the quote and what we can buy at, like 6.00. Enter 0 when there is none. It is recorded only.'),
                $this->reasonField('Reason'),
            ])
            ->modalSubmitActionLabel('Save the rate')
            ->modalCancelActionLabel('Cancel')
            ->registerModalActions([$this->confirmFirstRate(), $this->askSecondPerson(), $this->overrideRate()])
            ->action(function (array $data): void {
                $figures = self::figures($data);

                try {
                    $this->saidSet(app(SetPlatformRate::class)->handle($this->actor(), ...$figures)->words());
                } catch (InvalidRateDetails $e) {
                    $this->refuseFields($e->errors);
                } catch (RateChangeRefused $e) {
                    if ($e->why === RateRefusal::FirstRateNotConfirmed) {
                        $this->mountAction('confirmFirstRate', $figures);
                    } elseif ($e->why === RateRefusal::NeedsSecondPerson) {
                        $waiting = $this->waitingRequest();

                        if ($waiting !== null) {
                            $this->refuseFields(['rate' => app(RequestPlatformRateChange::class)->alreadyWaitingWords($waiting)]);
                        }

                        $this->mountAction('askSecondPerson', [...$figures, 'size' => (string) $e->check?->words(), 'seenVersionId' => (string) $e->check?->versionId]);
                    } elseif ($e->why === RateRefusal::ProbableTypingError && $this->canOverrideRate()) {
                        $this->mountAction('overrideRate', [...$figures, 'size' => (string) $e->check?->words(), 'seenVersionId' => (string) $e->check?->versionId]);
                    } else {
                        $this->refuseFields(['rate' => $e->getMessage()]);
                    }
                } catch (AuthorizationException $e) {
                    $this->say($e->getMessage(), refusal: true);
                }
            });
    }

    /** The first rate, shown back in words: nothing is saved until this is pressed. */
    private function confirmFirstRate(): Action
    {
        return Action::make('confirmFirstRate')
            ->modalHeading(fn (array $arguments): string => 'Is '.self::rateWords($arguments).' right?')
            ->modalDescription(fn (array $arguments): Htmlable => $this->willHappen([
                'This is the first rate, so there is nothing to check it against. Read it once more.',
                'It is in force at once, recorded with your name.',
            ]))
            ->modalWidth(Width::Large)
            ->modal()
            ->modalSubmitActionLabel('Yes, set this rate')
            ->modalCancelActionLabel('Go back')
            ->cancelParentActions()
            ->action(function (array $arguments): void {
                $this->answered(fn (): string => app(SetPlatformRate::class)->handle($this->actor(), ...[...self::figures($arguments), 'firstRateConfirmed' => true])->words());
            });
    }

    /** A change above 3%: nothing changes until somebody else approves it on the Approvals page. */
    private function askSecondPerson(): Action
    {
        return Action::make('askSecondPerson')
            ->modalHeading(fn (array $arguments): string => 'Ask a second person to approve '.self::rateWords($arguments).'?')
            ->modalDescription(fn (array $arguments): Htmlable => $this->willHappen([
                self::text($arguments, 'size').' Above '.RateCheck::SECOND_PERSON_ABOVE.'% a second person is needed.',
                'It waits on the Approvals page for another Finance member or an Admin. You cannot approve it yourself.',
                'The rate does not change until they approve it. They read the source, spread and reason you typed.',
                'It lapses at the end of today, or as soon as another rate goes in force. You can withdraw it while it waits.',
            ]))
            ->modalWidth(Width::Large)
            ->modal()
            ->modalSubmitActionLabel('Ask a second person')
            ->modalCancelActionLabel('Go back')
            ->cancelParentActions()
            ->action(function (array $arguments): void {
                try {
                    app(RequestPlatformRateChange::class)->handle($this->actor(), ...self::figures($arguments), seenVersionId: self::text($arguments, 'seenVersionId'));
                    $this->say('Asked a second person to approve '.self::rateWords($arguments).'. The rate has not changed.');
                } catch (InvalidRateDetails $e) {
                    $this->say('Nothing was asked: '.$e->getMessage(), refusal: true);
                } catch (RateChangeRefused|AuthorizationException $e) {
                    $this->say($e->getMessage(), refusal: true);
                }
            });
    }

    /** Whoever asked a second person takes it back. Opened with the request's id. */
    public function withdrawAction(): Action
    {
        return Action::make('withdraw')
            ->label('Withdraw the request…')
            ->color('gray')
            ->visible(fn (): bool => $this->canSetRate())
            ->modalHeading('Withdraw your request?')
            ->modalDescription(fn (): Htmlable => $this->willHappen([
                'It no longer waits for a second person. The rate stays as it is.',
                'It is kept on record as withdrawn. You can ask again.',
            ]))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Withdraw the request')
            ->modalCancelActionLabel('Keep it waiting')
            ->action(function (array $arguments): void {
                try {
                    app(WithdrawApproval::class)->handle($this->actor(), self::text($arguments, 'approval'));
                    $this->say('Withdrew the request. The rate has not changed.');
                } catch (TransitionRefused $e) {
                    $this->say($e->reason ?? $e->getMessage(), refusal: true);
                } catch (AuthorizationException $e) {
                    $this->say($e->getMessage(), refusal: true);
                } catch (ModelNotFoundException) {
                    $this->say('Nothing was changed: that request was not found.', refusal: true);
                }

                // The button that opened this dialog is gone, so focus goes to the section it was in.
                $this->dispatch('console-focus', id: 'platform-rate-heading');
            });
    }

    /** An Admin's way past the 10% check. The reason starts as the one typed for the change. */
    private function overrideRate(): Action
    {
        return Action::make('overrideRate')
            ->visible(fn (): bool => $this->canOverrideRate())
            ->modalHeading(fn (array $arguments): string => 'Override the check and set '.self::rateWords($arguments).'?')
            ->modalDescription(fn (array $arguments): Htmlable => $this->willHappen([
                self::text($arguments, 'size').' That is a probable typing error.',
                'If you go on, it is in force at once, and marked as an override in the history and the audit trail with your name and reason.',
                ...$this->lapseWarning(),
            ]))
            ->modalWidth(Width::Large)
            ->fillForm(fn (array $arguments): array => ['reason' => self::text($arguments, 'reason')])
            ->schema([
                View::make('pricing::platform-rate-refusals')->viewData(['dialog' => 1]),
                $this->reasonField('Reason for the override')->id('platform-rate-override-reason'),
            ])
            ->modalSubmitAction(fn (Action $action) => $action->color('danger')->label('Override and set the rate'))
            ->modalCancelActionLabel('Go back')
            ->cancelParentActions()
            ->action(function (array $data, array $arguments): void {
                $this->answered(fn (): string => app(OverridePlatformRate::class)->handle($this->actor(), ...self::figures([...$arguments, 'reason' => self::text($data, 'reason')]), seenVersionId: self::text($arguments, 'seenVersionId'))->words(), override: true);
            });
    }

    /**
     * What a dialog's list of refusals shows: each refusal and the field it is
     * about. Every mounted dialog is drawn, so one that is not on top shows none.
     *
     * @param  int  $dialog  its place in the stack: 0 for the change, 1 for the dialog over it
     * @return list<array{target: string, message: string}>
     */
    public function dialogRefusals(int $dialog): array
    {
        $refusals = [];

        if ($dialog !== count($this->mountedActions) - 1) {
            return $refusals;
        }

        foreach (['rate', 'source', 'spread', 'reason'] as $field) {
            $message = $this->getErrorBag()->first("mountedActions.{$dialog}.data.{$field}");

            if ($message !== '') {
                $refusals[] = ['target' => $dialog === 0 ? "platform-rate-{$field}" : "platform-rate-override-{$field}", 'message' => $message];
            }
        }

        return $refusals;
    }

    /**
     * Runs a second dialog's save. An empty reason is shown beside its field;
     * anything else that changed since the first dialog closes both and is
     * said above the page.
     *
     * @param  callable(): string  $save  returns the new rate in words
     */
    private function answered(callable $save, bool $override = false): void
    {
        try {
            $this->saidSet($save(), $override);
        } catch (InvalidRateDetails $e) {
            if ($override && array_keys($e->errors) === ['reason']) {
                $this->refuseFields($e->errors);
            }

            $this->say('Nothing was changed: '.$e->getMessage(), refusal: true);
        } catch (RateChangeRefused|AuthorizationException $e) {
            $this->say($e->getMessage(), refusal: true);
        }
    }

    private function saidSet(string $rate, bool $override = false): void
    {
        $this->say("The Platform Rate is now {$rate}".($override ? ', set by override.' : '.'));
        // A request that waited has lapsed, so the rail's count may have changed.
        $this->dispatch('refresh-sidebar');
    }

    /**
     * What a new rate does to a change that waits for a second person.
     *
     * @return list<string>
     */
    private function lapseWarning(): array
    {
        return $this->waitingRequest() === null ? [] : ['The change that waits for a second person lapses, because it was asked against the old rate.'];
    }

    /**
     * Shows each refusal beside its field in the dialog on top.
     *
     * @param  non-empty-array<string, string>  $errors  field => words
     */
    private function refuseFields(array $errors): never
    {
        $this->failedSaves++;
        $top = count($this->mountedActions) - 1;
        $messages = [];

        foreach ($errors as $field => $message) {
            $messages["mountedActions.{$top}.data.{$field}"] = $message;
        }

        throw ValidationException::withMessages($messages);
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
    private function typed(TextInput|Textarea $field): TextInput|Textarea
    {
        return $field->id('platform-rate-'.$field->getName())->markAsRequired()->autocomplete('off')->extraInputAttributes(['aria-required' => 'true']);
    }

    private function reasonField(string $label): Textarea
    {
        return $this->typed(Textarea::make('reason'))
            ->label($label)
            ->rows(3)
            ->helperText('Kept on record with the change, and shown in the history to every staff member who opens this page.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{rate: string, source: string, spread: string, reason: string}
     */
    private static function figures(array $data): array
    {
        return ['rate' => self::text($data, 'rate'), 'source' => self::text($data, 'source'), 'spread' => self::text($data, 'spread'), 'reason' => self::text($data, 'reason')];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function text(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param  list<string>  $lines
     */
    private function willHappen(array $lines): Htmlable
    {
        $items = implode('', array_map(fn (string $line) => '<li>'.e($line).'</li>', $lines));

        return new HtmlString('<p>What will happen:</p><ul class="console-dialog-list">'.$items.'</ul>');
    }

    /**
     * "₦1,368.00 to the dollar" for the figure typed in the first dialog.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function rateWords(array $arguments): string
    {
        try {
            return Format::rate(Naira::rate(self::text($arguments, 'rate'), 'rate'));
        } catch (InvalidPricingInput) {
            return 'this rate';
        }
    }
}
