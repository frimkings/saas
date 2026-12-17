{{-- "Lens wanted" (14 Dec 2026): the doctor picks the lens itself, with its stock here and at the lab branch.
     Needs $lensChoices (InHouseLensService::choices), $lensOptions, $state, $refractionLensProductId, $showLensPrices. --}}
@php
    $lensWantedValue = $refractionLensProductId ? 'p'.$refractionLensProductId : (filled($state['lensType'] ?? null) ? 't'.$state['lensType'] : '');
@endphp
<div class="w-full md:w-8/12 px-2 {{ $wrapClass ?? 'mb-3' }}" data-tour="rf-lens-wanted">
    <label for="structured-r-lens-wanted" class="font-semibold text-sm">Lens wanted <span class="text-red-700">*</span></label>
    <select id="structured-r-lens-wanted" wire:key="lens-wanted-{{ md5($lensWantedValue) }}" wire:change="chooseLensWanted($event.target.value)" class="ui-input @error('state.lensType') is-invalid @enderror">
        <option value="">Choose the lens...</option>
        @foreach($lensChoices as $design => $lenses)
            <optgroup label="{{ $design }}">
                @foreach($lenses as $lens)
                    <option value="p{{ $lens['id'] }}" @selected($lensWantedValue === 'p'.$lens['id']) @disabled($lens['stock'] === 'out')>{{ $lens['name'] }}@if($showLensPrices) — {{ currency() }} {{ number_format($lens['price'], 2) }}@endif · {{ \App\Services\Optical\InHouseLensService::stockLabel($lens['stock']) }}</option>
                @endforeach
            </optgroup>
        @endforeach
        <optgroup label="Lens type only: no lens on the bill">
            @if(filled($state['lensType'] ?? null) && ! $refractionLensProductId && !$lensOptions->flatten()->contains('display_name', $state['lensType']))
                <option value="t{{ $state['lensType'] }}" selected>{{ $state['lensType'] }} (Existing)</option>
            @endif
            @foreach($lensOptions as $family => $familyOptions)
                @foreach($familyOptions as $lensOption)<option value="t{{ $lensOption->display_name }}" @selected($lensWantedValue === 't'.$lensOption->display_name)>{{ $lensOption->display_name }}</option>@endforeach
            @endforeach
        </optgroup>
    </select>
    @if($summary = $this->lensWantedSummary())
        <small class="mt-1 block text-xs text-slate-600" data-lens-wanted-stock><i class="fas fa-box-open mr-1"></i>{{ $summary }}</small>
    @endif
    <small class="mt-1 block text-xs text-slate-500">The lens goes on the bill by itself and the glasses order follows it.@if(\App\Support\Clinical\PrescribingRules::deskChangesDoctorLens()) The front desk may change it with the patient, giving a reason you will see here.@endif</small>
    @if($lensChangeNote = $this->lensChangeNote())<small class="mt-1 block text-xs text-amber-800" data-lens-changed><i class="fas fa-exchange-alt mr-1"></i>{{ $lensChangeNote }}</small>@endif
    @if($lensHint ?? null)<small class="mt-1 block text-xs text-amber-800"><i class="fas fa-lightbulb mr-1"></i>{{ $lensHint }}</small>@endif
</div>
