<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierBankDetails;
use App\Modules\Catalogue\Actions\BankDetailsRefused;
use App\Modules\Catalogue\Actions\InvalidBankDetails;
use App\Modules\Catalogue\Actions\RequestSupplierBankDetails;
use App\Modules\Catalogue\Actions\ShowSupplierBankDetails;
use App\Modules\Catalogue\Approvals\SupplierBankDetailsChange;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\DeclineApproval;
use App\Modules\Staff\Actions\NoteRefused;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\SupplierBankDetailsOnFile as OnFile;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    StaffConsole::useConsole();
    $this->admin = StaffConsole::admin();
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Dayo Finance');
    $this->supplier = app(AddSupplier::class)->handle($this->admin, SupplierFactory::COMPLETE)->id;
    $this->bank = app(SupplierBankAccounts::class);
});

afterEach(fn () => app(Clock::class)->reset());

/** Every stored word a detail must never reach, with identifiers, hashes and sealed values taken out. */
function recordedWords(): string
{
    $words = '';

    foreach (['audit_entries', 'outbox_events', 'jobs', 'failed_jobs', 'pending_approvals', 'supplier_bank_details', 'supplier_bank_approvals', 'supplier_bank_showings', 'suppliers'] as $table) {
        foreach (DB::table($table)->get() as $row) {
            $row = (array) $row;
            unset($row['sealed'], $row['payload_hash'], $row['hash'], $row['previous_hash']);
            $words .= json_encode($row, JSON_THROW_ON_ERROR)."\n";
        }
    }

    return (string) preg_replace(['/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/', '/[0-9a-f]{64}/', '/eyJpdiI6[A-Za-z0-9+\/=]+/'], '', $words);
}

it('asks without changing what is in force, and one request waits for 7 days', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $request = OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS);

    expect($this->bank->standing($this->supplier)->words())->toBe('Bank details waiting for Finance')
        ->and($request->expiresAt->toIso8601ZuluString())->toBe('2027-01-02T09:00:00Z')
        ->and($this->bank->inForce($this->supplier)?->lastFour)->toBe('4417')
        ->and($this->bank->asked($request)->lastFour)->toBe('8823')
        ->and($this->bank->asked($request)->currency)->toBe('US dollars (USD)');

    OnFile::ask($this->admin, $this->supplier);
})->throws(BankDetailsRefused::class, 'Ada F. already asked for a change of these bank details at 10:00 am, and it still waits for Finance.');

it('refuses every bad detail at once, without repeating the number, and saves nothing', function (array $details, array $fields) {
    try {
        app(RequestSupplierBankDetails::class)->handle($this->admin, $this->supplier, $details, '');
        $this->fail('Nothing was refused.');
    } catch (InvalidBankDetails $e) {
        expect(array_keys($e->errors))->toBe([...$fields, 'reason']);
        $number = (string) ($details['account_number'] ?? '');

        if ($number !== '') {
            expect(implode(' ', $e->errors))->not->toContain($number);
        }
    }

    expect(DB::table('supplier_bank_details')->count())->toBe(0)
        ->and(DB::table('pending_approvals')->count())->toBe(0);
})->with([
    'nothing' => [[], ['currency', 'bank_name', 'account_name', 'account_number']],
    '9 digits' => [[...OnFile::NAIRA, 'account_number' => '069038441'], ['account_number']],
    '11 digits' => [[...OnFile::NAIRA, 'account_number' => '06903844177'], ['account_number']],
    'letters' => [[...OnFile::NAIRA, 'account_number' => '06903844AB'], ['account_number']],
    'a short SWIFT code and no address' => [[...OnFile::DOLLARS, 'swift' => 'EXAMNGL', 'bank_address' => ' '], ['swift', 'bank_address']],
    'a 9-character SWIFT code' => [[...OnFile::DOLLARS, 'swift' => 'EXAMNGLAX'], ['swift']],
    'a dollar number of 5 characters' => [[...OnFile::DOLLARS, 'account_number' => '77190'], ['account_number']],
    'a dollar number of 35 characters' => [[...OnFile::DOLLARS, 'account_number' => str_repeat('77190', 7)], ['account_number']],
    'a dollar number with a symbol' => [[...OnFile::DOLLARS, 'account_number' => '7719#5528823'], ['account_number']],
    'the number in both names' => [[...OnFile::NAIRA, 'bank_name' => 'Example Bank 0690 384 417', 'account_name' => 'Northgate 0690-384417'], ['bank_name', 'account_name']],
    'dollars with naira details only' => [[...OnFile::NAIRA, 'currency' => 'USD'], ['swift', 'bank_address']],
]);

