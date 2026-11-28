---
title: 'Operations creates and edits a Product'
type: 'feature'
created: '2026-11-21'
status: 'done'
baseline_commit: 'a1ce87528b98381e06b3d2f41d195f8758cf501d'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** The Catalogue has Ranges and Suppliers but no Products, so nothing can be priced, stocked or sold (FR-12). Ranges also cannot yet refuse retirement for the Products they hold, and Suppliers show 0 Products.

**Approach:** Add Products to Catalogue. Operations or Admin create one as a draft, then fill in its five sections on a full-page form and enter a Supplier Cost per Supplier. Every write goes through an audited Action. Nothing typed is lost, and errors are listed at the top and beside each field. The Platform Markup and Active Supplier are shown read-only as Admin's.

## Boundaries & Constraints

**Always:**
- A Product is saved as Draft. Saving needs only a SKU, a name and an active Product Range. Every other field may be empty while it is a draft, and is marked "needed" or "Optional" in words. Story 2.4 decides what going live needs.
- A SKU is unique regardless of case. It is refused with a link to the Product that holds it. Once saved it never changes: the Action refuses a change, and so does a database trigger.
- The four returnability flags (special order, end-of-life, refurbished or demonstration, software or licence) and "Is it serialised?" are Yes, No or unanswered, with nothing preselected. Warranty Period is a whole number of months or an explicit "None", never both. The serial format is optional. A compliance reference is marked "needed for this range" when the range's compliance flag is not None.
- Measures: a unit of measure, a pack size (a whole number of 1 or more), weight in kg (to 3 dp) and length, width and height in cm (to 1 dp). Each must be above zero when given. A dead-on-arrival window, when given, is 1 to 9999 days.
- A Supplier Cost belongs to one Product and one recorded Supplier, in USD, `numeric(14,4)`. It must be above zero, and the Action and a CHECK both enforce this. Setting it stamps the date it was set, from the Clock. The latest cost per Supplier is the current one, and changes are audited.
- Product writes take `LockProductRange` on the range a Product is added to, and on both ranges when it moves. A retired range takes no new Products. `ProductRanges::productCount` and `Suppliers::productCount` read real counts: the Products in a range, and the Products a Supplier has a cost for.
- Operations and Admin create and edit. Finance views. No Product Action accepts a markup or an Active Supplier, and an attempt to pass one is refused.
- A failed save keeps every typed value on the page. The page's fields carry the existing console session-draft hook (`resources/console/session.ts`), so a session that ends keeps them.
- Follow ADR 0002.

**Decisions (owner, 21 November 2026):**
- Saving a draft Product needs no reason. A Supplier Cost's first value needs none, and every later change to it needs a written reason, stored in the audit row and shown in History. Story 2.4 adds reasons for edits to live Products.
- "Stock and content" holds the description and the Lead Time, a whole number of days of 0 or more, for now. Stories 2.5 and 2.13 add images and stock to it.
- The Products list is plain: SKU, Product, Range, Status and Active supplier, with "Add a product". Story 2.4 adds chips and search.
- One spec covers the story. The owner accepted the size, about 2,800 tokens.

**Never:**
- No going live, discontinuing, quarantine, "Before it can go live" checklist, list chips or search (Story 2.4). No images or stock (2.5, 2.13). No setting the Active Supplier (2.4, 2.16). No price shown (2.10).
- No Money type yet: the cost is a validated decimal string, as `Percentage` is.
- No Supplier Cost or Supplier name on any Integrator surface.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Create | SKU, name, active range | Draft saved and audited | A missing SKU, name or range is listed at the top and beside its field |
| Duplicate SKU | "cam-0415" when "CAM-0415" exists | Nothing saved | "CAM-0415 is already used by 8MP PoE bullet camera." with a link |
| Change SKU | An edit with a new SKU | Refused, and the SKU is unchanged | "A SKU cannot change once saved." |
| Warranty | 24 months and None ticked | Refused | Beside Warranty Period, in words |
| Supplier Cost | USD 55.00 for Northgate | Stored as 55.0000 with today's date and audited | 0 or below: "A Supplier Cost must be above zero." |
| Retired range | A Product added to or moved into it | Refused | Words beside Range |
| Retire a range with Products | A range holding 3 | Refused | "Move its 3 Products to another range first." |
| Locked values | Operations passes a markup or an Active Supplier | Refused, nothing saved | In words |
| Save fails | Any refusal | Every typed value stays on the page | Errors at the top and beside each field |

</frozen-after-approval>

## Code Map

