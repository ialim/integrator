---
title: 'Selling Prices computed to the kobo'
type: 'feature'
created: '2026-12-27'
status: 'done'
baseline_commit: 'c085fc59a79b11767c8885f8f5adb60dfcbd2d2b'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** Costs, markups, the margin floor and the Platform Rate are all kept, but nothing turns them into a price. Without one formula and one rounding rule, a screen, a document and a ledger will disagree by a kobo.

**Approach:** Pricing gets the one unit-price formula, on a new Shared Money type that rounds once. Staff see each Product's price on its page. The VAT rate becomes a setting that only changes with a second person's agreement.

## Boundaries & Constraints

**Always:**
- Before VAT, a unit in US dollars is Supplier Cost × the larger of (1 + markup) × (1 − discount) and (1 + margin floor). Times (1 + VAT) and the Platform Rate, it is the Selling Price in naira.
- Decimal arithmetic at full precision, never a float. The Selling Price is rounded half-up to the kobo once. A line is that unit × a whole quantity of 1 or more. The VAT shown for a unit is its Selling Price less its price before VAT, each rounded from full precision.
- Money lives in Shared: naira to 2 decimals, dollars to 4, and in JSON `{"amount": "<decimal string>", "currency": "NGN"|"USD"}`. Two currencies are never added. Only Pricing multiplies, divides or takes a percentage of it.
- A price is worked out when it is read, from the cost, markup, floor, VAT and rate in force then. Nothing computed is stored. A new rate, markup, floor or VAT rate changes every price at once.
- The price uses the Active Supplier's cost and the Product Range's markup. A discount of 100% or more, or below zero, is refused.
- The Product page shows the Wholesale Price (cost × (1 + markup)) labelled USD, and the base-tier Selling Price in naira with "VAT included". Where the floor sets the price, it says so. Where a price cannot be worked out, it says what is missing. All staff who open the page see both. No Integrator surface shows either.
- The VAT rate starts at 7.5%, from 0 to 100 inclusive, kept to 4 decimals. Only an Admin asks to change it, with a reason. It changes only inside Approve, by somebody else. One change waits at a time, and it reuses 2.8's decline, withdraw, lapse and audit.

**Decisions (owner, 27 December 2026):**
- A Finance member or another Admin approves a VAT rate change.
- It waits 7 days, then lapses.
- It applies as soon as it is approved.
- A waiting Platform Rate or VAT change shows what up to three real Products cost now and after, base tier, VAT included: of those on sale with a price, the cheapest, the middle one and the dearest. With none, it says so. It shows only while the request waits, worked out from what is in force when read.

**Never:**
- No tier or Back-order Discount rules, `QuoteLines`, snapshot, VAT split, repricing or fees (2.11). No markup override, markup preview or floor check on saving (2.12).
- No price column in any table, no API endpoint, no blocking on an old rate.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Plain unit | USD 100, 25%, no discount, VAT 7.5%, rate 1,330 | ₦166,250.00 before VAT, ₦12,468.75 VAT, ₦178,718.75; 1,000 of them ₦178,718,750.00 | N/A |
| Rounding once | ₦12.345 before VAT | ₦13.27 a unit; 7 of them ₦92.89 | N/A |
| Discounted unit | USD 45, 25%, 2% off, same rate and VAT | ₦78,814.97 | N/A |
| Below the floor | Markup 5%, or a discount past the headroom, with the floor at 8% | Priced at cost × 1.08, and the page says the floor sets it | N/A |
| Bad input | Discount of 100 or more or below 0, VAT outside 0 to 100, quantity below 1, cost or rate of zero | No price | Refused in words |
| Nothing to price from | No Platform Rate, no Active Supplier or no cost from it | Page works and names what is missing | N/A |
| New rate, cost or markup | Saved, then the Product page is opened | The new price, with nothing recomputed in the background | N/A |
| Ask for VAT | Admin enters 10 and a reason | One waiting request; the VAT rate and prices unchanged | N/A |
| Bad VAT | −1, 100.01, letters, the rate in force, no reason | Nothing saved | Refused beside its field |
| Ask twice | A request waits | One request | Refused, naming who asked and when |
| Approve VAT | The second person | In force at once, audited naming both, prices follow | N/A |
| Wrong approver | The requester, or Operations | Nothing changed | Server refuses, naming who can |
| Preview | A waiting rate or VAT change, with 0, 1 or many Products on sale | None, one or three rows of now and after | N/A |
| Decline, withdraw, lapse, two at once | As in 2.8 | VAT unchanged, or the first decision wins | As in 2.8 |

</frozen-after-approval>

## Code Map

