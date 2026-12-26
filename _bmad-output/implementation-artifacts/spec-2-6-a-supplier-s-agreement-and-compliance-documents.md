---
title: 'A Supplier''s agreement and compliance documents'
type: 'feature'
created: '2026-12-26'
status: 'done'
baseline_commit: '2025e1f63ef82586cba73ca18d93fc1f52c6a2b4'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** Admin approves a Supplier on typed details alone. There is nowhere to keep its signed agreement, certificates and letters, or to see that one has expired (FR-81).

**Approach:** Add a Papers panel to the Supplier page. Operations and Admin upload papers through Story 2.5's staged pipeline. Each paper is versioned private evidence, opened through a short-lived signed URL, and the onboarding checklist gains document items that read them.

## Boundaries & Constraints

**Always:**
- Types: signed supplier agreement, CAC certificate, TIN certificate, SON or NCC certificate, authorised-distributor letter, and Other. The last three need a name. The same type and name, ignoring case, is a new version of the same paper.
- An expiry date is required for a SON or NCC certificate and for a distributor letter, and optional otherwise. The agreement also needs its signed date, today or earlier. A date is a Lagos calendar day. A paper is valid through its expiry day and reads Expired from the next.
- A file is a PDF, JPEG, PNG or HEIC, judged by its bytes. Images lose their metadata, and a HEIC is kept as a JPEG at full size. A PDF is kept byte for byte, because it may be signed. A PDF that is damaged or has a password is refused.
- A version gets its number, and makes the one before it Replaced, only when its checks pass, in one transaction. A refused, stopped or abandoned upload changes nothing on file and leaves nothing in storage.
- Stored papers are never overwritten or deleted. Replaced and Withdrawn versions stay listed, with who and when, and can still be opened.
- Opening a paper checks the capability on the server, then redirects to a signed URL that lasts 5 minutes. No page or log holds that URL.
- A document item is Clear only while a current, unexpired version of its type exists. Withdrawing the current version never brings an older one back.
- Papers never change a Supplier's approval or a Product's sellability.
- Operations and Admin add, replace and withdraw. Finance only opens. The server refuses every out-of-role attempt.
- Each add, promotion, refusal, stop and withdrawal is audited on the Supplier. The audit never holds the file's name.
- Follow ADR 0002. Production promotes nothing until a scan provider is chosen (Story 2.5's decision).

**Decisions (owner, 26 December 2026):**
- The agreement, CAC and TIN items start as required. The SON or NCC certificate and the distributor letter start as optional. Admin can change any of the five.
- A Supplier may hold several SON or NCC certificates, distributor letters and Other papers at once. Each has a name, such as its brand, and its own versions. The item is Clear while at least one is valid. The agreement, CAC and TIN are one per Supplier and have no name.
- A paper may be up to 20 MB.
- One spec covers the story. The owner accepted the size, about 2,700 tokens.

**Never:**
- No warnings, sweep, work items or change of a paper's dates (Story 2.20). Until then a wrong date is put right by uploading a new version.
- No bank details (2.9), no un-withdraw, and no Supplier data on any Integrator surface or API.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| First paper | Operations adds a CAC certificate as a PDF | Sending, Checking, then Current, version 1; its item is Clear | N/A |
| New version | A second CAC certificate passes its checks | Version 2 is Current; version 1 is Replaced, with who and when | Until then version 1 stays Current |
| Second letter | A distributor letter with another name | Both are Current, each at version 1 | No name: refused beside the field |
| Missing date | A SON certificate with no expiry, or an agreement with no signed date | Nothing is sent | Refused beside the field |
| Past expiry | An expiry date before today | Nothing is sent | "This paper has already expired." beside the field |
| Bad file | Wrong type, damaged, blank image, password, too large, or the scan finds something | Refused in one sentence | The current version stays; nothing is kept |
| Scanner down | No verdict after 3 tries | "We could not check this paper", with nothing promoted | Upload again |
| Two at once | Two versions of one paper pass together | Two numbers, one Current: the later to pass | A database constraint allows one Current |
| Expired | The day after its expiry date | Expired in words, and its item Needs action; approval is unchanged | N/A |
| Withdrawn | Operations confirms with a reason | Withdrawn, kept and openable; its item Needs action | No reason: refused beside the field |
| Finance | Opens, then tries to add or withdraw | The file opens; the change is refused | Refusal naming who can |
| Not allowed | Signed out, or another Supplier's paper id | Sign-in, or not found | No URL is given |
| Stopped | Stop during sending or checking | Gone at once | Someone else's upload: not found |

</frozen-after-approval>

## Code Map

- `app/Modules/Shared/Uploads/`, `Shared/Actions/{StartUpload,AttachMultipartUpload,CompleteUpload,SettleUpload,DiscardUpload,ClearUpload}` -- reuse as they are. `UploadStorage::putOnce()` stores the evidence. Add one method that signs a GET, beside `partUrls()`, at the public endpoint, with a fixed content type and a safe file name. `StartUpload::cleanName()` falls back to "photo"; make that neutral.
- `app/Modules/Catalogue/Actions/{ProductImageAction,AddProductImage,CompleteProductImage,SettleProductImage,StopProductImage,AbandonProductImage}.php`, `Images/{CheckProductPhoto,ProductPhotoUploads}.php`, `Http/ProductPhotosController.php` -- the model for the paper Actions, job, upload owner and endpoints. Share the intent, `gather()` and stop steps rather than copying them, and leave the photo tests' behaviour unchanged.
- `app/Modules/Catalogue/Images/{PhotoType,PhotoHeader,PhotoProcessor,PhotoRefused}.php` -- reuse for images: type, size, wholeness, blankness, sRGB and orientation. WebP is not a paper. No PDF library is installed and none is needed: check `%PDF-`, the closing `%%EOF`, and `/Encrypt`.
- `app/Modules/Catalogue/Queries/{SupplierChecklist,ChecklistItemState,Suppliers,SupplierRecord}.php`, `Models/OnboardingChecklistItem.php` -- items are rows. `SupplierChecklist::state()` is a `match` by key and is called per Supplier in the list, so load papers for all Suppliers in one query.
- `app/Modules/Catalogue/Database/Migrations/2026_11_19_000300*.php` -- how items are inserted, at positions 10 to 50. Add the five document items after them in a new migration.
- `app/Modules/Catalogue/Actions/{SupplierAction,SupplierApprovalAction}.php` -- `lockActorAndSupplier()` and `reason()`. The lock order already runs supplier, onboarding_setting, product, upload.
- `app/Modules/Catalogue/Capabilities/CatalogueCapabilities.php` -- `VIEW_SUPPLIERS` opens and `RECORD_SUPPLIERS` changes, so no new capability.
- `app/Modules/Catalogue/Filament/{SupplierPage,ManagesSuppliers}.php`, `views/supplier.blade.php` -- the panel goes after Agreement terms.
- `resources/console/photos.ts` and its test -- move the sending, stopping, retrying and polling into a shared module that both panels use. `vite.config.ts` lists the entries.
- `_bmad-output/planning-artifacts/ux-designs/ux-integrator-2026-10-07/mockups/console/flow-uj6-step18-console-content-suppliers-zones.html` l.353 and l.424-436 -- the Papers table: Paper, Version, Expires, Status, Actions.
- `database/factories/Catalogue/{SuppliersScenario,SupplierFactory}.php`, `tests/Feature/Catalogue/Suppliers*Test.php`, `tests/Feature/SeedTestStateTest.php`, `tests/Accessibility/console.spec.ts` l.651 -- they count "of 5 clear" and will change.
- No AD-13 visibility suite exists yet.

## Tasks & Acceptance

**Execution:**
- [x] `app/Modules/Catalogue/Database/Migrations/`, `Models/`, `StatusTables/` -- the papers table with its constraints (one Current per paper, dates by type), its status table, and the checklist items.
- [x] `app/Modules/Shared/Uploads/UploadStorage.php` -- the signed GET.
- [x] `app/Modules/Catalogue/Actions/`, `Papers/` -- add, complete, settle, stop, abandon and withdraw; the checking job and file checks.
- [x] `app/Modules/Catalogue/Queries/`, `Http/`, `Providers/` -- the papers Query, checklist rules, endpoints and the open route.
- [x] `app/Modules/Catalogue/Filament/`, `resources/console/` -- the Papers panel, its dialogs, and the shared upload script.
- [x] `tests/`, `database/factories/Catalogue/` -- every matrix row, every endpoint per role, the shared script, and seeded papers for the approved Supplier.
- [x] `tests/Architecture/` -- the start of the visibility suite: no route outside `/console` returns Supplier data.
- [x] `docs/operations/laravel-cloud.md` -- never expire `evidence/`.

**Acceptance Criteria:**
- Given a keyboard, screen-reader or 200% zoom user, when they upload a paper, then progress, checking and the result are announced, and each row reads its type, version, status and expiry in words.
- Given a Supplier approved before this story, when it deploys, then it stays approved and its new items show Needs action.
- Given a promoted paper, when any Action runs, then its stored bytes are unchanged.

## Implementation Notes

## Spec Change Log

## Review Triage Log

BH: blind hunter. EC: edge-case hunter. VG: verification gap.

| # | Finding | Verdict | Route | Evidence |
|---|---|---|---|---|
| BH1 | Page says nothing changed when Stop loses to the check | medium | patch | `SupplierPage::stopPaper()` ignores the Action's false, returned when the paper is already Current. |
| BH2 | Bytes can stay under evidence/ for good | medium | patch | `takeBack()` and `failed()` only log on the last try, and nothing else ever removes the object; the spec says nothing is left in storage. |
| BH3 | A restricted PDF is told it has a password | medium | patch | Any `/Encrypt` refuses, also when the file opens freely, so the sentence reads as wrong. Refusing it stays right; the words change. |
| BH4 | /Encrypt is searched in the whole file | low | reject | Needs the exact key and value in uncompressed content of an unencrypted PDF: rare, and parsing the trailer adds complexity. |
| BH5 | PDF damage check is shallow | low | reject | A cut-off PDF is caught; damage in the middle with a whole end is rare, and finding it needs a PDF parser. The checks are the ones the spec chose. |
| BH6 | Opening a paper is not audited | false | reject | The spec lists what is audited, and opening is not on it. Raised with the owner. |
| BH7 | Try again offered when it cannot work | low | reject | Only after an expiry at midnight, a lost role or a stop elsewhere, all rare; the refusal's words show, and Dismiss works. Fix adds branches. |
| BH8 | Old errors stay after the type changes | medium | patch | `showFields()` hides a field but leaves its error, whose link then focuses a hidden input. |
| BH9 | New version leaves type and name editable | medium | patch | A slip in the name files a separate paper at version 1 and leaves the old one Current, under the heading "Upload a new version". |
| BH10 | Implausible years are taken | medium | patch | Typing "26" as the year gives 0026 in a browser, which passes as a signed date; `PaperDates::read()` has no bounds. |
| BH11 | The largest picture is untested | false | reject | Measured: 50-megapixel JPEGs, upright and turned by EXIF, passed `decode`, `isBlank` and `fullSize` in 2 to 4 seconds. |
| BH12 | The kept picture has no size limit | low | reject | Measured 7.7 MB kept as 15.6 MB, PHP peak 36 MB of a 1 GB limit. The 20 MB limit is on what is uploaded. |
| BH13 | Wrong architecture decisions cited | low | patch | AD-15 is providers; evidence is AD-14 and visibility AD-13. |
| BH14 | The visibility test has no paper on file | medium | patch | It looks only for typed details, so a leaked paper name, id or evidence key would pass. |
| BH15 | Runbook incomplete | low | patch | Line 85 names only photo checks, and nothing tells the operator that existing Suppliers will read Needs action. |
| EC1 | Stop loses to the check | medium | patch | Same as BH1. |
| EC2 | Take-back fails on the last try | medium | patch | Same as BH2. |
| EC3 | Expiry passes while the paper is checked | low | reject | Needs a paper expiring that same day and a check crossing midnight; it then reads Expired, truthfully. Fix adds a branch. |
| EC4 | PDF with bytes before %PDF- is refused | low | reject | Rare, refused in words, and accepting it would add a looser type rule. |
| EC5 | Restricted PDF's words mislead | medium | patch | Same as BH3. |
| EC6 | The kept picture can pass 20 MB | low | reject | Same as BH12. |
| EC7 | 35 to 50 megapixels may fail | false | reject | Same measurement as BH11. |
| EC8 | A lost answer then Cancel leaves an unsent row | low | reject | The row shows with its own Stop button, and clean-up removes it after 24 hours. |
| EC9 | Seeder aborts if storage fails on the last paper | low | reject | Developer seeding only, with storage failing between two calls; it can be run again. |
| EC10 | Seeded reason blames storage when the scan failed | low | reject | Developer seeding only, and the fake scanner answers there. Fix adds a branch. |
| VG1 | Approval with an expired required paper is untested | medium | patch | Filed gap: approval computes today separately from the page. |
| VG2 | Clean-up queueing a paper's check again is untested | medium | patch | Filed gap: `SupplierPaperUploads::check()` has no test. |
| VG3 | A half-typed date is untested | medium | patch | Filed gap: the `badInput` line can be dropped with every test passing. |
| VG4 | Opening a paper kept as a picture is untested | medium | patch | Filed gap: only PDFs are opened in tests. |
| VG5 | Another person's upload on the page is untested | medium | patch | Filed gap: neither its words nor the missing Stop button is asserted. |
| VG6 | Bytes can stay under evidence/ | medium | patch | Same as BH2. |

## Design Notes

Adding or replacing a paper asks for no reason, because the paper and its uploader are the record. Withdrawing one does.

## Verification

Never run `migrate:fresh`, `db:wipe` or a seeder against the `integrator` database, which holds the owner's data. `--env=testing` does not protect it. Pass `-e DB_DATABASE=integrator_a11y` to `docker compose run`.

**Commands:**
- `docker compose run --rm --no-deps -T app php artisan test --parallel --processes=4 --testsuite=Unit,Feature,Modules,Flows` -- expected: all pass
- `docker compose run --rm --no-deps -T app php artisan test --testsuite=Architecture` -- expected: all pass; run it alone, because it plants files under `app/`
- `docker compose run --rm --no-deps -T app sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress --memory-limit=1G'` -- expected: clean
- `npm run lint`, `npm run typecheck`, `npm test`, `npm run build` -- expected: clean
- Playwright on `integrator_a11y` with a queue worker and opcache on -- expected: all pass
