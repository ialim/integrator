/*
 * A Product page's photos panel, in the browser. Each chosen file is sent
 * one at a time: the server answers the upload's intent with a presigned
 * address for each part, the parts go straight to object storage, and the
 * server is asked to finish it. A row shows the name, the size and how much
 * is sent, in words beside its meter. Once the parts are in, the row is the
 * server's: this script asks how it stands until its check is over.
 *
 * Changes are announced politely, as they happen and not at every percent.
 * A retry uses the same key, so the server answers the same upload. The
 * server refuses anything out of role or over a limit, whatever is sent.
 */

import { measure } from '../formats';

const PART_TRIES = 3;
const POLL_MS = 2_000;
const SLOW_POLL_MS = 10_000;
const QUICK_POLLS = 30;

export const NO_CONNECTION = 'It could not be sent. Check your connection, then try again.';

interface Intent {
    photo: string;
    state: string;
    urls: string[];
    part_bytes: number;
}

interface PhotoState {
    id: string;
    name: string;
    state: string;
    words: string;
}

interface LivewireComponent {
    $refresh: () => unknown;
}

/** Sends one part, reporting the bytes sent; rejects when it did not arrive. */
export type PutPart = (url: string, body: Blob, sent: (bytes: number) => void, signal: AbortSignal) => Promise<void>;

export interface Options {
    put?: PutPart;
    wait?: (ms: number) => Promise<void>;
    refresh?: (panel: HTMLElement) => void;
}

/** A refusal the server gave in words, beside the field it belongs to when it names one. */
export class Refused extends Error {
    constructor(
        message: string,
        readonly errors: Record<string, string> = {},
    ) {
        super(message);
    }
}

class SessionEnded extends Error {}

/** Its sending was stopped: nothing more is done for it. */
class Stopped extends Error {}

/** Rejects once the signal is aborted: raced against what a stop should not wait for. */
function stopping(signal: AbortSignal): Promise<never> {
    return new Promise((_resolve, reject) => {
        if (signal.aborted) {
            reject(new Stopped());
        }

        signal.addEventListener('abort', () => reject(new Stopped()), { once: true });
    });
}

/** "2.1 MB", "340 KB". */
export function sizeWords(bytes: number): string {
    return bytes >= 1024 * 1024
        ? measure(String(Number((bytes / 1024 / 1024).toFixed(1))), 'MB')
        : measure(String(Math.max(1, Math.round(bytes / 1024))), 'KB');
}

/** "45% sent": never 100 until every byte is. */
export function sentWords(sent: number, total: number): string {
    return `${total === 0 ? 100 : Math.floor((sent / total) * 100)}% sent`;
}

/** The file cut as the server's parts are. An empty file is still one part. */
export function partsOf(file: Blob, partBytes: number): Blob[] {
    const parts: Blob[] = [];

    for (let at = 0; at === 0 || at < file.size; at += partBytes) {
        parts.push(file.slice(at, at + partBytes));
    }

    return parts;
}

/** A UUID, also where the browser offers none (a page not served over HTTPS). */
export function newKey(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40;
    bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

const putWithXhr: PutPart = (url, body, sent, signal) =>
    new Promise((resolve, reject) => {
        if (signal.aborted) {
            reject(new Stopped());

            return;
        }

        const request = new XMLHttpRequest();
        const stop = (): void => request.abort();
        signal.addEventListener('abort', stop, { once: true });
        request.upload.addEventListener('progress', (event) => sent(event.loaded));
        request.addEventListener('loadend', () => {
            signal.removeEventListener('abort', stop);

            if (request.status >= 200 && request.status < 300) {
                resolve();
            } else {
                reject(new Error('The part did not arrive.'));
            }
        });
        request.open('PUT', url);
        request.send(body);
    });

function refreshWithLivewire(panel: HTMLElement): void {
    const id = panel.closest('[wire\\:id]')?.getAttribute('wire:id');
    const livewire = window.Livewire as { find?: (id: string) => LivewireComponent | undefined } | undefined;

    if (id) {
        livewire?.find?.(id)?.$refresh();
    }
}

async function ask<T>(doc: Document, url: string, body?: Record<string, unknown>, signal?: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        ...(signal === undefined ? {} : { signal }),
        method: body === undefined ? 'GET' : 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': doc.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
            ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
        },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });

    if (response.status === 401 || response.status === 419) {
        throw new SessionEnded();
    }

    const answer = (await response.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string> };

    if (!response.ok) {
        throw new Refused(answer.message ?? 'That did not work. Try again in a moment.', answer.errors ?? {});
    }

    return answer as T;
}

/** A file on its way: its row, its key, and what to stop. */
class Sending {
    readonly row: HTMLLIElement;

    readonly key = newKey();

    photo: string | null = null;

    /** Whether send() is working on it now. */
    active = false;

