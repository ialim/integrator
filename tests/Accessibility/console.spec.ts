import { expect, test, type Locator, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { expectNoSidewaysScroll, expectNoViolations } from './checks';
import { totp } from './totp';

/*
 * The staff console's accessibility criteria (Stories 1.3 to 1.6 and 2.1 to 2.10),
 * including the Staff page's dialogs, the Pricing and rules page's dialogs,
 * the Platform Rate page with its dialogs and its reconfirmation,
 * the Approvals page with its dialogs, as a second person and as whoever asked,
 * the Suppliers list and a Supplier's page with their dialogs and its papers
 * (sent to object storage and checked by the queue) and bank details, asked
 * for by an Admin and agreed to by Finance, the Products
 * list with its chips and search, and a Product's full-page form with its
 * error summary and draft, its "Before it can go live" checklist and its
 * lifecycle dialogs, its photos sent to object storage and checked by the queue,
 * the session warning and its dialog, and the phone notice,
 * against a fresh database holding the founder's Admin, one invited
 * Operations account, one active Operations account with Support duties
 * Off, one active Finance account, two Product Ranges, three Suppliers and
 * four Products: a draft with gaps, an active one, a quarantined one and a
 * discontinued one, and a Platform Rate last confirmed yesterday, with a
 * change of it that Finance asked a second person for, and one Supplier's bank
 * details in force and another's waiting for Finance, and a change of the VAT
 * rate an Admin asked a second person for (`app:seed-test-state first-admin invited-staff
 * active-operations active-finance product-ranges suppliers products platform-rate rate-request
 * supplier-bank-details vat-request`).
 * The test values match database/factories/Staff/FirstAdminFactory.php,
 * StaffAccountFactory.php, InvitedStaffScenario.php,
 * ActiveOperationsScenario.php, ActiveFinanceScenario.php and
 * database/factories/Catalogue/ProductRangesScenario.php,
 * SuppliersScenario.php, SupplierBankDetailsOnFile.php and ProductsScenario.php, and
 * database/factories/Pricing/PlatformRateScenario.php, PlatformRateRequestScenario.php and VatRateRequestScenario.php.
 */
const email = process.env.A11Y_STAFF_EMAIL ?? 'founder@example.test';
const password = process.env.A11Y_STAFF_PASSWORD ?? 'ledger-test-password';
const inviteeName = 'Bola Operations';
const invitationToken =
    process.env.A11Y_INVITATION_TOKEN ?? 'a11yInvitationToken0000000000000000000000000000000000000000000000';
const operationsName = 'Chika Operations';
const operationsEmail = process.env.A11Y_OPERATIONS_EMAIL ?? 'chika@example.test';
const operationsPassword = process.env.A11Y_OPERATIONS_PASSWORD ?? 'operations-test-passphrase';
const operationsSecret = process.env.A11Y_OPERATIONS_SECRET ?? 'KRUGS4ZANFZSAYJAORSXG5BAONSWG4TF';
const financeEmail = process.env.A11Y_FINANCE_EMAIL ?? 'dayo@example.test';
const financePassword = process.env.A11Y_FINANCE_PASSWORD ?? 'finance-test-passphrase';
const financeSecret = process.env.A11Y_FINANCE_SECRET ?? 'MZXW6YTBOI4TEMBQGEYDAMBQGAYDAMBQ';

test.describe.configure({ mode: 'serial' });

let secret = '';

async function expectOneTopHeading(page: Page): Promise<void> {
    await expect(page.locator('h1')).toHaveCount(1);
}

/** The ring is drawn on the control, or on Filament's field wrapper around an input. */
async function focusRingWidth(page: Page): Promise<string> {
    return page.evaluate(() => {
        const active = document.activeElement;

        if (!(active instanceof HTMLElement)) {
            return '0px';
        }

        const target = active.closest('.fi-input-wrp') ?? active;

        return getComputedStyle(target).outlineWidth;
    });
}

async function firstStep(page: Page, as = { email, password }): Promise<void> {
    await page.goto('/console/login');
    await page.getByLabel('Email address').fill(as.email);
    await page.locator('input[type="password"]').fill(as.password);
    await page.getByRole('button', { name: 'Continue' }).click();
}

/** The rail: each group is a list named by the group's label. */
function railList(page: Page, group: string): Locator {
    return page.locator('.fi-sidebar-nav').getByRole('list', { name: group, exact: true });
}

/** The field's error is in words, and the field points at it with aria-describedby. */
async function expectErrorTiedToField(page: Page, field: Locator, message: string): Promise<void> {
    await expect(field).toHaveAttribute('aria-invalid', 'true');

    const ids = ((await field.getAttribute('aria-describedby')) ?? '').split(/\s+/).filter(Boolean);
    const described = await Promise.all(
        ids.map((id) =>
            page
                .locator(`[id="${id}"]`)
                .innerText()
                .catch(() => ''),
        ),
    );

    expect(described.join(' '), 'the error is referenced by aria-describedby').toContain(message);
}

async function expectWorksAt200PercentZoom(page: Page, where: string): Promise<void> {
    const size = page.viewportSize();
    await page.setViewportSize({ width: 640, height: 400 });
    await expectNoSidewaysScroll(page, `${where} at 200% zoom`);
    await expectNoViolations(page, `${where} at 200% zoom`);

    if (size !== null) {
        await page.setViewportSize(size);
    }
}

/*
 * Filament allows 5 sign-in attempts a minute. CI clears the rate limits
 * (the database cache table) before each test through A11Y_RESET_LIMITS_CMD,
 * so a fast runner never trips the limit; the app's limits stay as they are.
 */
test.beforeEach(() => {
    const command = process.env.A11Y_RESET_LIMITS_CMD;

    if (command) {
        execSync(command, { stdio: 'inherit' });
    }
});

async function waitForNextCode(): Promise<void> {
    // A code can be used once; wait for the next 30-second step before reusing the app.
    const msIntoStep = Date.now() % 30_000;
    await new Promise((resolve) => setTimeout(resolve, 30_000 - msIntoStep + 500));
}

test('the sign-in page: no violations, reading-order focus with a 3px ring, errors in words', async ({ page }) => {
    await page.goto('/console/login');
    await expectOneTopHeading(page);
    await expectNoViolations(page, 'the sign-in page');

    // The email field has focus on arrival; Tab then moves on in reading order.
    await expect(page.getByLabel('Email address')).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    const order: string[] = [];

    for (let i = 0; i < 4; i++) {
        await page.keyboard.press('Tab');
        order.push(
            await page.evaluate(() => {
                const el = document.activeElement as HTMLElement | null;

                return el?.getAttribute('type') === 'password' ? 'password' : el?.id || el?.textContent?.trim() || '';
            }),
        );
        expect(await focusRingWidth(page)).toBe('3px');
    }

    expect(order[0]).toContain('email');
    expect(order[1]).toBe('password');
    expect(order.at(-1)).toBe('Continue');

    await page.getByLabel('Email address').fill(email);
    await page.locator('input[type="password"]').fill('not-the-password');
    await page.getByRole('button', { name: 'Continue' }).click();

    await expect(page.getByText('The email address or password is not right.')).toBeVisible();
    await expectErrorTiedToField(page, page.getByLabel('Email address'), 'The email address or password is not right.');
    await expectNoViolations(page, 'the sign-in page with an error');
    await expectWorksAt200PercentZoom(page, 'the sign-in page');
});

test('the set-up page: a staff member without a second factor sets one up first', async ({ page }) => {
    await firstStep(page);
    await page.waitForURL('**/console/multi-factor-authentication/set-up');
    await expectOneTopHeading(page);
    await expectNoViolations(page, 'the set-up page');
    await expectWorksAt200PercentZoom(page, 'the set-up page');

    // No other console page opens yet.
    await page.goto('/console/today');
    await page.waitForURL('**/console/multi-factor-authentication/set-up');

    await page.getByRole('button', { name: 'Set up the authenticator app' }).click();
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await expect(dialog).toBeVisible();

    await expect(dialog).toContainText('Or type this key into the app');
    secret = /^[A-Z2-7]{16,}$/m.exec(await dialog.innerText())?.[0] ?? '';
    expect(secret).toMatch(/^[A-Z2-7]{16,}$/);

    await expectNoViolations(page, 'the set-up dialog');

    await dialog.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await dialog.getByLabel('Your password').fill(password);
    await dialog.getByRole('button', { name: 'Next' }).click();
    await expect(dialog.getByText('Keep these recovery codes somewhere safe')).toBeVisible();
    await dialog.getByRole('button', { name: 'Turn on the authenticator app' }).click();

    await page.getByRole('button', { name: 'Go to the console' }).click();
    await page.waitForURL('**/console/today');
});

test('the Today page and the shell: one heading, skip link, landmarks, 200% zoom', async ({ page }) => {
    await waitForNextCode();
    await firstStep(page);
    // The second-step field submits itself once all six digits are in (Filament's submitOnCompletion).
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    await expectOneTopHeading(page);
    await expect(page.getByRole('main')).toHaveCount(1);
    await expect(page.getByText('Staff console', { exact: true })).toBeVisible();
    await expect(page.locator('[data-console-clock]')).toHaveText(/^\d{1,2}:\d{2} [ap]m$/);
    await expectNoViolations(page, 'the Today page');

    // The skip link is the first stop and passes the menu.
    await page.keyboard.press('Tab');
    const skip = page.getByRole('link', { name: 'Skip to the page' });
    await expect(skip).toBeFocused();
    expect(await focusRingWidth(page)).toBe('3px');
    await page.keyboard.press('Enter');
    await expect(page.locator('#fi-main-content')).toBeFocused();

    // 200% zoom of a 1280px window: the rail becomes a menu button, nothing scrolls sideways.
    await page.setViewportSize({ width: 640, height: 400 });
    await expect(page.getByRole('button', { name: 'Open the menu' })).toBeVisible();
    await expectNoSidewaysScroll(page, 'the Today page at 200% zoom');
    await expectNoViolations(page, 'the Today page at 200% zoom');

    // A phone gets the notice that the console is for a desktop.
    await page.setViewportSize({ width: 375, height: 812 });
    await expect(page.getByText('The staff console is made for a desktop.')).toBeVisible();
    await expectNoSidewaysScroll(page, 'the Today page at phone width');
    await expectNoViolations(page, 'the Today page at phone width, with the phone notice');

    // The session warning: the browser's clock moves to 2 minutes inside the warning, worked out
    // from the end time and warning length the page carries. The server's session is untouched.
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.clock.install();
    await page.reload();
    const sessionWarning = page.locator('[data-session-warning]');
    await expect(sessionWarning).toBeHidden();
    const untilInsideWarning = await page.locator('#console-session').evaluate((root: HTMLElement) => {
        const offset = Date.parse(root.dataset.serverTime ?? '') - Date.now();
        const endsAt = Date.parse(root.dataset.endsAt ?? '');
        const warningMs = Number(root.dataset.warningSeconds) * 1000;

        return endsAt - (Date.now() + offset) - warningMs + 120_000;
    });
    expect(untilInsideWarning, 'the session is not yet in its warning').toBeGreaterThan(0);
    await page.clock.fastForward(untilInsideWarning);
    await expect(sessionWarning).toBeVisible();
    await expect(sessionWarning).toHaveAttribute('role', 'alert');
    await expect(sessionWarning).toContainText(/Your session ends in \d+ min,\s+at /);
    await expectNoViolations(page, 'the Today page with the session warning');
    await expectWorksAt200PercentZoom(page, 'the Today page with the session warning');

    await sessionWarning.getByRole('button', { name: 'Stay signed in' }).click();
    const stayDialog = page.getByRole('dialog', { name: 'Stay signed in for another 12 hours?' });
    await expect(stayDialog).toBeVisible();
    await expect(stayDialog.getByLabel('Code from your authenticator app')).toBeFocused();
    await expectNoViolations(page, 'the Stay signed in dialog');
    await stayDialog.getByRole('button', { name: 'Not now' }).click();
    await expect(stayDialog).toBeHidden();
    await expect(sessionWarning.getByRole('button', { name: 'Stay signed in' })).toBeFocused();
});

test('the second step: no violations, a wrong code is refused in words beside the field', async ({ page }) => {
    await firstStep(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Enter your authenticator code');
    await expectOneTopHeading(page);
    await expectNoViolations(page, 'the second step');

    const code = page.getByRole('textbox', { name: 'Code from your authenticator app' });
    const current = totp(secret);
    // The field submits itself once all six digits are in, so no click is needed.
    await code.fill(current === '000000' ? '111111' : '000000');

    await expect(page.getByText('That code is not right.')).toBeVisible();
    await expectErrorTiedToField(page, code, 'That code is not right.');
    await expectNoViolations(page, 'the second step with an error');

    await page.setViewportSize({ width: 640, height: 400 });
    await expectNoSidewaysScroll(page, 'the second step at 200% zoom');
    await expectNoViolations(page, 'the second step at 200% zoom');
});

test('the invitation page: one heading, labelled fields, errors in words, and a dead link said in words', async ({
    page,
}) => {
    await page.goto(`/console/invitation/${invitationToken}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Set up your staff console sign-in');
    await expectOneTopHeading(page);
    await expect(page.getByText(`Welcome, ${inviteeName}.`)).toBeVisible();
    await expectNoViolations(page, 'the invitation page');

    // Mismatched passwords are refused beside the field; the link is not used up.
    const first = page.getByLabel('New password');
    const again = page.getByLabel('Type the password again');
    await first.fill('a-long-enough-passphrase');
    await again.fill('a-different-passphrase');
    await page.getByRole('button', { name: 'Set the password and continue' }).click();
    await expect(page.getByText('The two passwords do not match.')).toBeVisible();
    await expectErrorTiedToField(page, again, 'The two passwords do not match.');
    await expectNoViolations(page, 'the invitation page with an error');
    await expectWorksAt200PercentZoom(page, 'the invitation page');

    await page.goto('/console/invitation/notARealInvitationToken');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('This invitation link does not work');
    await expect(page.getByText('ask an Admin to send you a new one')).toBeVisible();
    await expectOneTopHeading(page);
    await expectNoViolations(page, 'an invitation link that does not work');
});

test('the Staff page: caption and headings, J, K, Enter and /, dialogs and 200% zoom', async ({ page }) => {
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/staff');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Staff');

    // An Admin's rail: every group that has a page, each announced as a labelled list, the current place marked.
    await expect(railList(page, 'Queues')).toBeVisible();
    await expect(railList(page, 'People')).toBeVisible();
    await expect(railList(page, 'People').getByRole('link', { name: 'Staff' })).toHaveAttribute('aria-current', 'page');
    await expect(railList(page, 'Queues').getByRole('link', { name: 'Today' })).not.toHaveAttribute(
        'aria-current',
        'page',
    );

    const table = page.getByRole('table');
    await expect(table.locator('caption')).toContainText('Staff accounts: 4 people.');
    await expect(table.getByRole('columnheader')).toHaveText(['Name', 'Role', 'Duties', 'Status', 'Changes']);
    await expect(page.getByRole('row', { name: new RegExp(inviteeName) })).toContainText('Invited');
    await expectNoViolations(page, 'the Staff page');

    // The header stays in view: it is sticky inside the table's own scroll box.
    expect(
        await table
            .locator('thead th')
            .first()
            .evaluate((th) => getComputedStyle(th).position),
    ).toBe('sticky');

    // J and K move between rows, Enter goes to the row's first button, / goes to search.
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
    await page.keyboard.press('j');
    await expect(page.locator('[data-row][data-current]')).toContainText('Ada Founder');
    await page.keyboard.press('j');
    await expect(page.locator('[data-row][data-current]')).toContainText(operationsName);
    await page.keyboard.press('k');
    await expect(page.locator('[data-row][data-current]')).toContainText('Ada Founder');
    expect(await focusRingWidth(page)).toBe('3px');
    await page.keyboard.press('j');
    await page.keyboard.press('Enter');

    // The Operations row's first control is its Support duties switch, announced with the person and the word Off.
    const supportSwitch = page.locator('[data-row][data-current]').getByRole('switch');
    await expect(supportSwitch).toBeFocused();
    await expect(supportSwitch).toHaveAccessibleName(`Support duties for ${operationsName}: Off`);
    await expect(supportSwitch).toHaveAttribute('aria-checked', 'false');
    expect(await focusRingWidth(page)).toBe('3px');
    await expectNoViolations(page, 'the Support duties switch, Off');

    // Enter switches it On; focus stays on the switch, which now says On.
    await page.keyboard.press('Enter');
    await expect(page.getByText(`Support duties are now On for ${operationsName}.`)).toBeVisible();
    const operationsSwitch = page.getByRole('row', { name: new RegExp(operationsName) }).getByRole('switch');
    await expect(operationsSwitch).toHaveAccessibleName(`Support duties for ${operationsName}: On`);
    await expect(operationsSwitch).toHaveAttribute('aria-checked', 'true');
    await expect(operationsSwitch).toBeFocused();
    await expect(page.getByRole('row', { name: new RegExp(operationsName) })).toContainText('Goods and Support');
    await expectNoViolations(page, 'the Support duties switch, On');

    // Space switches it back Off, so the Operations account's later checks start from the seeded state; focus stays.
    await page.keyboard.press('Space');
    await expect(page.getByText(`Support duties are now Off for ${operationsName}.`)).toBeVisible();
    await expect(operationsSwitch).toHaveAccessibleName(`Support duties for ${operationsName}: Off`);
    await expect(operationsSwitch).toHaveAttribute('aria-checked', 'false');
    await expect(operationsSwitch).toBeFocused();

    await page.keyboard.press('/');
    await expect(page.getByLabel('Search by name or email')).toBeFocused();

    // The add dialog.
    await page.getByRole('button', { name: 'Add a staff member' }).click();
    const addDialog = page.locator('.fi-modal-open .fi-modal-window');
    await expect(addDialog.getByRole('heading', { name: 'Add a staff member' })).toBeVisible();
    await expect(addDialog.getByLabel('Full name')).toBeVisible();
    await expectNoViolations(page, 'the add staff dialog');
    await page.keyboard.press('Escape');
    await expect(addDialog).toBeHidden();
    // Wait until no dialog is left, not even one still fading out, before the next scan.
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // The deactivate dialog: a question naming the person, what will happen, red only on the irreversible button.
    await page
        .getByRole('row', { name: new RegExp(inviteeName) })
        .getByRole('button', { name: 'Deactivate' })
        .click();
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await expect(dialog.getByRole('heading', { name: `Deactivate ${inviteeName}?` })).toBeVisible();
    await expect(dialog).toContainText('This cannot be undone');
    await expect(dialog.getByRole('button', { name: `Deactivate ${inviteeName}` })).toHaveClass(/fi-color-danger/);
    await expect(dialog.getByRole('button', { name: 'Keep the account' })).not.toHaveClass(/fi-color-danger/);
    await expectNoViolations(page, 'the deactivate dialog');
    await dialog.getByRole('button', { name: 'Keep the account' }).click();
    await expect(dialog).toBeHidden();
    // Wait until no dialog is left, not even one still fading out, before the next scan.
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // The resend dialog, on the invited row: closed without sending, so the seeded invitation stays.
    await page
        .getByRole('row', { name: new RegExp(inviteeName) })
        .getByRole('button', { name: 'Send a new invitation' })
        .click();
    await expect(dialog.getByRole('heading', { name: `Send ${inviteeName} a new invitation?` })).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Send a new invitation' })).not.toHaveClass(/fi-color-danger/);
    await expectNoViolations(page, 'the resend dialog');
    await dialog.getByRole('button', { name: 'Do not send' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // The reset dialog, on the Operations row: kept, so the Operations account still signs in later.
    await page
        .getByRole('row', { name: new RegExp(operationsName) })
        .getByRole('button', { name: 'Reset sign-in' })
        .click();
    await expect(dialog.getByRole('heading', { name: `Reset ${operationsName}'s sign-in?` })).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Reset sign-in' })).toHaveClass(/fi-color-danger/);
    await expect(dialog.getByRole('button', { name: 'Keep their sign-in' })).not.toHaveClass(/fi-color-danger/);
    await expectNoViolations(page, 'the reset dialog');
    await dialog.getByRole('button', { name: 'Keep their sign-in' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await expectWorksAt200PercentZoom(page, 'the Staff page');
});

test('the Audit trail page: Watch group, the chain check announced, Look up errors in words, History read-only', async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/audit-trail');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Audit trail');
    await expect(railList(page, 'Watch').getByRole('link', { name: 'Audit trail' })).toHaveAttribute(
        'aria-current',
        'page',
    );

    const table = page.getByRole('table');
    await expect(table.locator('caption')).toContainText('of the audit trail, newest first.');
    await expect(table.getByRole('columnheader')).toHaveText([
        'Sequence',
        'When',
        'Who',
        'What',
        'Record',
        'Changes',
        'Seal',
    ]);
    await expect(page.getByRole('button', { name: /^(Edit|Delete|Export)/ })).toHaveCount(0);
    await expectNoViolations(page, 'the Audit trail page');

    // The chain check, by keyboard: its result is announced in a status region.
    const check = page.getByRole('button', { name: 'Check the chain' });
    await check.focus();
    expect(await focusRingWidth(page)).toBe('3px');
    await page.keyboard.press('Enter');
    const result = page.getByRole('status').filter({ hasText: 'The chain is' });
    await expect(result).toContainText(/The chain is intact/);
    await expect(result).toHaveAttribute('aria-live', 'polite');
    await expectNoViolations(page, 'the Audit trail page with the chain check result');

    // Look up refuses what is not an identifier, in words tied to the field.
    const lookup = page.getByLabel('Record or person identifier');
    await lookup.fill('not an identifier');
    await page.getByRole('button', { name: 'Look up', exact: true }).click();
    await expect(page.getByText('Enter an identifier like')).toBeVisible();
    await expectErrorTiedToField(page, lookup, 'Enter an identifier like');
    await expectNoViolations(page, 'the Audit trail page with a Look up error');
    await expectWorksAt200PercentZoom(page, 'the Audit trail page');

    // History on a staff row: focus moves into the dialog, its title names the person, no Edit or Delete.
    await page.goto('/console/staff');
    await page
        .getByRole('row', { name: new RegExp(operationsName) })
        .getByRole('button', { name: 'History' })
        .click();
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await expect(dialog.getByRole('heading', { name: `History of ${operationsName}` })).toBeVisible();
    await expect
        .poll(() => page.evaluate(() => document.activeElement?.closest('.fi-modal-window') !== null))
        .toBe(true);
    await expect(dialog.getByRole('list', { name: 'History, newest first' })).toBeVisible();
    await expect(dialog.getByRole('button', { name: /^(Edit|Delete)/ })).toHaveCount(0);
    await expect(dialog.getByRole('button', { name: 'Close' }).first()).toBeVisible();
    await expectNoViolations(page, 'the History dialog');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('the Pricing and rules page: Rules group, the caption, the floor, dialogs with errors in words, History and 200% zoom', async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/pricing-and-rules');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Pricing and rules');
    await expect(railList(page, 'Rules').getByRole('link', { name: 'Pricing and rules' })).toHaveAttribute(
        'aria-current',
        'page',
    );

    const table = page.getByRole('table', { name: 'Platform Markup by Product Range' });
    await expect(table.locator('caption')).toContainText('Platform Markup by Product Range');
    await expect(table.getByRole('columnheader')).toHaveText([
        'Product Range',
        'Compliance',
        'Markup',
        'Products',
        'Status',
        'Changes',
    ]);
    await expect(page.getByRole('row', { name: /IP cameras/ })).toContainText('25%');
    await expect(page.locator('[data-margin-floor]')).toContainText('8% over Supplier Cost');
    await expect(page.getByText('Set by an Admin. Only an Admin can change these.')).toHaveCount(0);
    await expectNoViolations(page, 'the Pricing and rules page');

    // The add dialog.
    await page.getByRole('button', { name: 'Add a Product Range' }).click();
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await expect(dialog.getByRole('heading', { name: 'Add a Product Range' })).toBeVisible();
    await expectNoViolations(page, 'the add range dialog');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // The markup dialog: a markup below zero is refused in a sentence beside the field, and nothing is saved.
    await page
        .getByRole('row', { name: /IP cameras/ })
        .getByRole('button', { name: 'Change markup' })
        .click();
    await expect(dialog.getByRole('heading', { name: 'Change the markup for IP cameras?' })).toBeVisible();
    await expectNoViolations(page, 'the markup dialog');
    await dialog.getByLabel('New markup, as a percentage over Supplier Cost').fill('-1');
    await dialog.getByLabel('Reason').fill('Checking the refusal');
    await dialog.getByRole('button', { name: 'Save the markup' }).click();
    await expect(dialog.getByText('A markup cannot be below zero.')).toBeVisible();
    await expectNoViolations(page, 'the markup dialog with an error');
    await expectWorksAt200PercentZoom(page, 'the markup dialog');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByRole('row', { name: /IP cameras/ })).toContainText('25%');

    // The retire dialog: red only on the irreversible button; kept, so the range stays Active.
    await page
        .getByRole('row', { name: /Recorders/ })
        .getByRole('button', { name: 'Retire' })
        .click();
    await expect(dialog.getByRole('heading', { name: 'Retire Recorders?' })).toBeVisible();
    await expect(dialog).toContainText('This cannot be undone');
    await expect(dialog.getByRole('button', { name: 'Retire Recorders' })).toHaveClass(/fi-color-danger/);
    await expect(dialog.getByRole('button', { name: 'Keep the range' })).not.toHaveClass(/fi-color-danger/);
    await expectNoViolations(page, 'the retire dialog');
    await dialog.getByRole('button', { name: 'Keep the range' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // History: read-only, the range and its markup together.
    await page
        .getByRole('row', { name: /IP cameras/ })
        .getByRole('button', { name: 'History' })
        .click();
    await expect(dialog.getByRole('heading', { name: 'History of IP cameras' })).toBeVisible();
    await expect(dialog.getByRole('list', { name: 'History, newest first' })).toBeVisible();
    await expect(dialog.getByRole('button', { name: /^(Edit|Delete)/ })).toHaveCount(0);
    await expectNoViolations(page, 'the range History dialog');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await expectWorksAt200PercentZoom(page, 'the Pricing and rules page');

    // The VAT rate: a seeded change waits, with real Products now and after, and the button is off with its reason.
    const vat = page.getByRole('region', { name: 'VAT', exact: true });
    const status = page.locator('main').getByRole('status');
    await expect(vat.locator('[data-vat-rate]')).toHaveText('7.5%, included in every Selling Price.');
    await expect(vat).toContainText('VAT rate: 7.5% to 10%');
    const preview = vat.getByRole('table');
    await expect(preview.getByRole('columnheader')).toHaveText(['Product', 'Now', 'After']);
    // USD 96.50 × 1.25 at ₦1,368.00: with 7.5% VAT, then with 10%.
    const product = preview.getByRole('row', { name: /NVR-0208/ });
    await expect(product).toContainText('₦177,391.13');
    await expect(product).toContainText('₦181,516.50');
    const off = vat.getByRole('button', { name: 'Change the VAT rate…' });
    await expect(off).toHaveAttribute('aria-disabled', 'true');
    await expect(off).toHaveAccessibleDescription(/^Off because a change already waits for a second person/);
    await off.focus();
    await expect(off).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // Withdrawn by keyboard: announced, and focus goes to the section.
    await vat.getByRole('button', { name: 'Withdraw the request…' }).press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Withdraw your request?' })).toBeVisible();
    await expectNoViolations(page, 'the withdraw VAT request dialog');
    await dialog.getByRole('button', { name: 'Withdraw the request' }).press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(status.filter({ hasText: 'Withdrew the request. The VAT rate has not changed.' })).toBeVisible();
    await expect(vat.getByRole('heading', { name: 'VAT', exact: true })).toBeFocused();
    await expect(preview).toHaveCount(0);

    // Asked again: every refusal at once, listed and tied to its field, then asked by keyboard.
    await vat.getByRole('button', { name: 'Change the VAT rate…' }).press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Ask for another VAT rate' })).toBeVisible();
    await expectNoViolations(page, 'the VAT rate dialog');
    const rate = dialog.getByLabel('New VAT rate, as a percentage');
    await rate.fill('100.01');
    await rate.press('Enter');
    const summary = dialog.locator('[data-error-summary]');
    await expect(summary).toContainText('There are 2 problems. Nothing was saved.');
    await expect(summary).toBeFocused();
    await expectErrorTiedToField(page, rate, 'The VAT rate cannot be above 100%.');
    await expectErrorTiedToField(page, dialog.getByLabel('Reason'), 'Give a reason for the change.');
    await expectNoViolations(page, 'the VAT rate dialog with errors');
    await expectWorksAt200PercentZoom(page, 'the VAT rate dialog with errors');
    await summary.getByRole('link').first().press('Enter');
    await expect(rate).toBeFocused();
    await rate.fill('10');
    await dialog.getByLabel('Reason').fill('The new Finance Act raises VAT');
    await dialog.getByRole('button', { name: 'Ask a second person' }).press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(status.filter({ hasText: 'Asked a second person to approve this change.' })).toBeVisible();
    await expect(vat.locator('[data-vat-rate]')).toContainText('7.5%');
    await expect(vat).toContainText('Your change is waiting for a second person');
});

test('the Approvals page as a second person: the rail count read in words, what a change does and why two, the dialogs, a decline that needs a reason, 200% zoom', async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    // The count is read as words, not as a bare number.
    await railList(page, 'Queues').getByRole('link', { name: 'Approvals 1 waiting for a second person' }).click();
    await page.waitForURL('**/console/approvals');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Approvals');

    // The Admin's own requests, for a Supplier's bank details and the VAT rate, are listed but not counted.
    const list = page.getByRole('list', { name: 'Waiting for a second person' });
    await expect(list.getByRole('button')).toHaveCount(3);
    const waiting = list.getByRole('button', { name: /^Platform Rate/ });
    await expect(waiting).toContainText('Platform Rate +3.4%');
    await expect(waiting).toContainText('Asked by Dayo F., Finance');

    const opened = page.getByRole('region', { name: 'Platform Rate: ₦1,368.00 to ₦1,414.50' });
    await expect(opened).toContainText('The bank moved after the 10:30 am announcement');
    await expect(opened).toContainText("Our bank's dollar rate at 10:45 am");
    await expect(opened).toContainText('12:00 am');
    await expect(opened).toContainText('Why two people');
    // What real Products would cost, while it waits.
    await expect(opened.getByRole('table').locator('caption')).toContainText('Selling Price of one unit in naira');
    await expect(opened.getByRole('row', { name: /NVR-0208/ })).toContainText('₦177,391.13');
    await expect(opened.getByRole('row', { name: /NVR-0208/ })).toContainText('₦183,420.87');
    await expectNoViolations(page, 'the Approvals page');
    await expectWorksAt200PercentZoom(page, 'the Approvals page');

    // Opening a request by keyboard moves focus to its heading.
    const heading = opened.getByRole('heading', { level: 2 });
    await waiting.focus();
    expect(await focusRingWidth(page)).toBe('3px');
    await page.keyboard.press('Enter');
    await expect(heading).toBeFocused();
    expect(await focusRingWidth(page)).toBe('3px');

    // The approve dialog says what will happen; going back changes nothing and returns focus.
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    const approve = opened.getByRole('button', { name: 'Approve the change…' });
    await approve.focus();
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Approve this change?' })).toBeVisible();
    await expect(dialog).toContainText('It is in force at once.');
    await expect(dialog.getByLabel('Your note (optional)')).toBeVisible();
    await expectNoViolations(page, 'the approve dialog');
    await expectWorksAt200PercentZoom(page, 'the approve dialog');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(approve).toBeFocused();

    // Declining without a reason is refused beside the field, and announced.
    await opened.getByRole('button', { name: 'Decline…' }).focus();
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Decline this change?' })).toBeVisible();
    await expectNoViolations(page, 'the decline dialog');
    await dialog.getByRole('button', { name: 'Decline the change' }).focus();
    await page.keyboard.press('Enter');
    const summary = dialog.locator('[data-error-summary]');
    await expect(summary).toContainText('There is 1 problem. Nothing was saved.');
    await expect(summary).toBeFocused();
    const reason = dialog.getByLabel('Reason');
    await expectErrorTiedToField(page, reason, 'Give a reason for declining.');
    await expectNoViolations(page, 'the decline dialog with an error');
    await expectWorksAt200PercentZoom(page, 'the decline dialog with an error');
    await summary.getByRole('link').press('Enter');
    await expect(reason).toBeFocused();
    await page.keyboard.type('The quote is from yesterday');
    await dialog.getByRole('button', { name: 'Decline the change' }).focus();
    await page.keyboard.press('Enter');

    // The result is announced, focus goes to the request, now declined, and the rail's count is gone.
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(
        page.locator('main').getByRole('status').filter({ hasText: 'Declined. Dayo F. is shown your reason.' }),
    ).toBeVisible();
    await expect(heading).toBeFocused();
    await expect(opened).toContainText(/Declined by Ada F\. at /);
    await expect(opened).toContainText('The quote is from yesterday');
    await expect(opened.getByRole('button')).toHaveCount(0);
    await expect(railList(page, 'Queues').getByRole('link', { name: 'Approvals', exact: true })).toBeVisible();
    await expectNoViolations(page, 'the Approvals page, declined');
});