- `app/Modules/Catalogue/Actions/SupplierAction.php` -- the model for a `ProductAction` base: `lockActor()`, `details()`/`detail()` with the `DETAILS` rule table (kinds, max lengths, the Unicode-aware `trimmed()`), `reason()`, and `saveWithReason`-style audit. `InvalidSupplierDetails` maps to field errors.
- `app/Modules/Catalogue/Locks/LockProductRange.php` + `Shared/Locks/LockOrder.php:14` -- add a `product` root after `onboarding_setting`. Take range locks before the product lock, in root order.
- `app/Modules/Catalogue/Queries/ProductRanges.php:46` and `Queries/Suppliers.php:115` -- the `productCount` stubs to make real. `Actions/RetireProductRange.php:40` already refuses on a count above 0. Add its Action-level test (deferred-work.md, spec 2.1).
- `app/Modules/Catalogue/Models/RangeCompliance.php` -- `None`, `NccTypeApproval`, `Soncap`. Use it for "needed for this range". The hint is the case's label.
- `app/Modules/Pricing/Queries/PricingRules.php` `markupFor($rangeId)` -- the read-only markup ("25%, from IP cameras"). Catalogue may call this public Query.
- `app/Modules/Pricing/Actions/Percentage.php` -- the model for a `UsdAmount` parser (string in, `numeric(14,4)` string out, no floats).
- `app/Modules/Catalogue/Filament/SuppliersPage.php`, `SupplierPage.php`, `ManagesSuppliers.php` -- page registration in `CatalogueServiceProvider`, `mayCall()`, `attempt()` (refusals as field errors or `say()`), History, and the Admin-only line pattern. No full-page Filament form exists yet: the Product page is a `Page` with an `InteractsWithSchemas` form inside `#fi-main-content`, so `session.ts` (`collectDraft`, prefix `console-draft:{member}:{path}`) covers it. Fields that must not be drafted take `data-no-draft`.
- `app/Modules/Staff/Filament/views/session-banner.blade.php` -- the session warning that already promises a draft. Reuse it, don't change it.
- Error summary: none exists. Add a Shared Blade component (`<x-shared::error-summary>`) listing each error as a link to its field, focused after a failed save. It is reused later by the deferred dialog work.
- `_bmad-output/planning-artifacts/ux-designs/ux-integrator-2026-10-07/mockups/console/flow-uj6-step17-console-catalogue-stock.html` l.205-310 -- the list's columns and the form: the header "SKU · name", the "Draft" chip, section tabs, field labels and hints ("Is it serialised?", "needed, or None", "30 days usual", "needed for this range"), and the Supplier Costs table (Supplier | Cost | Set on | Active). Show "Admin sets this" as text with no padlock (UX-DR29). Leave out "Make it active" and the checklist.
- `database/factories/` -- add `ProductFactory` and a `products` scenario (a draft with gaps, a complete one with two Supplier Costs), the CI seed line and the `console.spec.ts` header. `ForeignKeysTest`: Products → ranges and Supplier Costs → products and suppliers, all `restrictOnDelete`. Update `FrameworkTablesTest`, `ConsolePanelCapabilitiesTest` and the rollback `--step` in `StaffAccountsFlowTest`.

## Tasks & Acceptance

**Execution:**
- [x] `app/Modules/Shared/Locks/LockOrder.php` + `app/Modules/Catalogue/Database/Migrations/` -- `products` (UUIDv7, the fields above, a unique `upper(sku)`, the SKU-immutable trigger, CHECKs) and `supplier_costs` (product, supplier, `cost_usd numeric(14,4)` > 0, `set_on`, a unique pair). Add the lock root.
- [x] `app/Modules/Catalogue/` -- models, `ProductStatus` (draft only, plus `edit`; 2.4 adds moves), `LockProduct`, the Actions `CreateProduct`, `EditProduct` and `SetSupplierCost`, a `Products` Query (list rows, one Product with its costs, the markup and Active Supplier read-only), the real `productCount`s, the capabilities `catalogue.products.view` (Finance, Operations) and `catalogue.products.record` (Operations), and tests for every I/O row.
- [x] `app/Modules/Shared/Filament/` + `app/Modules/Catalogue/Filament/` -- the error summary, the Products list, and the Product page with its five sections, the Supplier Costs table and its "Set a cost…" dialog, the read-only markup and Active Supplier, and History.
- [x] `database/factories/` + `tests/Accessibility/console.spec.ts` + `.github/workflows/ci.yml` -- the `products` scenario, and an a11y test of the list and the form as Operations: labels, "needed" and "Optional" in words, the error summary after a failed save, 200% zoom, and a draft restored after the session ends.

**Acceptance Criteria:**
- Given a keyboard or screen-reader user on the Product form, when a save fails, then focus moves to the error summary, each error links to its field, and the same words are beside the field.
- Given Operations on a Product, when it is viewed, then the Platform Markup ("25%, from IP cameras") and the Active Supplier ("None yet") are shown as text with "Admin sets this", with no control to change them.
- Given the full architecture suite, when it runs, then no module imports another's internals, and every new page and Action declares its capability.

## Implementation Notes

## Spec Change Log

## Review Triage Log

Pass 1: Blind Hunter (BH), Edge Case Hunter (EC), Verification Gap (VG). The edge-case layer was resumed after a session restart.

