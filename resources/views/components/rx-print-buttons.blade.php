@props(['visit' => null])
{{-- Front desk: the slips this visit has. $visit: a consultation with refraction loaded and outside_prescriptions_count. --}}
@php
    $button = 'inline-flex h-8 items-center justify-center gap-1 whitespace-nowrap rounded-md border px-2 text-xs font-semibold no-underline';
    $live = $button.' border-indigo-300 bg-white text-indigo-700 hover:bg-slate-50';
@endphp
@if($visit?->refraction)
    <a href="{{ route('frontdesk.rx.spectacle', $visit) }}" target="_blank" rel="noopener" class="{{ $live }}" title="Print the spectacle prescription"><i class="fas fa-glasses" aria-hidden="true"></i>Spectacle Rx</a>
@endif
@if($visit?->outside_prescriptions_count)
    <a href="{{ route('frontdesk.rx.drug', $visit) }}" target="_blank" rel="noopener" class="{{ $live }}" title="Print the drugs to buy at a pharmacy"><i class="fas fa-prescription" aria-hidden="true"></i>Drug Rx</a>
@endif
@if(! $visit?->refraction && ! $visit?->outside_prescriptions_count)
    <span class="{{ $button }} cursor-not-allowed border-slate-200 bg-slate-50 text-slate-400" title="Nothing to print until the doctor saves a refraction or a drug to buy at a pharmacy" aria-disabled="true"><i class="fas fa-print" aria-hidden="true"></i>Print Rx</span>
@endif