- `docker/php/Dockerfile` l.19 -- bcmath is installed; PHP 8.4's `BcMath\Number` is available.
- `app/Modules/Shared/Formats/Format.php` -- naira in words from kobo; dollars are written by Catalogue's `UsdAmount`.
- `app/Modules/Pricing/Actions/{Naira,Percentage,RateMove}.php` -- rate in kobo, typed percentages; keep them.
- `app/Modules/Pricing/Queries/{PricingRules,RulePercent,PlatformRates}.php`, `Models/PricingSetting.php`, migration `2026_11_19_000200*` -- the settings table, whose check allows only `margin_floor`.
- `app/Modules/Pricing/Actions/{SetMarginFloor,PricingRuleAction,RequestPlatformRateChange,ApprovePlatformRateChange}.php`, `Approvals/PlatformRateChange.php`, `Locks/LockPricingSetting.php`, migration `2026_12_26_000400*` -- the pattern for a setting and for a two-person change; both people locked before the setting.
- `app/Modules/Pricing/Filament/{PricingAndRules,ManagesPricingRules}.php`, `views/pricing-and-rules.blade.php` -- the VAT section goes under the floor.
- `app/Modules/Catalogue/Queries/{Products,ProductRecord,SupplierCostRow}.php`, `Filament/views/product.blade.php` l.143 -- where the price joins "Lifecycle and cost". Catalogue already reads Pricing's queries.
- `app/Modules/Shared/Approvals/ChangeWords.php`, `app/Modules/Staff/Filament/views/approvals.blade.php` -- a request's words; an optional before-and-after table is new; the rate change of 2.8 gains it.
- `tests/Architecture/{ClockOnlyTest.php,Support/,Fixtures/}` -- the scanner pattern: fixtures, exact lines, and a case planted in a real module.

## Tasks & Acceptance

**Execution:**
- [x] `app/Modules/Shared/Money/` -- Money and its currency: exact values, one half-up rounding, add, compare, JSON, words -- AD-6.
- [x] `app/Modules/Pricing/` -- the formula as one pure class with its inputs and its result; a query that prices Products from what is in force, or says what is missing.
- [x] `app/Modules/Pricing/` -- the VAT setting and its database checks, Request and Approve Actions, the kind's words, capabilities, and the section on Pricing and rules with its waiting, refused and History states.
- [x] `app/Modules/Catalogue/` -- the two prices on the Product page; a query giving Pricing the Products on sale with their range and Active Supplier's cost.
- [x] `app/Modules/Shared/`, `app/Modules/Staff/`, `app/Modules/Pricing/` -- the before-and-after preview on a waiting rate or VAT change.
- [x] `tests/Architecture/` -- money arithmetic outside Pricing fails the build: decimal functions, multiplying or dividing money, and the same inside SQL -- AD-7.
- [x] `tests/`, `database/factories/` -- each vector as a named test; every matrix row; random inputs against the floor and unit × quantity; a race; a seeded waiting VAT request; the visibility suite; accessibility of the new parts.

**Acceptance Criteria:**
- Given any valid inputs, when Pricing computes a price, then before VAT it is never below Supplier Cost × (1 + the floor).
- Given a module other than Pricing, when it multiplies, divides or takes a percentage of money, then the architecture test names the file and line.
- Given a keyboard, screen-reader or 200% zoom user, when they read a price or change the VAT rate, then amounts, currency and "VAT included" are read in words and every step works.

## Implementation Notes

- The formula is `Pricing/Formulas/UnitPriceFormula` (private to Pricing). Catalogue reads `Pricing/Queries/ProductPrices`; Pricing reads `Catalogue/Queries/ProductsOnSale`.
- `ChangeWords` takes the before-and-after table as a closure, so lists and audit titles never work out a price. The table shows on the Approvals page, and in the waiting panels of the Platform Rate and Pricing and rules pages.
- With two Products on sale the table has two rows. With an even number, the middle one is the lower middle. Equal prices go by SKU.
- The new migration adds the VAT rate's row, so the Product and Pricing and rules pages need `php artisan migrate` first.
- PHP carries no unit, so the money arithmetic scanner knows money by its name, by the `Money` type, and by assignment within one method. An amount under a name that says nothing of money is not caught.

## Spec Change Log

## Review Triage Log