test('the Platform Rate page: the rate and history, every refusal announced and tied to its field, the override, one press to reconfirm, 200% zoom', async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/platform-rate');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Platform Rate');
    await expect(railList(page, 'Money').getByRole('link', { name: 'Platform Rate' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    await expect(page.locator('[data-rate]')).toHaveText('₦1,368.00 to the dollar');

    const history = page.getByRole('table').filter({ hasText: 'newest first' });
    await expect(history.locator('caption')).toContainText('newest first');
    await expect(history.getByRole('columnheader')).toHaveText([
        'When',
        'By',
        'What',
        'Rate',
        'Change',
        'Second person',
        'Source and spread',
        'Reason',
    ]);
    await expect(history.locator('tbody tr')).toHaveCount(3);
    await expect(history.locator('tbody tr').first()).toContainText('Reconfirmed');
    await expect(history.locator('tbody tr').nth(1)).toContainText('+₦18.00, +1.33%');
    await expect(page.getByRole('button', { name: /^(Edit|Delete)/ })).toHaveCount(0);
    await expectNoViolations(page, 'the Platform Rate page');
    await expectWorksAt200PercentZoom(page, 'the Platform Rate page');

    // The change dialog, by keyboard. Sent empty, it lists every refusal at its top, where focus goes.
    const change = page.getByRole('button', { name: 'Change the rate…' });
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await change.focus();
    expect(await focusRingWidth(page)).toBe('3px');
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Change the Platform Rate' })).toBeVisible();
    await expectNoViolations(page, 'the change rate dialog');
    await dialog.getByRole('button', { name: 'Save the rate' }).focus();
    await page.keyboard.press('Enter');
    const summary = dialog.locator('[data-error-summary]');
    await expect(summary).toContainText('There are 4 problems. Nothing was saved.');
    await expect(summary).toBeFocused();
    const rate = dialog.getByLabel('New rate, naira to one US dollar');
    await expectErrorTiedToField(page, rate, 'Enter the rate in naira to one US dollar');
    await expectErrorTiedToField(page, dialog.getByLabel('Where it comes from'), 'Say where the rate comes from');
    await expectErrorTiedToField(page, dialog.getByLabel('Spread, in naira'), 'Enter 0 when there is none');
    await expectErrorTiedToField(page, dialog.getByLabel('Reason'), 'Give a reason for the change.');
    await summary.getByRole('link', { name: /^Enter the rate/ }).press('Enter');
    await expect(rate).toBeFocused();
    await expectNoViolations(page, 'the change rate dialog with errors');
    await expectWorksAt200PercentZoom(page, 'the change rate dialog with errors');

    // Above 3%: an Admin too is asked whether to ask a second person. Nothing changes until one approves.
    const fillRate = async (figure: string): Promise<void> => {
        await rate.fill(figure);
        await dialog.getByLabel('Where it comes from').fill("Our bank's dollar rate at 10:45 am");
        await dialog.getByLabel('Spread, in naira').fill('6.00');
        await dialog.getByLabel('Reason').fill('The bank moved');
    };
    const status = page.locator('main').getByRole('status');
    await fillRate('1,414.50');
    await rate.press('Enter');
    await expect(
        dialog.getByRole('heading', { name: 'Ask a second person to approve ₦1,414.50 to the dollar?' }),
    ).toBeVisible();
    await expect(dialog).toContainText('is 3.4% above ₦1,368.00');
    await expectNoViolations(page, 'the ask a second person dialog');
    await expectWorksAt200PercentZoom(page, 'the ask a second person dialog');
    await dialog.getByRole('button', { name: 'Ask a second person' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(status.filter({ hasText: 'Asked a second person to approve ₦1,414.50 to the dollar.' })).toBeVisible();
    await expect(page.locator('[data-rate]')).toHaveText('₦1,368.00 to the dollar');
    await expect(page.getByRole('region', { name: 'Your change is waiting for a second person' })).toBeVisible();
    await expectNoViolations(page, 'the Platform Rate page with a request waiting');
    await expectWorksAt200PercentZoom(page, 'the Platform Rate page with a request waiting');

    // On the Approvals page, one's own request is off, and each off button is read with its reason.
    await page.goto('/console/approvals');
    await expect(railList(page, 'Queues').getByRole('link', { name: 'Approvals', exact: true })).toBeVisible();
    for (const name of ['Approve the change…', 'Decline…']) {
        const off = page.getByRole('button', { name });
        await expect(off).toHaveAttribute('aria-disabled', 'true');
        await expect(off).toHaveAccessibleDescription(/^Off because you asked for this change/);
        await off.focus();
        await expect(off).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('dialog')).toHaveCount(0);
    }
    await page.locator('#approval-off-why').focus();
    await expect(page.locator('#approval-off-why')).toBeFocused();
    await expectNoViolations(page, "the Approvals page with one's own request");
    await expectWorksAt200PercentZoom(page, "the Approvals page with one's own request");

    // Withdrawn from the Platform Rate page by keyboard: announced, and focus is not lost with the button.
    await page.goto('/console/platform-rate');
    await page.getByRole('button', { name: 'Withdraw the request…' }).focus();
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Withdraw your request?' })).toBeVisible();
    await expectNoViolations(page, 'the withdraw dialog');
    await dialog.getByRole('button', { name: 'Withdraw the request' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(status.filter({ hasText: 'Withdrew the request. The rate has not changed.' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'In force now' })).toBeFocused();
    await expect(page.locator('[data-waiting-request]')).toHaveCount(0);
    await change.click();
    await fillRate('1,414.50');

    // Above 10%: an Admin is asked to override with a reason; going back keeps what was typed.
    await rate.fill('13,680');
    await rate.press('Enter');
    await expect(
        dialog.getByRole('heading', { name: 'Override the check and set ₦13,680.00 to the dollar?' }),
    ).toBeVisible();
    await expect(dialog).toContainText('is 900% above ₦1,368.00');
    await expect
        .poll(() => page.evaluate(() => document.activeElement?.closest('.fi-modal-window')?.textContent ?? ''))
        .toContain('Override the check');
    await expectNoViolations(page, 'the override dialog');
    await dialog.getByLabel('Reason for the override').fill('');
    await dialog.getByRole('button', { name: 'Override and set the rate' }).click();
    await expect(summary).toContainText('There is 1 problem. Nothing was saved.');
    await expect(summary).toBeFocused();
    await expectErrorTiedToField(
        page,
        dialog.getByLabel('Reason for the override'),
        'Give a reason for the change. It is kept on record',
    );
    await expectNoViolations(page, 'the override dialog with an error');
    await expectWorksAt200PercentZoom(page, 'the override dialog with an error');
    await dialog.getByRole('button', { name: 'Go back' }).click();
    await expect(dialog.getByRole('heading', { name: 'Change the Platform Rate' })).toBeVisible();
    await expect(rate).toHaveValue('13,680');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('[data-rate]')).toHaveText('₦1,368.00 to the dollar');

    // Reconfirm: one press, announced; focus stays on the button, now off, and its reason is read with it.
    const reconfirm = page.getByRole('button', { name: 'Reconfirm the rate' });
    await expect(reconfirm).not.toHaveAttribute('aria-disabled', /.*/);
    await reconfirm.focus();
    expect(await focusRingWidth(page)).toBe('3px');
    await page.keyboard.press('Enter');
    await expect(status.filter({ hasText: 'Reconfirmed the rate for today' })).toBeVisible();
    await expect(reconfirm).toHaveAttribute('aria-disabled', 'true');
    await expect(reconfirm).toHaveAccessibleDescription(/^Off because the rate was reconfirmed today at .+ by Ada F\./);
    await expect(reconfirm).toBeFocused();
    await expect(history.locator('tbody tr')).toHaveCount(4);
    await page.locator('#platform-rate-off-why').focus();
    await expect(page.locator('#platform-rate-off-why')).toBeFocused();
    await expectNoViolations(page, 'the Platform Rate page, reconfirmed');

    // A small change is in force at once, and announced.
    await change.click();
    await rate.fill('1,370');
    await dialog.getByLabel('Where it comes from').fill("Our bank's dollar rate at 11:00 am");
    await dialog.getByLabel('Spread, in naira').fill('0');
    await dialog.getByLabel('Reason').fill('A small move');
    await dialog.getByRole('button', { name: 'Save the rate' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(status.filter({ hasText: 'The Platform Rate is now ₦1,370.00 to the dollar.' })).toBeVisible();
    await expect(history.locator('tbody tr').first()).toContainText('+₦2.00, +0.15%');
    await expectWorksAt200PercentZoom(page, 'the Platform Rate page, reconfirmed');

    // One more request, for the next test's second person.
    await change.click();
    await fillRate('1,420');
    await rate.press('Enter');
    await dialog.getByRole('button', { name: 'Ask a second person' }).click();
    await expect(page.locator('[data-waiting-request]')).toContainText('Platform Rate: ₦1,370.00 to ₦1,420.00');
});

test('the Approvals page as Finance: from the Platform Rate page to an approval by keyboard, both names in the history, an earlier decline read by whoever asked', async ({
    page,
}) => {
    await firstStep(page, { email: financeEmail, password: financePassword });
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(financeSecret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/platform-rate');
    await expect(page.getByRole('region', { name: 'A change is waiting for a second person' })).toBeVisible();
    await expectNoViolations(page, 'the Platform Rate page for a second person');
    await page.getByRole('link', { name: 'Open it on the Approvals page' }).press('Enter');
    await page.waitForURL('**/console/approvals?request=*');

    const heading = page.locator('#approval-heading');
    await expect(heading).toHaveText('Platform Rate: ₦1,370.00 to ₦1,420.00');
    await page.getByRole('button', { name: 'Approve the change…' }).focus();
    await page.keyboard.press('Enter');
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await dialog.getByLabel('Your note (optional)').focus();
    await page.keyboard.type('Matches the quote');
    await page.keyboard.press('Tab');
    await dialog.getByRole('button', { name: 'Approve the change' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(
        page
            .locator('main')
            .getByRole('status')
            .filter({ hasText: 'Approved. The Platform Rate is now ₦1,420.00 to the dollar.' }),
    ).toBeVisible();
    await expect(heading).toBeFocused();
    await expect(page.locator('[data-outcome]')).toContainText(/^Approved by Dayo F\. at /);
    // The bank details an Admin entered still wait for Finance.
    await expect(
        page.getByRole('list', { name: 'Waiting for a second person' }).getByRole('button', {
            name: /Bank details: Brightwave Wholesale Ltd/,
        }),
    ).toBeVisible();
    await expectNoViolations(page, 'the Approvals page, approved');

    // The reason an Admin gave for declining Finance's own request.
    await page
        .getByRole('list', { name: 'No longer waiting' })
        .getByRole('button', { name: /Declined by Ada F\./ })
        .press('Enter');
    await expect(heading).toHaveText('Platform Rate: ₦1,368.00 to ₦1,414.50');
    await expect(heading).toBeFocused();
    await expect(page.locator('[data-closing-note]')).toHaveText('The quote is from yesterday');

    await page.goto('/console/platform-rate');
    await expect(page.locator('[data-rate]')).toHaveText('₦1,420.00 to the dollar');
    const latest = page.getByRole('table').locator('tbody tr').first();
    await expect(latest).toContainText('Ada F.');
    await expect(latest).toContainText('Dayo F.');
    await expectWorksAt200PercentZoom(page, 'the Platform Rate page after an approval');

    // The VAT change an Admin asked for: no button to ask on the page, and agreed to by keyboard.
    await page.goto('/console/pricing-and-rules');
    const vat = page.getByRole('region', { name: 'VAT', exact: true });
    await expect(vat).toContainText('A change is waiting for a second person');
    await expect(vat.getByRole('button', { name: /^(Change|Withdraw)/ })).toHaveCount(0);
    await expectNoViolations(page, 'the Pricing and rules page for a second person');
    await vat.getByRole('link', { name: 'Open it on the Approvals page' }).press('Enter');
    await page.waitForURL('**/console/approvals?request=*');
    await expect(heading).toHaveText('VAT rate: 7.5% to 10%');
    await expect(page.getByRole('row', { name: /NVR-0208/ })).toContainText('₦188,416.25');
    await expectNoViolations(page, 'a VAT change on the Approvals page');
    await expectWorksAt200PercentZoom(page, 'a VAT change on the Approvals page');
    await page.getByRole('button', { name: 'Approve the change…' }).press('Enter');
    await dialog.getByRole('button', { name: 'Approve the change' }).press('Enter');
    await expect(
        page.locator('main').getByRole('status').filter({ hasText: 'Approved. The VAT rate is now 10%.' }),
    ).toBeVisible();
    await expect(page.getByRole('row', { name: /NVR-0208/ })).toHaveCount(0);
});

test('Operations: a rail of its own groups only, and the Staff page refused in words naming who can', async ({
    page,
}) => {
    await firstStep(page, { email: operationsEmail, password: operationsPassword });
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(operationsSecret));
    await page.waitForURL('**/console/today');

    // Only the groups the role can use: Queues with Today, the current place. No People group, nothing greyed out.
    await expect(railList(page, 'Queues')).toBeVisible();
    await expect(railList(page, 'Queues').getByRole('link', { name: 'Today' })).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('.fi-sidebar-nav').getByRole('list', { name: 'People' })).toHaveCount(0);
    await expect(page.locator('.fi-sidebar-nav').getByRole('link', { name: 'Staff' })).toHaveCount(0);
    await expectNoViolations(page, 'the Today page for Operations');

    // Following a link to the Staff page: refused by the server, inside the console shell, naming who can.
    const response = await page.goto('/console/staff');
    expect(response?.status()).toBe(403);
    await expectOneTopHeading(page);
    await expect(page.getByText('The Staff page is for Admins. Ask Ada Founder.')).toBeVisible();
    await expect(page.getByText('Staff console', { exact: true })).toBeVisible();
    await expect(page.getByText('Access denied')).toHaveCount(0);
    await expect(page.getByRole('table')).toHaveCount(0);
    await expectNoViolations(page, 'the refused Staff page');
    await expectWorksAt200PercentZoom(page, 'the refused Staff page');

    // The Audit trail page is not in the rail for Operations, and is refused on load in words naming who can.
    await expect(page.locator('.fi-sidebar-nav').getByRole('link', { name: 'Audit trail' })).toHaveCount(0);
    const auditResponse = await page.goto('/console/audit-trail');
    expect(auditResponse?.status()).toBe(403);
    await expectOneTopHeading(page);
    await expect(page.getByText('The Audit trail page is for Admins. Ask Ada Founder.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Check the chain' })).toHaveCount(0);
    await expectNoViolations(page, 'the refused Audit trail page');

    // The Pricing and rules page opens read-only: the same values, no change buttons, nothing shown disabled.
    await page.goto('/console/pricing-and-rules');
    await expect(railList(page, 'Rules').getByRole('link', { name: 'Pricing and rules' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    await expectOneTopHeading(page);
    await expect(page.getByText('Set by an Admin. Only an Admin can change these.')).toBeVisible();
    await expect(page.getByRole('table').locator('caption')).toContainText('Platform Markup by Product Range');
    await expect(
        page.getByRole('button', {
            name: /^(Add a Product Range|Change markup|Rename|Retire|Change the floor|Change the VAT rate|Withdraw)/,
        }),
    ).toHaveCount(0);
    await expect(page.locator('main [disabled]')).toHaveCount(0);
    await expectNoViolations(page, 'the read-only Pricing and rules page');
    await expectWorksAt200PercentZoom(page, 'the read-only Pricing and rules page');

    // The Platform Rate page opens read-only too.
    await page.goto('/console/platform-rate');
    await expect(railList(page, 'Money').getByRole('link', { name: 'Platform Rate' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    await expect(page.locator('[data-rate]')).toContainText('to the dollar');
    await expect(page.getByText('Set by Finance or an Admin. Only they can change or reconfirm it.')).toBeVisible();
    await expect(page.getByRole('button', { name: /^(Reconfirm|Change|Set)/ })).toHaveCount(0);
    await expectNoViolations(page, 'the read-only Platform Rate page');
});

test('the Suppliers pages as Admin: chips with counts, dialogs, the checklist in words, the dashed button and its reason, 200% zoom', async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/suppliers');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Suppliers');
    await expect(railList(page, 'Catalogue').getByRole('link', { name: 'Suppliers' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    await expect(page.getByRole('table').getByRole('columnheader')).toHaveText([
        'Supplier',
        'Status',
        'Products',
        'Checklist',
    ]);
    await expect(page.getByRole('row', { name: /Brightwave Wholesale/ })).toContainText('Not approved');
    await expect(page.getByRole('row', { name: /Northgate Distribution/ })).toContainText('9 of 9 clear');
    await expect(page.getByRole('row', { name: /Sentinel Imports/ })).toContainText('Approved with a reason');
    await expect(page.getByText('Only an Admin approves Suppliers or changes the checklist.')).toHaveCount(0);
    await expectNoViolations(page, 'the Suppliers list');

    // The chips: toggle buttons with counts; the one in use is pressed.
    const chips = page.getByRole('group', { name: 'Show Suppliers' });
    await expect(chips.getByRole('button', { name: 'All · 3' })).toHaveAttribute('aria-pressed', 'true');
    await chips.getByRole('button', { name: 'Not approved · 1' }).click();
    await expect(chips.getByRole('button', { name: 'Not approved · 1' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByRole('row', { name: /Northgate Distribution/ })).toHaveCount(0);
    await expect(page.getByRole('row', { name: /Brightwave Wholesale/ })).toBeVisible();
    await chips.getByRole('button', { name: 'All · 3' }).click();
    await expect(page.getByRole('row', { name: /Northgate Distribution/ })).toBeVisible();

    // The add dialog: only the legal name is required, and a window of 0 days is refused beside its field.
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await page.getByRole('button', { name: 'Add a supplier…' }).click();
    await expect(dialog.getByRole('heading', { name: 'Add a supplier' })).toBeVisible();
    await expect(dialog.getByLabel('Legal name')).toHaveAttribute('required', /.*/);
    await expectNoViolations(page, 'the add supplier dialog');
    await dialog.getByLabel('Legal name').fill('Checking Ltd');
    await dialog.getByLabel('Dead-on-arrival window, in days').fill('0');
    await dialog.getByRole('button', { name: 'Add the supplier' }).click();
    await expectErrorTiedToField(
        page,
        dialog.getByLabel('Dead-on-arrival window, in days'),
        'Enter the dead-on-arrival window as a whole number of days, 1 or more.',
    );
    await expectNoViolations(page, 'the add supplier dialog with an error');
    await expectWorksAt200PercentZoom(page, 'the add supplier dialog');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // The settings dialog: the three terms are always required, in words, not as greyed-out boxes.
    await page.getByRole('button', { name: 'Onboarding settings…' }).click();
    await expect(dialog.getByRole('heading', { name: 'Supplier onboarding settings' })).toBeVisible();
    await expect(dialog.getByText('Returns terms: always required.')).toBeVisible();
    await expect(dialog.getByRole('checkbox', { name: 'Business details is required' })).toBeChecked();
    await expect(dialog.locator('[disabled]')).toHaveCount(0);
    await expectNoViolations(page, 'the onboarding settings dialog');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await expectWorksAt200PercentZoom(page, 'the Suppliers list');

    // A Supplier with gaps: its sections, the checklist in words, and the off button with its reason.
    await page
        .getByRole('row', { name: /Brightwave Wholesale/ })
        .getByRole('link', { name: 'Brightwave Wholesale Ltd' })
        .click();
    await page.waitForURL('**/console/suppliers/*');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Brightwave Wholesale Ltd');
    await expect(railList(page, 'Catalogue').getByRole('link', { name: 'Suppliers' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    for (const section of [
        'Business details',
        'Contacts',
        'Agreement terms',
        'Papers',
        'Bank details',
        'Onboarding checklist',
    ]) {
        await expect(page.getByRole('heading', { level: 2, name: section })).toBeVisible();
    }

    const checklist = page.getByRole('list', { name: 'Onboarding checklist' });
    await expect(checklist.getByRole('listitem')).toHaveCount(11);
    await expect(checklist.getByRole('listitem').first()).toContainText('Business details');
    await expect(checklist.getByRole('listitem').first()).toContainText('Needs action');
    await expect(checklist.getByRole('listitem').nth(3)).toContainText('Clear · 14 days');

    const off = page.getByRole('button', { name: 'Approve the supplier' });
    await expect(off).toHaveAttribute('aria-disabled', 'true');
    await expect(off).toHaveAccessibleDescription(/^Off because 7 required items need action:/);
    await off.focus();
    expect(await focusRingWidth(page)).toBe('3px');
    await page.keyboard.press('Tab');
    await expect(page.getByRole('button', { name: 'Approve with a reason…' })).toBeFocused();
    const reason = page.locator('#supplier-approve-why');
    await reason.focus();
    await expect(reason).toBeFocused();
    await expect(reason).toContainText('Off because 7 required items need action');
    await expectNoViolations(page, 'a Supplier with gaps');

    // Approve with a reason: an empty reason is refused beside the field; cancelled, nothing changes.
    await page.getByRole('button', { name: 'Approve with a reason…' }).click();
    await expect(
        dialog.getByRole('heading', { name: 'Approve Brightwave Wholesale Ltd with a reason?' }),
    ).toBeVisible();
    await expect(dialog.getByLabel('Reason')).toHaveAttribute('required', /.*/);
    await expect(dialog).toContainText('Off because 7 required items need action');
    await expectNoViolations(page, 'the approve with a reason dialog');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // The edit dialog asks for a reason.
    await page.getByRole('button', { name: 'Edit details…' }).click();
    await expect(dialog.getByRole('heading', { name: 'Edit Brightwave Wholesale Ltd' })).toBeVisible();
    await expect(dialog.getByLabel('Reason')).toBeVisible();
    await expectNoViolations(page, 'the edit supplier dialog');
    await expectWorksAt200PercentZoom(page, 'the edit supplier dialog');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // History: read-only.
    await page.getByRole('button', { name: 'History' }).click();
    await expect(dialog.getByRole('heading', { name: 'History of Brightwave Wholesale Ltd' })).toBeVisible();
    await expect(dialog.getByRole('list', { name: 'History, newest first' })).toBeVisible();
    await expectNoViolations(page, 'the Supplier History dialog');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await expectWorksAt200PercentZoom(page, 'a Supplier with gaps');

    // The Supplier approved with a reason shows that reason.
    await page.goto('/console/suppliers');
    await page.getByRole('link', { name: 'Sentinel Imports Nigeria Ltd' }).click();
    await page.waitForURL('**/console/suppliers/*');
    await expect(page.locator('[data-approval-reason]')).toContainText('Counterfeit term agreed by phone');
    await expectNoViolations(page, 'a Supplier approved with a reason');
});

test("a Supplier's bank details as Admin: masked and read in words, the off button and its reason, shown in full with a reason code by keyboard, asked for, 200% zoom", async ({
    page,
    context,
}) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    // Waiting for Finance: its state in words, and the change button off with its reason.
    await page.goto('/console/suppliers');
    await page.getByRole('link', { name: 'Brightwave Wholesale Ltd' }).click();
    await page.waitForURL('**/console/suppliers/*');
    const panel = page.getByRole('region', { name: 'Bank details' });
    await expect(panel).toContainText('Bank details waiting for Finance');
    await expect(panel.locator('[data-masked-number] .sr-only')).toHaveText('ending in 8823');
    await expect(panel.locator('[data-masked-number] [aria-hidden="true"]')).toHaveText('•••• 8823');
    const off = panel.getByRole('button', { name: 'Add bank details…' });
    await expect(off).toHaveAttribute('aria-disabled', 'true');
    await expect(off).toHaveAccessibleDescription(/^Off because a change already waits for Finance\./);
    await expectNoViolations(page, 'bank details waiting for Finance');

    // In force: shown in full only after a reason code.
    await page.goto('/console/suppliers');
    await page.getByRole('link', { name: 'Northgate Distribution Ltd' }).click();
    await page.waitForURL('**/console/suppliers/*');
    await expect(panel).toContainText('Bank details on file');
    await expect(panel.locator('[data-masked-number] .sr-only')).toHaveText('ending in 4417');
    await expect(page.getByText('0690384417')).toHaveCount(0);
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    const summary = dialog.locator('[data-error-summary]');
    await panel.getByRole('button', { name: 'Show full details… in force now' }).focus();
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Show the full bank details?' })).toBeVisible();
    await expect(dialog.getByLabel('Note')).toBeHidden();
    await dialog.getByRole('button', { name: 'Show the details' }).press('Enter');
    await expect(summary).toBeFocused();
    const why = dialog.getByLabel('Why you need them');
    await expectErrorTiedToField(page, why, 'Choose why you need the full details.');
    await expectNoViolations(page, 'the show bank details dialog with an error');
    await why.selectOption({ label: 'Other, with a note' });
    await expect(dialog.getByLabel('Note')).toBeVisible();
    await dialog.getByRole('button', { name: 'Show the details' }).press('Enter');
    await expectErrorTiedToField(page, dialog.getByLabel('Note'), 'Say in the note why you need them.');
    await expectWorksAt200PercentZoom(page, 'the show bank details dialog');
    await why.selectOption({ label: 'Paying the Supplier' });
    await dialog.getByRole('button', { name: 'Show the details' }).press('Enter');

    const full = dialog.locator('[data-bank-details-in-full]');
    await expect(full).toContainText('0690384417');
    await expect(full).toBeFocused();
    await expectNoViolations(page, 'the full bank details');
    await expectWorksAt200PercentZoom(page, 'the full bank details');
    await dialog.getByRole('button', { name: 'Copy the Account number' }).press('Enter');
    await expect(dialog.getByRole('button', { name: 'Copied the Account number' })).toBeVisible();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('0690384417');
    await expect(dialog.getByRole('button', { name: 'Copy the Account number' })).toBeVisible();

    // Closed: gone from the page, and focus is back in the panel.
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect.poll(async () => (await page.content()).includes('0690384417')).toBe(false);
    await expect(panel.getByRole('button', { name: 'Show full details… in force now' })).toBeFocused();

    // A change: every refusal at once, the dollar fields only for dollars, then asked for.
    await panel.getByRole('button', { name: 'Change bank details…' }).focus();
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Bank details of Northgate Distribution Ltd' })).toBeVisible();
    await expect(dialog.getByLabel('Account number')).toHaveValue('');
    await expect(dialog.getByLabel('SWIFT or BIC code')).toBeHidden();
    await dialog.getByLabel('Currency of the account').selectOption({ label: 'US dollars (USD)' });
    await expect(dialog.getByLabel('SWIFT or BIC code')).toBeVisible();
    await expectNoViolations(page, 'the change bank details dialog');
    await dialog.getByRole('button', { name: 'Ask Finance to agree' }).press('Enter');
    await expect(summary).toContainText('There are 6 problems. Nothing was saved.');
    await expect(summary).toBeFocused();
    await expectErrorTiedToField(page, dialog.getByLabel('SWIFT or BIC code'), 'Enter the SWIFT or BIC code.');
    await expectNoViolations(page, 'the change bank details dialog with errors');
    await expectWorksAt200PercentZoom(page, 'the change bank details dialog');
    await summary.getByRole('link', { name: 'Enter the account number.' }).press('Enter');
    await expect(dialog.getByLabel('Account number')).toBeFocused();
    await dialog.getByLabel('Currency of the account').selectOption({ label: 'Naira (NGN)' });
    await dialog.getByLabel('Bank', { exact: false }).first().fill('Example Bank of Abuja');
    await dialog.getByLabel('Account name').fill('Northgate Distribution Ltd');
    await dialog.getByLabel('Account number').fill('0123987654');
    await dialog.getByLabel('Reason').fill('They moved banks');
    await dialog.getByRole('button', { name: 'Ask Finance to agree' }).press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(
        page.locator('main').getByRole('status').filter({ hasText: 'Asked Finance to agree to these bank details.' }),
    ).toBeVisible();
    await expect(page.locator('#supplier-bank-heading')).toBeFocused();
    await expect(panel).toContainText('Bank details waiting for Finance');
    await expectNoViolations(page, 'bank details in force with a change waiting');
    await expectWorksAt200PercentZoom(page, 'bank details in force with a change waiting');

    // On the Approvals page an Admin who asked cannot decide it.
    await page.goto('/console/approvals');
    await page.getByRole('button', { name: /^Bank details: Northgate Distribution Ltd Asked by you/ }).press('Enter');
    await expect(page.locator('#approval-heading')).toHaveText('Bank details of Northgate Distribution Ltd');
    await expect(page.getByRole('button', { name: 'Approve the change…' })).toHaveAttribute('aria-disabled', 'true');
    await expectNoViolations(page, "an Admin's own bank details request");
});

test("a Supplier's bank details as Finance: Approve off until they are shown, then agreed by keyboard", async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page, { email: financeEmail, password: financePassword });
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(financeSecret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/approvals');
    await page.getByRole('button', { name: /Bank details: Brightwave Wholesale Ltd/ }).press('Enter');
    await expect(page.locator('#approval-heading')).toHaveText('Bank details of Brightwave Wholesale Ltd');
    const approve = page.getByRole('button', { name: 'Approve the change…' });
    await expect(approve).toHaveAttribute('aria-disabled', 'true');
    await expect(approve).toHaveAccessibleDescription(/^Off until you have seen what you are agreeing to/);
    await expect(page.getByRole('button', { name: 'Decline…' })).toBeVisible();
    await expectNoViolations(page, 'bank details not shown yet on the Approvals page');
    await expectWorksAt200PercentZoom(page, 'bank details not shown yet on the Approvals page');

    await page.getByRole('link', { name: 'Open the bank details of Brightwave Wholesale Ltd' }).press('Enter');
    await page.waitForURL('**/console/suppliers/*');
    const panel = page.getByRole('region', { name: 'Bank details' });
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await expect(panel.getByRole('button', { name: /^(Add|Change) bank details/ })).toHaveCount(0);
    await panel.getByRole('button', { name: 'Show full details… waiting for Finance' }).press('Enter');
    await dialog.getByLabel('Why you need them').selectOption({ label: 'Checking with the Supplier or bank' });
    await dialog.getByRole('button', { name: 'Show the details' }).press('Enter');
    await expect(dialog.locator('[data-bank-details-in-full]')).toContainText('771905528823');
    await expect(dialog.getByRole('button', { name: 'Copy the SWIFT or BIC code' })).toBeVisible();
    await dialog.getByRole('button', { name: 'Close' }).last().press('Enter');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await panel.getByRole('link', { name: 'decide on the Approvals page' }).press('Enter');
    await page.waitForURL('**/console/approvals?request=*');
    await expect(approve).not.toHaveAttribute('aria-disabled', 'true');
    await approve.press('Enter');
    await dialog.getByRole('button', { name: 'Approve the change' }).press('Enter');
    await expect(
        page
            .locator('main')
            .getByRole('status')
            .filter({ hasText: 'Approved. Brightwave Wholesale Ltd now has these bank details in force.' }),
    ).toBeVisible();
    await expect(page.locator('[data-outcome]')).toContainText(/^Approved by Dayo F\. at /);
    await expectNoViolations(page, 'bank details agreed to');
});

test('the Suppliers pages as Operations: add and edit, no approve or settings buttons, one line instead, nothing greyed out', async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page, { email: operationsEmail, password: operationsPassword });
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(operationsSecret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/suppliers');
    await expect(railList(page, 'Catalogue').getByRole('link', { name: 'Suppliers' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    await expectOneTopHeading(page);
    await expect(page.getByText('Only an Admin approves Suppliers or changes the checklist.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Add a supplier…' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Onboarding settings…' })).toHaveCount(0);
    await expect(page.locator('main [disabled], main [aria-disabled="true"]')).toHaveCount(0);
    await expectNoViolations(page, 'the Suppliers list for Operations');

    await page.getByRole('link', { name: 'Brightwave Wholesale Ltd' }).click();
    await page.waitForURL('**/console/suppliers/*');
    await expectOneTopHeading(page);
    await expect(page.getByText('Only an Admin approves Suppliers or changes the checklist.')).toBeVisible();
    await expect(page.getByRole('button', { name: /^Approve/ })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Edit details…' })).toBeVisible();
    const bank = page.getByRole('region', { name: 'Bank details' });
    await expect(bank.locator('p')).toHaveText(['Bank details on file']);
    await expect(bank.getByRole('button')).toHaveCount(0);
    expect(await page.content()).not.toMatch(/771905528823|ending in|•••• /);
    await expect(page.locator('main [disabled], main [aria-disabled="true"]')).toHaveCount(0);
    await expectNoViolations(page, 'a Supplier for Operations');
    await expectWorksAt200PercentZoom(page, 'a Supplier for Operations');
});

test("a Supplier's papers as Operations: added by keyboard, checked, replaced, refused, opened and withdrawn, each said in words, 200% zoom", async ({
    page,
}) => {
    await waitForNextCode();
    await firstStep(page, { email: operationsEmail, password: operationsPassword });
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(operationsSecret));
    await page.waitForURL('**/console/today');
    await page.goto('/console/suppliers');

    // The seeded Supplier: every version in words.
    await page.getByRole('link', { name: 'Northgate Distribution Ltd' }).click();
    await page.waitForURL('**/console/suppliers/*');
    const panel = page.locator('[data-papers]');
    const row = (name: RegExp): Locator => panel.getByRole('row', { name });
    await expect(row(/^Signed supplier agreement .* Version 2 Current/)).toBeVisible();
    await expect(row(/^Signed supplier agreement .* Version 1 Replaced by /)).toBeVisible();
    await expect(row(/^CAC certificate Version 1 Current No expiry date PDF/)).toBeVisible();
    await expectNoViolations(page, 'a Supplier with papers');
    await expectWorksAt200PercentZoom(page, 'a Supplier with papers');

    await page.goto('/console/suppliers');
    await page.getByRole('link', { name: 'Brightwave Wholesale Ltd' }).click();
    await page.waitForURL('**/console/suppliers/*');
    await expect(panel.getByText('No papers on file yet.')).toBeVisible();
    const status = panel.locator('[data-paper-status]');
    const dialog = panel.getByRole('dialog');
    const add = panel.getByRole('button', { name: 'Add a paper…' });
    const checklist = page.getByRole('list', { name: 'Onboarding checklist' });
    const letter = 'Authorised-distributor letter: Hikvision';
    const pdf = { name: 'letter.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.7\n1 0 obj\n%%EOF\n') };

    // The dialog, by keyboard; its refusals at the top and beside each field.
    await add.focus();
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('heading', { name: 'Add a paper' })).toBeVisible();
    await expect(dialog.getByLabel(/^Paper/)).toBeFocused();
    expect(await focusRingWidth(page)).toBe('3px');
    await expectNoViolations(page, 'the add a paper dialog');
    await dialog.getByLabel(/^Paper/).selectOption({ label: 'Authorised-distributor letter' });
    await dialog.getByRole('button', { name: 'Upload the paper' }).focus();
    await page.keyboard.press('Enter');
    const summary = dialog.getByRole('group', { name: 'Nothing was sent' });
    await expect(summary).toBeFocused();
    await expect(summary.getByRole('link')).toHaveText([
        'Give this paper a name, such as its brand.',
        'Enter the date this paper expires.',
        'Choose the file.',
    ]);
    await expectErrorTiedToField(page, dialog.getByLabel(/^Name/), 'Give this paper a name, such as its brand.');
    await expectErrorTiedToField(page, dialog.getByLabel(/^Expiry date/), 'Enter the date this paper expires.');
    await expectErrorTiedToField(page, dialog.getByLabel(/^File/), 'Choose the file.');
    await expectNoViolations(page, 'the add a paper dialog with errors');
    await expectWorksAt200PercentZoom(page, 'the add a paper dialog');
    await dialog.getByLabel(/^Name/).fill('Hikvision');
    await dialog.getByLabel(/^Expiry date/).fill('2020-01-01');
    await dialog.getByLabel(/^File/).setInputFiles(pdf);
    await dialog.getByRole('button', { name: 'Upload the paper' }).click();
    await expect(summary.getByRole('link')).toHaveText(['This paper has already expired.']);

    // Sent, checked and on file, each announced; focus is back on the button.
    await dialog.getByLabel(/^Expiry date/).fill('2099-06-18');
    await dialog.getByRole('button', { name: 'Upload the paper' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(add).toBeFocused();
    await expect(status).toHaveText(`${letter}: Checked. Version 1 is on file.`);
    await expect(row(/Hikvision Version 1 Current 18 Jun 2099 PDF/)).toBeVisible();
    await expect(checklist.getByRole('listitem').nth(9)).toContainText('Clear · expires 18 Jun 2099');

    // A new version, from the row; the one before is Replaced.
    await row(/Hikvision Version 1/)
        .getByRole('button', { name: `New version… of ${letter}` })
        .click();
    await expect(dialog.getByRole('heading', { name: `Upload a new version of ${letter}` })).toBeVisible();
    await expect(dialog.getByLabel(/^Name/)).toHaveValue('Hikvision');
    await expect(dialog.getByLabel(/^Name/)).toBeDisabled();
    await dialog.getByLabel(/^Expiry date/).fill('2099-07-01');
    await dialog.getByLabel(/^File/).setInputFiles(pdf);
    await dialog.getByRole('button', { name: 'Upload the paper' }).click();
    await expect(status).toHaveText(`${letter}: Checked. Version 2 is on file.`);
    await expect(row(/Hikvision Version 1 Replaced by Chika Operations/)).toBeVisible();

    // A bad file: refused in one sentence, and dismissed.
    await add.click();
    await dialog.getByLabel(/^Paper/).selectOption({ label: 'CAC certificate' });
    await dialog.getByLabel(/^File/).setInputFiles({ ...pdf, name: 'cac.pdf', buffer: Buffer.from('not a paper') });
    await dialog.getByRole('button', { name: 'Upload the paper' }).click();
    await expect(status).toHaveText(
        'CAC certificate: This file cannot be kept as a paper. Use a PDF, JPEG, PNG or HEIC.',
    );
    await expectNoViolations(page, 'a paper refused');
    await panel.getByRole('button', { name: 'Dismiss CAC certificate' }).click();
    await expect(panel.locator('[data-paper-id]')).toHaveCount(0);
    await expect(page.locator('#supplier-papers-heading')).toBeFocused();

    // Opens in a new tab, from storage.
    const link = row(/Hikvision Version 2/).getByRole('link', { name: `Open ${letter}, version 2, in a new tab` });
    const opened = await page.request.get((await link.getAttribute('href')) ?? '');
    expect(opened.status()).toBe(200);
    expect(opened.headers()['content-type']).toBe('application/pdf');
    expect((await opened.body()).equals(pdf.buffer)).toBe(true);

    // Withdrawn with a reason: it stays listed, and its item needs action.
    const modal = page.locator('.fi-modal-open .fi-modal-window');
    await row(/Hikvision Version 2/)
        .getByRole('button', { name: /^Withdraw/ })
        .click();
    await expect(modal.getByRole('heading', { name: `Withdraw ${letter}, version 2?` })).toBeVisible();
    await expectNoViolations(page, 'the withdraw dialog');
    await modal.getByLabel('Reason').fill('Checked by the accessibility run');
    await modal.getByRole('button', { name: 'Withdraw this paper' }).click();
    await expect(row(/Hikvision Version 2 Withdrawn by Chika Operations/)).toContainText(
        'Checked by the accessibility run',
    );
    await expect(checklist.getByRole('listitem').nth(9)).toContainText('Needs action: not on file');
    await expect(page.locator('#supplier-papers-heading')).toBeFocused();
    await expectNoViolations(page, 'a Supplier with a withdrawn paper');
});

test('the Products pages as Operations: chips and search, the checklist in words, the off button and its reason, a reason dialog, the full-page form, the error summary, 200% zoom, and a draft kept when the session ends', async ({
    page,
    context,
}) => {
    // The longest test in the suite: give it room on a slow machine.
    test.setTimeout(600_000);

    const signInAsOperations = async (): Promise<void> => {
        await waitForNextCode();
        await firstStep(page, { email: operationsEmail, password: operationsPassword });
        await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(operationsSecret));
    };

    await signInAsOperations();
    await page.waitForURL('**/console/today');

    // The list: first in the Catalogue group, its columns, and "Add a product".
    await page.goto('/console/products');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Products');
    await expect(railList(page, 'Catalogue').getByRole('link', { name: 'Products' })).toHaveAttribute(
        'aria-current',
        'page',
    );
    await expect(page.getByRole('table').getByRole('columnheader')).toHaveText([
        'SKU',
        'Product',
        'Brand',
        'Model',
        'Status',
        'Active supplier',
    ]);
    await expect(page.getByRole('row', { name: /CAM-0415/ })).toContainText('Draft');
    await expect(page.getByRole('row', { name: /CAM-0415/ })).toContainText('1 of 6 clear');
    await expect(page.getByRole('row', { name: /NVR-0208/ })).toContainText('On sale');
    await expect(page.getByRole('row', { name: /NVR-0208/ })).toContainText('Northgate Distribution Ltd');
    await expect(page.getByRole('row', { name: /NVR-0104/ })).toContainText('Discontinued');
    await expect(page.getByRole('link', { name: 'Add a product' })).toBeVisible();
    await expectNoViolations(page, 'the Products list');

    // The chips: toggle buttons with counts; Needs attention holds the quarantined Product only.
    const chips = page.getByRole('group', { name: 'Show Products' });
    await expect(chips.getByRole('button', { name: 'All · 4' })).toHaveAttribute('aria-pressed', 'true');
    await chips.getByRole('button', { name: 'Needs attention · 1' }).click();
    await expect(chips.getByRole('button', { name: 'Needs attention · 1' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByRole('row', { name: /NVR-0416/ })).toContainText('Quarantined, not on sale');
    await expect(page.getByRole('row', { name: /CAM-0415/ })).toHaveCount(0);
    await chips.getByRole('button', { name: 'Drafts · 1' }).click();
    await expect(page.getByRole('row', { name: /CAM-0415/ })).toContainText('1 of 6 clear');
    await expect(page.getByRole('row', { name: /NVR-0208/ })).toHaveCount(0);
    await chips.getByRole('button', { name: 'All · 4' }).click();
    await expect(page.getByRole('row', { name: /NVR-0208/ })).toBeVisible();

    // Search: a near SKU still finds the Product, closest first; no match is said in words.
    const search = page.getByLabel('Search by SKU, name, brand or model');
    await search.fill('CAM-0145');
    await expect(page.getByRole('table')).toContainText('matching "CAM-0145"');
    await expect(page.getByRole('table').getByRole('row').nth(1)).toContainText('CAM-0415');
    await expectNoViolations(page, 'the Products list, searched');
    await search.fill('router');
    await expect(page.getByRole('table')).toContainText('No Products match "router".');
    await search.fill('');
    await expect(page.getByRole('row', { name: /NVR-0208/ })).toBeVisible();
    await expectWorksAt200PercentZoom(page, 'the Products list');

    // A complete Product: its Supplier Costs, and Admin's values as text with no control.
    await page.getByRole('link', { name: 'NVR-0208' }).click();
    await page.waitForURL('**/console/products/*');
    await expectOneTopHeading(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('NVR-0208 · 8-channel PoE NVR, 2 TB drive');
    for (const section of [
        'Identity',
        'Measures',
        'Returns and compliance',
        'Lifecycle and cost',
        'Stock and content',
    ]) {
        await expect(page.getByRole('heading', { level: 2, name: section })).toBeVisible();
    }
    const costs = page.getByRole('table', { name: 'Supplier Costs, in US dollars' });
    await expect(costs.getByRole('row', { name: /Northgate Distribution/ })).toContainText('USD 96.50');
    await expect(costs.getByRole('row', { name: /Sentinel Imports/ })).toContainText('USD 99.00');
    await expect(page.locator('[data-platform-markup]')).toContainText('25%, from Recorders');
    await expect(page.locator('[data-platform-markup]')).toContainText('Admin sets this');
    await expect(page.locator('[data-active-supplier]')).toContainText('Northgate Distribution Ltd');
    // Worked out from the rate and the VAT approved earlier: ₦1,420.00 and 10%.
    await expect(page.locator('[data-wholesale-price]')).toHaveText('USD 120.625');
    await expect(page.locator('[data-selling-price]')).toHaveText('₦188,416.25, VAT included');
    await expect(page.locator('[data-admins-values]').locator('input, select, button')).toHaveCount(0);
    await expect(page.locator('[data-lifecycle-status]')).toContainText('Active');
    await expect(page.locator('[data-lifecycle-status]')).toContainText('On sale');
    await expect(page.getByRole('list', { name: 'Before it can go live' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Make it active' })).toHaveCount(0);
    await expect(page.getByLabel('Reason for the change needed')).toBeVisible();
    await expectNoViolations(page, 'a complete Product');

    // "Set a cost…": a cost of zero is refused beside its field.
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await page.getByRole('button', { name: 'Set a cost…' }).click();
    await expect(dialog.getByRole('heading', { name: 'Set a Supplier Cost for NVR-0208' })).toBeVisible();
    await dialog.getByLabel('Supplier').selectOption({ label: 'Brightwave Wholesale Ltd' });
    await dialog.getByLabel('Cost, in US dollars').fill('0');
    await dialog.getByRole('button', { name: 'Set the cost' }).click();
    await expectErrorTiedToField(page, dialog.getByLabel('Cost, in US dollars'), 'A Supplier Cost must be above zero.');
    await expectNoViolations(page, 'the Set a cost dialog with an error');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // A lifecycle move asks for a reason, said who reads it; cancelled, nothing changes.
    await page.getByRole('button', { name: 'Quarantine…' }).click();
    await expect(dialog.getByRole('heading', { name: 'Quarantine NVR-0208?' })).toBeVisible();
    await expect(dialog.getByLabel('Reason')).toHaveAttribute('required', /.*/);
    await expect(dialog).toContainText('It stays Active but is taken off sale until it is released.');
    await expectNoViolations(page, 'the Quarantine dialog');
    await expectWorksAt200PercentZoom(page, 'the Quarantine dialog');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('[data-lifecycle-status]')).toContainText('On sale');

    // A quarantined Product: Active, off sale, and the reason it was set in its own panel.
    await page.goto('/console/products');
    await page.getByRole('link', { name: 'NVR-0416' }).click();
    await page.waitForURL('**/console/products/*');
    await expectOneTopHeading(page);
    await expect(page.locator('[data-lifecycle-status]')).toContainText('Quarantined, not on sale');
    await expect(page.locator('[data-quarantine-reason]')).toContainText(
        'A batch failed its power-on test at goods-in; held until the Supplier replies.',
    );
    await expect(page.getByRole('button', { name: 'Release from quarantine…' })).toBeVisible();
    await expectNoViolations(page, 'a quarantined Product');
    await expectWorksAt200PercentZoom(page, 'a quarantined Product');

    // A discontinued Product: every value read as text, no move offered.
    await page.goto('/console/products');
    await page.getByRole('link', { name: 'NVR-0104' }).click();
    await page.waitForURL('**/console/products/*');
    await expectOneTopHeading(page);
    await expect(page.locator('[data-lifecycle-status]')).toContainText('Discontinued');
    await expect(
        page.getByRole('button', { name: /Discontinue|Quarantine|Make it active|Save the changes/ }),
    ).toHaveCount(0);
    await expectNoViolations(page, 'a discontinued Product');
    await expectWorksAt200PercentZoom(page, 'a discontinued Product');

    // Adding a Product: an empty save lists what saving needs, at the top and beside each field.
    const summary = page.locator('[data-error-summary]');
    await page.goto('/console/products/new');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Add a product');
    await expect(page.getByLabel('SKU needed to save')).toBeVisible();
    await page.getByRole('button', { name: 'Save the draft' }).click();
    await expect(summary).toBeFocused();
    await expect(summary.getByRole('heading')).toHaveText('There are 3 problems. Nothing was saved.');
    await expectErrorTiedToField(page, page.getByLabel('Name needed to save'), "Enter the Product's name.");
    await expectNoViolations(page, 'adding a Product after a failed save');
    await expectWorksAt200PercentZoom(page, 'adding a Product after a failed save');

    // A Product with gaps: every label says needed or Optional in words, and no answer is preselected.
    // The browser's clock is installed first (it keeps running), so the session's end can be reached below.
    await page.clock.install();
    await page.goto('/console/products');
    await page.getByRole('link', { name: 'CAM-0415' }).click();
    await page.waitForURL('**/console/products/*');
    const productUrl = page.url();
    for (const question of [
        'Is it serialised? needed',
        'Is it a special order? needed',
        'Is it end-of-life? needed',
        'Is it refurbished or a demonstration unit? needed',
        'Is it software or a licence? needed',
    ]) {
        await expect(page.getByRole('radiogroup', { name: question })).toBeVisible();
    }
    await expect(page.locator('main input[type="radio"]:checked')).toHaveCount(0);
    await expect(page.getByLabel('Compliance reference needed for this range')).toBeVisible();
    await expect(page.getByLabel('Serial format Optional')).toBeVisible();

    // "Before it can go live": each line read with its state in words, and "Make it active" off with its reason.
    const goLive = page.getByRole('list', { name: 'Before it can go live' });
    await expect(goLive.getByRole('listitem')).toHaveCount(6);
    await expect(goLive.getByRole('listitem').first()).toContainText('A Product Range');
    await expect(goLive.getByRole('listitem').first()).toContainText('Clear · IP cameras');
    await expect(goLive.getByRole('listitem').nth(2)).toContainText('A Warranty Period or None');
    await expect(goLive.getByRole('listitem').nth(2)).toContainText('Needs action: not given');
    await expect(goLive.getByRole('listitem').last()).toContainText('Needs action: none chosen yet');
    const activateOff = page.getByRole('button', { name: 'Make it active' });
    await expect(activateOff).toHaveAttribute('aria-disabled', 'true');
    await expect(activateOff).toHaveAccessibleDescription(/^Off because 5 lines need action:/);
    await activateOff.focus();
    expect(await focusRingWidth(page)).toBe('3px');
    const activateWhy = page.locator('#product-activate-why');
    await activateWhy.focus();
    await expect(activateWhy).toBeFocused();
    await expect(activateWhy).toContainText('Off because 5 lines need action');
    await expectNoViolations(page, 'a Product with gaps');
    await expectWorksAt200PercentZoom(page, 'a Product with gaps');

    // A failed save: focus moves to the summary, each error links to its field, the same words sit
    // beside it, and every typed value stays.
    const brand = page.getByLabel('Brand needed');
    const packSize = page.getByLabel('Pack size needed');
    const warranty = page.getByLabel('Warranty Period, in months needed, or None');
    const none = page.getByLabel('None: it has no warranty');
    await brand.fill('Northgate Vision');
    await packSize.fill('0');
    await warranty.fill('24');
    await none.check();
    await page.getByRole('button', { name: 'Save the draft' }).click();
    await expect(summary).toBeFocused();
    await expect(summary.getByRole('heading')).toHaveText('There are 2 problems. Nothing was saved.');
    await expectErrorTiedToField(page, packSize, 'Enter the pack size as a whole number, 1 or more.');
    await expectErrorTiedToField(page, warranty, 'Give the Warranty Period in months or tick None, not both.');
    await summary.getByRole('link', { name: 'Enter the pack size as a whole number, 1 or more.' }).click();
    await expect(packSize).toBeFocused();
    await expect(packSize).toHaveValue('0');
    await expect(brand).toHaveValue('Northgate Vision');
    await expectNoViolations(page, 'a Product after a failed save');
    await expectWorksAt200PercentZoom(page, 'a Product after a failed save');

    // The session ends with those values unsaved: 12 hours pass, the console's script keeps them as a draft
    // and reloads, the server (holding no session now) asks for a sign-in, and the draft is offered back.
    await context.clearCookies();
    await page.clock.fastForward('12:01:00');
    await page.waitForURL('**/console/login');
    await signInAsOperations();
    await page.waitForURL(/\/console\/(today|products\/.+)$/);

    if (page.url() !== productUrl) {
        await page.goto(productUrl);
    }

    const banner = page.locator('[data-draft-banner]');
    await expect(banner).toBeVisible();
    await expect(brand).toHaveValue('Northgate');
    await banner.getByRole('button', { name: 'Put them back' }).click();
    await expect(brand).toHaveValue('Northgate Vision');
    await expect(packSize).toHaveValue('0');
    await expect(warranty).toHaveValue('24');
    await expect(none).toBeChecked();
});

test("a Product's photos as Operations: sent, checked, made main and removed, refusals in words, the reason field, 200% zoom", async ({
    page,
}) => {
    test.setTimeout(600_000);
    await waitForNextCode();
    await firstStep(page, { email: operationsEmail, password: operationsPassword });
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(operationsSecret));
    await page.waitForURL('**/console/today');
    await page.goto('/console/products');
    await page.getByRole('link', { name: 'CAM-0415' }).click();
    await page.waitForURL('**/console/products/*');

    const panel = page.locator('[data-photos]');
    const input = panel.getByLabel('Add photos');
    const status = panel.locator('[data-photo-status]');
    const row = (file: string): Locator => panel.locator('[data-photo-id]', { hasText: file });
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await expect(panel.getByRole('heading', { name: 'Photos' })).toBeVisible();
    await expect(panel.getByText('No photos yet.')).toBeVisible();
    await expectNoViolations(page, 'a Product with no photos');

    // Two pictures drawn here, and a file that is not one.
    const draw = async (colour: string): Promise<Buffer> =>
        Buffer.from(
            await page.evaluate((fill) => {
                const canvas = document.createElement('canvas');
                canvas.width = 800;
                canvas.height = 600;
                const context = canvas.getContext('2d');

                if (context !== null) {
                    context.fillStyle = fill;
                    context.fillRect(0, 0, 400, 600);
                }

                return canvas.toDataURL('image/png').split(',')[1] ?? '';
            }, colour),
            'base64',
        );
    const photo = async (file: string, colour: string) => ({
        name: file,
        mimeType: 'image/png',
        buffer: await draw(colour),
    });

    await input.focus();
    expect(await focusRingWidth(page)).toBe('3px');
    await input.setInputFiles([
        await photo('front.png', 'tomato'),
        await photo('back.png', 'teal'),
        { name: 'contract.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('%PDF-1.7 not a photo') },
    ]);

    await expect(row('front.png').locator('[data-photo-words]')).toHaveText('Ready');
    await expect(row('back.png').locator('[data-photo-words]')).toHaveText('Ready');
    await expect(row('contract.jpg').locator('[data-photo-words]')).toHaveText(
        'This is not a photo. Use a JPEG, PNG, WebP or HEIC.',
    );
    await expect(status).not.toBeEmpty();
    await expect(status).toHaveAttribute('aria-live', 'polite');
    await expect(row('front.png').locator('[data-main-photo]')).toHaveText('Main photo');
    await expect(row('contract.jpg').getByRole('button', { name: /^Make main/ })).toHaveCount(0);

    // The picture is really there, named after the Product.
    const picture = row('front.png').getByRole('img');
    await expect(picture).toHaveAttribute('alt', /camera/);
    await expect
        .poll(() => picture.evaluate((image) => (image instanceof HTMLImageElement ? image.naturalWidth : 0)))
        .toBeGreaterThan(0);
    await expectNoViolations(page, 'a Product with photos');
    await expectWorksAt200PercentZoom(page, 'a Product with photos');

    // Too big: refused beside the field, before anything is sent.
    await input.setInputFiles({
        name: 'huge.jpg',
        mimeType: 'image/jpeg',
        buffer: Buffer.alloc(10 * 1024 * 1024 + 1),
    });
    await expect(panel.locator('[data-photo-error="photo"]')).toContainText('10 MB');
    await expectErrorTiedToField(page, input, '10 MB');
    await expectNoViolations(page, 'a photo refused');

    // The buttons name their file.
    await row('back.png').getByRole('button', { name: 'Make main back.png' }).click();
    await expect(dialog.getByRole('heading', { name: 'Make back.png the main photo?' })).toBeVisible();
    await expectNoViolations(page, 'the Make main dialog');
    await dialog.getByRole('button', { name: 'Make it the main photo' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(row('back.png').locator('[data-main-photo]')).toBeVisible();

    await row('back.png').getByRole('button', { name: 'Remove back.png' }).click();
    await expect(dialog.getByRole('heading', { name: 'Remove back.png?' })).toBeVisible();
    await expectNoViolations(page, 'the Remove dialog');
    await expectWorksAt200PercentZoom(page, 'the Remove dialog');
    await dialog.getByRole('button', { name: 'Remove the photo' }).click();
    await expect(row('back.png')).toHaveCount(0);
    await expect(page.locator('#product-photos-heading')).toBeFocused();
    await expect(row('front.png').locator('[data-main-photo]')).toBeVisible();

    // An active Product asks for a reason, beside its field.
    await page.goto('/console/products');
    await page.getByRole('link', { name: 'NVR-0208' }).click();
    await page.waitForURL('**/console/products/*');
    await expect(row('nvr-0208-front.jpg').locator('[data-photo-words]')).toHaveText('Ready');
    const reason = panel.getByLabel(/^Reason for adding photos/);
    await input.setInputFiles(await photo('side.png', 'plum'));
    await expectErrorTiedToField(page, reason, 'reason');
    await expectNoViolations(page, 'an active Product asking for a reason');
    await reason.fill('A clearer picture');
    await input.setInputFiles(await photo('side.png', 'plum'));
    await expect(row('side.png').locator('[data-photo-words]')).toHaveText('Ready');
});

test('the Products pages as Admin: the "Set the Active Supplier…" dialog, 200% zoom', async ({ page }) => {
    test.setTimeout(600_000);
    await waitForNextCode();
    await firstStep(page);
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(secret));
    await page.waitForURL('**/console/today');

    await page.goto('/console/products');
    await page.getByRole('link', { name: 'CAM-0415' }).click();
    await page.waitForURL('**/console/products/*');
    const dialog = page.locator('.fi-modal-open .fi-modal-window');
    await page.getByRole('button', { name: 'Set the Active Supplier…' }).click();
    await expect(dialog.getByRole('heading', { name: 'Set the Active Supplier for CAM-0415' })).toBeVisible();
    await expect(dialog.getByLabel('Active Supplier')).toBeVisible();
    await expectNoViolations(page, 'the Set the Active Supplier dialog');
    await expectWorksAt200PercentZoom(page, 'the Set the Active Supplier dialog');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('with the app installed: the console still signs in and works, every page and Livewire call answered by the server', async ({
    page,
}) => {
    // The app's service worker covers the whole site; opening the app installs it.
    await page.goto('/');
    await page.evaluate(async () => {
        await navigator.serviceWorker.ready;
    });

    const fromWorker: string[] = [];
    let livewireCalls = 0;
    page.on('response', (response) => {
        const request = response.request();
        const path = new URL(response.url()).pathname;
        const isLivewireCall = request.method() === 'POST' && /^\/livewire(-[0-9a-f]+)?\//.test(path);
        livewireCalls += isLivewireCall ? 1 : 0;

        if ((request.resourceType() === 'document' || isLivewireCall) && response.fromServiceWorker()) {
            fromWorker.push(`${request.method()} ${path}`);
        }
    });

    // The previous test used this account's code; a code can be used once.
    await waitForNextCode();
    await firstStep(page, { email: operationsEmail, password: operationsPassword });
    await page.getByRole('textbox', { name: 'Code from your authenticator app' }).fill(totp(operationsSecret));
    await page.waitForURL('**/console/today');
    await expect(page.getByText('Staff console', { exact: true })).toBeVisible();

    const refused = await page.goto('/console/staff');
    expect(refused?.status()).toBe(403);
    await page.goto('/console/today');
    await expect(railList(page, 'Queues')).toBeVisible();

    // The worker really was in charge of these pages, or the check below proves nothing.
    expect(
        await page.evaluate(() => navigator.serviceWorker.controller !== null),
        'the worker controls the console',
    ).toBe(true);
    expect(livewireCalls, 'the sign-in steps went through Livewire').toBeGreaterThan(0);
    expect(fromWorker, 'console pages and Livewire calls answered by the worker').toEqual([]);
});
