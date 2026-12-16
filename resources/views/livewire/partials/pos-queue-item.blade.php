{{-- One patient on the till's waiting list (pos-component). $earlier: found by search, from another day. --}}
<div class="pos-queue__row" wire:key="queue-{{ $earlier ? 'earlier' : 'today' }}-{{ $waiting['patient_id'] }}">
    <button type="button"
            class="pos-queue__item {{ $earlier ? 'pos-queue__item--earlier' : '' }} {{ (int) $patientId === $waiting['patient_id'] && $hasPrescriptionCart ? 'pos-queue__item--active' : '' }}"
            wire:click="loadCartFromList({{ $waiting['patient_id'] }}, {{ (int) $waiting['consultation_id'] }})">
        <span class="pos-queue__name">{{ $waiting['name'] }}</span>
        <span class="pos-queue__meta"><span>{{ $waiting['number'] }}</span>@if($earlier)<span class="pos-queue__day">{{ $waiting['waiting'] }}</span>@else<span>{{ $waiting['waiting'] }}</span>@endif</span>
        <span class="pos-queue__meta"><span>{{ $waiting['by'] ? 'From '.$waiting['by'] : '' }} · {{ $waiting['items'] }} {{ \Illuminate\Support\Str::plural('item', $waiting['items']) }}</span><strong>{{ number_format($waiting['total'], 2) }}</strong></span>
        @if($waiting['not_bought'] ?? false)
            <span class="pos-queue__tag">Didn't buy · open to bring back</span>
        @endif
        @if($waiting['lens'] ?? null)
            <span class="mt-1 inline-flex w-fit items-center gap-1 rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-800"><i class="fas fa-glasses" aria-hidden="true"></i> Lens to price: {{ $waiting['lens'] }}</span>
        @elseif($waiting['lens_chosen'] ?? false)
            <span class="mt-1 inline-flex w-fit items-center gap-1 rounded bg-green-100 px-1.5 py-0.5 text-[11px] font-semibold text-green-800"><i class="fas fa-glasses" aria-hidden="true"></i> Lens chosen</span>
        @endif
    </button>
    @if(($waiting['can_close'] ?? false) && !($waiting['not_bought'] ?? false))
        <button type="button" class="pos-queue__close" title="Didn't buy" aria-label="Didn't buy: {{ $waiting['name'] }}"
                @click="ask({{ $waiting['patient_id'] }}, @js($waiting['name']), {{ (int) $waiting['consultation_id'] }})"><i class="fas fa-times" aria-hidden="true"></i></button>
    @endif
</div>