    /** Whether every part reached storage, so a retry goes straight to the completion. */
    partsSent = false;

    private readonly meter: HTMLProgressElement;

    private readonly words: HTMLElement;

    private readonly retry: HTMLButtonElement;

    private readonly close: HTMLButtonElement;

    private stopper = new AbortController();

    constructor(
        doc: Document,
        readonly file: File,
    ) {
        const name = doc.createElement('span');
        name.className = 'console-photo-name';
        name.textContent = file.name;

        const size = doc.createElement('span');
        size.className = 'console-muted';
        size.textContent = sizeWords(file.size);

        this.meter = doc.createElement('progress');
        this.meter.max = 100;
        this.meter.value = 0;
        this.meter.setAttribute('aria-label', `${file.name} sent`);

        this.words = doc.createElement('span');
        this.words.dataset.photoWords = '';
        this.words.textContent = 'Waiting';

        this.retry = this.button(doc, 'Try again');
        this.retry.hidden = true;
        this.close = this.button(doc, 'Stop sending');

        const about = doc.createElement('div');
        about.className = 'console-photo-about';
        about.append(name, ' ', size);

        const state = doc.createElement('div');
        state.className = 'console-photo-state';
        state.append(this.meter, ' ', this.words);

        const actions = doc.createElement('div');
        actions.className = 'console-row-actions';
        actions.append(this.retry, this.close);

        this.row = doc.createElement('li');
        this.row.className = 'console-photo';
        this.row.append(about, state, actions);
    }

    get signal(): AbortSignal {
        return this.stopper.signal;
    }

    get stopped(): boolean {
        return this.stopper.signal.aborted;
    }

    begin(): void {
        this.stopper = new AbortController();
        this.retry.hidden = true;
        this.meter.hidden = false;
        this.label(this.close, 'Stop sending');
        this.progress(0);
    }

    progress(sent: number): void {
        this.meter.value = this.file.size === 0 ? 100 : Math.floor((sent / this.file.size) * 100);
        this.words.textContent = sentWords(sent, this.file.size);
    }

    fail(words: string, canRetry: boolean): void {
        this.meter.hidden = true;
        this.words.textContent = words;
        this.words.classList.add('console-field-error');
        this.retry.hidden = !canRetry;
        this.label(this.close, 'Dismiss');
    }

    onRetry(run: () => void): void {
        this.retry.addEventListener('click', () => {
            this.words.classList.remove('console-field-error');
            this.close.focus();
            run();
        });
    }

    onClose(run: () => void): void {
        this.close.addEventListener('click', () => {
            this.stopper.abort();
            run();
        });
    }

    private button(doc: Document, label: string): HTMLButtonElement {
        const button = doc.createElement('button');
        button.type = 'button';
        button.className = 'console-button-secondary';
        this.label(button, label);

        return button;
    }

    /** Its words, with the file's name for anyone who hears it out of its row. */
    private label(button: HTMLButtonElement, label: string): void {
        const name = button.ownerDocument.createElement('span');
        name.className = 'sr-only';
        name.textContent = ` ${this.file.name}`;
        button.replaceChildren(label, name);
    }
}

