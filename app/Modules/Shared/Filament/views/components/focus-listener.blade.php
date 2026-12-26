{{--
    Moves focus where a page asks, for any module's console page:
    <x-shared::focus-listener>. A page whose button is gone after it was
    pressed dispatches `console-focus` with the id of what to read next, so a
    keyboard or screen-reader user is not left at the top of the page. It
    waits for an open dialog to close, which gives focus back first.
--}}
<div
    wire:ignore
    hidden
    x-data="{
        move(id, tries = 0) {
            const isOpen = document.querySelector('.fi-modal-open') !== null
            if (isOpen && tries < 40) return setTimeout(() => this.move(id, tries + 1), 50)
            setTimeout(() => document.getElementById(id)?.focus(), 50)
        },
    }"
    x-on:console-focus.window="move($event.detail.id)"
></div>