| # | Finding | Verdict | Route | Evidence |
|---|---|---|---|---|
| Blind 1 | `composer.json` does not require ext-bcmath | medium | patch | It lists only php and four packages. A host without bcmath installs, then every price fails. |
| Blind 2 | The refused VAT panel can stay for years | low | patch | `refusedVatRequest()` ends only on a VAT change, which may not come for years. One age condition fixes it. |
| Blind 3 | `PriceBasis` says it is read at one moment | low | patch | Four separate reads. The harm is a mixed figure for one page view, but 2.11 could rely on the words, so the docblock is corrected. |
| Blind 4 | The preview prices the whole catalogue on each render | low | reject | True, but timed: 10,000 Products priced and sorted in 111 ms, against a design scale of 5,000 (NFR-1). |
| Blind 5 | `ProductsOnSale` reads costs of Products not on sale | low | patch | The cost query has no status filter. Two conditions fix it. |
| Blind 6 | Scanner lacks percent, tax and plural words | medium | patch | Absent from `MONEY_WORDS`, so `$total * $percent / 100` passes against the third acceptance criterion. |
| Blind 7 | Scanner misses number_format and Money properties | medium | patch | A `Money`-typed property read in another method is not money to it. number_format neither multiplies nor divides, and the only uses are on counts and file sizes, so that half is left. |
| Blind 8 | The change time is told from updated_at | low | reject | Only `ApproveVatRateChange` writes that row, and Actions are the only writers (AD-1). |
| Blind 9 | Rollback leaves requests whose rows are gone | low | reject | Real only when this migration alone is rolled back with requests kept, then run again. Unlikely, and the fix adds a guard. |
| Blind 10 | The VAT hint says like 25 | low | reject | The field's own help beside it says like 7.5. The fix adds a parameter for wording. |
| Blind 11 | Typing is lost when another request already waits | low | reject | The button is off while one waits, so it needs two Admins with the dialog open at once. As in 2.8. |
| Blind 12 | Price now shows on Products not for sale | low | reject | The page shows the Product's state above it, only staff read it, and a draft's price is what they need before going live. |
| Blind 13 | The no-stored-price test's pattern is narrow | low | patch | A column named `selling_ngn` or `vat_amount` would pass. Widening the pattern is direct. |
| Blind 14a | No test gives ApproveVatRateChange another kind's request | low | patch | `RecordApproval` refuses it, but nothing shows it for VAT. One test. |
| Blind 14b | The Platform Rate page's preview is not asserted | medium | patch | Same as Gap 1. |
| Blind 14c | Two waiting changes ignore each other's preview | false | reject | Each preview is worked out from what is in force when read, as decided. Once one is approved, the other shows it. |
| Gap 1 | The Platform Rate page's preview is not asserted | medium | patch | As filed: deleting the line leaves every test green. |
| Gap 2 | The lapsed VAT panel is never rendered | medium | patch | As filed: only the declined case is tested on the page. |
| Gap 3 | A withdrawal decided meanwhile has no page test | medium | patch | As filed: the refusal arm is never run. |
| Gap 4 | CI's rule list omits AD-7 | medium | patch | As filed: seven of eight fixture-backed rules are listed. |
| Edge 1 | SQL split separates money from its operator | medium | patch | Commas split inside parentheses, so `coalesce(unit_price, 0) * quantity` passes. |
| Edge 2 | Generated columns are not read as SQL | medium | patch | `storedAs` and `virtualAs` are not in `RAW_METHODS`. |
| Edge 3 | Bare percent with a bare total | medium | patch | Same as Blind 6. |
| Edge 4 | Names bound by foreach are not followed | medium | patch | Only parameters and plain assignments are tracked. |
| Edge 5 | Single-quoted bound attributes are not read | low | patch | The pattern takes double quotes only. One more pattern. |
| Edge 6 | Rollback leaves orphaned requests | low | reject | Same as Blind 9. |
| Edge 7 | The preview prices the whole catalogue | low | reject | Same as Blind 4. |
| Edge 8 | The rounded price before VAT can sit under the floor | false | reject | By design: the floor is judged on the exact figure, which the formula and the random test hold. |
| Edge 9 | A green build is taken as proof of AD-7 | medium | patch | Same cause as Edge 1 to 5 and Blind 6 and 7. |

## Design Notes

- `max((1 + markup)(1 − discount), 1 + floor)` is compared at full precision, before any rounding. Rounding a price before VAT may land a fraction of a kobo under the floor; the rule is judged on the exact figure.
- The Wholesale Price on the page is for reading only, to 4 decimals at most. Nothing is computed from it.

## Verification

Never run `migrate:fresh`, `db:wipe` or a seeder against the `integrator` database, which holds the owner's data. `--env=testing` does not protect it. Pass `-e DB_DATABASE=integrator_a11y` to `docker compose run`.

**Commands:**
- `docker compose run --rm --no-deps -T app php artisan test --parallel --processes=4 --testsuite=Unit,Feature,Modules,Flows` -- expected: all pass
- `docker compose run --rm --no-deps -T app php artisan test --testsuite=Architecture` -- expected: all pass; run it alone, because it plants files under `app/`
- `docker compose run --rm --no-deps -T app sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress --memory-limit=1G'` -- expected: clean
- `npm run lint`, `npm run typecheck`, `npm test`, `npm run build` -- expected: clean
- Playwright on `integrator_a11y` with a queue worker, opcache on and a throwaway `SUPPLIER_BANK_DETAILS_KEY` -- expected: all pass