/** Wires up the photos panel; returns a function that stops it. */
export function start(doc: Document = document, options: Options = {}): () => void {
    const panel = doc.querySelector<HTMLElement>('[data-photos]');

    if (panel === null) {
        return () => undefined;
    }

    const put = options.put ?? putWithXhr;
    const wait = options.wait ?? ((ms: number) => new Promise<void>((resolve) => window.setTimeout(resolve, ms)));
    const refresh = options.refresh ?? refreshWithLivewire;
    const url = panel.dataset.url ?? '';
    const maxBytes = Number(panel.dataset.maxBytes ?? '0');
    const notArrived = panel.dataset.notArrived ?? '';
    const queue: Sending[] = [];
    const inFlight = new Map<string, Sending | null>();
    let running = false;
    let polling = false;
    let stopped = false;

    // Looked up each time: Livewire redraws the panel when the Product goes live.
    const find = <T extends HTMLElement>(selector: string): T | null => panel.querySelector<T>(selector);

    // "a.jpg: sent. Checking.", kept to be said with the next file's "Sending b.jpg.", which follows at once.
    let carried = '';

    const say = (words: string): void => {
        const status = find('[data-photo-status]');
        carried = '';

        if (status !== null) {
            status.textContent = words;
        }
    };

    const showError = (field: 'photo' | 'reason', words: string): void => {
        const error = find(`[data-photo-error="${field}"]`);
        const input = find(field === 'reason' ? '[data-photo-reason]' : '[data-photo-input]');

        if (error !== null) {
            error.textContent = words;
            error.hidden = words === '';
        }

        if (words === '') {
            input?.removeAttribute('aria-invalid');
        } else {
            input?.setAttribute('aria-invalid', 'true');
        }
    };

    const endSession = (): void => {
        stopped = true;
        doc.dispatchEvent(new CustomEvent('console:session-ended'));
    };

    const serverRows = (): HTMLElement[] => Array.from(panel.querySelectorAll<HTMLElement>('[data-photo-id]'));

    // A photo still being sent here is shown once, by its sending row.
    const hideInFlight = (): void => {
        serverRows().forEach((row) => {
            const hide = inFlight.has(row.dataset.photoId ?? '');

            if (row.hidden !== hide) {
                row.hidden = hide;
            }
        });
    };

    const finishRow = (sending: Sending, keepHidden = false): void => {
        if (sending.photo !== null && !keepHidden) {
            inFlight.delete(sending.photo);
        }

        sending.row.remove();
        hideInFlight();
        refresh(panel);
    };

    // Stopped, or dismissed after it failed: the server lets go of the photo at once. Its row stays
    // hidden until then; if that fails, the panel shows it again, with its Remove button.
    const clearPhoto = async (photo: string): Promise<void> => {
        inFlight.set(photo, inFlight.get(photo) ?? null);
        hideInFlight();

        try {
            await ask(doc, `${url}/${photo}/stop`, {});
        } catch (error) {
            if (error instanceof SessionEnded) {
                endSession();
            }
        }

        inFlight.delete(photo);
        hideInFlight();
        refresh(panel);
    };

    const poll = async (): Promise<void> => {
        if (polling) {
            return;
        }

        polling = true;
        const checking = new Set(
            serverRows()
                .filter((row) => row.dataset.photoState === 'checking')
                .map((row) => row.dataset.photoId ?? ''),
        );
        awaited.forEach((id) => checking.add(id));
        awaited.clear();

        for (let turn = 0; checking.size > 0 && !stopped; turn++) {
            await wait(turn < QUICK_POLLS ? POLL_MS : SLOW_POLL_MS);
            awaited.forEach((id) => checking.add(id));
            awaited.clear();

            try {
                const { photos } = await ask<{ photos: PhotoState[] }>(doc, url);
                const settled = photos.filter((photo) => checking.has(photo.id) && photo.state !== 'checking');
                const there = new Set(photos.map((photo) => photo.id));
                const gone = Array.from(checking).filter((id) => !there.has(id));
                settled.forEach((photo) => checking.delete(photo.id));
                gone.forEach((id) => checking.delete(id));

                if (settled.length > 0) {
                    say(settled.map((photo) => `${photo.name}: ${photo.words}`).join(' '));
                }

                if (settled.length > 0 || gone.length > 0) {
                    refresh(panel);
                }
            } catch (error) {
                if (error instanceof SessionEnded) {
                    endSession();
                }
                // Anything else: ask again next time.
            }
        }

        polling = false;

        if (awaited.size > 0 && !stopped) {
            void poll();
        }
    };

    const awaited = new Set<string>();

    const sendParts = async (sending: Sending, intent: Intent): Promise<void> => {
        const parts = partsOf(sending.file, intent.part_bytes);
        let before = 0;

        for (const [index, part] of parts.entries()) {
            const address = intent.urls[index];

            if (address === undefined) {
                throw new Error('The server gave no address for a part.');
            }

            for (let tries = 1; ; tries++) {
                try {
                    await put(address, part, (bytes) => sending.progress(before + bytes), sending.signal);
                    break;
                } catch (error) {
                    if (sending.stopped) {
                        throw new Stopped();
                    }

                    if (tries >= PART_TRIES) {
                        throw error;
                    }

                    await Promise.race([wait(tries * 1_000), stopping(sending.signal)]);
                }
            }

            if (sending.stopped) {
                throw new Stopped();
            }

            before += part.size;
            sending.progress(before);
        }
    };

    const complete = (sending: Sending, photo: string): Promise<{ state: string }> =>
        ask<{ state: string }>(doc, `${url}/${photo}/complete`, {}, sending.signal);

    const send = async (sending: Sending): Promise<void> => {
        const { file } = sending;
        const note = carried;
        sending.begin();
        sending.active = true;
        say(note === '' ? `Sending ${file.name}.` : `${note} Sending ${file.name}.`);

        // The intent is never cut off: once it answers, a stopped photo is let go of on the server.
        const asking = ask<Intent>(doc, url, {
            key: sending.key,
            name: file.name,
            size: file.size,
            reason: find<HTMLTextAreaElement>('[data-photo-reason]')?.value ?? null,
        });

        try {
            const intent = await Promise.race([asking, stopping(sending.signal)]);
            sending.photo = intent.photo;
            inFlight.set(intent.photo, sending);
            hideInFlight();
            let { state } = intent;

            if (state === 'uploading') {
                // A retry after every part arrived goes straight to the completion; the parts are sent
                // again only when the server answers that they did not arrive.
                const alreadySent = sending.partsSent;

                if (!alreadySent) {
                    await sendParts(sending, intent);
                    sending.partsSent = true;
                }

                try {
                    ({ state } = await complete(sending, intent.photo));
                } catch (error) {
                    if (!(alreadySent && error instanceof Refused && error.message === notArrived) || sending.stopped) {
                        throw error;
                    }

                    sending.partsSent = false;
                    await sendParts(sending, intent);
                    sending.partsSent = true;
                    ({ state } = await complete(sending, intent.photo));
                }
            }

            if (sending.stopped) {
                throw new Stopped();
            }

            sending.active = false;
            finishRow(sending);

            if (state === 'checking') {
                say(`${file.name}: sent. Checking.`);
                carried = `${file.name}: sent. Checking.`;
            }

            awaited.add(intent.photo);
            void poll();
        } catch (error) {
            sending.active = false;

            if (sending.stopped) {
                if (sending.photo !== null) {
                    void clearPhoto(sending.photo);
                } else {
                    // Asked, and not answered yet: let go of the photo it names once it answers.
                    void asking.then((intent) => clearPhoto(intent.photo)).catch(() => undefined);
                }

                return;
            }

            if (error instanceof SessionEnded) {
                endSession();

                return;
            }

            // A refused intent keeps nothing on the server, so it cannot be tried again as it is.
            const refused = error instanceof Refused;
            const words = refused ? error.message : NO_CONNECTION;
            const reason = refused ? error.errors.reason : undefined;

            if (reason !== undefined) {
                showError('reason', reason);
                find('[data-photo-reason]')?.focus();
            }

            sending.fail(words, true);
            say(`${file.name}: ${words}`);
        }
    };

    const run = async (): Promise<void> => {
        if (running) {
            return;
        }

        running = true;

        for (let next = queue.shift(); next !== undefined && !stopped; next = queue.shift()) {
            await send(next);
        }

        running = false;
        carried = '';
    };

    const choose = (input: HTMLInputElement): void => {
        const files = Array.from(input.files ?? []);
        const reason = find<HTMLTextAreaElement>('[data-photo-reason]');
        input.value = '';
        showError('photo', '');
        showError('reason', '');

        if (files.length === 0) {
            return;
        }

        if (reason !== null && reason.value.trim() === '') {
            showError('reason', panel.dataset.reasonNeeded ?? '');
            reason.focus();

            return;
        }

        const tooBig = files.filter((file) => file.size > maxBytes);

        if (tooBig.length > 0) {
            showError('photo', tooBig.map((file) => `${file.name}: ${panel.dataset.tooBig ?? ''}`).join(' '));
        }

        for (const file of files.filter((chosen) => chosen.size <= maxBytes)) {
            const sending = new Sending(doc, file);
            sending.onRetry(() => {
                showError('reason', '');
                queue.push(sending);
                void run();
            });
            sending.onClose(() => {
                const waiting = queue.indexOf(sending);

                if (waiting >= 0) {
                    queue.splice(waiting, 1);
                }

                say(`${file.name}: not being sent.`);
                // While send() works on it, it lets go of the photo itself once it notices.
                finishRow(sending, sending.photo !== null);

                if (!sending.active && sending.photo !== null) {
                    void clearPhoto(sending.photo);
                }
                find('[data-photo-input]')?.focus();
            });
            find('[data-photo-sending]')?.append(sending.row);
            queue.push(sending);
        }

        void run();
    };

    const onChange = (event: Event): void => {
        if (event.target instanceof HTMLInputElement && event.target.matches('[data-photo-input]')) {
            choose(event.target);
        }
    };

    // The removed photo's own button, which held focus, is gone.
    const onRemoved = (): void => {
        window.setTimeout(() => {
            if (doc.activeElement === null || doc.activeElement === doc.body) {
                doc.getElementById('product-photos-heading')?.focus();
            }
        }, 400);
    };

    const onLeave = (event: BeforeUnloadEvent): void => {
        if (running && !stopped) {
            event.preventDefault();
        }
    };

    const observer = new MutationObserver(hideInFlight);
    observer.observe(panel, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden'] });
    panel.addEventListener('change', onChange);
    window.addEventListener('photo-removed', onRemoved);
    window.addEventListener('beforeunload', onLeave);
    void poll();

    return () => {
        stopped = true;
        observer.disconnect();
        panel.removeEventListener('change', onChange);
        window.removeEventListener('photo-removed', onRemoved);
        window.removeEventListener('beforeunload', onLeave);
    };
}

// Vitest drives start() itself; the console page starts it on load.
if (typeof document !== 'undefined' && !import.meta.env.VITEST) {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => start(), { once: true });
    } else {
        start();
    }
}
