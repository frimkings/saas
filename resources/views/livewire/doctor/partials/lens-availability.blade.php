{{-- Lens availability (14 Dec 2026): a look at the stock lenses for the final prescription where the glasses will be made.
     Runs by itself when the powers, lens or place change; never holds a lens and never shows counts. --}}
@php
    $lensSources = app(\App\Services\Optical\DoctorLensAvailability::class)->sources();
    $lensRx = \App\Services\Optical\InHouseLensService::rx($state);
    $lensRxReady = \App\Services\Optical\DoctorLensAvailability::hasPowers($lensRx);
@endphp
@if($lensSources)
    <div class="mb-3 rounded-lg border border-sky-200 bg-sky-50/60 px-3 py-2 text-sm" data-tour="rf-lens-availability" data-lens-availability>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="font-semibold text-sky-900"><i class="fas fa-glasses mr-1" aria-hidden="true"></i> Lens availability</span>
            <span class="flex items-center gap-2">
                @if(count($lensSources) > 1)
                    <label for="lens-check-source" class="sr-only">Where the glasses are made</label>
                    <select id="lens-check-source" wire:model.live="lensCheckSource" class="ui-input ui-input-sm !w-auto !py-0.5 text-xs">
                        @foreach($lensSources as $lensSource)<option value="{{ $lensSource['id'] }}">{{ $lensSource['name'] }}</option>@endforeach
                    </select>
                @else
                    <span class="text-xs text-slate-600">{{ $lensSources[0]['name'] }}</span>
                @endif
                @if($lensRxReady)
                    <button type="button" class="text-xs font-semibold text-sky-800 underline" wire:click="checkLensAvailability(true)" wire:loading.attr="disabled" wire:target="checkLensAvailability">Check again</button>
                @endif
            </span>
        </div>
        @if(! $lensRxReady)
            <p class="mt-1 text-xs text-slate-600">Enter the final sphere for both eyes to see which lenses are in stock.</p>
        @else
            {{-- A new prescription, lens or place gives a new key: the check runs again by itself. --}}
            <div wire:key="lens-availability-{{ $this->lensAvailabilityKey() }}" x-init="$wire.checkLensAvailability()">
                <p class="mt-1 text-xs text-slate-500" wire:loading wire:target="checkLensAvailability,lensCheckSource">Checking…</p>
                @if(($lensAvailability['error'] ?? null))
                    <p class="mt-1 text-xs text-amber-800" role="status">{{ $lensAvailability['error'] }}</p>
                @elseif($lensAvailabilityFor === $this->lensAvailabilityKey())
                    @if(empty($lensAvailability['rows']))
                        <p class="mt-1 text-xs text-slate-700">No stock lens for these powers at {{ $lensAvailability['source'] ?? 'the optical centre' }}: the lenses will be ordered in.</p>
                    @else
                        <ul class="mt-1 space-y-0.5">
                            @foreach($lensAvailability['rows'] as $row)
                                <li class="flex items-center justify-between gap-2 text-xs">
                                    <span class="text-slate-800">{{ $row['label'] }}</span>
                                    <span class="flex items-center gap-2">
                                        @if($row['price'] !== null)<span class="whitespace-nowrap text-slate-500">{{ currency() }} {{ number_format($row['price'], 2) }}</span>@endif
                                        <span @class(['rounded px-1.5 py-0.5 font-semibold text-right',
                                            'whitespace-nowrap' => $row['stock'] !== 'one_eye',
                                            'bg-emerald-100 text-emerald-800' => $row['stock'] === 'in_stock',
                                            'bg-amber-100 text-amber-900' => $row['stock'] === 'one_eye',
                                            'bg-slate-200 text-slate-700' => $row['stock'] === 'order_in'])>{{ \App\Services\Optical\DoctorLensAvailability::stockText($row['stock'], $row['eye'] ?? null) }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <p class="mt-1 text-[11px] text-slate-500">Checked {{ $lensAvailability['checked_at'] ?? '' }}. Nothing is held: the lens is held when the glasses are sent or paid for.</p>
                @endif
            </div>
        @endif
    </div>
@endif
