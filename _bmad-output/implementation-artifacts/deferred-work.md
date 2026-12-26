- source_spec: `_bmad-output/implementation-artifacts/spec-1-1-scaffold-the-project-with-its-rules-enforced.md`
  summary: Make the staging FrozenClock settable across requests (persist the frozen instant, with a command or endpoint to set and advance it), alongside the one-tick sweep command of TC-2.
  evidence: FrozenClock is an in-memory singleton per PHP process, so in staging a set instant is lost on the next request; review finding 35 of Story 1.1.

- source_spec: `_bmad-output/implementation-artifacts/spec-1-7-the-integrator-app-installs-on-a-phone.md`
  summary: Serve the app shell compressed in production and set a bundle-size budget so the cold start on the test phone approaches the NFR-6 targets.
  evidence: The emulated baseline in docs/operations/performance-baseline.md is 13.6 s to the first usable screen, with 330 KB served uncompressed (about 104 KB gzipped); nothing yet enforces compression or a budget.

- source_spec: `_bmad-output/implementation-artifacts/spec-2-1-admin-sets-up-product-ranges-and-their-markup.md`
  summary: List dialog errors at the top of the form as well as beside each field, in the console's dialogs (Staff's and Pricing and rules').
  evidence: The Epic 2 accessibility rule asks for both. Epic 1's Staff dialogs and the new Pricing dialogs show errors only beside the field (review finding 20).
- source_spec: `_bmad-output/implementation-artifacts/spec-2-4-a-product-goes-live-and-leaves.md`
  summary: An edit to an active Product does not lock its Product Range, so a range's compliance flag changing from None at the same moment can let the edit clear the compliance reference past the go-live check, and no database constraint covers it.
  evidence: Reported by the 2.4 implementer; EditProduct takes LockProduct only for a non-range change, and products_live_check does not mention compliance. Settled by locking the range in EditProduct on an active Product, or by EditProductRange refusing a compliance change while live Products lack a reference.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-5-product-images.md`
  summary: Choose a malware scan provider and build its FileScanner adapter before launch.
  evidence: No provider is chosen, so NoFileScanner fails every scan closed and production promotes no Product photo until one is bound; local, testing and staging run the fake.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-5-product-images.md`
  summary: No test covers a HEIC photo stored turned on its side, as a portrait iPhone photo is.
  evidence: PhotoProcessor skips autoOrient() for HEIC because libheif turns it while decoding. The fixtures cannot make such a file; settle it by committing a small HEIC with a rotation and checking it comes out upright. Until then the deploy checklist asks for a portrait iPhone photo.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-5-product-images.md`
  summary: Derivatives under media/ stay in the bucket after their photo is removed.
  evidence: RemoveProductImage clears only quarantine. They are no longer served, but a photo that must be erased is not. Two photos can share a derivative by its hash, so a clean-up must check that no photo still uses it.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-5-product-images.md`
  summary: Presigned parts do not sign their size, and starting an upload is not throttled.
  evidence: The 10 MB limit applies at completion, so more can be sent and kept for up to 24 hours. Only staff upload today; settle it before Integrators upload Receipts (Epic 8).
- source_spec: `_bmad-output/implementation-artifacts/spec-2-8-a-rate-change-above-3-needs-a-second-person.md`
  summary: Add the price preview for real Products to a waiting rate change on the Approvals page, once Story 2.10 computes Selling Prices.
  evidence: Story 2.8's criteria ask for it, but no price exists before 2.10. The owner chose on 26 December 2026 to leave it out until then.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-8-a-rate-change-above-3-needs-a-second-person.md`
  summary: Show how many open Carts, Projects and Orders outside their Price Lock a waiting rate change touches, as each of them arrives.
  evidence: Story 2.8's criteria ask for the counts, but the epics that build Carts, Projects and Orders come later. The owner chose on 26 December 2026 to leave them out until then.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-9-supplier-bank-details-with-finance-s-agreement.md`
  summary: Supplier bank details have no key rotation, so a lost key or one unreadable record stops new details for every Supplier.
  evidence: `RequestSupplierBankDetails::mustHaveTheKey()` opens the newest stored row of any Supplier and refuses when it cannot; rows cannot be edited. Needs a way to re-seal or set records aside, audited.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-9-supplier-bank-details-with-finance-s-agreement.md`
  summary: Finance is not warned when a Supplier's new account is already in force for another Supplier.
  evidence: The keyed hash covers all details and nothing compares it across Suppliers. A shared account is a known sign of a redirected payment.
- source_spec: `_bmad-output/implementation-artifacts/spec-2-9-supplier-bank-details-with-finance-s-agreement.md`
  summary: An Admin who controls a Finance staff account can ask for and approve the same two-person change.
  evidence: Admins invite staff and change roles; approvals compare two account ids and the approver's role now. It affects Platform Rate changes and Supplier bank details. A fix could refuse or show an approver whose account the requester recently made or changed.
