---
title: 'A rate change above 3% needs a second person'
type: 'feature'
created: '2026-12-26'
status: 'done'
baseline_commit: '920e97636f34911667f69ddb28cc74c64160ac64'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** A Platform Rate change above 3% and up to 10% is refused outright, so Finance cannot follow a real market move. Later stories need the same two-person step for other changes.

**Approach:** Finance or an Admin asks for the change, and it waits on one new Approvals page until a different person approves or declines it. The waiting, deciding and counting belong to `Staff` and work for any kind of change; the rate change is the first kind.

## Boundaries & Constraints

**Always:**
- Asking changes nothing but the request. The rate changes only inside the Approve Action, which makes a new version in force at once, naming who asked and who approved.
- Whoever asked cannot approve or decline, whatever their role. The server refuses it, and a database check refuses an approver equal to the requester.
- A request keeps who asked, when, the rate, source, spread and reason, the version it was asked against, and an expiry. It cannot be edited.
- States: waiting, then approved, declined, withdrawn or lapsed, each final. Every move is audited; the approval's audit row names both people.
- Another Finance member or an Admin can decide. Each decision re-checks the person, the state, the expiry and the rate's guards under locks.
- Declining needs a reason, which the requester sees on the Approvals and Platform Rate pages. Approving takes an optional note.
- The requester can withdraw a request while it waits.
- Changes up to 3%, above 10%, and the first rate behave as in Story 2.7. Approving a change counts as that day's reconfirmation.
- Follow ADR 0002 and the module rules (AD-2).

**Decisions (owner, 26 December 2026):**
- A rate request lapses at the end of the Lagos day it was asked.
- One rate request waits at a time, and any new rate in force makes it lapse, so the second person approves exactly the change they were shown.
- After an approval, the approved rate takes the place of the day's first, as an override's does.
- The price preview and the counts of Carts, Projects and Orders are left out, and the page does not promise them. 2.10 adds the preview, and later epics the counts.

**Never:**
- No Today card, email, reminder, sweep, or switch to pause orders while it waits (2.19). A request past its expiry reads as lapsed without a timer.
- No other kind of change (2.9 onwards), and no "acting as" (2.21).

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Ask | 1,368.00 in force; Finance enters 1,414.50 (3.4%) and confirms asking | One waiting request; the rate is unchanged; the Platform Rate page says it waits | N/A |
| Ask outside the band | Up to 3%, or above 10% | No request | Refused in words, as 2.7 |
| Ask twice | A request already waits | One request | Refused, saying who asked and when |
| Approve | A different Finance member or an Admin | New version in force; history shows both names | N/A |
| Own request | The requester opens it | Approve and Decline dashed and off, reason beside them | Server and database refuse |
| Decline | With a reason / without | Declined, the reason shown to the requester / nothing saved | Refused beside the field |
| Two decide at once | Both submit | The first wins | The other sees "Already approved by Tolu K. at 11:40 am" |
| Expired | Anyone decides after the expiry | Rate unchanged; shown as lapsed | Refused, saying it lapsed and when |
| Overtaken | A small change or an override goes in force meanwhile | The request lapses, saying why; a new one can be asked | Deciding it is refused |
| After approval | 1,414.50 approved; then 1,440.00 the same day (1.8%) | Saved: measured from the approved rate | N/A |
| Withdraw | The requester, while waiting | Withdrawn; can ask again | After a decision: refused, saying who and when |
| Out of role | Operations asks or decides | Nothing saved | Refusal naming who can |
| Rail | Requests this person can decide | "Approvals" shows their count, read as "2 waiting for a second person" | None: no count; own requests are not counted |

</frozen-after-approval>

## Code Map

