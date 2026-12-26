<?php

namespace App\Modules\Staff\Filament;

use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Approvals\TwoPersonChanges;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\DeclineApproval;
use App\Modules\Staff\Actions\NoReasonToDecline;
use App\Modules\Staff\Actions\NoteRefused;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Filament\Pages\Approvals;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The Approvals page's dialogs: approve with an optional note, decline with
 * a reason, and withdraw one's own request. Each is opened with the request's
 * id and is one call that checks everything again on the server. However it
 * ends, that request stays open on the page, showing how it stands now, and
 * focus goes to its heading.
 *
 * @mixin Approvals
 */
trait DecidesApprovals
{
    /** Counts the refused declines, so each refusal is announced afresh. */
    #[Locked]
    public int $failedSaves = 0;

    public function approveAction(): Action
    {
        return Action::make('approve')
            ->label('Approve the change…')
            ->modalHeading('Approve this change?')
            ->modalDescription(function (array $arguments): Htmlable {
                $approval = $this->asked($arguments);

                return $approval === null ? $this->willHappen([]) : $this->willHappen([$this->wordsOf($approval)->title.'.', ...$this->wordsOf($approval)->effects]);
            })
            ->modalWidth(Width::Large)
            ->schema([
                View::make('staff::approval-refusals'),
                Textarea::make('note')
                    ->id('approval-note')
                    ->label('Your note (optional)')
                    ->rows(3)
                    ->autocomplete('off')
                    ->helperText('Kept on record with the change. The person who asked can read it.'),
            ])
            ->modalSubmitActionLabel('Approve the change')
            ->modalCancelActionLabel('Go back')
            ->action(function (array $data, array $arguments): void {
                $this->decided($arguments, function (Approval $approval) use ($data): string {
                    try {
                        return app(TwoPersonChanges::class)->of($approval->kind)->approve($this->member(), $approval->id, self::typed($data, 'note'));
                    } catch (NoteRefused $e) {
                        $this->refuseField('note', $e->getMessage());
                    }
                });
            });
    }

    public function declineAction(): Action
    {
        return Action::make('decline')
            ->label('Decline…')
            ->color('gray')
            ->modalHeading('Decline this change?')
            ->modalDescription(function (array $arguments): Htmlable {
                $approval = $this->asked($arguments);

                return $this->willHappen($approval === null ? [] : [
                    $this->wordsOf($approval)->title.' does not happen.',
                    "{$approval->requestedByName} is shown your reason, and can ask again.",
                ]);
            })
            ->modalWidth(Width::Large)
            ->schema([
                View::make('staff::approval-refusals'),
                Textarea::make('reason')
                    ->id('approval-reason')
                    ->label('Reason')
                    ->rows(3)
                    ->markAsRequired()
                    ->autocomplete('off')
                    ->extraInputAttributes(['aria-required' => 'true'])
                    ->helperText('The person who asked reads it. It is kept on record.'),
            ])
            ->modalSubmitActionLabel('Decline the change')
            ->modalCancelActionLabel('Go back')
            ->action(function (array $data, array $arguments): void {
                $this->decided($arguments, function (Approval $approval) use ($data): string {
                    try {
                        app(DeclineApproval::class)->handle($this->member(), $approval->id, self::typed($data, 'reason'));
                    } catch (NoReasonToDecline|NoteRefused $e) {
                        $this->refuseField('reason', $e->getMessage());
                    }

                    return "Declined. {$approval->requestedByName} is shown your reason.";
                });
            });
    }

    public function withdrawAction(): Action
    {
        return Action::make('withdraw')
            ->label('Withdraw the request…')
            ->color('gray')
            ->modalHeading('Withdraw your request?')
            ->modalDescription(function (array $arguments): Htmlable {
                $approval = $this->asked($arguments);

                return $this->willHappen($approval === null ? [] : [
                    $this->wordsOf($approval)->title.' no longer waits for a second person, and does not happen.',
                    'It is kept on record as withdrawn. You can ask again.',
                ]);
            })
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Withdraw the request')
            ->modalCancelActionLabel('Keep it waiting')
            ->action(function (array $arguments): void {
                $this->decided($arguments, function (Approval $approval): string {
                    app(WithdrawApproval::class)->handle($this->member(), $approval->id);

                    return 'Withdrawn. Nothing was changed.';
                });
            });
    }

    /**
     * What a dialog's list of refusals shows: its one field's.
     *
     * @return list<array{target: string, message: string}>
     */
    public function dialogRefusals(): array
    {
        $refusals = [];

        foreach (['note', 'reason'] as $field) {
            $message = $this->getErrorBag()->first("mountedActions.0.data.{$field}");

            if ($message !== '') {
                $refusals[] = ['target' => "approval-{$field}", 'message' => $message];
            }
        }

        return $refusals;
    }

    /** Shows a refusal beside its field, and at the dialog's top. */
    private function refuseField(string $field, string $message): never
    {
        $this->failedSaves++;

        throw ValidationException::withMessages(["mountedActions.0.data.{$field}" => $message]);
    }

    /**
     * Runs one decision and says how it ended.
     *
     * @param  array<string, mixed>  $arguments
     * @param  callable(Approval): string  $decide  returns what happened, in words
     */
    private function decided(array $arguments, callable $decide): void
    {
        $approval = $this->asked($arguments);

        try {
            $this->say($approval === null ? 'Nothing was changed: that request was not found.' : $decide($approval), refusal: $approval === null);
        } catch (TransitionRefused $e) {
            $this->say($e->reason ?? $e->getMessage(), refusal: true);
        } catch (ChangeNoLongerApplies|AuthorizationException $e) {
            $this->say($e->getMessage(), refusal: true);
        } catch (ModelNotFoundException) {
            $this->say('Nothing was changed: that request was not found.', refusal: true);
        }

        // One that was not found stays named, so no other request opens in its place.
        $id = $approval->id ?? self::typed($arguments, 'approval');
        $this->opened = $id === '' ? $this->opened : $id;
        $this->dispatch('refresh-sidebar');
        $this->dispatch('console-focus', id: 'approval-heading');
    }

    /**
     * The request a dialog was opened for, when the member may see it.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function asked(array $arguments): ?Approval
    {
        return app(PendingApprovals::class)->findFor($this->member(), self::typed($arguments, 'approval'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function typed(array $data, string $field): string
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
}
