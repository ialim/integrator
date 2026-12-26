---
title: 'Finance sets and reconfirms the Platform Rate'
type: 'feature'
created: '2026-12-26'
status: 'done'
baseline_commit: '58c5a7e16ea7f5c179d44b237188ba15e26b35aa'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** Every naira price depends on what a dollar costs us today, and there is nowhere to record it, confirm it each day, or catch a typing error in it (FR-20).

**Approach:** Add a Platform Rate page in the console's Money group. Finance and Admin set the rate with its source and spread, and reconfirm it once a day. Guards refuse a bad or unusually large change, and an append-only history keeps every line.

## Boundaries & Constraints

**Always:**
- A rate is naira to one US dollar, above zero, typed with at most 2 decimals and stored as `numeric(12,4)`. All arithmetic on it is exact; no float.
- Each change is a new version that is never edited or deleted: who, when, the old and new rate, the reference source, the spread and a reason. The database refuses an edit or delete.
- The spread is a naira amount, zero or more: the difference between the quote and what we can buy at. It is recorded only. The rate typed is already the final one.
- A change takes effect at once. The size of a change is the larger of its difference from the rate in force and from the rate the day began with, each as a share of the rate it is compared with, up or down.
- Up to and including 3%: saved. Above 3%, up to and including 10%: refused, saying a second person is needed, for Finance and Admin alike. Above 10%: refused as a probable typing error; an Admin can override with a reason, which is audited as an override.
- A day is a Lagos calendar day, any day of the week. Every check is made again on the server under a lock.
- Finance and Admin set and reconfirm. Operations opens the page read-only. The server refuses every out-of-role attempt.
- Every change, override and reconfirmation is audited.
- Follow ADR 0002.

**Decisions (owner, 26 December 2026):**
- Finance or Admin sets the first rate, and confirms it after the page shows it back in words. The first rate has no size to check.
- Setting a rate counts as that day's reconfirmation.
- The day's total is checked as well as the rate in force. When the day began with no rate, only the rate in force is compared. After an Admin's override, the overridden rate takes the place of the day's first.
- Reconfirming is one press. It keeps the source and spread already on the rate, and asks for no reason.

**Never:**
- No approval route (2.8), no 48-hour stop, stop time, warnings, pause or Today card (2.19), and no price preview, because prices do not exist until 2.10. The page does not promise any of them.
- No Platform Rate on any Integrator surface or API.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Small change | 1,350.00 in force; Finance sets 1,368.00 with source, spread, reason | New version in force at once; history shows +₦18.00, +1.33% | N/A |
| Exactly 3% | 1,000.00 to 1,030.00 | Saved | N/A |
| Needs two | 1,368.00 to 1,414.50 (3.4%), or exactly 10% | Rate unchanged | Refused: a second person is needed |
| Typing error | 1,368.00 to 13,680.00 by Finance | Rate unchanged | Refused as a probable typing error, naming Admin |
| Override | The same by an Admin, who confirms with a reason | In force at once, marked as an override in history and audit | No reason: refused beside the field |
| Small steps | 1,000.00 at the day's start; 1,029.00, then 1,058.00 the same day | The first is saved; the second is 5.8% on the day | Refused: a second person is needed, saying it is the day's total |
| First rate | None yet; Finance enters 1,368.00 | Shown back as "₦1,368.00 to the dollar"; saved once confirmed | Not confirmed: nothing saved |
| Bad values | Zero, negative, text, 3 decimals, no source, no spread, a spread below zero, no reason | Nothing saved | Each refused beside its field, all at once |
| Same rate | The rate already in force | Nothing saved | Refused, pointing to "Reconfirm the rate" |
| Reconfirm | Rate last confirmed yesterday | Recorded with who and when; the button is off for the day, with the reason beside it | N/A |
| Reconfirm twice | Already confirmed or set today, or two people press at once | One record | The second is refused, saying who and when |
| No rate yet | Nothing set | The page says no rate is set; Reconfirm is off with the reason | N/A |
| Two at once | Two changes submitted together | The second is judged against the first's result | Refused if it now breaks a guard |
| Operations | Tries to set or reconfirm | Nothing saved | Refusal naming who can |

