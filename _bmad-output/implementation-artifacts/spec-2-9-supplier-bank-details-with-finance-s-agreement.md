---
title: 'Supplier bank details, with Finance''s agreement'
type: 'feature'
created: '2026-12-26'
status: 'done'
baseline_commit: 'b9fea11e0cf94e00d199ee255edce56c6249192e'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** Staff have nowhere safe to keep a Supplier's bank details. One person must never be able to redirect what we pay a Supplier, or read an account number unseen.

**Approach:** An Admin enters the details, sealed under their own key. They wait on the Approvals page until a Finance member approves them. Everywhere they read masked, and showing them in full needs a reason code and is recorded.

## Boundaries & Constraints

**Always:**
- Only an Admin asks. Only a Finance member approves or declines: an Admin cannot, even one who did not ask. The server and the database refuse the requester as approver.
- Asking changes nothing in force. The details take effect only inside Approve. One change per Supplier waits at a time, and it reuses 2.8's decline, withdraw, lapse and audit.
- NGN needs a bank name, account name and 10-digit account number. USD needs a bank name, account name, account number, SWIFT or BIC (8 or 11 characters) and bank address. A change is typed whole: nothing is filled in from the old one.
- Every detail is encrypted under a dedicated key, never `APP_KEY`. With no key set, saving and showing are refused in words and the rest of the console works.
- Admin and Finance see the bank, account name, currency and "•••• 4417", read as "ending in 4417". Operations sees only "Bank details on file", "No bank details on file" or "Bank details waiting for Finance", and the server sends it nothing more.
- "Show full details…" is for Admin and Finance, on the details in force and on those waiting. It needs a reason code, writes an audit row naming the code and never the details, and shows them only in that open dialog.
- No detail, not even the last four digits, reaches a log, exception report, queue or outbox payload, export or audit row. The audit row of a change holds a keyed hash. A reason or note containing the account number is refused.
- An approval emits an event with identifiers and facts only. Epic 11 will email Admin and Finance from it.
- "Bank details" joins the checklist as a required item an Admin can turn off, as the approved design shows. It is Clear only while approved details are in force. No Supplier's approval changes.

**Decisions (owner, 26 December 2026):**
- A request lapses 7 days after it was asked.
- A Supplier has one account in force, naira or dollars, replaced by each approved change.
- Reason codes: Paying the Supplier, Checking with the Supplier or bank, Dispute, Other with a note.
- Approve stays off, with its reason beside it, until that Finance member has shown those waiting details in full. The server checks it. Declining does not need it.

**Never:**
- No email yet, no payment or export, no removing of details without new ones, no key rotation, no "acting as" (2.21).
- No key in the repository.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Ask | Admin enters valid NGN or USD details and a reason | One waiting request; the Supplier shows "Bank details waiting for Finance"; what is in force is unchanged | N/A |
| Bad details | 9 or 11 digits, letters, wrong SWIFT length, a missing field | Nothing saved | Every refusal at once, beside its field and at the dialog's top, without repeating an account number |
| Ask twice | A request already waits | One request | Refused, saying who asked and when |
| Approve | A Finance member | In force at once; audited naming both; event emitted; checklist item Clear | N/A |
| Approve unread | A Finance member who has not shown these waiting details | Approve dashed and off, saying to show them first | Server refuses; the request still waits |
| Wrong approver | The requester, another Admin, Operations | Nothing changed | Off for the requester with the reason beside it; server refuses each, naming who can |
| Decline, withdraw, expiry | As in 2.8 | Details in force unchanged; the requester sees why on the Supplier's page; can ask again | As in 2.8 |
| Two decide at once | Both submit | First wins | The other sees who decided and when |
| Show in full | Admin or Finance gives a reason code | Full details in the dialog, gone when it closes; one audit row each time | No code, or "Other" without a note: refused beside the field, nothing shown or recorded |
| Operations | Opens the page, or calls ask or show | One line in words | Server refuses, naming who can |
| Key missing or wrong | Page opened; ask or show | Page works and says the details cannot be read | Refused in words; no detail or key in the log |

</frozen-after-approval>

## Code Map

