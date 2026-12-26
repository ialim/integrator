import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { start } from './papers';
import { NO_CONNECTION, type PutPart } from './uploads';

const PAPER = '0193a000-0000-7000-8000-000000000001';
const URL = '/console/suppliers/s/papers';
const PART = 5 * 1024 * 1024;
const LETTER = 'Authorised-distributor letter: Hikvision';

function page(): void {
    document.head.innerHTML = '<meta name="csrf-token" content="token">';
    document.body.innerHTML = `
        <section data-papers data-url="${URL}" data-not-arrived="The file did not arrive. Try again.">
            <h2 id="supplier-papers-heading" tabindex="-1">Papers</h2>
            <button type="button" data-paper-open-dialog data-type="distributor_letter" data-name="Hikvision" data-label="${LETTER}">New version…</button>
            <ul data-paper-sending></ul>
            <p role="status" data-paper-status></p>
            <button type="button" data-paper-open-dialog>Add a paper…</button>
            <dialog data-paper-dialog><form method="dialog" data-paper-form>
                <h2 data-paper-heading>Add a paper</h2>
                <div data-paper-summary tabindex="-1" hidden><ul></ul></div>
                <select id="type" data-paper-field="type">
                    <option value="">Choose one</option>
                    <option value="signed_agreement" data-signed>Agreement</option>
                    <option value="cac_certificate">CAC</option>
                    <option value="distributor_letter" data-named data-expires>Letter</option>
                </select><p data-paper-error="type" hidden></p>
                <div data-paper-when="name" hidden><input id="name" data-paper-field="name"><p data-paper-error="name" hidden></p></div>
                <div data-paper-when="signed_on" hidden><input type="date" data-paper-field="signed_on"><p data-paper-error="signed_on" hidden></p></div>
                <span data-paper-expiry-need>Optional</span>
                <input id="expires" type="date" data-paper-field="expires_on"><p data-paper-error="expires_on" hidden></p>
                <input type="file" data-paper-field="paper"><p data-paper-error="paper" hidden></p>
                <button type="submit" data-paper-submit>Upload the paper</button>
                <button type="button" data-paper-cancel>Cancel</button>
            </form></dialog>
        </section>`;
    const dialog = find<HTMLDialogElement>('dialog');
    dialog.showModal = () => dialog.setAttribute('open', '');
    dialog.close = () => {
        dialog.removeAttribute('open');
        dialog.dispatchEvent(new Event('close'));
    };
}

function find<T extends Element>(selector: string): T {
    const found = document.querySelector<T>(selector);

    if (found === null) {
        throw new Error(`No ${selector} on the page.`);
    }

    return found;
}

const json = (body: unknown, status = 200): Response =>
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
const intent = (): Response =>
    json({ paper: PAPER, label: LETTER, state: 'uploading', urls: ['/1'], part_bytes: PART });
const status = (): string => find('[data-paper-status]').textContent;
const sending = (): string => find('[data-paper-sending]').textContent;
const isOpen = (): boolean => find('dialog').hasAttribute('open');
const press = (text: string): void =>
    Array.from(document.querySelectorAll('button'))
        .find((button) => !button.hidden && button.textContent === text)
        ?.click();

function choose(type: string): void {
    find<HTMLSelectElement>('#type').value = type;
    find('#type').dispatchEvent(new Event('change'));
}

function chooseFile(name = 'letter.pdf', size = 1000): void {
    const file = new File(['x'], name);
    Object.defineProperty(file, 'size', { value: size });
    Object.defineProperty(find('[data-paper-field="paper"]'), 'files', { value: [file], configurable: true });
}

const submit = (): boolean => find('form').dispatchEvent(new Event('submit', { cancelable: true }));