</frozen-after-approval>

## Code Map

- `app/Modules/Pricing/Actions/{PricingRuleAction,SetMarginFloor,Percentage,InvalidPricingInput}.php` -- the model for the Actions: actor lock, capability, reason, refusals by field. `Percentage` shows how a typed figure is read without floats.
- `app/Modules/Pricing/Capabilities/PricingCapabilities.php` -- add a set capability (Finance; Admin holds all), an override capability (Admin only) and a view capability (Finance, Operations).
- `app/Modules/Shared/Locks/LockOrder.php`, `app/Modules/Pricing/Locks/LockPricingSetting.php` -- add a `platform_rate` root after `pricing_setting`. Versions are only ever inserted, so lock one parent row that the migration creates and that points at the version in force; 2.19 will keep its deadline and pause there.
- `app/Modules/Pricing/Database/Migrations/2026_11_19_000200*.php` -- migration style and checks. `products_sku_unchanged` in `Catalogue/Database/Migrations/2026_11_21_000100*.php` -- a trigger that refuses a change.
- `app/Modules/Pricing/Queries/PricingRules.php` -- Query style. Return DTOs with the version id, which 2.10's price snapshot will name.
- `app/Modules/Pricing/Filament/{PricingAndRules,ManagesPricingRules}.php`, `views/pricing-and-rules.blade.php`, `Providers/PricingServiceProvider.php` -- page, dialogs, notice line and registration. `ConsoleRail::MONEY` is the group.
- `app/Modules/Catalogue/Filament/views/supplier.blade.php` -- how a dashed, off button and its reason are drawn.
- `app/Modules/Shared/Formats/Format.php` -- `rate()` gives "₦1,368.00 to the dollar"; `percent()`, `dateTime()`, `timeLeft()`. `Shared/Filament/AuditWords.php` -- names for audit subjects.
- `_bmad-output/planning-artifacts/ux-designs/ux-integrator-2026-10-07/mockups/console/flow-uj6-step26a-console-finance-rate-credit.html` -- frames 1 and 2: the page, its rules and history columns.
- `database/factories/TestStateScenarios.php`, `.github/workflows/ci.yml`, `playwright.config.ts` -- seeding. `tests/Accessibility/console.spec.ts` l.495 and l.579 -- the Pricing page and the Operations rail. `tests/Architecture/ConsolePanelCapabilitiesTest.php` l.83 -- lists every page.

## Tasks & Acceptance

**Execution:**
- [x] `app/Modules/Pricing/Database/Migrations/`, `Models/`, `Locks/`, `Shared/Locks/LockOrder.php` -- the rate's parent row, its versions and its reconfirmations, with checks and the insert-only triggers.
- [x] `app/Modules/Pricing/Actions/`, `Capabilities/` -- set, override and reconfirm, with the guards and typed-figure reading.
- [x] `app/Modules/Pricing/Queries/` -- the rate in force and the history, as DTOs.
- [x] `app/Modules/Pricing/Filament/`, `Providers/`, `Shared/Filament/AuditWords.php` -- the page, its dialogs, rules and history.
- [x] `database/factories/`, `.github/workflows/ci.yml`, `playwright.config.ts` -- a seeded rate with a short history.
- [x] `tests/` -- every matrix row, each guard at, just under and just over its limit both up and down, the day's edge in Lagos, the triggers, every role, and an accessibility test of the page and its dialogs.

**Acceptance Criteria:**
- Given the page, when it is viewed, then it shows the rate in force as "₦1,368.00 to the dollar", its source, spread and age in words, and the history newest first with no Edit or Delete.
- Given a keyboard, screen-reader or 200% zoom user, when they set or reconfirm the rate, then every step works, results and refusals are announced, and an off button's reason is read with it.

## Implementation Notes

## Spec Change Log

## Review Triage Log