it('takes numbers and codes as banks print them', function () {
    $request = OnFile::ask($this->admin, $this->supplier, [...OnFile::DOLLARS, 'account_number' => '7719-0552 8823', 'swift' => 'exam ng la xxx']);
    $shown = app(ShowSupplierBankDetails::class)->handle($this->admin, $this->supplier, $request->changeId, 'paying');

    expect($shown->accountNumber)->toBe('771905528823')
        ->and($shown->swift)->toBe('EXAMNGLAXXX');
});

it('refuses a reason that holds an account number, however it is written', function (string $reason) {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);

    expect(fn () => app(RequestSupplierBankDetails::class)->handle($this->admin, $this->supplier, OnFile::DOLLARS, $reason))
        ->toThrow(InvalidBankDetails::class, 'Take the account number out.');
})->with(['The new one is 771905528823', '7719 0552-8823', '7.7.1.9.0.5.5.2.8.8.2.3', '７７１９０５５２８８２３', 'Instead of 0690384417']);

it('refuses words that hold a number the Supplier\'s details in force do not: one waiting, or one declined', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $id = (string) $this->bank->inForce($this->supplier)?->id;
    $request = OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS);
    $refused = 'Take the account number out.';

    expect(fn () => app(ShowSupplierBankDetails::class)->handle($this->finance, $this->supplier, $id, 'other', 'To compare with 7719 0552 8823'))
        ->toThrow(InvalidBankDetails::class, $refused);

    app(DeclineApproval::class)->handle($this->finance, $request->id, 'Not what the bank says');
    expect(fn () => app(RequestSupplierBankDetails::class)->handle($this->admin, $this->supplier, OnFile::NAIRA, 'Not 771905528823 after all'))
        ->toThrow(InvalidBankDetails::class, $refused);
});

it('says why it refuses long numbers when the key is not set, and takes ordinary words', function () {
    $request = OnFile::ask($this->admin, $this->supplier);
    config(['services.supplier_bank_details.key' => null]);
    $decline = fn (string $reason) => app(DeclineApproval::class)->handle($this->finance, $request->id, $reason);

    foreach (['Not 0690 384 417', 'Not the letter of 26-12-2026'] as $reason) {
        expect(fn () => $decline($reason))->toThrow(NoteRefused::class, 'The bank details cannot be read here, so these words cannot be checked');
    }

    $decline('Not the letter we hold from 26 December');
    expect($this->bank->standing($this->supplier)->isWaiting)->toBeFalse();
});

