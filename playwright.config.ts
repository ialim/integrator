import { defineConfig, devices } from '@playwright/test';

/*
 * The automated accessibility check (axe-core) of every Integrator app shell
 * screen (tests/Accessibility/app.spec.ts: built assets only, no rows needed)
 * and of the staff console's sign-in,
 * second-step, set-up, Today, Staff, Audit trail, Approvals, Pricing and rules, Platform Rate, Suppliers, Supplier, Products,
 * Product, refused and invitation pages, the Staff, Approvals, Pricing and rules, Platform Rate, Suppliers and Product pages' dialogs (the Product's lifecycle and photo dialogs and the Supplier's paper and bank details dialogs included), the session warning and its dialog, the
 * phone notice, and the rail per role. The shared checks are in checks.ts.
 * It needs the app running with a fresh database seeded by
 * `php artisan app:seed-test-state first-admin invited-staff active-operations active-finance product-ranges suppliers products platform-rate rate-request supplier-bank-details vat-request`; CI does this
 * in the `accessibility` job, with object storage and a queue worker for the photos and the Suppliers' papers. A11Y_BASE_URL points it elsewhere.
 */
export default defineConfig({
    testDir: 'tests/Accessibility',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 300_000,
    expect: { timeout: 60_000 },
    forbidOnly: Boolean(process.env.CI),
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: process.env.A11Y_BASE_URL ?? 'http://127.0.0.1:8000',
        trace: 'retain-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 } } }],
});
