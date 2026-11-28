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