it('refuses a second Supplier\'s details under another key than the stored ones, and saves nothing', function () {
    OnFile::ask($this->admin, $this->supplier);
    $other = app(AddSupplier::class)->handle($this->admin, ['legal_name' => 'Brightwave Wholesale Ltd'])->id;
    config(['services.supplier_bank_details.key' => 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'))]);

    expect(fn () => OnFile::ask($this->admin, $other, OnFile::DOLLARS))->toThrow(BankDetailsRefused::class, 'missing or wrong')
        ->and(DB::table('supplier_bank_details')->count())->toBe(1)
        ->and(DB::table('pending_approvals')->count())->toBe(1);
});

it('stops showing an Admin their declined request once another Admin\'s details are approved', function () {
    app(DeclineApproval::class)->handle($this->finance, OnFile::ask($this->admin, $this->supplier)->id, 'Not what the bank says');
    expect($this->bank->lastRefused($this->supplier, $this->admin->id)?->isDeclined())->toBeTrue();

    $second = StaffConsole::active($this->admin, StaffRole::Admin, 'Second Admin');
    app(Clock::class)->set('2026-12-26T09:05:00Z');
    OnFile::inForce($second, $this->finance, $this->supplier, OnFile::DOLLARS);

    expect($this->bank->lastRefused($this->supplier, $this->admin->id))->toBeNull();
});

it('puts details in force when Finance agrees, audited naming both, with an event and a Clear checklist item', function () {
    $states = fn () => collect(app(Suppliers::class)->find($this->supplier)?->checklist)->firstWhere('key', 'bank_details');
    expect($states()->clear)->toBeFalse()->and($states()->words())->toBe('Needs action: not on file')->and($states()->required)->toBeTrue();

    $request = OnFile::ask($this->admin, $this->supplier);
    expect($states()->clear)->toBeFalse()->and($states()->words())->toBe('Needs action: waiting for Finance');

    OnFile::agree($this->finance, $this->supplier, $request);
    $audit = DB::table('audit_entries')->where('action', 'catalogue.supplier_bank_details_approved')->sole();
    $changes = json_decode((string) $audit->changes, true);
    $event = json_decode((string) DB::table('outbox_events')->where('type', 'catalogue.supplier_bank_details_approved')->sole()->payload, true);

    expect($states()->clear)->toBeTrue()
        ->and($this->bank->standing($this->supplier)->words())->toBe('Bank details on file')
        ->and($audit->actor_id)->toBe($this->finance->id)
        ->and($audit->subject_id)->toBe($this->supplier)
        ->and($changes['asked_by'])->toBe($this->admin->id)
        ->and($changes['bank_details']['from'])->toBeNull()
        ->and($changes['bank_details']['to'])->toMatch('/^hmac-sha256:[0-9a-f]{64}$/')
        ->and($event)->toEqual([
            'supplier_id' => $this->supplier,
            'approval_id' => $request->id,
            'asked_by' => $this->admin->id,
            'approved_by' => $this->finance->id,
            'approved_at' => '2026-12-26T09:00:00Z',
            'replaced' => false,
        ])
        ->and(app(Suppliers::class)->find($this->supplier)?->isApproved)->toBeFalse();
});

it('replaces the account in force with each approved change', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    OnFile::inForce($this->admin, $this->finance, $this->supplier, OnFile::DOLLARS);
    $rows = DB::table('audit_entries')->where('action', 'catalogue.supplier_bank_details_approved')->orderBy('sequence')->pluck('changes')->map(fn ($row) => json_decode($row, true)['bank_details']);

    expect($this->bank->inForce($this->supplier)?->lastFour)->toBe('8823')
        ->and(DB::table('outbox_events')->where('type', 'catalogue.supplier_bank_details_approved')->pluck('payload')->map(fn ($payload) => json_decode((string) $payload, true)['replaced'])->sort()->values()->all())->toBe([false, true])
        ->and($rows[1]['from'])->toBe($rows[0]['to'])
        ->and($rows[1]['to'])->not->toBe($rows[0]['to']);
});

it('refuses an approval by Finance that has not shown these very details', function () {
    // Shown once, but an earlier request's.
    $first = OnFile::ask($this->admin, $this->supplier);
    app(ShowSupplierBankDetails::class)->handle($this->finance, $this->supplier, $first->changeId, 'checking');
    app(WithdrawApproval::class)->handle($this->admin, $first->id);
    $request = OnFile::ask($this->admin, $this->supplier);
    // Somebody else has shown them.
    app(ShowSupplierBankDetails::class)->handle($this->admin, $this->supplier, $request->changeId, 'checking');

    expect(fn () => app(ApproveSupplierBankDetails::class)->handle($this->finance, $request->id))
        ->toThrow(ChangeNoLongerApplies::class, 'show these details in full on the Supplier\'s page first')
        ->and($this->bank->request($this->supplier)?->id)->toBe($request->id)
        ->and($this->bank->inForce($this->supplier))->toBeNull();

    app(DeclineApproval::class)->handle($this->finance, $request->id, 'Not what the bank says');
    expect($this->bank->lastRefused($this->supplier, $this->admin->id)?->closingNote)->toBe('Not what the bank says');
});

it('lets nobody but Finance decide, naming who can', function (string $who) {
    $other = match ($who) {
        'the requester' => $this->admin,
        'another Admin' => StaffConsole::active($this->admin, StaffRole::Admin, 'Second Admin'),
        default => StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Operations'),
    };
    $request = OnFile::ask($this->admin, $this->supplier);

    expect(fn () => app(ApproveSupplierBankDetails::class)->handle($other, $request->id))->toThrow(AuthorizationException::class, 'Ask Dayo Finance.')
        ->and(fn () => app(DeclineApproval::class)->handle($other, $request->id, 'No'))->toThrow(AuthorizationException::class, 'Finance')
        ->and($this->bank->standing($this->supplier)->isWaiting)->toBeTrue()
        ->and($this->bank->standing($this->supplier)->inForce)->toBeFalse();
})->with(['the requester', 'another Admin', 'Operations']);

it('refuses in the database the same person as asker and approver, a false asker and details in clear', function (Closure $break, string $words) {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $request = OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS);

    expect(fn () => $break($this, $request->changeId))->toThrow(QueryException::class, $words);
})->with([
    'same person' => [fn ($test, $id) => DB::table('supplier_bank_approvals')->insert(['id' => (string) Str::uuid7(), 'details_id' => $id, 'supplier_id' => $test->supplier, 'version' => 2, 'asked_by' => $test->admin->id, 'approved_by' => $test->admin->id, 'approved_at' => now()]), 'supplier_bank_approvals_second_person_check'],
    'a false asker' => [fn ($test, $id) => DB::table('supplier_bank_approvals')->insert(['id' => (string) Str::uuid7(), 'details_id' => $id, 'supplier_id' => $test->supplier, 'version' => 2, 'asked_by' => $test->finance->id, 'approved_by' => $test->admin->id, 'approved_at' => now()]), 'supplier_bank_approvals_details_id_supplier_id_asked_by_foreign'],
    'in clear' => [fn ($test) => DB::table('supplier_bank_details')->insert(['id' => (string) Str::uuid7(), 'supplier_id' => $test->supplier, 'sealed' => '0690384417', 'asked_by' => $test->admin->id, 'asked_at' => now()]), 'supplier_bank_details_sealed_check'],
    'in clear and long' => [fn ($test) => DB::table('supplier_bank_details')->insert(['id' => (string) Str::uuid7(), 'supplier_id' => $test->supplier, 'sealed' => json_encode(OnFile::DOLLARS), 'asked_by' => $test->admin->id, 'asked_at' => now()]), 'supplier_bank_details_sealed_check'],
]);

