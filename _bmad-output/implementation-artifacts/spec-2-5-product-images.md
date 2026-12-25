---
title: 'Product images'
type: 'feature'
created: '2026-11-30'
status: 'done'
baseline_commit: 'ea41547dee47432c13944ee67972549803a283af'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/implementation-artifacts/epic-2-context.md'
  - '{project-root}/docs/decisions/0002-code-conventions-from-epic-2.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** A Product has no photo, and the platform has no safe way to take in a file. Stories 2.6 and later need the same upload pipeline (FR-12, AD-14, AD-15).

**Approach:** Build the staged upload pipeline in `Shared`: intent, presigned multipart parts, completion, quarantine, a queued check. Use it to give the Product page a photos panel, whose checked photos get WebP derivatives. Put the malware scanner behind a Catalogue interface with a fake.

## Boundaries & Constraints

**Always:**
- An intent call stamps `upload_started_at` (Clock), takes an idempotency key and returns presigned multipart URLs. The same key from the same person returns the same upload. A completion call finishes it, reading the parts from storage and not trusting the browser. Both check the capability and that the upload is that person's.
- The server sets the storage key, under `quarantine/`. The size in storage, not the declared one, is judged.
- A queued job, dispatched after commit and safe to run twice, checks in this order: size; real type from the bytes (JPEG, PNG, WebP or HEIC); pixel dimensions, read before decoding and limited; the scan; a whole decode; not blank. Then it turns the image upright, strips all metadata (EXIF, GPS, comments) and writes WebP at 320, 640 and 1280 px wide, never enlarging. Nothing under quarantine is ever served.
- Derivatives live under `media/<sha256 of the derivative>.webp` and are never overwritten. An authenticated console route serves them with a long immutable cache header, and only for promoted photos.
- A refused file is deleted from quarantine, and its row keeps one plain sentence saying why. A scanner or storage failure is not a verdict: the job retries, then the row says "We could not check this photo. Remove it and try again." Nothing is promoted without a clean scan.
- The states go through a declared status table: uploading → checking → ready or refused, and checking → unchecked. Adding, removing and "Make main" are audited. File names never reach the logs.
- The scanner is `Catalogue/Contracts/FileScanner`, with a fake (AD-15). No provider or storage call runs inside a database transaction.
- A photo's alt text is the Product's name. A row says the name, size and "45% sent" in words beside its meter, then "Checking", "Ready" or the refusal. Changes are announced politely, not at every percent. Remove and "Make main" name their file.
- Operations and Admin add, remove and choose the main photo. Finance sees ready photos only. A discontinued Product takes no changes.
- Follow ADR 0002. No photo in the Products list (UX-DR5).

**Decisions (owner, 30 November 2026):**
- Imagick, with the local PHP image rebuilt. The package download for that image is permitted. HEIC on Laravel Cloud is checked by hand, on the deploy checklist.
- Until a scan provider is chosen, production promotes nothing: its adapter fails closed and photos stay unchecked. Logged in `deferred-work.md` as needed before launch.
- Up to 8 photos, each up to 10 MB. The first is the main photo, and "Make main" changes it. The limit counts every photo not refused, and is enforced under the Product lock.
- On an active Product, adding, removing and "Make main" each need a reason. A draft needs none.
- One spec covers the story. The owner accepted the size, about 2,600 tokens.
- (25 December 2026, during review) "Stop sending" clears the photo at once: its row, its place in the 8 and what storage holds. So does "Dismiss" on a photo that failed to send.

