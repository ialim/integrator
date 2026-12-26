/*
 * A Supplier page's Papers panel, in the browser: the dialog that asks which
 * paper it is, its name and its dates. The server checks every answer when
 * the upload is asked for, before anything is sent, and each refusal is
 * listed at the top of the dialog and beside its field. Once it is accepted
 * the dialog closes and uploads.ts sends the file.
 */

import { newKey, NO_CONNECTION, onLoad, Refused, SessionEnded, uploads, type Intent, type Options } from './uploads';

const FIELDS = ['type', 'name', 'signed_on', 'expires_on', 'paper'] as const;

type Field = (typeof FIELDS)[number];

/** Wires up the Papers panel; returns a function that stops it. */
export function start(doc: Document = document, options: Options = {}): () => void {
    const panel = doc.querySelector<HTMLElement>('[data-papers]');
    const dialog = panel?.querySelector<HTMLDialogElement>('[data-paper-dialog]') ?? null;
    const form = dialog?.querySelector<HTMLFormElement>('[data-paper-form]') ?? null;

    if (panel === null || dialog === null || form === null) {
        return () => undefined;
    }

    const find = <T extends HTMLElement>(selector: string): T | null => dialog.querySelector<T>(selector);
    const input = (field: Field): HTMLInputElement | HTMLSelectElement | null =>
        find<HTMLInputElement | HTMLSelectElement>(`[data-paper-field="${field}"]`);
    const addButton = (): HTMLElement | null =>
        panel.querySelector<HTMLElement>('[data-paper-open-dialog]:not([data-type])');

    const sender = uploads(
        doc,
        panel,
        {
            kind: 'paper',
            notArrived: panel.dataset.notArrived ?? '',
            headingId: 'supplier-papers-heading',
            removedEvent: 'paper-removed',
            closed: () => addButton()?.focus(),
        },
        options,
    );

    // One key for the same answers, so asking again after a lost answer is the same upload; other answers are another.
    let key = newKey();
    let askedWith = '';
    let chosen: File | null = null;
    // Counts each time the dialog opens or closes, so an answer that comes too late is known.
    let turn = 0;

    const showErrors = (errors: Partial<Record<string, string>>): void => {
        const summary = find('[data-paper-summary]');
        const list = summary?.querySelector('ul');
        list?.replaceChildren();

        for (const field of FIELDS) {
            const words = errors[field] ?? '';
            const error = find(`[data-paper-error="${field}"]`);
            const control = input(field);

            if (error !== null) {
                error.textContent = words;
                error.hidden = words === '';
            }

            if (words === '') {
                control?.removeAttribute('aria-invalid');

                continue;
            }

            control?.setAttribute('aria-invalid', 'true');
            const link = doc.createElement('a');
            link.className = 'console-link';
            link.href = `#${control?.id ?? ''}`;
            link.textContent = words;
            link.addEventListener('click', (event) => {
                event.preventDefault();
                control?.focus();
            });
            const item = doc.createElement('li');
            item.append(link);
            list?.append(item);
        }

        const other = errors[''];

        if (other !== undefined) {
            const item = doc.createElement('li');
            item.textContent = other;
            list?.append(item);
        }

        if (summary !== null) {
            summary.hidden = list?.childElementCount === 0;

            if (!summary.hidden) {
                summary.focus();
            }
        }
    };

    /** Shows the fields the chosen type has. */
    const showFields = (): void => {
        const option = (input('type') as HTMLSelectElement | null)?.selectedOptions[0];
        const name = find('[data-paper-when="name"]');
        const signed = find('[data-paper-when="signed_on"]');
        const need = find('[data-paper-expiry-need]');

        if (name !== null) {
            name.hidden = !option?.hasAttribute('data-named');
        }

        if (signed !== null) {
            signed.hidden = !option?.hasAttribute('data-signed');
        }

        if (need !== null) {
            need.textContent = option?.hasAttribute('data-expires') ? 'needed' : 'Optional';
        }
    };

    /** A field as sent: a half-typed date reads as empty to a script, so it is sent as one that is none. */
    const value = (field: Field): string => {
        const control = input(field);

        return control === null ? '' : control.validity.badInput ? 'not a date' : control.value;
    };

    const setBusy = (busy: boolean): void => {
        const submit = find<HTMLButtonElement>('[data-paper-submit]');
        submit?.setAttribute('aria-disabled', String(busy));

        if (submit !== null) {
            submit.textContent = busy ? 'Starting the upload' : 'Upload the paper';
        }
    };

    const open = (button: HTMLElement): void => {
        const { type } = button.dataset;
        form.reset();
        showErrors({});
        setBusy(false);
        turn++;

        const typeField = input('type');
        const nameField = input('name');

        // From a row, the paper is settled: another type or name would file another paper.
        if (typeField !== null) {
            typeField.value = type ?? '';
            typeField.disabled = type !== undefined;
        }

        if (nameField !== null) {
            nameField.value = button.dataset.name ?? '';
            nameField.disabled = type !== undefined;
        }

        const heading = find('[data-paper-heading]');

        if (heading !== null) {
            heading.textContent =
                type === undefined ? 'Add a paper' : `Upload a new version of ${button.dataset.label ?? ''}`;
        }

        showFields();
        dialog.showModal();
        FIELDS.map(input)
            .find((control) => control !== null && !control.disabled && control.closest('[hidden]') === null)
            ?.focus();
    };

    const submit = async (): Promise<void> => {
        if (find('[data-paper-submit]')?.getAttribute('aria-disabled') === 'true') {
            return;
        }

        const file = (input('paper') as HTMLInputElement | null)?.files?.[0] ?? null;
        const body = {
            file: file?.name ?? '',
            size: file?.size ?? 0,
            type: value('type'),
            name: value('name'),
            signed_on: value('signed_on'),
            expires_on: value('expires_on'),
        };
        const asked = JSON.stringify(body);

        if (asked !== askedWith || file !== chosen) {
            key = newKey();
            askedWith = asked;
            chosen = file;
        }

        const mine = turn;
        const myKey = key;
        setBusy(true);
        let intent: Intent;

        try {
            intent = await sender.intend(myKey, body);
        } catch (error) {
            if (error instanceof SessionEnded) {
                dialog.close();
                sender.endSession();
            } else if (mine === turn) {
                setBusy(false);
                const refused = error instanceof Refused;
                const named = refused && Object.keys(error.errors).length > 0;
                showErrors(named ? error.errors : { '': refused ? error.message : NO_CONNECTION });
            }

            return;
        }

        askedWith = '';

        // Closed before the answer came: nothing is sent, and the server lets go of it.
        if (mine !== turn || file === null) {
            void sender.letGo(intent.id);

            return;
        }

        dialog.close();
        sender.add({ file, title: intent.label ?? file.name, key: myKey, body: () => body, id: intent.id });
    };

    const onClick = (event: Event): void => {
        const target = event.target instanceof Element ? event.target : null;
        const opener = target?.closest<HTMLElement>('[data-paper-open-dialog]');

        if (opener) {
            open(opener);
        } else if (target?.closest('[data-paper-cancel]')) {
            dialog.close();
        }
    };

    // Another type has other fields: what was refused no longer stands.
    const onType = (): void => {
        showErrors({});
        showFields();
    };

    const onSubmit = (event: Event): void => {
        event.preventDefault();
        void submit();
    };

    const onClose = (): void => {
        turn++;
    };

    panel.addEventListener('click', onClick);
    form.addEventListener('submit', onSubmit);
    dialog.addEventListener('close', onClose);
    input('type')?.addEventListener('change', onType);

    return () => {
        sender.stop();
        panel.removeEventListener('click', onClick);
        form.removeEventListener('submit', onSubmit);
        dialog.removeEventListener('close', onClose);
        input('type')?.removeEventListener('change', onType);
    };
}

onLoad(start);
