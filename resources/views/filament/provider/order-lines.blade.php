{{-- The same lines as the receipt: the label on one side, the value on the other. --}}
<dl class="farah-receipt">
    @foreach ($lines($getRecord()) as $line)
        <div>
            <dt>{{ $line[0] }}</dt>
            <dd>
                @if ($line['copy'] ?? false)
                    {{-- Copied without the invisible direction marks that keep a number readable inside Arabic. --}}
                    @php $plain = preg_replace('/[\x{200E}\x{200F}\x{2066}-\x{2069}]/u', '', $line[1]); @endphp
                    <button type="button" x-data x-on:click="navigator.clipboard.writeText(@js($plain)); new FilamentNotification().title(@js(__('provider.orders.copied'))).success().send()" title="{{ $line[1] }}">
                        <bdi>{{ ($line['short'] ?? false) ? \Illuminate\Support\Str::limit($line[1], 13) : $line[1] }}</bdi>
                        <x-filament::icon icon="heroicon-o-clipboard-document" />
                    </button>
                @else
                    <bdi>{{ $line[1] }}</bdi>
                @endif
                @if ($line['hint'] ?? null)<small>{{ $line['hint'] }}</small>@endif
            </dd>
        </div>
    @endforeach
</dl>