**Never:**
- No Integrator-facing route, camera button, on-device resize or captions. No Supplier documents (2.6). A photo is not a go-live line (2.4 settled those).
- No secret or bucket key in the repository. No real provider in tests.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Good photo | A sideways 3000 px JPEG with GPS | Ready, upright, three WebP sizes with no metadata, audited | N/A |
| Small photo | 500 px wide | 320 px, and 500 px for both larger sizes | N/A |
| HEIC | An iPhone photo | Converted and ready | N/A |
| Wrong type | A PDF named photo.jpg | Refused, never shown | "This is not a photo. Use a JPEG, PNG, WebP or HEIC." |
| Corrupt | A truncated JPEG | Refused | "This photo is damaged and cannot be opened." |
| Blank | One flat colour, or zero bytes | Refused | "This photo is blank." |
| Scan finds something | The fake says infected | Refused, quarantine object deleted | "This photo did not pass the safety check." |
| Too large | Above 10 MB, or above the pixel limit | Refused before sending where it can be, and by the server | Names the limit |
| Retry | The same key, twice | One upload, one row | N/A |
| Scanner down | The fake errors on every try | Unchecked and never shown | Retried, never promoted |
| Wrong person | Finance, or someone else's upload | Refused, nothing saved | Capability refusal, or not found |
| Ninth photo | A Product with 8 | Refused | "A Product has at most 8 photos." |
| Live Product | Add or remove with no reason | Refused beside the field | Names the reason |
| Main removed | The main photo is removed | The next photo becomes main | N/A |
| Removed while checking | Remove, then the job runs | Nothing is promoted | N/A |
| Stopped | "Stop sending" or "Dismiss" before the photo is ready | The photo is gone at once, audited, and its place is free | Someone else's upload: not found |
| Abandoned | Not completed for 24 hours | A scheduled clean-up aborts it and removes its row | N/A |

</frozen-after-approval>

## Code Map

- `app/Modules/Shared/Providers/ProviderFakes.php`, `HasFake.php`, `ScriptsOutcomes.php` -- fakes are bound in testing and staging only. `Notifications/Contracts/EmailProvider`, `Fakes/FakeEmailProvider` and `Providers/SmtpEmailProvider` are the model for the scanner. The local and a11y runs use `APP_ENV=local`, so bind the fake there too, and only there, when no provider is configured. It must be impossible in production.
- The storage wrapper is a concrete `Shared` class, not a `Contracts/` interface: staging would bind its fake and store nothing.
- `app/Modules/Shared/Events/RelayOutbox.php` -- the job model. `config/queue.php`: `retry_after` is 90, so keep the job's timeout below it. `after_commit` is false, so dispatch with `afterCommit()`.
- `app/Modules/Shared/Locks/LockOrder.php` -- add the `upload` root last, after `product`.
- `app/Modules/Catalogue/Actions/ProductAction.php`, `ProductLifecycleAction.php`, `Capabilities/CatalogueCapabilities.php` -- `RECORD_PRODUCTS` already covers who adds and removes. `reasonFor()` refuses a missing reason.
- `app/Modules/Catalogue/Filament/ProductPage.php`, `views/product.blade.php` -- the panel goes in "Stock and content". `resources/console/session.ts` and `vite.config.ts` show how a console script is built and tested.
- `app/Modules/Staff/Http/ExtendStaffSessionController.php` -- the JSON console endpoint model. New routes stay under `/console` and behind its auth, because the service worker never answers that path. The session-expiry and revoked-staff guards must cover them.
- `config/filesystems.php` -- the `s3` disk. Presigned URLs need an endpoint the browser can reach: add `AWS_PUBLIC_ENDPOINT`, falling back to `AWS_ENDPOINT`. Parts are 5 MB. Completion uses ListParts, so the browser need not read ETag.
- `compose.yaml` -- `minio` is there already, and its image is present locally. The a11y server needs a worker for the queue.
- PHP tests fake S3 with the AWS `MockHandler` or a faked disk. Build fixture images in code where Imagick can.

## Tasks & Acceptance