it('refuses in the database any edit, delete or truncation of the bank tables', function (string $table, string $column, string $operation) {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);

    expect(fn () => DB::statement(match ($operation) {
        'UPDATE' => "UPDATE {$table} SET {$column} = {$column}",
        'DELETE' => "DELETE FROM {$table}",
        default => "TRUNCATE {$table} CASCADE",
    }))->toThrow(QueryException::class, "Supplier bank details are insert-only: {$operation} on {$table} is refused.");
})->with([
    'details' => ['supplier_bank_details', 'asked_at'],
    'approvals' => ['supplier_bank_approvals', 'approved_at'],
    'showings' => ['supplier_bank_showings', 'shown_at'],
])->with(['UPDATE', 'DELETE', 'TRUNCATE']);

it('leaves what is in force after a decline, a withdrawal and a lapse, and can be asked again', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    app(WithdrawApproval::class)->handle($this->admin, OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS)->id);
    $request = OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS);
    app(Clock::class)->set('2027-01-02T09:00:01Z');

    expect($this->bank->standing($this->supplier)->words())->toBe('Bank details on file')
        ->and($this->bank->lastRefused($this->supplier, $this->admin->id)?->isLapsed())->toBeTrue()
        ->and(fn () => OnFile::agree($this->finance, $this->supplier, $request))->toThrow(BankDetailsRefused::class)
        ->and(fn () => app(ApproveSupplierBankDetails::class)->handle($this->finance, $request->id))->toThrow(TransitionRefused::class, 'lapsed')
        ->and($this->bank->inForce($this->supplier)?->lastFour)->toBe('4417')
        ->and(OnFile::ask($this->admin, $this->supplier)->isWaiting())->toBeTrue();
});