- `app/Modules/Pricing/Actions/{PlatformRateAction,SetPlatformRate,OverridePlatformRate,RateCheck,RateRefusal}.php` -- the guards, `putInForce()`, the seen-version check. `RateRefusal::NeedsSecondPerson` is where the dialog now offers to ask.
- `app/Modules/Pricing/Filament/{ManagesPlatformRate,PlatformRatePage}.php`, `views/platform-rate.blade.php` -- the override's second dialog is the pattern for "Ask a second person"; the rules text and history change.
- `app/Modules/Pricing/Database/Migrations/2026_12_26_000200*.php`, `Queries/PlatformRates.php` -- versions are insert-only; a new migration adds a nullable approver with a check, and the history shows it.
- `app/Modules/Shared/Capabilities/CapabilityDeclarations.php`, `Shared/Events/OutboxListeners.php`, `Shared/Audit/ActorNames.php` -- the registry pattern: a contract in `Shared`, filled by each module through `callAfterResolving`, so `Staff` can draw and decide a kind without importing `Pricing`.
- `app/Modules/Staff/` -- owns the new `pending_approvals` table, its status table, Lock, Actions, Query and page. `StatusTables/StaffAccountStatus.php` and `Shared/StatusTables/TransitionRefused.php` show moves and lost races; `Capabilities/{CapabilityRegistry,StaffCapabilities}.php` hold who can.
- `app/Modules/Shared/Locks/LockOrder.php` -- a `pending_approval` root after every root a change can touch, before `upload`.
- `app/Modules/Shared/Filament/{ConsoleRail,AuditWords}.php` -- `QUEUES` group; names for audit subjects. No rail badge exists yet; the theme styles `.fi-badge`.
- `_bmad-output/planning-artifacts/ux-designs/ux-integrator-2026-10-07/mockups/console/flow-uj6-step16-console-admin-settings.html` frame 1 and "The two-person rule"; `flow-uj6-step26a-…html` frame 2 and "Waiting for a second person".
- `database/factories/Pricing/PlatformRateScenario.php`, `TestStateScenarios.php`, `.github/workflows/ci.yml`, `playwright.config.ts` -- seeding. `tests/Support/CommittedDatabase.php`, `tests/Flows/PlatformRateRaceTest.php` -- real races. `tests/Accessibility/console.spec.ts` l.581, l.707.

## Tasks & Acceptance

**Execution:**
- [x] `app/Modules/Shared/` -- the contract for a kind of two-person change and its registry; the lock root; audit words.
- [x] `app/Modules/Staff/` -- `pending_approvals` with its checks, states, lock, capability, the nested open and decide Actions, decline, withdraw, and the Query with counts and names.
- [x] `app/Modules/Pricing/` -- the stored rate request, the Request and Approve Actions, the kind's words, the approver on versions, and the dialogs, waiting notice and history on the Platform Rate page.
- [x] `app/Modules/Staff/Filament/` -- the Approvals page: waiting requests oldest first, one opened beside the list, the latest decided ones, and the rail count.
- [x] `database/factories/`, `ci.yml`, `playwright.config.ts` -- a seeded waiting request.
- [x] `tests/` -- every matrix row, the database check, each state's moves, the expiry just before, at and after, two real processes deciding at once, a second fake kind through the same page, and an accessibility test of the page and dialogs.

**Acceptance Criteria:**
- Given a waiting rate change, when someone who can decide opens it, then it says what will change, why two people are needed, who asked and when, the source, spread and reason, and when it lapses.
- Given a keyboard, screen-reader or 200% zoom user, when they ask, approve, decline or withdraw, then every step works, results and refusals are announced, and an off button's reason is read with it.

## Implementation Notes

- A module declares a kind of change in `Shared/Approvals/TwoPersonChanges`. `Staff` asks it for its words and calls its Approve Action, so it imports no other module. The deciding capability is the kind's own; `approvals.use` only opens the page and allows withdrawing.
- Approving locks both staff rows first, because the new version names both. Otherwise an approval and a withdrawal at the same moment could deadlock (`tests/Flows/ApprovalRaceTest.php`).
- A request past its expiry reads as lapsed at once. Its row moves to `lapsed`, dated at its expiry, only when the next request is asked or a rate goes in force.
- Reconfirming the rate does not lapse a waiting request, because no new rate goes in force.
- A request stays open to a decision if whoever asked is deactivated meanwhile.

## Spec Change Log

## Review Triage Log