**Execution:**
- [x] `docker/php/Dockerfile`, `.github/workflows/ci.yml` -- add Imagick with HEIC in every PHP job, and MinIO, its bucket and a queue worker to the accessibility job.
- [x] `app/Modules/Shared/Uploads/` and `Shared/Database/Migrations/` -- the uploads table, status table, intent and completion Actions, storage wrapper, and the scheduled clean-up command.
- [x] `app/Modules/Catalogue/Contracts/FileScanner.php`, `Fakes/`, `Providers/` -- the scanner, its fake and the fail-closed production adapter.
- [x] `app/Modules/Catalogue/` -- the `product_images` migration and model, the add, remove and "Make main" Actions, the checking job, the image processor, the media route and the Query.
- [x] `app/Modules/Catalogue/Filament/`, `resources/console/` -- the photos panel and its upload script, with Vitest tests.
- [x] `docs/operations/laravel-cloud.md`, `.env.example`, `deferred-work.md` -- the bucket's CORS rule, the new variable, the HEIC check, and the missing scan provider.
- [x] `tests/`, `database/factories/Catalogue/ProductsScenario.php`, `tests/Accessibility/console.spec.ts` -- every I/O row, the endpoints per role, an end-to-end upload, and the panel.

**Acceptance Criteria:**
- Given a keyboard or screen-reader user, when they choose, watch and remove a file at 200% zoom, then each control is reachable and each state is announced in words.
- Given the architecture suite, when it runs, then no module imports another's internals, the scanner has a fake, and every Action declares its capability.
- Given a promoted photo, when its stored bytes are read, then they hold no metadata and the key equals their hash.

## Implementation Notes

## Spec Change Log

- 25 December 2026, review pass 1, finding 11. The owner chose that Stop clears the photo at once, so the decision and the "Stopped" row were added to the frozen block at the owner's request. Avoids: a stopped photo holding one of the 8 places for up to 24 hours. KEEP: all of the existing code; this adds one Action and one endpoint. The agent's own choice: no reason is asked, even on an active Product, because the photo was never shown.

## Review Triage Log

Pass 1 (Blind Hunter BH, Edge Case Hunter ECH, Verification Gap VG). One row per distinct claim; its sources are named:

