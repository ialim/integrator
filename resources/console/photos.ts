/*
 * A Product page's photos panel, in the browser: the chosen files, the
 * reason an active Product needs, and the refusals beside each field.
 * Sending them is uploads.ts. The server refuses anything out of role or
 * over a limit, whatever is sent.
 */

import { newKey, onLoad, uploads, type Options } from './uploads';

export { newKey, NO_CONNECTION, partsOf, Refused, sentWords, sizeWords } from './uploads';
export type { Options, PutPart } from './uploads';

/** Wires up the photos panel; returns a function that stops it. */
export function start(doc: Document = document, options: Options = {}): () => void {
    const panel = doc.querySelector<HTMLElement>('[data-photos]');

    if (panel === null) {
        return () => undefined;
    }

    const maxBytes = Number(panel.dataset.maxBytes ?? '0');

    // Looked up each time: Livewire redraws the panel when the Product goes live.
    const find = <T extends HTMLElement>(selector: string): T | null => panel.querySelector<T>(selector);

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

    const sender = uploads(
        doc,
        panel,
        {
            kind: 'photo',
            notArrived: panel.dataset.notArrived ?? '',
            headingId: 'product-photos-heading',
            removedEvent: 'photo-removed',
            refused: ({ reason }) => {
                if (reason !== undefined) {
                    showError('reason', reason);
                    find('[data-photo-reason]')?.focus();
                }
            },
            retrying: () => showError('reason', ''),
            closed: () => find('[data-photo-input]')?.focus(),
        },
        options,
    );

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
            sender.add({
                file,
                title: file.name,
                key: newKey(),
                body: () => ({
                    name: file.name,
                    size: file.size,
                    reason: find<HTMLTextAreaElement>('[data-photo-reason]')?.value ?? null,
                }),
            });
        }
    };

    const onChange = (event: Event): void => {
        if (event.target instanceof HTMLInputElement && event.target.matches('[data-photo-input]')) {
            choose(event.target);
        }
    };

    panel.addEventListener('change', onChange);

    return () => {
        sender.stop();
        panel.removeEventListener('change', onChange);
    };
}

onLoad(start);
