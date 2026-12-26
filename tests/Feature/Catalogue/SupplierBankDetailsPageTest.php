<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Filament\SupplierPage;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Filament\Pages\Approvals;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\SupplierBankDetailsOnFile as OnFile;
use Database\Factories\Catalogue\SupplierFactory;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\FakeS3;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    StaffConsole::useConsole();
    FakeS3::install();
    $this->admin = StaffConsole::admin();
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Dayo Finance');
    $this->operations = StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Operations');
    $this->supplier = app(AddSupplier::class)->handle($this->admin, SupplierFactory::COMPLETE)->id;
    $this->pageAs = function ($member): Testable {
        $this->actingAs($member, 'staff');

        return Livewire::test(SupplierPage::class, ['supplier' => $this->supplier]);
    };
});

afterEach(fn () => app(Clock::class)->reset());

/** All that one Livewire answer sends the browser, without identifiers. */
function sentToBrowser(Testable $page): string
{
    $sent = $page->html(false).json_encode($page->snapshot, JSON_UNESCAPED_UNICODE).json_encode($page->effects, JSON_UNESCAPED_UNICODE);

    return (string) preg_replace(['/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/', '/[0-9a-f]{64}/'], '', $sent);
}

it('shows Admin and Finance the details masked, read as "ending in", and never the full number', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);

    foreach ([$this->admin, $this->finance] as $member) {
        StaffConsole::signIn($this, $member);
        $html = $this->get('/console/suppliers/'.$this->supplier)->assertOk()
            ->assertSeeInOrder(['Papers', 'Bank details', 'Bank details on file', 'Approved by Dayo Finance on', 'Asked for by Ada Founder.', 'Example Bank of Lagos', 'Naira (NGN)', '•••• 4417', 'ending in 4417', 'Show full details…', 'Onboarding checklist'])
            ->getContent();

        expect($html)->toContain('<span aria-hidden="true">•••• 4417</span><span class="sr-only">ending in 4417</span>')
            ->not->toContain('0690384417');
        $this->flushSession();
    }
});

it('sends Operations one line and nothing more, not even through a call or History', function () {
    foreach (['No bank details on file', 'Bank details waiting for Finance', 'Bank details on file'] as $i => $words) {
        if ($i === 1) {
            $request = OnFile::ask($this->admin, $this->supplier);
        } elseif ($i === 2) {
            OnFile::agree($this->finance, $this->supplier, $request);
        }

        $page = ($this->pageAs)($this->operations)->assertSee($words)
            ->assertActionHidden('changeBankDetails')->assertActionHidden('showBankDetails')->assertActionHidden('bankDetailsInFull')->assertActionHidden('withdrawBankDetails');
        $sent = sentToBrowser($page);

        foreach (['4417', 'Example Bank', 'NGN)', 'Show full details', 'ending in', 'Dayo Finance'] as $detail) {
            expect($sent)->not->toContain($detail);
        }
    }

    foreach (['bankDetailsInForce', 'waitingBankRequest', 'refusedBankRequest', 'bankApprovalUrl'] as $method) {
        expect(($this->pageAs)($this->operations)->instance()->{$method}())->toBeNull();
    }

    $history = sentToBrowser(($this->pageAs)($this->operations)->mountAction('history')->assertMountedActionModalSee('Supplier added'));
    expect($history)->not->toContain('ank details approved')->not->toContain('ank details shown')->not->toContain(OnFile::REASON);
    ($this->pageAs)($this->finance)->mountAction('history')->assertMountedActionModalSee(['Supplier bank details approved', 'to fingerprint', 'Supplier bank details shown', 'Bank details: fingerprint']);
});

it('asks from the dialog, with every refusal beside its field and at the top', function () {
    ($this->pageAs)($this->admin)
        ->callAction('changeBankDetails', data: ['currency' => 'NGN', 'account_number' => '069038441'])
        ->assertHasActionErrors(['bank_name', 'account_name', 'account_number', 'reason'])
        ->assertMountedActionModalSee('There are 4 problems. Nothing was saved.')
        ->assertMountedActionModalSee('A naira account number has exactly 10 digits.');
    expect(DB::table('supplier_bank_details')->count())->toBe(0);

    ($this->pageAs)($this->admin)
        ->callAction('changeBankDetails', data: [...OnFile::NAIRA, 'reason' => OnFile::REASON])
        ->assertHasNoActionErrors()
        ->assertSet('noticeIsRefusal', false)
        ->assertSee('Asked Finance to agree to these bank details.')
        ->assertSee('Bank details waiting for Finance')
        ->assertSee('Off because a change already waits for Finance.')
        ->assertSee('Withdraw the request…')
        ->assertDontSee('0690384417');
});

it('never fills the dialog in from the details on file', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $page = ($this->pageAs)($this->admin)->mountAction('changeBankDetails');

    expect(array_filter($page->get('mountedActions.0.data')))->toBe([]);
});

it('shows the full details in one answer only, and only after a reason code', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier, OnFile::DOLLARS);
    $id = app(SupplierBankAccounts::class)->inForce($this->supplier)?->id;
    $page = ($this->pageAs)($this->finance);

    $page->mountAction('showBankDetails', ['details' => $id])->callMountedAction()
        ->assertHasActionErrors(['reason_code'])->assertMountedActionModalSee('Choose why you need the full details.');
    $page->setActionData(['reason_code' => 'other'])->callMountedAction()->assertHasActionErrors(['note']);
    expect(sentToBrowser($page))->not->toContain('771905528823');

    $page->setActionData(['reason_code' => 'paying'])->callMountedAction()->assertActionMounted('bankDetailsInFull');
    expect(sentToBrowser($page))->toContain('771905528823')->toContain('EXAMNGLA')->toContain('14 Test Marina Road')
        ->and(json_encode($page->snapshot))->not->toContain('771905528823')->not->toContain('EXAMNGLA');

    $page->call('$refresh');
    expect(sentToBrowser($page))->not->toContain('771905528823');
    $page->unmountAction();
    expect(sentToBrowser($page))->not->toContain('771905528823')->not->toContain('EXAMNGLA');

    // The dialog opened without the question holds nothing.
    expect(sentToBrowser(($this->pageAs)($this->finance)->mountAction('bankDetailsInFull')))->not->toContain('771905528823')
        ->and(DB::table('supplier_bank_showings')->count())->toBe(2);
});