| # | Source | Finding | Verdict | Evidence | Route |
|---|--------|---------|---------|----------|-------|
| 1 | VG | No test proves the part count for a photo over 5 MB that is not a whole number of parts | medium | Only exactly 10 MB and small files are tested; `ceil` could become `floor` with CI green | patch |
| 2 | VG | Animated PNG and WebP refusals are untested | medium | No dataset row; pre-verified by the layer | patch |
| 3 | VG | The transparency rules of the blank check are untested | medium | All fixtures are opaque | patch |
| 4 | VG | The half-size decode above 20 megapixels never runs in a test | medium | The largest decoded fixture is 6 megapixels | patch |
| 5 | VG | ImageMagick's own failures being no verdict is untested | medium | No test raises one | patch |
| 6 | VG | A HEIC with an orientation is untested | medium | Needs a real rotated HEIC, which the code fixtures cannot make; the deploy check now asks for a portrait photo | defer |
| 7 | VG | The intent race that clears the losing multipart upload is untested | medium | The second call in the only test never starts one | patch |
| 8 | VG | Nothing tests that session.ts acts on the panel's session-ended event | medium | photos.test.ts uses its own listener | patch |
| 9 | VG, BH, ECH | "Stop sending" is ignored during the intent request or between part tries | high | `send()` never checks `stopped` after an await, and an aborted signal never fires its listener again: the stopped photo is added | patch |
| 10 | VG | The deploy doc says a missing HEIC decoder refuses photos as unreadable | low | `decode()` throws, so they end unchecked | patch |
| 11 | BH | A stopped upload keeps its row, counting towards 8, until removed or 24 hours pass | low | True, and the row shows with its Remove button; the matrix settles an upload that is never completed as Abandoned at 24 hours. The fix adds an endpoint | intent_gap: the owner decided that Stop clears it; added without reverting the code |
| 12 | BH, ECH | "Try again" is offered for a refusal that can never succeed (removed, bad key, now active) | low | True but rare, and each sentence says what to do instead; the fix adds branches | reject |
| 13 | BH, ECH | Making the Product active while photos send wipes their rows, with Stop and Try again | medium | The sending list is inside the block keyed by the status | patch |
| 14 | BH, ECH | Completion takes fewer parts than the upload has | medium | `gather()` refuses only zero parts, so a missing one is assembled and refused as damaged for good | patch |
| 15 | BH | Derivatives under media/ are never deleted | medium | True; they are no longer served. Keys are shared by hash, so deleting needs its own rule | defer |
| 16 | BH, ECH | Colour profiles are dropped without converting the pixels | medium | `derivatives()` converts only when the colourspace is not sRGB; a Display P3 photo is sRGB with a profile, so its colours shift | patch |
| 17 | BH, ECH | A check that times out gets no retry | medium | `$failOnTimeout` fails it on the first try, against "the job retries" | patch |
| 18 | BH | A photo completed on a draft that goes live while it is checked has no reason | false | It was added while the Product was a draft, which needs none; checking is not a change | reject |
| 19 | BH | History does not say which photo changed | low | Leaving the file name out of the permanent audit trail is deliberate | reject |
| 20 | BH | The photo list endpoint shows unready photos of a discontinued Product, and an empty list for an unknown one | low | Only to those who may record Products, who saw them before; nothing is served | reject |
| 21 | BH | A part's size is not signed and the start route is not throttled | medium | Staff only today; it matters once Integrators upload | defer |
| 22 | BH | An upload resumed just before 24 hours can be cleaned up while it is sent | low | A rare moment; the person sends it again | reject |
| 23 | BH | The clean-up can be starved by 200 uploads that always fail | low | Not reachable at this size; each failure is logged | reject |
| 24 | BH | The local image build does not prove HEIC decodes | low | The PHP suite converts a real HEIC in that image | reject |
| 25 | ECH | A stalled intent or completion request blocks every queued file, even after Stop | medium | `ask()` takes no signal | patch |
| 26 | ECH | A retry after storage put the parts together always fails | medium | The script sends the parts again to a finished multipart upload and never reaches the recovery in `gather()` | patch |
| 27 | ECH | The loser of an intent race can delete the winner's object | medium | `clear()` also deletes the shared key | patch |
| 28 | ECH | An intent whose upload is already being checked is told it was removed | low | `attach` answers null for any upload no longer uploading; a direct correction | patch |
| 29 | ECH | A second completion after the check settled says the photo did not arrive | low | The panel sends one completion at a time; needs a script of its own | reject |
| 30 | ECH | An upload abandoned while it is being completed can leave its object in quarantine | low | The bucket's lifecycle rule on quarantine/ removes it | reject |
| 31 | ECH | A CMYK photo with a picture only in black is refused as blank | low | True: only the first three channels are measured. The colour fix covers it by converting first | patch |
| 32 | ECH | The page polls for ever after a lasting refusal | low | Only after a role change with the page open | reject |
| 33 | ECH | With several files, "sent. Checking." is overwritten at once by "Sending b." | medium | `run()` starts the next file in the same task, so it is never read out, against "each state is announced" | patch |

## Verification

**Commands:**
- `docker compose run --rm --no-deps -T app sh -c 'php artisan config:clear -q; php artisan test'` -- expected: all pass
- `vendor/bin/pint --test` and `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` -- expected: clean
- `npm run lint`, `npm run typecheck`, `npm test`, then the Playwright suite on a freshly seeded `integrator_a11y` database -- expected: all pass
- Never run `migrate:fresh`, `db:wipe` or any seeding against the `integrator` database (the owner's dev data), and never use `--env=testing` with artisan: it still hits `integrator`. `php artisan test` resets its own `integrator_test`. For a11y, pass `-e DB_DATABASE=integrator_a11y` to `docker compose run`.