- `app/Modules/Catalogue/Actions/SupplierAction.php`, `InvalidRateDetails` in Pricing -- actor and Supplier locks, trimming; the pattern for every refusal at once.
- `app/Modules/Catalogue/Filament/{SupplierPage,ManagesSuppliers}.php`, `views/supplier.blade.php` -- the panel goes after Papers; dialogs, notices, `attempt()`.
- `app/Modules/Catalogue/Queries/{SupplierChecklist,SupplierRecord,Suppliers}.php`, `Models/OnboardingChecklistItem.php`, migration `2026_12_26_000100*` -- how an item joins the checklist and its rule.
- `app/Modules/Pricing/{Approvals/PlatformRateChange,Actions/RequestPlatformRateChange,Actions/ApprovePlatformRateChange}.php` -- the pattern for a kind of two-person change; both people locked before the record.
- `app/Modules/Shared/Approvals/ChangeWords.php`, `app/Modules/Staff/Filament/views/approvals.blade.php` -- a kind needs an optional link, so a request can lead to its Supplier, and an optional reason why this person cannot approve yet. Its title is audited: no detail in it.
- `app/Modules/Shared/Capabilities/CapabilityDeclarations.php`, `Staff/Capabilities/CapabilityRegistry.php` -- `declare()` always adds Admin; this story needs a declaration that does not.
- `app/Modules/Shared/Audit/PersonalFields.php`, `Filament/AuditWords.php`, `Http/QueryExceptionRedactor.php` -- audit masking and words; database errors already lose their values.
- `app/Modules/Shared/Events/OutboxEvent.php`, `Staff/Events/StaffAccountCreated.php` -- the event pattern.
- `.env.example`, `config/services.php`, `tests/bootstrap.php`, `.github/workflows/ci.yml` l.79 and l.217, `README.md`, `docs/operations/{laravel-cloud,restore-runbook}.md` -- where a key is named, generated and escrowed.
- `tests/Architecture/SupplierVisibilityTest.php`, `tests/Support/Race.php`, `tests/Accessibility/console.spec.ts`, `database/factories/Catalogue/SuppliersScenario.php` -- suites and seeds to extend.

## Tasks & Acceptance

**Execution:**
- [x] `app/Modules/Shared/`, `app/Modules/Staff/` -- a capability that leaves Admin out, answered by the registry and its words; the optional link and "not yet" reason on a request; audit words.
- [x] `app/Modules/Catalogue/` -- the key's config; one class that seals, opens and hashes; the table with its database checks (rows are never edited or deleted, and one is in force per Supplier); the checklist item and rule.
- [x] `app/Modules/Catalogue/` -- Request, Approve and Show Actions, the kind's words, the event, and a Query whose masked result is all a page can hold.
- [x] `app/Modules/Catalogue/Filament/` -- the Bank details panel and dialogs, with a Copy button for each full number.
- [x] `app/Modules/Catalogue/Console/` -- a command that says how many stored details open with the key, printing none, for the restore drill.
- [x] `docs/operations/`, `README.md`, `.env.example`, `ci.yml` -- how to make the key, where it is escrowed, its drill step; CI makes a throwaway one.
- [x] `database/factories/`, `tests/` -- seeded details in force and waiting; every matrix row; real races; a sweep of audit, outbox, jobs, logs, reports and Livewire responses for the test account numbers; the visibility suite; accessibility of the panel and dialogs.

**Acceptance Criteria:**
- Given stored details, when the database is read with `APP_KEY` alone, then no detail can be read.
- Given any route outside the console, when the visibility suite runs, then no bank detail is returned.
- Given a keyboard, screen-reader or 200% zoom user, when they ask, approve or show details, then every step works, the masked number is read as "ending in" and four digits, and the request's state is read in words.

## Implementation Notes

- The key is `SUPPLIER_BANK_DETAILS_KEY`. A malformed key, or the same value as `APP_KEY`, counts as no key. Asking is also refused while the key does not open what is already stored, so records are never split between two keys. A lost key therefore blocks new details until key rotation is built.
- Three insert-only tables: the sealed details, the approvals (the highest version is in force) and the showings (what Approve checks). Not even the currency is in clear. A sealed value names its row and Supplier, so it does not open on another.
- A US dollar account number has 6 to 34 letters and digits, so that the last four never show a whole number.
- The check on reasons and notes looks for the account number, however it is spaced. It does not look for a bank name or for the last four digits alone.
- A Supplier's History leaves the bank details rows out for Operations, which is sent only the one line.
- `GuardedChange` is an optional contract beside `TwoPersonChange`: "not yet" and refused notes. 2.8's kind is untouched.

## Spec Change Log

## Review Triage Log

