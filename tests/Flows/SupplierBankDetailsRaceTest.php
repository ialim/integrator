<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierBankDetails;
use App\Modules\Catalogue\Actions\BankDetailsRefused;
use App\Modules\Catalogue\Actions\ShowSupplierBankDetails;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\DeclineApproval;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\SupplierBankDetailsOnFile;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedDatabase;
use Tests\Support\Race;
use Tests\Support\StaffConsole;

/*
 * Two people act on one Supplier's bank details at the same moment, in two
 * real processes ({@see Race}): the first wins, the other is told who and
 * when, and nobody ends in a deadlock.
 */
beforeEach(function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The race needs pcntl, which the Docker image and CI have.');
    }

    CommittedDatabase::claim();
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->first = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
    $this->second = StaffConsole::active($this->admin, StaffRole::Finance, 'Tolu Kay');
    $this->supplier = app(AddSupplier::class)->handle($this->admin, SupplierFactory::COMPLETE)->id;
    $request = SupplierBankDetailsOnFile::ask($this->admin, $this->supplier);
    $this->request = $request->id;

    foreach ([$this->first, $this->second] as $finance) {
        app(ShowSupplierBankDetails::class)->handle($finance, $this->supplier, $request->changeId, 'checking');
    }
});

afterEach(function () {
    CommittedDatabase::release();
    app(Clock::class)->reset();
});

const BANK_GATE = 'SELECT id FROM pending_approvals FOR UPDATE';

it('lets the first of two approvals win; the other sees who and when', function () {
    $results = Race::at(BANK_GATE, [
        fn () => app(ApproveSupplierBankDetails::class)->handle($this->first, $this->request),
        fn () => app(ApproveSupplierBankDetails::class)->handle($this->second, $this->request),
    ], TransitionRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toBe('Already approved by '.($results[1]['racer'] === 0 ? 'Ngozi A.' : 'Tolu K.').' at 10:00 am. Nothing else was changed.')
        ->and(DB::table('supplier_bank_approvals')->count())->toBe(1);
});

it('lets one of an approval and a decline, or a withdrawal, win', function (string $other) {
    $results = Race::at(BANK_GATE, [
        fn () => app(ApproveSupplierBankDetails::class)->handle($this->first, $this->request),
        fn () => $other === 'decline'
            ? app(DeclineApproval::class)->handle($this->second, $this->request, 'Not now')
            : app(WithdrawApproval::class)->handle($this->admin, $this->request),
    ], TransitionRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and(DB::table('supplier_bank_approvals')->count())->toBe($results[1]['racer'] === 0 ? 1 : 0);
})->with(['decline', 'withdraw']);

it('keeps one request when two Admins ask at once', function () {
    app(WithdrawApproval::class)->handle($this->admin, $this->request);
    $other = StaffConsole::active($this->admin, StaffRole::Admin, 'Second Admin');
    $results = Race::at('SELECT id FROM suppliers FOR UPDATE', [
        fn () => SupplierBankDetailsOnFile::ask($this->admin, $this->supplier),
        fn () => SupplierBankDetailsOnFile::ask($other, $this->supplier),
    ], BankDetailsRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toContain('already asked for a change of these bank details at 10:00 am')
        ->and(DB::table('pending_approvals')->where('status', 'waiting')->count())->toBe(1);
});
