{{--
    What a waiting change would do to a few real things, for any module's
    console page: <x-shared::before-and-after>. A table named by its caption,
    with each thing's name as its row's heading; or, with nothing to compare,
    the note alone, which says so.

    @var \App\Modules\Shared\Approvals\BeforeAndAfter $table
    @var string $id  unique on the page
--}}
@props(['table', 'id'])

<div data-before-and-after>
    <h3 class="console-queue-subheading">{{ $table->heading }}</h3>
    <p>{{ $table->note }}</p>
    @if ($table->rows !== [])
        <div class="console-table-scroll" role="region" aria-labelledby="{{ $id }}-caption" tabindex="0">
            <table class="console-table">
                <caption id="{{ $id }}-caption">{{ $table->caption }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ $table->item }}</th>
                        <th scope="col" class="console-num">Now</th>
                        <th scope="col" class="console-num">After</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($table->rows as $row)
                        <tr>
                            <th scope="row" class="console-breaks">{{ $row['name'] }}</th>
                            <td class="console-num">{{ $row['now'] }}</td>
                            <td class="console-num">{{ $row['after'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