| # | Finding | Verdict | Route | Evidence |
| --- | --- | --- | --- | --- |
| B1 | Showing note may hold the other waiting number | medium | patch | `note()` passes only the shown row to `refusalOf()`; the waiting or a superseded number passes into the audit trail. |
| B2 | Last four, SWIFT, bank name accepted in reasons | low | patch | Frozen text refuses the account number only; matching four digits would refuse years and dates. The help text is widened to all bank details. |
| B3 | Without the key an ordinary note is refused with a false reason | medium | patch | `numberIsIn()` fallback returns the HOLDS_NUMBER words for a date such as 26/12/2026; its own words are needed. |
| B4 | Ask button stays on without the key | low | reject | An operations fault, refused in words as the matrix says; turning it off adds a state. |
| B5 | One unreadable row blocks every Supplier | medium | defer | Deliberate, so records never split between keys. Recovery needs key rotation, which the intent excludes. |
| B6 | Key cannot be proved before anything is stored | medium | patch | The command exits 0 with nothing stored, even with an unusable key, and the go-live text asks for a drill first. |
| B7 | Drill puts the escrowed key on a command line | medium | patch | Runbook drill step 5 does; the key would stay in shell history. |
| B8 | Audit row of a showing does not say which details | medium | patch | Only "in force" or "waiting"; a keyed hash ties it to the change's row. |
| B9 | Audit holds the reason's words, not its code | low | reject | The trail keeps the words as they read that day; nothing filters by code. |
| B10 | Asking for details already in force | low | reject | Harmless repeat; a comparison adds a guard. |
| B11 | Same account at two Suppliers is not flagged | medium | defer | Real fraud sign, not in the intent; a new check with its own words. |
| B12 | Approver not told which fields differ | low | reject | The page shows both masked, one above the other, and both can be shown in full. |
| B13 | An Admin who controls a Finance account can approve alone | medium | defer | Staff management predates this story; every two-person rule shares it. |
| B14 | Asking with no active Finance member | low | reject | The page says it waits for Finance and when it lapses; the release notes say one is needed. |
| B15 | Rolling back the migration orphans requests | low | reject | Production does not roll back migrations; developers only. |
| B16 | Full details stay until closed | low | reject | As the intent says; a timer needs a warning and an extension. |
| B17 | Copy failure words vanish after 2 seconds | low | patch | The same timer clears both; clear only the success. |
| B18 | Repeated queries on one render | low | reject | One Supplier's page, small queries; the re-read that can fail is E2. |
| V1 | No test holds the no-draft mark | medium | patch | Filed evidence. |
| V2 | Decline without the key untested | medium | patch | Filed evidence. |
| V3 | Second key refused for another Supplier untested | medium | patch | Filed evidence. |
| V4 | Dollar number limits untested | medium | patch | Filed evidence. |
| V5 | Event values untested | medium | patch | Filed evidence. |
| V6 | Stale refusal after a later approval untested | medium | patch | Filed evidence. |
| V7 | Audit words for waiting details untested | medium | patch | Filed evidence. |
| V8 | Database protections partly tested | medium | patch | Filed evidence. |
| V9 | Showing note may hold the waiting number | medium | patch | Same as B1. |
| E1 | Number typed in the bank or account name | medium | patch | Both names print unmasked in the panel, so the full number would show with no record. |
| E2 | Request ends between two reads of one render | medium | patch | `waitingBankDetails()` fetches the request again; null makes the view fail. |
| E3 | Superseded, declined or lapsed number in a reason | medium | patch | Same as B1: only two rows are searched. |
| E4 | Non-Latin digits that NFKC leaves alone | low | reject | Unlikely in these consoles; adds a mapping. |
| E5 | Reason has no length limit | low | reject | As every other reason in the console; staff only. |
| E6 | Requester who is now Finance is told to decide | low | reject | Rare role change; Approvals refuses in words. |
| E7 | Tampered withdraw argument | low | reject | Only the member's own requests can be withdrawn, and only by a forged call. |
| E8 | Focus lost when a showing is refused | low | patch | The other two dialogs send focus to the section; one line. |
| E9 | Raw APP_KEY equal to the bank key | low | reject | `key:generate` never makes a raw key; adds a branch. |
| E10 | Seed aborts with a malformed key | false | reject | Failing loudly on a wrong local setting is correct; a blank key is handled. |
| E11 | Seed no longer checks that papers passed | medium | patch | The `isClear()` check was removed, so refused papers now make `ApproveSupplier` throw and the seed abort. |
| O1 | Operations declining is told to ask an Admin (implementer's note) | low | reject | `approvals.use` keeps Operations off the page, so only a forged call reads it; nothing is changed. |

## Design Notes

- The hash key is derived from the bank-details key with its own label, so there is one secret to escrow. Laravel's `Encrypter` with that key does the sealing.
- The founder must create the production key, escrow it and run a drill before this ships. The code does not wait for that.

## Verification

Never run `migrate:fresh`, `db:wipe` or a seeder against the `integrator` database, which holds the owner's data. `--env=testing` does not protect it. Pass `-e DB_DATABASE=integrator_a11y` to `docker compose run`.

**Commands:**
- `docker compose run --rm --no-deps -T app php artisan test --parallel --processes=4 --testsuite=Unit,Feature,Modules,Flows` -- expected: all pass
- `docker compose run --rm --no-deps -T app php artisan test --testsuite=Architecture` -- expected: all pass; run it alone, because it plants files under `app/`
- `docker compose run --rm --no-deps -T app sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress --memory-limit=1G'` -- expected: clean
- `npm run lint`, `npm run typecheck`, `npm test`, `npm run build` -- expected: clean
- Playwright on `integrator_a11y` with a queue worker and opcache on -- expected: all pass
