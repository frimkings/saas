@props(['patient', 'width' => null])
{{-- Insured or not, for the doctor: the insurer's name only. Nothing on plans without insurance. --}}
@if($patient && \App\Services\LicenseService::has(\App\Support\Feature::INSURANCE))
    @php
        $insurer = $patient->insurer_id ? $patient->insurer : null;
        [$text, $tone, $icon, $title] = match (true) {
            ! $patient->insurer_id => ['Cash', 'border-slate-200 bg-slate-50 text-slate-600', 'fa-wallet', 'Not insured: the patient pays'],
            (bool) $insurer?->active => ['Insured · '.$insurer->name, 'border-green-200 bg-green-50 text-green-800', 'fa-shield-alt', 'Insured with '.$insurer->name],
            default => ['Insurance inactive'.($insurer ? ' · '.$insurer->name : ''), 'border-amber-200 bg-amber-50 text-amber-800', 'fa-exclamation-triangle', 'The insurer is switched off in this clinic: the patient pays'],
        };
    @endphp
    <span {{ $attributes->merge(['class' => 'inline-flex max-w-full items-center gap-1 rounded-md border px-2 py-0.5 text-xs font-semibold '.$tone]) }} title="{{ $title }}"><i class="fas {{ $icon }} text-[10px]" aria-hidden="true"></i><span class="truncate" @if($width) style="max-width:{{ $width }}" @endif>{{ $text }}</span></span>
@endif