| Reviewer | Finding | Verdict | Route | Why |
|---|---|---|---|---|
| Blind | A wrong source or spread cannot be corrected at the same rate | false | reject | The frozen matrix refuses the same rate. Told to the owner. |
| Blind | Two overrides in one day can end 3-10% from the day's start | false | reject | Follows from the owner's decision that an override takes the place of the day's first. An Admin alone may already move it further, and both are audited. Told to the owner. |
| Blind | Set and Override do not check that the rate was the one shown | medium | patch | For Override only, where the person signs a stated comparison. For Set the matrix asks only that the second change is judged against the first's result. |
| Blind | The override dialog's size can be out of date when it is confirmed | medium | patch | Same fix as the row above. |
| Blind | A double press on Reconfirm ends with a refusal | low | reject | The matrix asks for that refusal, and its words are true. |
| Blind | The reason has no length limit | low | reject | No other reason in the console has one. |
| Blind | A tiny refused override reads "0% above" | low | patch | One expression. |
| Blind | The database does not protect the pointer to the version in force | low | reject | Actions are the only writers, and the history itself is protected. Needs another trigger. |
| Blind | The database does not check that history lines join up | low | reject | The same: one Action writes them, under the lock. |
| Blind | The card does not say who set a rate that was later reconfirmed | low | reject | The history says so, and the frozen criteria ask for source, spread and age. |
| Blind | The spread has no plausibility check | false | reject | The frozen rule is zero or more, recorded only. |
| Blind | Race tests leave out mixed cases | low | reject | Every Action takes the same lock first, which the two races prove. |
| Blind | The race helper does not handle its own failures | low | reject | Test code; it would fail anyway, less clearly. |
| Blind | CommittedDatabase can wait without a limit | low | reject | Needs added machinery; the CI job has a time limit. |
| Blind | A render reads the rate several times | low | reject | A few small reads on one staff page. |
| Verification | The override baseline is tested on its own day only, with one override | medium | patch | Two cases. |
| Verification | "Last confirmed" is untested after a second reconfirmation or a later change | medium | patch | Two cases. |
| Verification | Nothing checks that the page sends the version shown | medium | patch | One case. |
| Verification | The second dialog's same-rate refusal is never exercised | medium | patch | One case. |
| Verification | The Platform Rate's name in the Audit trail is not checked | medium | patch | One case. |
| Edge | Two overrides in one day avoid the second person | false | reject | Same as the Blind row. |
| Edge | The rate changes while the override dialog is open | medium | patch | Same as the Blind row. |
| Edge | A tiny move reads "0% above" | low | patch | Same as the Blind row. |
| Edge | Both open dialogs draw the same error list | medium | patch | Filament draws every mounted dialog, so ids repeat and the hidden copy also asks for focus. |
| Edge | A NUL byte or zero-width text in the source or reason | low | reject | Needs a crafted request, saves nothing harmful, and every typed field in the console behaves alike. |
| Edge | A test clock moved back hits the one-a-day constraint | low | reject | Time does not run backwards in production; nothing is saved. |
| Edge | A seed that fails half way is not completed on a second run | low | reject | Test databases are made afresh. |
| Edge | A failed fork is reported unclearly | low | reject | Test code only. |
| Edge | An identical second notice is not announced | low | reject | The off button's reason is read with it, and every console page shares this pattern. |

## Design Notes

The page states only the rules that hold today: 3%, 10%, "change it when the market has moved more than ₦5", and reconfirm each business day. The ₦5 rule is words only; nothing checks it.

## Verification

Never run `migrate:fresh`, `db:wipe` or a seeder against the `integrator` database, which holds the owner's data. `--env=testing` does not protect it. Pass `-e DB_DATABASE=integrator_a11y` to `docker compose run`.

**Commands:**
- `docker compose run --rm --no-deps -T app php artisan test --parallel --processes=4 --testsuite=Unit,Feature,Modules,Flows` -- expected: all pass
- `docker compose run --rm --no-deps -T app php artisan test --testsuite=Architecture` -- expected: all pass; run it alone, because it plants files under `app/`
- `docker compose run --rm --no-deps -T app sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress --memory-limit=1G'` -- expected: clean
- `npm run lint`, `npm run typecheck`, `npm test`, `npm run build` -- expected: clean
- Playwright on `integrator_a11y` with a queue worker and opcache on -- expected: all pass
