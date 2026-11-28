---
title: 'A Product goes live, and leaves'
type: 'feature'
created: '2026-11-28'
status: 'done'
baseline_commit: 'eeb9509caad13ae10df99f1de5caea62a2e3e09f'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** Every Product stays a draft forever. Nothing says what it still lacks, nobody can give it its first Active Supplier, make it active, discontinue or quarantine it, and the Products list cannot be filtered or searched (FR-12, FR-14, AD-17).

**Approach:** Add a "Before it can go live" checklist to the Product page, reusing Story 2.2's Shared checklist component, and gate "Make it active" on it. Let an Admin set a draft's first Active Supplier. Add the lifecycle moves draft → active → discontinued through the declared status table, and a quarantine flag, each audited with a reason. Give the list its chips and a `pg_trgm` search.

## Boundaries & Constraints

**Always:**
- The checklist lines, in this order:
  - a Product Range;
  - a serialised answer;
  - a Warranty Period or "None";
  - all four returnability answers;
  - a compliance reference, where the range's compliance flag is not None;
  - an Active Supplier with a Supplier Cost above zero.

  Each shows Clear or Needs action, in words. Documentation is never a line. The checklist is a Catalogue Query, and "Make it active" re-reads it under lock.
- "Make it active" is always visible on a draft. While any line needs action it is dashed and off, with the reason beside it naming the lines, the Story 2.2 pattern. A forced call is refused in words.
- Only an Admin sets the first Active Supplier, and only on a Product that has none. Only Suppliers that are approved and have a Supplier Cost above zero on that Product are offered, and the Action refuses any other. Locks run in root order: supplier, then product. Switching it later is Story 2.16.
- Lifecycle moves go only through `ProductStatus::moves()`, and only the moves the table allows from the current state are offered. Each move is audited. Make it active needs no reason. Discontinue, setting quarantine and clearing quarantine each need one.
- Quarantine is a flag on an active Product, not a state. Setting or clearing it is audited with a reason.
- Editing an active Product needs a reason (Story 2.3's decision). Clearing a field that a checklist line depends on is refused, and the refusal names the line.
- The list chips are All, Needs attention, Drafts and Discontinued, with counts. Rows show SKU, name, brand, model, lifecycle in words and the Active Supplier.
- Search uses PostgreSQL `pg_trgm` over SKU, name, brand and model, through a migration that enables the extension and adds trigram indexes. An exact or near SKU or model match ranks first, and a one-letter typo still finds the Product.
- Operations and Admin make active, discontinue and quarantine. Finance views. The server refuses every out-of-role Action.
- Follow ADR 0002.

**Decisions (owner, 28 November 2026):**
- Discontinued is final. No move leaves it, and a replacement is a new Product with a new SKU.
- "Needs attention" holds quarantined Products only. A draft's row shows its checklist progress ("4 of 6 clear") under Drafts.
- One spec covers the story. The owner accepted the size, about 2,400 tokens.

**Never:**
- No switching or removing an Active Supplier (2.16). No price shown (2.10). No stock, images or documents (2.5, 2.6, 2.13).
- No Integrator surface yet. "On sale" is not computed here beyond lifecycle and quarantine.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Gaps | A draft missing its warranty and an Active Supplier | Checklist "4 of 6 clear". "Make it active" dashed, with "Off because 2 lines need action: …" | A forced call is refused in words |
| First Active Supplier | Admin picks an approved Supplier with a cost of 55.00 | Set and audited | A Supplier that is not approved, or has no cost, is refused in words |
| Go live | Every line Clear | Draft → Active, audited | N/A |
| Discontinue | An active Product, with a reason | Active → Discontinued, audited | An empty reason is refused beside the field |
| Quarantine | An active Product, set with a reason, then cleared with a reason | The flag is on, then off, both audited | Not offered on a draft or a discontinued Product |
| Edit a live Product | Clears its Warranty Period | Refused | "An active Product needs its Warranty Period." |
| Search | "CAM-0145" when CAM-0415 exists | CAM-0415 is first | No match: "No Products match …" |
| Other roles | Finance makes a Product active, or Operations sets an Active Supplier | Refused, nothing saved | Capability refusal naming who can |

</frozen-after-approval>

## Code Map

- `app/Modules/Catalogue/StatusTables/ProductStatus.php` -- holds only Draft and `edit` today. Add Active and Discontinued, the moves `activate`, `discontinue` and `edit` (from Draft and from Active, each to itself), and labels.
- `app/Modules/Catalogue/Actions/ProductAction.php`, `EditProduct.php` -- the base (lockActor, details, `refuseIfAny`, `guardingSku`) and the edit to extend with the live-Product reason and the checklist-field refusal. Use `SupplierChecklist`-style rules for a new `Queries/ProductGoLive` (the lines) alongside `Queries/Products`.
- `app/Modules/Catalogue/Actions/SupplierApprovalAction.php` -- the model for re-reading a checklist under lock before a move.
- `app/Modules/Catalogue/Locks/LockSupplier.php`, `LockProduct.php`, `Shared/Locks/LockOrder.php` -- the supplier root ranks before product.
- `app/Modules/Catalogue/Queries/Suppliers.php` -- a Supplier's status (approved), for the Active Supplier picker. Supplier Costs come from `Products` (`SupplierCostRow`).
- `app/Modules/Shared/Filament/views/components/checklist.blade.php` and `filter-chips.blade.php` -- reuse both unchanged, as Story 2.2's `SupplierPage` and `SuppliersPage` use them.
- `app/Modules/Catalogue/Filament/ProductPage.php`, `ProductsPage.php`, views `product.blade.php` and `products.blade.php` -- add the checklist panel, the lifecycle buttons with their reason dialogs, the Admin's "Set the Active Supplier…" dialog, and the list's chips, search box and columns.
- `app/Modules/Catalogue/Database/Migrations/` -- a new migration: `quarantined` (boolean, default false), `quarantine_reason`, a CHECK that only an active Product is quarantined, a status CHECK covering the three states, `CREATE EXTENSION IF NOT EXISTS pg_trgm`, and GIN trigram indexes on `sku`, `name`, `brand` and `model`.
- `database/factories/Catalogue/ProductsScenario.php` -- extend it to one draft with gaps, one active Product with an Active Supplier, one quarantined and one discontinued, through ActionFactories.
- `tests/Accessibility/console.spec.ts` -- extend the Products test: the checklist read in words, the off button's reason focusable, a reason dialog, the chips and search, at 200% zoom.

## Tasks & Acceptance

**Execution:**
- [x] `app/Modules/Catalogue/Database/Migrations/` + `StatusTables/ProductStatus.php` -- the migration and the status table.
- [x] `app/Modules/Catalogue/` -- `ProductGoLive` Query; Actions `SetFirstActiveSupplier`, `MakeProductActive`, `DiscontinueProduct`, `QuarantineProduct` and `ReleaseFromQuarantine`; `EditProduct`'s live rules; the capabilities `catalogue.products.lifecycle` (Operations) and `catalogue.products.active_supplier` (Admin only); the `Products` list Query with chips and trigram search; tests for every I/O row.
- [x] `app/Modules/Catalogue/Filament/` -- the Product page panel and dialogs, and the list's chips and search.
- [x] `database/factories/` + `tests/Accessibility/console.spec.ts` -- the scenario and the a11y test.

**Acceptance Criteria:**
- Given a screen-reader user on a draft, when they reach the checklist, then each line is read with its status in words, and the reason beside the off "Make it active" is focusable and read.
- Given a Product page, when its lifecycle buttons are drawn, then only the moves `ProductStatus::moves()` allows from its state are offered, and the server refuses any other.
- Given the full architecture suite, when it runs, then no module imports another's internals, and every new page and Action declares its capability.

## Implementation Notes

## Spec Change Log

## Review Triage Log

Pass 1 (Blind Hunter BH, Edge Case Hunter ECH, Verification Gap VG):

| # | Source | Finding | Verdict | Evidence | Route |
|---|--------|---------|---------|----------|-------|
| 1 | VG, BH, ECH | The DB-constraint rows "a quarantine without a reason" and "active with no warranty" fail on the Active Supplier clause, so their own clauses go untested | medium | `completeDraft()` sets no `active_supplier_id`; `products_live_check` rejects both rows before the named clause matters | patch |
| 2 | VG | MakeProductActive's range lock and "moved to another range" refusal are untested | medium | Only the SetFirstActiveSupplier test asserts locks; grep finds no LockProductRange assertion for MakeProductActive | patch |
| 3 | VG | The list subheading counts are unasserted | low | No test matches the subheading words; one assertSee closes it | patch |
| 4 | BH, ECH | Discontinued is not final in the database; a raw UPDATE can reopen it | low | True, but Actions are the only writers (AD-2) and every Action refuses through `ProductStatus::moves()`; the fix adds a trigger | reject |
| 5 | BH, ECH (x2) | `EditProduct::keepLiveLines` refuses any edit while any line needs action, not only an edit that clears a field | medium | It evaluates the whole checklist after the edit; a line already at Needs action (e.g. a range's compliance flag set after go-live) blocks every unrelated edit, against "clearing a field ... is refused" | patch |
| 6 | BH | MakeProductActive does not recheck that the Active Supplier is still approved | false | `SupplierStatus::moves()` has no move leaving Approved, so an approved Supplier cannot become unapproved | reject |
| 7 | BH, ECH | Migration `down()` fails half-way once an active or discontinued row exists | medium | It re-adds `CHECK (status IN ('draft'))` with no guard | patch |
| 8 | BH | Search is unbounded and recounts the chips several times a render | low | The GIN trigram indexes serve both `%` and ILIKE; the unsearched list is unpaged too; extra COUNTs are cheap at this size | reject |
| 9 | BH | Screen-reader users are not told when search or a chip changes the results | medium | The count is only in the table caption, which is not announced; the spec reads everything in words | patch |
| 10 | BH | "On sale" words and "N of M clear" are computed in two places | low | Both copies give the same words today; the harm is future drift, and the fix is a refactor | reject |
| 11 | BH | A first Supplier Cost on an active Product saves without a reason; a draft's edit keeps a reason a client sent | false | Story 2.3's owner decision makes only costs after the first need a reason; a kept reason on a draft hurts nothing | reject |
| 12 | BH | Quarantine keeps its reason twice in the audit row, and Release shows it cleared | low | `saveWithReason` merges the `quarantine_reason` field diff and the `reason` key; History shows both on every quarantine | patch |
| 13 | BH | The a11y test skips the Set the Active Supplier dialog, the quarantined reason panel and the discontinued page | medium | console.spec.ts opens only the Quarantine dialog; all three are new surfaces of this story | patch |
| 14 | BH | The move table differs from the Code Map (`edit_active`, `release`) and nothing records it | low | The fix is editing this build's spec | reject |
| 15 | BH | MakeProductActive re-reads the checklist from the database, not from the locked instance | false | The read runs in the same transaction after the Product lock, so it sees the locked row | reject |
| 16 | ECH | A reason error targets a field not drawn when the Product went active elsewhere before Save | low | A rare race; the fix adds reload branches | reject |
| 17 | ECH | `?q[]=x` hydrates an array into a string property and returns a 500 | low | Only a hand-made URL reaches it; the fix adds guards | reject |
| 18 | ECH | ProductsScenario stays half-seeded if a later step fails | low | Test seeding on a fresh database; a failure surfaces in the seed command | reject |
| 19 | ECH | Finance sees no "Make it active" on a draft | false | Out-of-role members see the one line instead of buttons (UX-DR29), as in Story 2.2; "always visible" is for those who can act | reject |

## Verification

**Commands:**
- `docker compose run --rm --no-deps -T app sh -c 'php artisan config:clear -q; php artisan test'` -- expected: all pass
- `vendor/bin/pint --test` and `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` -- expected: clean
- `npm run lint`, `npm run typecheck`, then the Playwright suite on a freshly seeded `integrator_a11y` database -- expected: all pass
- Never run `migrate:fresh`, `db:wipe` or any seeding against the `integrator` database (the owner's dev data), and never use `--env=testing` with artisan: there is no `.env.testing`, so it still reads `.env` and hits `integrator`. `php artisan test` resets its own `integrator_test`. For a11y, pass `-e DB_DATABASE=integrator_a11y` to `docker compose run`.
