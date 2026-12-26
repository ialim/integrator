/*
 * Sending files to object storage from a console panel, in the browser: a
 * Product's photos and a Supplier's papers share it. Each file is sent one
 * at a time: the server answers the upload's intent with a presigned address
 * for each part, the parts go straight to object storage, and the server is
 * asked to finish it. A row shows the name, the size and how much is sent,
 * in words beside its meter. Once the parts are in, the row is the server's:
 * this script asks how it stands until its check is over.
 *
 * Changes are announced politely, as they happen and not at every percent.
 * A retry uses the same key, so the server answers the same upload. The
 * server refuses anything out of role or over a limit, whatever is sent.
 *
 * What a panel is of (its kind) names its data attributes and the keys of
 * the server's answers: data-photo-id, "photo" and "photos".
 */

import { measure } from '../formats';

const PART_TRIES = 3;
const POLL_MS = 2_000;
const SLOW_POLL_MS = 10_000;
const QUICK_POLLS = 30;

export const NO_CONNECTION = 'It could not be sent. Check your connection, then try again.';

export interface Intent {
    id: string;
    /** What the server calls the file, when it is not the file's own name. */
    label?: string;
    state: string;
    urls: string[];
    part_bytes: number;
}

interface ItemState {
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

/** What differs between one panel and another. */
export interface Kind {
    kind: 'photo' | 'paper';
    /** The server's words when the parts are not all in storage. */
    notArrived: string;
    /** Where focus goes once a removed row's own button is gone, and the page event that says so. */
    headingId: string;
    removedEvent: string;
    /** After the intent, or a retry of it, is refused beside named fields. */
    refused?: (errors: Record<string, string>) => void;
    /** Before a retry is sent. */
    retrying?: () => void;
    /** Puts focus back after "Stop sending" or "Dismiss" took its own row away. */
    closed: () => void;
}

/** One file to send. */
export interface Item {
    file: File;
    /** What its row and its announcements call it. */
    title: string;
    key: string;
    /** The intent's body beside its key, read again for each try. */
    body: () => Record<string, unknown>;
    /** Its id on the server, when its intent was already answered. */
    id?: string;
}

export interface Uploads {
    add: (item: Item) => void;
    /** Lets go of an upload the server has already answered. */
    letGo: (id: string) => Promise<void>;
    /** The intent as the server answers it; the same key asks for the same upload. */
    intend: (key: string, body: Record<string, unknown>) => Promise<Intent>;
    endSession: () => void;
    stop: () => void;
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

export class SessionEnded extends Error {}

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

