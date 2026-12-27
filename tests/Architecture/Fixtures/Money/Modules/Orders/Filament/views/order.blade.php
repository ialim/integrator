{{-- $price * 2 in a comment is nothing. --}}
<div>
    @php($double = $order->price * 2)
    <p>{{ $order->price }} × {{ $order->quantity * 2 }}</p>
    <p>{{ $order->price * $order->quantity }}</p>
    @if ($order->quantity > 1 && ($order->costUsd / 2) > 1)
        <x-amount :value="$order->vat * 2" />
    @endif
    @foreach ($order->lines as $line)
        {!! $line['fee'] / 3 !!}
    @endforeach
    @php
        $rows = 2;
        $half = $order->discount / $rows;
    @endphp
    <x-amount :value='$order->vat * 2' :pairs='$order->quantity * 2' />
</div>