it('records each showing with its code and none of the details, and nothing when it is refused', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $id = (string) $this->bank->inForce($this->supplier)?->id;
    $show = fn (string $code, string $note = '', ?string $details = null) => app(ShowSupplierBankDetails::class)->handle($this->finance, $this->supplier, $details ?? $id, $code, $note);
    $rows = fn () => DB::table('audit_entries')->where('action', 'catalogue.supplier_bank_details_shown')->orderBy('sequence');
    $before = $rows()->count();

    foreach ([['', '', 'Choose why'], ['made-up', '', 'Choose why'], ['other', '  ', 'Say in the note'], ['other', 'For 0690 384 417', 'Take the account number out']] as [$code, $note, $words]) {
        expect(fn () => $show($code, $note))->toThrow(InvalidBankDetails::class, $words);
    }

    expect(fn () => $show('paying', '', (string) Str::uuid7()))->toThrow(BankDetailsRefused::class)
        ->and($rows()->count())->toBe($before)
        ->and($show('paying')->accountNumber)->toBe('0690384417')
        ->and($show('other', 'The auditor asked')->accountNumber)->toBe('0690384417')
        ->and($rows()->count())->toBe($before + 2);

    $last = json_decode((string) $rows()->get()->last()->changes, true);
    $approved = json_decode((string) DB::table('audit_entries')->where('action', 'catalogue.supplier_bank_details_approved')->sole()->changes, true)['bank_details']['to'];
    expect($last)->toEqual(['shown' => 'the details in force', 'bank_details' => $approved, 'reason_code' => 'Other, with a note', 'note' => 'The auditor asked']);

    $show('checking', '', OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS)->changeId);
    $waiting = json_decode((string) $rows()->get()->last()->changes, true);
    expect($waiting['shown'])->toBe('the details waiting for Finance')
        ->and($waiting['bank_details'])->toMatch('/^hmac-sha256:[0-9a-f]{64}$/')->not->toBe($approved);
});

it('refuses Operations to ask or show, naming who can', function () {
    $operations = StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Operations');
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $id = (string) $this->bank->inForce($this->supplier)?->id;

    expect(fn () => OnFile::ask($operations, $this->supplier))->toThrow(AuthorizationException::class, 'Ask Ada Founder.')
        ->and(fn () => OnFile::ask($this->finance, $this->supplier))->toThrow(AuthorizationException::class, 'Ask Ada Founder.')
        ->and(fn () => app(ShowSupplierBankDetails::class)->handle($operations, $this->supplier, $id, 'paying'))->toThrow(AuthorizationException::class, 'Ask ');
});

it('refuses an approver\'s note and a decline reason that hold the number', function () {
    $request = OnFile::ask($this->admin, $this->supplier);
    app(ShowSupplierBankDetails::class)->handle($this->finance, $this->supplier, $request->changeId, 'checking');

    expect(fn () => app(ApproveSupplierBankDetails::class)->handle($this->finance, $request->id, 'Checked 0690384417'))->toThrow(NoteRefused::class, 'Take the account number out.')
        ->and(fn () => app(DeclineApproval::class)->handle($this->finance, $request->id, 'Not 0690-384-417'))->toThrow(NoteRefused::class, 'Take the account number out.')
        ->and($this->bank->standing($this->supplier)->isWaiting)->toBeTrue();
});

it('keeps details that APP_KEY cannot open, and that do not open on another row', function () {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $sealed = (string) DB::table('supplier_bank_details')->value('sealed');

    foreach (['Northgate', '4417', 'NGN'] as $word) {
        expect(base64_decode($sealed))->not->toContain($word);
    }

    // The sealed value moved to another Supplier: it does not open there.
    $other = app(AddSupplier::class)->handle($this->admin, ['legal_name' => 'Brightwave Wholesale Ltd'])->id;
    DB::table('supplier_bank_details')->insert(['id' => $id = (string) Str::uuid7(), 'supplier_id' => $other, 'sealed' => $sealed, 'asked_by' => $this->admin->id, 'asked_at' => app(Clock::class)->now()]);
    DB::table('supplier_bank_approvals')->insert(['id' => (string) Str::uuid7(), 'details_id' => $id, 'supplier_id' => $other, 'version' => 1, 'asked_by' => $this->admin->id, 'approved_by' => $this->finance->id, 'approved_at' => app(Clock::class)->now()]);
    expect($this->bank->inForce($other)?->isReadable)->toBeFalse();

    Crypt::decryptString($sealed);
})->throws(DecryptException::class);