describe('the Papers panel', () => {
    const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();
    const refresh = vi.fn();
    let stop: () => void = () => undefined;
    const begin = (put: PutPart = async () => undefined): void => {
        stop = start(document, { put, refresh, wait: async () => undefined });
    };
    const bodies = (): Record<string, unknown>[] =>
        fetchMock.mock.calls
            .filter(([url, init]) => url === URL && init.method === 'POST')
            .map(([, init]) => JSON.parse(String(init.body)) as Record<string, unknown>);
    const urls = (): string[] => fetchMock.mock.calls.map(([url]) => url);

    beforeEach(() => {
        fetchMock.mockReset();
        refresh.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        page();
    });

    afterEach(() => {
        stop();
        vi.unstubAllGlobals();
    });

    it('shows only the fields the type has, and says whether it needs an expiry date', () => {
        begin();
        press('Add a paper…');
        expect(isOpen()).toBe(true);
        expect(document.activeElement).toBe(find('#type'));
        const shown = (): (boolean | string)[] => [
            !find<HTMLElement>('[data-paper-when="name"]').hidden,
            !find<HTMLElement>('[data-paper-when="signed_on"]').hidden,
            find('[data-paper-expiry-need]').textContent,
        ];
        expect(shown()).toEqual([false, false, 'Optional']);
        choose('signed_agreement');
        expect(shown()).toEqual([false, true, 'Optional']);
        choose('distributor_letter');
        expect(shown()).toEqual([true, false, 'needed']);
    });

    it('clears what was refused when the type changes', async () => {
        fetchMock.mockResolvedValue(json({ message: 'No.', errors: { name: 'Give it a name.' } }, 422));
        begin();
        press('Add a paper…');
        choose('distributor_letter');
        submit();
        await vi.waitFor(() => expect(find<HTMLElement>('[data-paper-summary]').hidden).toBe(false));
        choose('cac_certificate');
        expect(find<HTMLElement>('[data-paper-summary]').hidden).toBe(true);
        expect(find('[data-paper-summary]').textContent.trim()).toBe('');
        expect(find<HTMLElement>('[data-paper-error="name"]').hidden).toBe(true);
        expect(find('#name').hasAttribute('aria-invalid')).toBe(false);
    });

    it('locks the type and the name of a new version, still sent, and unlocks them for another paper', async () => {
        fetchMock.mockResolvedValue(json({ message: 'No.', errors: { paper: 'Choose the file.' } }, 422));
        begin();
        press('New version…');
        expect(find<HTMLSelectElement>('#type').disabled).toBe(true);
        expect(find<HTMLInputElement>('#name').disabled).toBe(true);
        expect(document.activeElement).toBe(find('#expires'));
        submit();
        await vi.waitFor(() => expect(bodies()[0]).toMatchObject({ type: 'distributor_letter', name: 'Hikvision' }));
        press('Cancel');
        press('Add a paper…');
        expect(find('[data-paper-heading]').textContent).toBe('Add a paper');
        expect(find<HTMLSelectElement>('#type').disabled).toBe(false);
        expect(find<HTMLInputElement>('#name').disabled).toBe(false);
        expect(find<HTMLInputElement>('#name').value).toBe('');
        expect(document.activeElement).toBe(find('#type'));
    });

    it('sends a half-typed date as one that is none, so it is refused rather than left out', async () => {
        fetchMock.mockResolvedValue(json({ message: 'No.', errors: { expires_on: 'Enter a real date.' } }, 422));
        begin();
        press('Add a paper…');
        choose('cac_certificate');
        Object.defineProperty(find('#expires'), 'validity', { value: { badInput: true }, configurable: true });
        submit();
        await vi.waitFor(() => expect(bodies()[0]?.expires_on).toBe('not a date'));
    });

    it('sends a new version, says each state, and hands the row to the server', async () => {
        fetchMock.mockImplementation(async (url, init) =>
            url.endsWith('/complete')
                ? json({ state: 'checking' })
                : init.method === 'POST'
                  ? intent()
                  : json({
                        papers: [
                            { id: PAPER, name: LETTER, state: 'on_file', words: 'Checked. Version 2 is on file.' },
                        ],
                    }),
        );
        const heard: string[] = [];
        begin(async () => {
            heard.push(status(), sending());
        });
        press('New version…');
        expect(find('[data-paper-heading]').textContent).toBe(`Upload a new version of ${LETTER}`);
        expect(find<HTMLInputElement>('#name').value).toBe('Hikvision');
        find<HTMLInputElement>('#expires').value = '2027-06-18';
        chooseFile();
        submit();

        await vi.waitFor(() => expect(status()).toBe(`${LETTER}: Checked. Version 2 is on file.`));
        expect(isOpen()).toBe(false);
        expect(heard[0]).toBe(`Sending ${LETTER}.`);
        expect(heard[1]).toContain('0% sent');
        expect(sending()).toBe('');
        expect(bodies()[0]).toMatchObject({
            file: 'letter.pdf',
            size: 1000,
            type: 'distributor_letter',
            name: 'Hikvision',
            expires_on: '2027-06-18',
        });
        // Asked for again when it is its turn to be sent, as the same upload.
        expect(bodies()[1]?.key).toBe(bodies()[0]?.key);
        expect(refresh).toHaveBeenCalled();
    });

    it('lists every refusal at the top and beside its field, sends nothing, and keeps what was typed', async () => {
        const put = vi.fn<PutPart>();
        fetchMock.mockResolvedValue(
            json({ message: 'No.', errors: { name: 'Give it a name.', expires_on: 'Expired.' } }, 422),
        );
        begin(put);
        press('Add a paper…');
        choose('distributor_letter');
        chooseFile();
        submit();
        await vi.waitFor(() => expect(find('[data-paper-summary]').textContent).toBe('Give it a name.Expired.'));

        expect(document.activeElement).toBe(find('[data-paper-summary]'));
        expect(find<HTMLElement>('[data-paper-error="name"]').textContent).toBe('Give it a name.');
        expect(find('#name').getAttribute('aria-invalid')).toBe('true');
        expect(find('#type').hasAttribute('aria-invalid')).toBe(false);
        find<HTMLAnchorElement>('[data-paper-summary] a').click();
        expect(document.activeElement).toBe(find('#name'));
        expect(isOpen()).toBe(true);
        expect(find<HTMLSelectElement>('#type').value).toBe('distributor_letter');
        expect(put).not.toHaveBeenCalled();

        // Other answers are another upload.
        find<HTMLInputElement>('#name').value = 'Dahua';
        submit();
        await vi.waitFor(() => expect(bodies()).toHaveLength(2));
        expect(bodies()[1]?.key).not.toBe(bodies()[0]?.key);
    });

    it('keeps the dialog and the key when there is no connection', async () => {
        fetchMock.mockRejectedValue(new TypeError('offline'));
        begin();
        press('Add a paper…');
        choose('cac_certificate');
        chooseFile();
        submit();
        await vi.waitFor(() => expect(find('[data-paper-summary]').textContent).toBe(NO_CONNECTION));
        submit();
        await vi.waitFor(() => expect(bodies()).toHaveLength(2));
        expect(bodies()[1]?.key).toBe(bodies()[0]?.key);
    });

    it('lets go of the upload when the dialog is cancelled before the answer', async () => {
        let answer: (response: Response) => void = () => undefined;
        fetchMock
            .mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
            .mockResolvedValue(json({ stopped: true }));
        const put = vi.fn<PutPart>();
        begin(put);
        press('Add a paper…');
        chooseFile();
        submit();
        submit();
        press('Cancel');
        answer(intent());
        await vi.waitFor(() => expect(urls()).toEqual([URL, `${URL}/${PAPER}/stop`]));
        expect(put).not.toHaveBeenCalled();
        expect(sending()).toBe('');
    });

    it('stops one being sent, says so, and puts focus on "Add a paper…"', async () => {
        fetchMock.mockImplementation(async (url) => (url.endsWith('/stop') ? json({ stopped: true }) : intent()));
        begin(
            (_url, _part, _sent, signal) =>
                new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(new Error('stopped')))),
        );
        press('Add a paper…');
        chooseFile();
        submit();
        await vi.waitFor(() => expect(sending()).toContain('0% sent'));
        press(`Stop sending ${LETTER}`);
        expect(status()).toBe(`${LETTER}: not being sent.`);
        expect(document.activeElement?.textContent).toBe('Add a paper…');
        await vi.waitFor(() => expect(urls()).toContain(`${URL}/${PAPER}/stop`));
    });

    it('hands an ended session to the session script', async () => {
        fetchMock.mockResolvedValue(json({}, 401));
        const ended = vi.fn();
        document.addEventListener('console:session-ended', ended, { once: true });
        begin();
        press('Add a paper…');
        chooseFile();
        submit();
        await vi.waitFor(() => expect(ended).toHaveBeenCalledOnce());
        expect(isOpen()).toBe(false);
    });

    it('does nothing on a page without the dialog', () => {
        document.body.innerHTML = '<section data-papers></section>';
        begin();
        expect(fetchMock).not.toHaveBeenCalled();
    });
});
