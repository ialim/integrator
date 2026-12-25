import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { newKey, NO_CONNECTION, partsOf, sentWords, sizeWords, start, type PutPart } from './photos';

const PHOTO = '0193a000-0000-7000-8000-000000000001';
const PART = 5 * 1024 * 1024;

function page({ reason = false, rows = '' } = {}): void {
    document.head.innerHTML = '<meta name="csrf-token" content="token">';
    document.body.innerHTML = `
        <div data-photos data-url="/console/products/p/photos" data-max-bytes="${10 * 1024 * 1024}"
            data-reason-needed="Give a reason." data-too-big="This photo is larger than 10 MB."
            data-not-arrived="The photo did not arrive. Try again.">
            <h3 id="product-photos-heading" tabindex="-1">Photos</h3>
            <ul>${rows}</ul>
            ${reason ? '<textarea data-photo-reason></textarea><p data-photo-error="reason" hidden></p>' : ''}
            <input type="file" multiple data-photo-input>
            <p data-photo-error="photo" hidden></p>
            <ul data-photo-sending></ul>
            <p role="status" data-photo-status></p>
        </div>`;
}

function file(name: string, size: number): File {
    const made = new File(['x'], name, { type: 'image/jpeg' });
    Object.defineProperty(made, 'size', { value: size });

    return made;
}

function find<T extends Element>(selector: string): T {
    const found = document.querySelector<T>(selector);

    if (found === null) {
        throw new Error(`No ${selector} on the page.`);
    }

    return found;
}