| # | Layer | Finding | Verdict | Evidence | Route |
|---|---|---|---|---|---|
| 1 | EC | A concurrent move can be undone by a stale form, outside the range locks | medium | `EditProduct` computes `$moves` from the unlocked `$before`. If the Product moved to C meanwhile and the form re-sends A, the save moves it C→A with neither range locked and no retired check. | patch |
| 2 | VG | Nothing proves Product writes hold the range lock | medium | Pre-verified: deleting `LockProductRange` from `CreateProduct` or `EditProduct` fails no test. The retire refusal depends on that lock. | patch |
| 3 | BH | `guardingSku`'s surviving-holder branch is untested | medium | Only the rolled-back race is tested. | patch |
| 4 | BH, VG | Two page tests claim more than they check (no-capability refusal; Operations and the cost dialog) | medium | Pre-verified: only the 404s and Finance are asserted. | patch |
| 5 | VG | The live "needed for this range" label on the Add page is untested | medium | Pre-verified: it is asserted only on a saved Product. | patch |
| 6 | EC | `facts(null)` throws a TypeError if `canRecord` turns false on `/products/new` | low | Reached only by a role change mid-session. The fix is a direct guard on a null value. | patch |
| 7 | BH | The error summary's `aria-labelledby` is on a role-less `div` | low | ARIA 1.2 does not name generic elements. The fix adds one attribute. | patch |
| 8 | BH | The pack size CHECK has no upper bound, and length, width and height at zero are untested | low | `pack_size >= 1` against the Action's 99999. The fix is a direct correction to an unshipped migration. | patch |
| 9 | BH | Decimals come back padded ("1.850 kg") | low | `numeric` scale is echoed. Staff see it on every Product. The fix is a direct formatting change. | patch |
| 10 | BH | Foreign keys have no indexes | low | Ranges and Suppliers are never deleted, and the counts run on small tables. | reject |
| 11 | BH | One measures CHECK covers four columns | low | The Action names the field. A raw write failing is loud either way. | reject |
| 12 | BH, EC | The Supplier Cost reason has no length cap | low | Same as every reason since Epic 1 (2.2 finding 14). | reject |
| 13 | BH, EC | `SetSupplierCost` reports one error at a time | low | The dialog has three fields. Collecting errors adds branches. | reject |
| 14 | BH | The cost dialog does not show a Supplier's current cost before submit | low | The Supplier Costs table beside the button lists them. The dialog change is new UI. | reject |
| 15 | BH | Pages re-read the record several times per render, and the list is not paged | low | Launch has hundreds of Products at most, and Story 2.4 reworks the list. | reject |
| 16 | BH | Queries read the Action's rule tables | low | Same module, so AD-2 is untouched (2.2 finding 21). | reject |
| 17 | BH | A concurrent range move reuses the status refusal, and that branch is untested | low | The words are correct. Finding 1's fix brings that branch under a test. | reject |
| 18 | BH | "Set the cost from the Supplier to ." when `costFrom()` is null | false | The line runs only after `SetSupplierCost` returns, so the row exists. | reject |
| 19 | BH | Finance's read-only view never says a reference is "needed" | low | Finance cannot act on it, and the label is still shown. | reject |
| 20 | BH | The scenario cannot recover from a half-finished run | low | The same holds for every scenario (2.2 finding 22). | reject |
| 21 | BH | The spec and sprint status disagree | false | That is the workflow's order (2.2 finding 20). | reject |
| 22 | EC | The edit form re-sends every stale field, so the last save wins | low | Same as Suppliers (2.2 finding 12). | reject |
| 23 | EC | A Supplier Cost's Supplier is read unlocked, with no status check | low | No Supplier state forbids costs in 2.3, and Suppliers are never deleted. | reject |
| 24 | EC | The SKU index name is parsed from the Postgres message text | low | Laravel's own parsing, as in 2.1 and 2.2. The server runs English messages. | reject |
| 25 | VG | Nothing pins Products above Suppliers in the rail | low | `navigationSort` 10 against 20, and a misorder is visible at once. | reject |

## Verification

**Commands:**
- `docker compose run --rm --no-deps -T app sh -c 'php artisan config:clear -q; php artisan test'` -- expected: all pass
- `vendor/bin/pint --test` and `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` -- expected: clean
- `npm run lint`, `npm run typecheck`, then the Playwright suite on a freshly seeded `integrator_a11y` database -- expected: all pass
- Never run `migrate:fresh` or any seeding against the `integrator` database (the owner's dev data). Use `integrator_a11y` for the a11y suite.
  `--env=testing` does not reach the test database here: there is no `.env.testing`, so it still reads `.env` (`integrator`). Pass `-e DB_DATABASE=...` to `docker compose run` instead. Review pass 1 broke this rule and wiped `integrator`.

**Verified (after review pass 1):** 634 PHP tests pass (2,521 assertions). Pint and PHPStan are clean. `npm run lint` and `npm run typecheck` pass. All 23 accessibility tests pass against a freshly seeded `integrator_a11y`: 22 in the full run, and the Products test in a rerun. In the full run it had timed out, because the PC slept during the run.
