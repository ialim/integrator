{{--
    The errors of a failed save, listed at the top of a form, for any
    module's console page: <x-shared::error-summary>. Each error is a link
    that moves focus to its field, where the same words sit beside it. The
    summary takes focus when it appears, so a keyboard or screen-reader user
    lands on it; `attempt` changes with each failed save, so it is drawn
    afresh, and focused again, every time.

    @var list<array{target: string, message: string, link?: array{url: string, label: string}}> $errors
    @var int $attempt  the failed save this summary is for
--}}
@props(['errors', 'attempt' => 0])

@if ($errors !== [])
    <div
        class="console-error-summary"
        role="region"
        tabindex="-1"
        aria-labelledby="console-error-summary-heading-{{ $attempt }}"
        wire:key="console-error-summary-{{ $attempt }}"
        x-data
        x-init="$nextTick(() => $el.focus())"
        data-error-summary
    >
        <h2 id="console-error-summary-heading-{{ $attempt }}" class="console-error-summary-heading">
            {{ count($errors) === 1 ? 'There is 1 problem. Nothing was saved.' : 'There are '.count($errors).' problems. Nothing was saved.' }}
        </h2>
        <ul>
            @foreach ($errors as $error)
                <li>
                    <a
                        class="console-link"
                        href="#{{ $error['target'] }}"
                        x-on:click.prevent="document.getElementById(@js($error['target']))?.focus()"
                    >{{ $error['message'] }}</a>
                    @isset($error['link'])
                        <a class="console-link" href="{{ $error['link']['url'] }}">{{ $error['link']['label'] }}</a>
                    @endisset
                </li>
            @endforeach
        </ul>
    </div>
@endif