    /** Its id on the server, once its intent is answered. */
    id: string | null;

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
        kind: Kind['kind'],
        readonly item: Item,
    ) {
        const { file, title } = item;
        this.id = item.id ?? null;

        const name = doc.createElement('span');
        name.className = 'console-photo-name';
        name.textContent = title;

        const size = doc.createElement('span');
        size.className = 'console-muted';
        size.textContent = sizeWords(file.size);

        this.meter = doc.createElement('progress');
        this.meter.max = 100;
        this.meter.value = 0;
        this.meter.setAttribute('aria-label', `${title} sent`);

        this.words = doc.createElement('span');
        this.words.setAttribute(`data-${kind}-words`, '');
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

    get file(): File {
        return this.item.file;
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
        name.textContent = ` ${this.item.title}`;
        button.replaceChildren(label, name);
    }
}

/** Sends files from the panel, and watches the ones the server is checking. */
export function uploads(doc: Document, panel: HTMLElement, kind: Kind, options: Options = {}): Uploads {
    const attribute = `data-${kind.kind}`;
    const put = options.put ?? putWithXhr;
    const wait = options.wait ?? ((ms: number) => new Promise<void>((resolve) => window.setTimeout(resolve, ms)));
    const refresh = options.refresh ?? refreshWithLivewire;
    const url = panel.dataset.url ?? '';
    const queue: Sending[] = [];
    const inFlight = new Map<string, Sending | null>();
    let running = false;
    let polling = false;
    let stopped = false;

    // Looked up each time: Livewire redraws the panel.
    const find = <T extends HTMLElement>(selector: string): T | null => panel.querySelector<T>(selector);

    // "a.jpg: sent. Checking.", kept to be said with the next file's "Sending b.jpg.", which follows at once.
    let carried = '';

    const say = (words: string): void => {
        const status = find(`[${attribute}-status]`);
        carried = '';

        if (status !== null) {
            status.textContent = words;
        }
    };

    const endSession = (): void => {
        stopped = true;
        doc.dispatchEvent(new CustomEvent('console:session-ended'));
    };

    const serverRows = (): HTMLElement[] => Array.from(panel.querySelectorAll<HTMLElement>(`[${attribute}-id]`));

    const idOf = (row: HTMLElement): string => row.getAttribute(`${attribute}-id`) ?? '';

    // A file still being sent here is shown once, by its sending row.
    const hideInFlight = (): void => {
        serverRows().forEach((row) => {
            const hide = inFlight.has(idOf(row));

            if (row.hidden !== hide) {
                row.hidden = hide;
            }
        });
    };

    const finishRow = (sending: Sending, keepHidden = false): void => {
        if (sending.id !== null && !keepHidden) {
            inFlight.delete(sending.id);
        }

        sending.row.remove();
        hideInFlight();
        refresh(panel);
    };

    // Stopped, or dismissed after it failed: the server lets go of the file at once. Its row stays
    // hidden until then; if that fails, the panel shows it again, with its own button.
    const letGo = async (id: string): Promise<void> => {
        inFlight.set(id, inFlight.get(id) ?? null);
        hideInFlight();

        try {
            await ask(doc, `${url}/${id}/stop`, {});
        } catch (error) {
            if (error instanceof SessionEnded) {
                endSession();
            }
        }

        inFlight.delete(id);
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
                .filter((row) => row.getAttribute(`${attribute}-state`) === 'checking')
                .map(idOf),
        );
        awaited.forEach((id) => checking.add(id));
        awaited.clear();

        for (let turn = 0; checking.size > 0 && !stopped; turn++) {
            await wait(turn < QUICK_POLLS ? POLL_MS : SLOW_POLL_MS);
            awaited.forEach((id) => checking.add(id));
            awaited.clear();

            try {
                const answer = await ask<Record<string, ItemState[]>>(doc, url);
                const items = answer[`${kind.kind}s`] ?? [];
                const settled = items.filter((item) => checking.has(item.id) && item.state !== 'checking');
                const there = new Set(items.map((item) => item.id));
                const gone = Array.from(checking).filter((id) => !there.has(id));
                settled.forEach((item) => checking.delete(item.id));
                gone.forEach((id) => checking.delete(id));

                if (settled.length > 0) {
                    say(settled.map((item) => `${item.name}: ${item.words}`).join(' '));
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

    const complete = (sending: Sending, id: string): Promise<{ state: string }> =>
        ask<{ state: string }>(doc, `${url}/${id}/complete`, {}, sending.signal);

    // The answer names the file by its kind: {"photo": "0193…"}.
    const intend = async (key: string, body: Record<string, unknown>): Promise<Intent> => {
        const answer = await ask<Omit<Intent, 'id'> & Record<string, unknown>>(doc, url, { key, ...body });

        return { ...answer, id: String(answer[kind.kind]) };
    };

    const send = async (sending: Sending): Promise<void> => {
        const { title } = sending.item;
        const note = carried;
        sending.begin();
        sending.active = true;
        say(note === '' ? `Sending ${title}.` : `${note} Sending ${title}.`);

        // The intent is never cut off: once it answers, a stopped file is let go of on the server.
        const asking = intend(sending.item.key, sending.item.body());

        try {
            const intent = await Promise.race([asking, stopping(sending.signal)]);
            sending.id = intent.id;
            inFlight.set(intent.id, sending);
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
                    ({ state } = await complete(sending, intent.id));
                } catch (error) {
                    if (
                        !(alreadySent && error instanceof Refused && error.message === kind.notArrived) ||
                        sending.stopped
                    ) {
                        throw error;
                    }

                    sending.partsSent = false;
                    await sendParts(sending, intent);
                    sending.partsSent = true;
                    ({ state } = await complete(sending, intent.id));
                }
            }

            if (sending.stopped) {
                throw new Stopped();
            }

            sending.active = false;
            finishRow(sending);

            if (state === 'checking') {
                say(`${title}: sent. Checking.`);
                carried = `${title}: sent. Checking.`;
            }

            awaited.add(intent.id);
            void poll();
        } catch (error) {
            sending.active = false;

            if (sending.stopped) {
                if (sending.id !== null) {
                    void letGo(sending.id);
                } else {
                    // Asked, and not answered yet: let go of the file it names once it answers.
                    void asking.then((intent) => letGo(intent.id)).catch(() => undefined);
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

            if (refused) {
                kind.refused?.(error.errors);
            }

            sending.fail(words, true);
            say(`${title}: ${words}`);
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

    const add = (item: Item): void => {
        const sending = new Sending(doc, kind.kind, item);
        sending.onRetry(() => {
            kind.retrying?.();
            queue.push(sending);
            void run();
        });
        sending.onClose(() => {
            const waiting = queue.indexOf(sending);

            if (waiting >= 0) {
                queue.splice(waiting, 1);
            }

            say(`${item.title}: not being sent.`);
            // While send() works on it, it lets go of the file itself once it notices.
            finishRow(sending, sending.id !== null);

            if (!sending.active && sending.id !== null) {
                void letGo(sending.id);
            }

            kind.closed();
        });

        if (sending.id !== null) {
            inFlight.set(sending.id, sending);
            hideInFlight();
        }

        find(`[${attribute}-sending]`)?.append(sending.row);
        queue.push(sending);
        void run();
    };

    // The removed row's own button, which held focus, is gone.
    const onRemoved = (): void => {
        window.setTimeout(() => {
            if (doc.activeElement === null || doc.activeElement === doc.body) {
                doc.getElementById(kind.headingId)?.focus();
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
    window.addEventListener(kind.removedEvent, onRemoved);
    window.addEventListener('beforeunload', onLeave);
    void poll();

    const stop = (): void => {
        stopped = true;
        observer.disconnect();
        window.removeEventListener(kind.removedEvent, onRemoved);
        window.removeEventListener('beforeunload', onLeave);
    };

    return { add, letGo, intend, endSession, stop };
}

/** Starts a panel's script once the page is parsed. Vitest drives start() itself. */
export function onLoad(start: () => unknown): void {
    if (typeof document === 'undefined' || import.meta.env.VITEST) {
        return;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => start(), { once: true });
    } else {
        start();
    }
}