it('sends focus to the section when a showing is refused above the page', function () {
    $request = OnFile::ask($this->admin, $this->supplier);
    $page = ($this->pageAs)($this->finance)->mountAction('showBankDetails', ['details' => $request->changeId]);
    app(WithdrawApproval::class)->handle($this->admin, $request->id);

    $page->setActionData(['reason_code' => 'checking'])->callMountedAction()
        ->assertSet('noticeIsRefusal', true)->assertSee('Nothing was shown:')
        ->assertDispatched('console-focus', id: 'supplier-bank-heading');
});

it('never lets the browser keep a draft of any field of the two dialogs', function () {
    $request = OnFile::ask($this->admin, $this->supplier);

    foreach (['changeBankDetails' => 7, 'showBankDetails' => 2] as $action => $fields) {
        $html = ($this->pageAs)($this->admin)->mountAction($action, ['details' => $request->changeId])->getMountedActionModalHtml();
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $controls = iterator_to_array($page->querySelectorAll('input[id^="bank-details-"], select[id^="bank-details-"], textarea[id^="bank-details-"]'));

        expect($controls)->toHaveCount($fields)
            ->and(array_filter($controls, fn ($control) => $control->getAttribute('data-no-draft') !== 'true'))->toBe([]);
    }
});

it('keeps Approve off until Finance has shown the waiting details, with Decline on', function () {
    $request = OnFile::ask($this->admin, $this->supplier);
    $this->actingAs($this->finance, 'staff');
    $approvals = Livewire::test(Approvals::class)
        ->assertSee('Bank details of Northgate Distribution Ltd')
        ->assertSee('Open the bank details of Northgate Distribution Ltd')
        ->assertSee('Off until you have seen what you are agreeing to: show these details in full on the Supplier\'s page first, and check them.')
        ->assertSeeHtml('data-not-yet')
        ->assertSee('Decline…');
    expect(sentToBrowser($approvals))->not->toContain('4417')->not->toContain('Example Bank');

    // Pressed anyway: the server refuses, and it still waits.
    $approvals->callAction('approve', arguments: ['approval' => $request->id])->assertSee('show these details in full');
    expect(app(SupplierBankAccounts::class)->standing($this->supplier)->isWaiting)->toBeTrue();

    ($this->pageAs)($this->finance)->assertSee('decide on the Approvals page')
        ->callAction('showBankDetails', data: ['reason_code' => 'checking'], arguments: ['details' => $request->changeId])
        ->assertMountedActionModalSee('0690384417');

    Livewire::test(Approvals::class)->assertDontSeeHtml('data-not-yet')
        ->callAction('approve', data: ['note' => 'It is 0690384417'], arguments: ['approval' => $request->id])->assertHasActionErrors(['note'])
        ->assertMountedActionModalSee('Take the account number out.');
    Livewire::test(Approvals::class)->callAction('approve', arguments: ['approval' => $request->id])
        ->assertSee('Northgate Distribution Ltd now has these bank details in force.');
    expect(app(SupplierBankAccounts::class)->standing($this->supplier)->inForce)->toBeTrue();
});

it('tells the Admin who asked that it is Finance\'s to decide, and why it was declined', function () {
    $request = OnFile::ask($this->admin, $this->supplier);
    $this->actingAs($this->admin, 'staff');
    $page = Livewire::test(Approvals::class, ['request' => $request->id])->assertSee('Bank details of Northgate Distribution Ltd');
    expect($page->html())->toContain('aria-disabled="true"');

    $this->actingAs($this->finance, 'staff');
    Livewire::test(Approvals::class)
        ->callAction('decline', data: ['reason' => 'Not 0690384417'], arguments: ['approval' => $request->id])->assertHasActionErrors(['reason']);
    Livewire::test(Approvals::class)
        ->callAction('decline', data: ['reason' => 'Not the letter we hold'], arguments: ['approval' => $request->id])->assertHasNoActionErrors();

    ($this->pageAs)($this->admin)->assertSee('Your change was declined')->assertSee('Not the letter we hold')->assertSee('Add bank details…');
});

it('withdraws the request from the page', function () {
    $request = OnFile::ask($this->admin, $this->supplier);

    ($this->pageAs)($this->admin)->callAction('withdrawBankDetails', arguments: ['approval' => $request->id])
        ->assertSee('Withdrew the request. The bank details have not changed.')->assertSee('No bank details on file');
});

it('opens without the key, says the details cannot be read, and refuses to ask in words', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    config(['services.supplier_bank_details.key' => null]);

    ($this->pageAs)($this->admin)->assertSee('These details cannot be read here:')->assertDontSee('Show full details…')->assertSee('Onboarding checklist')
        ->callAction('changeBankDetails', data: [...OnFile::DOLLARS, 'reason' => 'A new account'])
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('Nothing was asked: the key that protects', false)
        ->assertDontSee('771905528823');
    $this->actingAs($this->operations, 'staff');
    Livewire::test(SupplierPage::class, ['supplier' => $this->supplier])->assertSee('Bank details on file')->assertDontSee('cannot be read');
});