function choose(...files: File[]): void {
    const input = find<HTMLInputElement>('[data-photo-input]');
    Object.defineProperty(input, 'files', { value: files, configurable: true });
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

const json = (body: unknown, status = 200): Response =>
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

const status = (): string => document.querySelector('[data-photo-status]')?.textContent ?? '';
const sending = (): string => document.querySelector('[data-photo-sending]')?.textContent ?? '';
const button = (name: string): HTMLButtonElement | undefined =>
    Array.from(document.querySelectorAll('button')).find((found) => !found.hidden && found.textContent === name);

describe('the words', () => {
    it('gives a size and how much is sent', () => {
        expect(sizeWords(2_202_010)).toBe('2.1 MB');
        expect(sizeWords(2 * 1024 * 1024)).toBe('2 MB');
        expect(sizeWords(348_160)).toBe('340 KB');
        expect(sizeWords(10)).toBe('1 KB');
        expect(sentWords(45, 100)).toBe('45% sent');
        expect(sentWords(999, 1000)).toBe('99% sent');
        expect(sentWords(0, 0)).toBe('100% sent');
    });

    it('cuts a file into the server’s parts, an empty one into one', () => {
        expect(partsOf(new Blob(['abcdefg']), 3).map((part) => part.size)).toEqual([3, 3, 1]);
        expect(partsOf(new Blob(['abcdef']), 3).map((part) => part.size)).toEqual([3, 3]);
        expect(partsOf(new Blob([]), 3)).toHaveLength(1);
    });

    it('makes a UUID even where the browser offers none', () => {
        const randomUUID = crypto.randomUUID;
        Object.defineProperty(crypto, 'randomUUID', { value: undefined, configurable: true });
        expect(newKey()).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        Object.defineProperty(crypto, 'randomUUID', { value: randomUUID, configurable: true });
    });
});

describe('the photos panel', () => {
    const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();
    const refresh = vi.fn();
    const wait = async (): Promise<void> => undefined;
    let stop: () => void = () => undefined;

    const begin = (put: PutPart = async () => undefined): void => {
        stop = start(document, { put, refresh, wait });
    };
    const bodies = (): Record<string, unknown>[] =>
        fetchMock.mock.calls
            .filter(([, init]) => init.method === 'POST')
            .map(([, init]) => JSON.parse(String(init.body)) as Record<string, unknown>);

    beforeEach(() => {
        fetchMock.mockReset();
        refresh.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        stop();
        vi.unstubAllGlobals();
    });

    it('sends the parts, finishes, says each state, and hands the row to the server', async () => {
        page();
        fetchMock
            .mockResolvedValueOnce(json({ photo: PHOTO, state: 'uploading', urls: ['/1', '/2'], part_bytes: PART }))
            .mockResolvedValueOnce(json({ state: 'checking' }))
            .mockResolvedValueOnce(
                json({ photos: [{ id: PHOTO, name: 'a.jpg', state: 'checking', words: 'Checking' }] }),
            )
            .mockResolvedValueOnce(json({ photos: [{ id: PHOTO, name: 'a.jpg', state: 'ready', words: 'Ready' }] }));
        const seen: string[] = [];
        const put = vi.fn<PutPart>(async (_url, _part, sent) => {
            sent(Math.ceil(0.45 * 6 * 1024 * 1024));
            seen.push(sending(), status());
        });
        begin(put);
        choose(file('a.jpg', 6 * 1024 * 1024));

        await vi.waitFor(() => expect(status()).toBe('a.jpg: Ready'));
        expect(put.mock.calls.map(([url]) => url)).toEqual(['/1', '/2']);
        expect(seen[0]).toContain('a.jpg 6 MB');
        expect(seen[0]).toContain('45% sent');
        // Announced when it starts, not at every percent.
        expect(seen[1]).toBe('Sending a.jpg.');
        expect(sending()).toBe('');
        expect(refresh).toHaveBeenCalledTimes(2);
        expect(bodies()[0]).toMatchObject({ name: 'a.jpg', size: 6 * 1024 * 1024 });
        expect(fetchMock.mock.calls[1]?.[0]).toBe(`/console/products/p/photos/${PHOTO}/complete`);
    });

    it('tries a part again, then offers "Try again" with the same key', async () => {
        page();
        fetchMock.mockImplementation(async () =>
            json({ photo: PHOTO, state: 'uploading', urls: ['/1'], part_bytes: PART }),
        );
        const put = vi.fn<PutPart>().mockRejectedValue(new Error('offline'));
        begin(put);
        choose(file('a.jpg', 1000));

        await vi.waitFor(() => expect(sending()).toContain(NO_CONNECTION));
        expect(put).toHaveBeenCalledTimes(3);
        expect(status()).toBe(`a.jpg: ${NO_CONNECTION}`);
        button('Try again a.jpg')?.click();
        await vi.waitFor(() => expect(put).toHaveBeenCalledTimes(6));
        expect(bodies()[0]?.key).toBe(bodies()[1]?.key);
    });

    it('shows a file that is too large beside the field, without sending it', async () => {
        page();
        begin();
        choose(file('big.jpg', 11 * 1024 * 1024));
        const error = document.querySelector<HTMLElement>('[data-photo-error="photo"]');
        expect(error?.hidden).toBe(false);
        expect(error?.textContent).toBe('big.jpg: This photo is larger than 10 MB.');
        expect(document.querySelector('[data-photo-input]')?.getAttribute('aria-invalid')).toBe('true');
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('asks for the reason an active Product needs before sending, and sends it', async () => {
        page({ reason: true });
        begin();
        choose(file('a.jpg', 1000));
        const reason = find<HTMLTextAreaElement>('[data-photo-reason]');
        expect(document.querySelector('[data-photo-error="reason"]')?.textContent).toBe('Give a reason.');
        expect(document.activeElement).toBe(reason);
        expect(fetchMock).not.toHaveBeenCalled();

        fetchMock.mockResolvedValueOnce(json({ message: 'No.', errors: { reason: 'Say more.' } }, 422));
        reason.value = 'New pack shot';
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(sending()).toContain('No.'));
        expect(bodies()[0]?.reason).toBe('New pack shot');
        expect(document.querySelector('[data-photo-error="reason"]')?.textContent).toBe('Say more.');
    });

    it('shows the server’s refusal in the row and goes on to the next file', async () => {
        page();
        fetchMock
            .mockResolvedValueOnce(json({ message: 'A Product has at most 8 photos.', errors: {} }, 422))
            .mockResolvedValueOnce(json({ message: 'The second.', errors: {} }, 422));
        begin();
        choose(file('a.jpg', 1000), file('b.jpg', 1000));
        await vi.waitFor(() => expect(sending()).toContain('The second.'));
        expect(sending()).toContain('A Product has at most 8 photos.');
        button('Dismiss a.jpg')?.click();
        expect(sending()).not.toContain('a.jpg');
        expect(document.activeElement).toBe(document.querySelector('[data-photo-input]'));
    });

    const urls = (): string[] => fetchMock.mock.calls.map(([url]) => url);
    const stopUrl = (photo = PHOTO): string => `/console/products/p/photos/${photo}/stop`;
    const intent = (photo = PHOTO): Response => json({ photo, state: 'uploading', urls: ['/1'], part_bytes: PART });
    const hangs: PutPart = (_url, _part, _sent, signal) =>
        new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(new Error('stopped'))));

    it('stops sending a part when asked, lets go of the photo, and shows it only once meanwhile', async () => {
        page();
        let cleared: (answer: Response) => void = () => undefined;
        fetchMock.mockResolvedValueOnce(intent()).mockReturnValueOnce(new Promise((resolve) => (cleared = resolve)));
        begin(hangs);
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        const row = document.createElement('li');
        row.dataset.photoId = PHOTO;
        document.querySelector('[data-photos] ul')?.append(row);
        await vi.waitFor(() => expect(row.hidden).toBe(true));
        button('Stop sending a.jpg')?.click();
        expect(sending()).toBe('');
        expect(status()).toBe('a.jpg: not being sent.');
        await vi.waitFor(() => expect(urls()).toContain(stopUrl()));
        // Hidden until the server has let go of it.
        expect(row.hidden).toBe(true);
        cleared(json({ stopped: true }));
        await vi.waitFor(() => expect(row.hidden).toBe(false));
        expect(refresh).toHaveBeenCalled();
    });

    it('frees the queue at once when stopped during the intent, and lets go of the photo once it answers', async () => {
        page();
        let answer: (response: Response) => void = () => undefined;
        fetchMock
            .mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
            .mockResolvedValueOnce(json({ message: 'The second.', errors: {} }, 422))
            .mockResolvedValue(json({ stopped: true }));
        begin();
        choose(file('a.jpg', 1000), file('b.jpg', 1000));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        button('Stop sending a.jpg')?.click();
        // b.jpg goes on without waiting for a.jpg's answer, which is never cut off.
        await vi.waitFor(() => expect(sending()).toContain('The second.'));
        expect(fetchMock.mock.calls[0]?.[1].signal).toBeUndefined();
        answer(intent());
        await vi.waitFor(() => expect(urls()).toContain(stopUrl()));
        expect(urls()).not.toContain(`/console/products/p/photos/${PHOTO}/complete`);
    });

    it('stops while waiting to try a part again, without trying it', async () => {
        page();
        fetchMock.mockResolvedValueOnce(intent()).mockResolvedValue(json({ stopped: true }));
        const put = vi.fn<PutPart>().mockRejectedValue(new Error('offline'));
        stop = start(document, { put, refresh, wait: () => new Promise(() => undefined) });
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(put).toHaveBeenCalledOnce());
        button('Stop sending a.jpg')?.click();
        await vi.waitFor(() => expect(urls()).toContain(stopUrl()));
        expect(put).toHaveBeenCalledOnce();
    });

    it('cuts off the completion when stopped during it, and lets go of the photo', async () => {
        page();
        fetchMock.mockImplementation(async (url, init) => {
            if (url.endsWith('/complete')) {
                return new Promise((_resolve, reject) =>
                    init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError'))),
                );
            }

            return url.endsWith('/stop')
                ? json({ stopped: true })
                : init.method === 'POST'
                  ? intent()
                  : json({ photos: [] });
        });
        begin();
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(urls().some((url) => url.endsWith('/complete'))).toBe(true));
        button('Stop sending a.jpg')?.click();
        await vi.waitFor(() => expect(urls()).toContain(stopUrl()));
    });

    it('lets go of a photo that failed to send when it is dismissed, and shows it again if that fails', async () => {
        page();
        fetchMock.mockImplementation(async (url, init) =>
            url.endsWith('/stop')
                ? json({ message: 'No.' }, 503)
                : init.method === 'POST'
                  ? intent()
                  : json({ photos: [] }),
        );
        const put = vi.fn<PutPart>().mockRejectedValue(new Error('offline'));
        begin(put);
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(sending()).toContain(NO_CONNECTION));
        refresh.mockReset();
        button('Dismiss a.jpg')?.click();
        await vi.waitFor(() => expect(urls()).toContain(stopUrl()));
        // The panel is drawn again, so the row shows with its Remove button.
        await vi.waitFor(() => expect(refresh).toHaveBeenCalledTimes(2));
    });

    it('goes straight to the completion on "Try again" once every part was sent', async () => {
        page();
        let completions = 0;
        fetchMock.mockImplementation(async (url, init) => {
            if (url.endsWith('/complete')) {
                completions++;

                return completions === 1 ? json({ message: 'Busy.' }, 503) : json({ state: 'checking' });
            }

            return init.method === 'POST' ? intent() : json({ photos: [] });
        });
        const put = vi.fn<PutPart>(async () => undefined);
        begin(put);
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(sending()).toContain('Busy.'));
        button('Try again a.jpg')?.click();
        await vi.waitFor(() => expect(completions).toBe(2));
        expect(put).toHaveBeenCalledOnce();
    });

    it('sends the parts again on "Try again" when the completion says they did not arrive', async () => {
        page();
        let completions = 0;
        fetchMock.mockImplementation(async (url, init) => {
            if (url.endsWith('/complete')) {
                completions++;

                return completions === 1
                    ? json({ message: 'Busy.' }, 503)
                    : completions === 2
                      ? json({ message: 'The photo did not arrive. Try again.', errors: {} }, 422)
                      : json({ state: 'checking' });
            }

            return init.method === 'POST' ? intent() : json({ photos: [] });
        });
        const put = vi.fn<PutPart>(async () => undefined);
        begin(put);
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(sending()).toContain('Busy.'));
        button('Try again a.jpg')?.click();
        await vi.waitFor(() => expect(completions).toBe(3));
        expect(put).toHaveBeenCalledTimes(2);
    });

    it('says one file is being checked together with the next one being sent', async () => {
        page();
        const second = '0193a000-0000-7000-8000-000000000002';
        let intents = 0;
        fetchMock.mockImplementation(async (url, init) => {
            if (url.endsWith('/complete')) {
                return json({ state: 'checking' });
            }

            intents += init.method === 'POST' ? 1 : 0;

            return init.method === 'POST' ? intent(intents === 1 ? PHOTO : second) : json({ photos: [] });
        });
        const heard: string[] = [];
        begin(async () => {
            heard.push(status());
        });
        choose(file('a.jpg', 1000), file('b.jpg', 1000));
        await vi.waitFor(() => expect(heard).toHaveLength(2));
        expect(heard[1]).toBe('a.jpg: sent. Checking. Sending b.jpg.');
    });

    it('watches a photo already being checked when the page opens', async () => {
        page({ rows: `<li data-photo-id="${PHOTO}" data-photo-state="checking"></li>` });
        fetchMock.mockResolvedValueOnce(
            json({ photos: [{ id: PHOTO, name: 'a.jpg', state: 'refused', words: 'This photo is blank.' }] }),
        );
        begin();
        await vi.waitFor(() => expect(status()).toBe('a.jpg: This photo is blank.'));
        expect(refresh).toHaveBeenCalledOnce();
    });

    it.each([401, 419])('hands an ended session (%i) to the session script', async (code) => {
        page();
        fetchMock.mockResolvedValueOnce(json({}, code));
        const ended = vi.fn();
        document.addEventListener('console:session-ended', ended, { once: true });
        begin();
        choose(file('a.jpg', 1000));
        await vi.waitFor(() => expect(ended).toHaveBeenCalledOnce());
    });

    it('does nothing on a page without the panel', () => {
        document.body.innerHTML = '';
        begin();
        expect(fetchMock).not.toHaveBeenCalled();
    });
});