| Reviewer | Finding | Verdict | Route | Why |
|---|---|---|---|---|
| Blind | The list's percentage contradicts "Above 3% needs two" when the day's total is what passes 3% | medium | patch | 1,400 to 1,420 reads +1.43% beside that rule. The approver is misled until they read "Why two people". |
| Blind | A closed request still lists its effects as if they happen | medium | patch | A declined request reads "It is in force at once". The title already says what was asked. |
| Blind | A link to a request the person cannot see opens another one | medium | patch | `openedAmong()` falls back whenever nothing is found, not only when no id was given. |
| Blind | An approved version has no link to its request | false | reject | `against_version_id` and the approved status name it: a version is replaced once, so one approved request at most is against each version. |
| Blind | No length limit on the note and reasons | low | reject | Every reason in the project is unlimited, and only signed-in staff type them. |
| Blind | How a request ended is told before the kind's capability is checked | low | reject | Both pages reach the Actions with a request the person can see, and one kind exists. |
| Blind | No race between setting a rate and deciding | low | patch | Approve and set both queue on the rate's row. Decline does not, so set against decline is a lock path of its own, and the helper makes the test small. |
| Blind | A deactivated or moved requester is untested, and the approver is not told | low | patch | Test for the deactivated one only. Another person can decline, and the request lapses the same day. |
| Blind | "Latest decided" also holds withdrawn and lapsed requests, and stops at ten | low | patch | The heading only. Older ones are in the audit trail. |
| Blind | Whoever replaced their own request is told it lapsed | false | reject | It did lapse, and the matrix asks that it says why. The notice names the other rate. |
| Blind | The lapse warning can be out of date | low | reject | A colleague must ask in the seconds the dialog is open. Whoever asked is told why it lapsed. |
| Blind | The pages and rail repeat queries | low | reject | At most about ten small lookups by key on a page a few people open. |
| Blind | One unreadable request breaks the page | false | reject | The request and its record are saved in one transaction, and the database refuses to edit or delete either. |
| Blind | The accessibility run depends on the time of day | low | reject | Only a run that crosses midnight in Lagos, and a second run passes. |
| Blind | The race helper handles a failed fork poorly | low | reject | Moved unchanged from Story 2.7. It only affects a broken test machine. |
| Blind | The CI step's name lost a comma | low | patch | A direct correction. |
| Edge | Midnight passes between two clock reads while asking | low | reject | A window of milliseconds once a day. The database refuses it and nothing is saved. |
| Edge | The expiry passes between two clock reads while deciding | low | reject | The same: milliseconds, and the database refuses a decision after the expiry. |
| Edge | A withdrawal with a malformed id is a server error | low | reject | Only a tampered call. Nothing is changed. |
| Edge | Whoever asked may have lost the right to set the rate | low | reject | The second person decides, and both are named. Recorded in the Implementation Notes and told to the owner. |
| Edge | The only person who can approve can still ask | low | reject | The dialog says another person must approve it, and it can be withdrawn. |
| Edge | A link to an unknown request opens another one | medium | patch | Same defect as the Blind finding. |
| Edge | Seeding again after an approval fails | low | reject | The seed runs on a fresh database everywhere it is used. |
| Gap | The kind's own capability check has no test | medium | patch | Gap, as filed. |
| Gap | The rate's own guards at approval have no test | medium | patch | Gap, as filed. The first guard only; the second cannot be reached by normal use. |
| Gap | Approving after the requester is deactivated has no test | low | patch | Gap, as filed. Same test as the Blind finding. |
| Gap | An override and an approval on one day are never combined | medium | patch | Gap, as filed. |
| Gap | The ended list is not checked for lapsed requests, order or limit | medium | patch | Gap, as filed. |
| Gap | The rail's refresh after a new rate is not checked | low | patch | Gap, as filed. |
| Gap | The approver in "Set on", and gone after a reconfirmation, is not checked | medium | patch | Gap, as filed. |
| Gap | The history's "Second person" words without an approver are not checked | medium | patch | Gap, as filed. |
| Gap | The Audit trail page is not checked for who asked | medium | patch | Gap, as filed. |
| Gap | A withdrawal with a malformed id is a server error | low | reject | As the Edge finding. |
| Gap | The CI step's name lost a comma | low | patch | As the Blind finding. |

## Verification

Never run `migrate:fresh`, `db:wipe` or a seeder against the `integrator` database, which holds the owner's data. `--env=testing` does not protect it. Pass `-e DB_DATABASE=integrator_a11y` to `docker compose run`.

**Commands:**
- `docker compose run --rm --no-deps -T app php artisan test --parallel --processes=4 --testsuite=Unit,Feature,Modules,Flows` -- expected: all pass
- `docker compose run --rm --no-deps -T app php artisan test --testsuite=Architecture` -- expected: all pass; run it alone, because it plants files under `app/`
- `docker compose run --rm --no-deps -T app sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress --memory-limit=1G'` -- expected: clean
- `npm run lint`, `npm run typecheck`, `npm test`, `npm run build` -- expected: clean
- Playwright on `integrator_a11y` with a queue worker and opcache on -- expected: all pass