it('refuses to ask, show and approve without the right key, and says no detail', function (?Closure $key) {
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $id = (string) $this->bank->inForce($this->supplier)?->id;
    $request = OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS);
    app(ShowSupplierBankDetails::class)->handle($this->finance, $this->supplier, $request->changeId, 'checking');
    $showings = DB::table('supplier_bank_showings')->count();
    config(['services.supplier_bank_details.key' => $key === null ? null : $key()]);

    expect($this->bank->inForce($this->supplier))->isReadable->toBeFalse()->lastFour->toBe('')
        ->and(fn () => app(ShowSupplierBankDetails::class)->handle($this->finance, $this->supplier, $id, 'paying'))->toThrow(BankDetailsRefused::class, 'missing or wrong')
        ->and(fn () => app(ApproveSupplierBankDetails::class)->handle($this->finance, $request->id))->toThrow(ChangeNoLongerApplies::class, 'missing or wrong')
        ->and(DB::table('supplier_bank_showings')->count())->toBe($showings);

    app(WithdrawApproval::class)->handle($this->admin, $request->id);
    expect(fn () => OnFile::ask($this->admin, $this->supplier))->toThrow(BankDetailsRefused::class, 'missing or wrong');
    $this->artisan('suppliers:check-bank-details')->expectsOutputToContain('0 of 2 stored')->assertFailed();
})->with([
    'none' => [null],
    'malformed' => [fn () => 'base64:c2hvcnQ='],
    'another' => [fn () => 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'))],
    'APP_KEY' => [fn () => config('app.key')],
]);

it('fails with nothing stored when there is no usable key', function (?Closure $key) {
    config(['services.supplier_bank_details.key' => $key === null ? null : $key()]);
    $this->artisan('suppliers:check-bank-details')->expectsOutputToContain('There is no usable key')->assertFailed();
})->with(['none' => [null], 'malformed' => [fn () => 'base64:c2hvcnQ='], 'APP_KEY' => [fn () => config('app.key')]]);

it('counts what opens with the key, printing none of it', function () {
    $this->artisan('suppliers:check-bank-details')->expectsOutputToContain('No Supplier bank details are stored')->assertSuccessful();
    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $this->artisan('suppliers:check-bank-details')->expectsOutputToContain('1 of 1 stored')->doesntExpectOutputToContain('4417')->assertSuccessful();
});

it('leaves no detail, not even the last four digits, in any record, queue, event or log', function () {
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });

    OnFile::inForce($this->admin, $this->finance, $this->supplier);
    $request = OnFile::ask($this->admin, $this->supplier, OnFile::DOLLARS);
    app(ShowSupplierBankDetails::class)->handle($this->finance, $this->supplier, $request->changeId, 'other', 'The auditor asked');

    try {
        // A database error while details are being saved is reported with no value.
        DB::transaction(fn () => DB::table('supplier_bank_details')->insert(['id' => (string) Str::uuid7(), 'supplier_id' => $this->supplier, 'sealed' => OnFile::NAIRA['account_number'], 'asked_by' => $this->admin->id, 'asked_at' => app(Clock::class)->now()]));
    } catch (QueryException $e) {
        report($e);
    }

    $words = recordedWords()."\n".implode("\n", $logged);
    expect($logged)->not->toBe([]);

    // The Supplier's own legal name is no bank detail, so the account name that repeats it is not looked for.
    foreach (['0690384417', '4417', 'Example Bank', 'Brightwave Wholesale Limited', '771905528823', '8823', 'EXAMNGLA', 'Test Marina'] as $detail) {
        expect($words)->not->toContain($detail);
    }
});

it('names the kind without a detail, and links to the Supplier', function () {
    $words = app(SupplierBankDetailsChange::class)->describe(OnFile::ask($this->admin, $this->supplier)->changeId);

    expect($words->title)->toBe('Bank details of Northgate Distribution Ltd')
        ->and($words->link['url'] ?? '')->toContain('/console/suppliers/'.$this->supplier.'#supplier-bank-heading')
        ->and(json_encode($words))->not->toContain('4417')->not->toContain('Example Bank');
});
