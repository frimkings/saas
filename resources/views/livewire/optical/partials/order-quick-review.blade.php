{{--
    One-screen review of an order from a linked clinic whose patient brings the frame (10 Dec 2026): the
    prescription, the lens (held stock or a special order) and the price. Accept & send quote runs the same
    checks and save as the 7-step form; "Edit in full form" opens the steps with everything kept.
--}}
@php
    $request = \App\Models\OpticalOrderRequest::find($linkRequestId);
    $breakdown = $this->priceBreakdown();
    $wantedLabel = $this->wantedLensChoices()[$wantedLens] ?? null;
    $usable = collect($stockLensOptions)->filter(fn ($o) => in_array($o['status'] ?? null, ['available', 'partial'], true));
    $heightsNeeded = \App\Models\LensOrder::heightsMissing($lens_type, $frame_source, $this->currentMeasurementsForView(), $segment_height);
    $quoted = ! $request?->fromPage(); // a linked clinic approves a priced job
@endphp
<div class="ui-panel space-y-5 rounded-xl border border-slate-200 bg-white p-6 shadow-sm" data-tour="order-quick-review">
    @if($errors->any())
        <div class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700" role="alert">
            @foreach($errors->all() as $message)<p class="!mb-0">{{ $message }}</p>@endforeach
        </div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        <section class="space-y-1 text-sm">
            <h3 class="text-xs font-bold uppercase text-slate-500">Order</h3>
            <p class="!mb-0"><b>{{ $customer_name ?: '—' }}</b>@if($customer_phone) · {{ $customer_phone }}@endif</p>
            <p class="!mb-0 text-slate-600">From {{ $request?->senderLabel() }}@if($reference) · Ref {{ $reference }}@endif · Bill to the clinic</p>
            @if($request?->urgency === 'urgent')<p class="!mb-0 font-semibold text-red-700">Urgent</p>@endif
            <p class="!mb-0 text-slate-600">Frame: {{ $frame_model_number }} <span class="text-slate-400">(patient brings it, no charge)</span></p>
        </section>
        <section>
            <h3 class="text-xs font-bold uppercase text-slate-500">Prescription</h3>
            <table class="mt-1 w-full text-xs tabular-nums">
                <thead class="text-slate-500"><tr><th class="text-left">Eye</th><th>SPH</th><th>CYL</th><th>AXIS</th><th>ADD</th><th>PD</th><th>HGT</th></tr></thead>
                <tbody>
                    @foreach(['od' => 'R', 'os' => 'L'] as $eye => $side)
                        <tr class="text-center">
                            <th class="text-left">{{ $side }}</th>
                            @foreach(['sph', 'cyl', 'axis', 'add'] as $field)<td>{{ $this->{'rx_'.$eye.'_'.$field} !== '' ? $this->{'rx_'.$eye.'_'.$field} : '—' }}</td>@endforeach
                            <td><input type="number" step="0.5" wire:model.blur="rx_{{ $eye }}_pd" class="ui-input !w-16 !px-1 !py-0.5 text-center text-xs" aria-label="{{ $side }} PD"></td>
                            <td><input type="number" step="0.5" wire:model.blur="rx_{{ $eye }}_hgt" class="ui-input !w-16 !px-1 !py-0.5 text-center text-xs" aria-label="{{ $side }} fitting height"></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if($heightsNeeded)<p class="!mb-0 mt-1 rounded bg-amber-50 px-2 py-1 text-[11px] text-amber-900" data-tour="order-heights-note"><i class="fas fa-ruler-vertical mr-1"></i>Fitting heights are measured when the patient brings the frame. Leave them blank: the bench is asked for them before the job starts.</p>@endif
        </section>
    </div>

    <section class="space-y-2 border-t border-slate-200 pt-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-xs font-bold uppercase text-slate-500">Lenses</h3>
                <p class="!mb-0 text-sm">The clinic wants: <b>{{ $wantedLabel ?? ($request?->lens_type ?: 'any suitable lens') }}</b>@if($request?->lens_line_label === null && $request?->lens_type && $wantedLabel) <span class="text-xs text-slate-500">(from "{{ $request->lens_type }}")</span>@endif</p>
                @if($request?->lens_notes)<p class="!mb-0 text-xs text-slate-500">Lens notes: {{ $request->lens_notes }}</p>@endif
            </div>
            <div role="radiogroup" aria-label="Lens supply" class="inline-flex rounded-lg border border-slate-300 bg-slate-100 p-0.5 text-xs font-semibold">
                @foreach(['stock' => 'From stock', 'external' => 'Special order'] as $value => $title)
                    <button type="button" wire:click="quickLensSource('{{ $value }}')" class="rounded-md px-3 py-1.5 {{ $lens_fulfilment_source === $value ? 'bg-white text-teal-800 shadow-sm ring-1 ring-teal-600' : 'text-slate-600' }}" aria-pressed="{{ $lens_fulfilment_source === $value ? 'true' : 'false' }}">{{ $title }}</button>
                @endforeach
            </div>
        </div>

        @if($lens_fulfilment_source === 'stock')
            @if($usable->isEmpty())
                <p class="!mb-0 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">{{ $lensAvailability['message'] ?? 'No stock lens fits this prescription.' }} Choose <b>Special order</b> and price it.</p>
            @else
                <div class="space-y-1">
                    @foreach($usable as $option)
                        @php $chosen = $stock_lens_key === $option['key']; @endphp
                        <label wire:key="quick-lens-{{ md5($option['key']) }}" class="flex cursor-pointer flex-wrap items-center gap-2 rounded-md border px-3 py-1.5 text-xs {{ $chosen ? 'border-teal-600 bg-teal-50 ring-1 ring-teal-600' : 'border-slate-200' }}">
                            <input type="radio" name="quick_lens" wire:click="selectStockLensOption(@js($option['key']))" @checked($chosen) class="!m-0">
                            <span class="min-w-0 flex-1"><b>{{ \App\Support\Optical\LensOptions::label('design', $option['lens_type']) }}</b> · {{ \App\Support\Optical\LensOptions::label('treatment', $option['coating']) }}@if(($option['index'] ?? '') !== '') · {{ $option['index'] }}@endif @if(empty($option['matches']) && $wantedLens !== '')<span class="text-amber-700">(not the lens wanted)</span>@endif @if($pickedLensKey === $option['key'])<span class="rounded bg-emerald-100 px-1 text-emerald-800">held by the clinic</span>@endif</span>
                            @foreach(['od', 'os'] as $eye)
                                @php $line = $option['eyes'][$eye] ?? null; $stocked = $line ? $line['source'] === 'stock' : ($option[$eye.'_quantity'] ?? 0) > 0; @endphp
                                <span class="{{ $stocked ? 'text-emerald-700' : 'text-amber-700' }}">{{ strtoupper($eye) }} {{ $stocked ? 'in stock' : 'special order' }}</span>
                            @endforeach
                            <span class="w-24 text-right font-mono">{{ currency() }} {{ number_format($chosen ? (float) $lens_price : $option['price'], 2) }}</span>
                        </label>
                        @if($chosen)
                            @foreach($lensAvailability['eyes'] ?? [] as $eye => $availability)
                                @if(($availability['source'] ?? 'stock') === 'special_order')
                                    <label class="ml-6 flex items-center gap-2 text-xs"><span>{{ strtoupper($eye) }} lens is ordered in. Price {{ currency() }}</span>
                                        <input type="number" min="0" step="0.01" wire:model.blur="specialPrices.{{ $eye }}" placeholder="Required" class="ui-input !w-28 !py-1 !text-right font-mono text-xs"></label>
                                @endif
                            @endforeach
                        @endif
                    @endforeach
                </div>
            @endif
        @else
            <div class="flex flex-wrap items-end gap-3 text-xs">
                <p class="!mb-0 flex-1 text-slate-600">{{ $specialOrderLens ?: 'The lenses' }}: both eyes bought from a supplier. Glazing waits until they arrive.</p>
                <label class="flex flex-col gap-1"><span class="font-semibold">Lens price, pair ({{ currency() }})</span>
                    <input type="number" min="0" step="0.01" wire:model.live.debounce.600ms="lens_price" class="ui-input !w-32 !py-1 !text-right font-mono text-xs" data-tour="quick-special-price"></label>
            </div>
        @endif
    </section>

    <section class="grid gap-4 border-t border-slate-200 pt-4 md:grid-cols-2">
        <div class="space-y-2 text-xs">
            <label class="flex flex-col gap-1"><span class="font-semibold">Ready by</span><input type="date" wire:model.blur="pickUpDate" class="ui-input !w-44 !py-1 text-xs"></label>
            <label class="flex flex-col gap-1"><span class="font-semibold">Lab instructions</span><textarea wire:model.blur="lab_instructions" rows="2" class="ui-input text-xs" placeholder="Optional"></textarea></label>
        </div>
        <div class="text-xs">
            <h3 class="text-xs font-bold uppercase text-slate-500">Price to the clinic</h3>
            @foreach($breakdown['lines'] as $line)<div class="flex justify-between"><span>{{ $line['label'] }}</span><span class="font-mono">{{ number_format($line['amount'], 2) }}</span></div>@endforeach
            @if($breakdown['trade'] > 0)<div class="flex justify-between text-emerald-700"><span>{{ $breakdown['trade_label'] }}</span><span class="font-mono">− {{ number_format($breakdown['trade'], 2) }}</span></div>@endif
            <div class="mt-1 flex justify-between border-t border-slate-200 pt-1 text-sm font-bold"><span>Total</span><span class="font-mono">{{ currency() }} {{ number_format($breakdown['total'], 2) }}</span></div>
            @if($quoted && $this->startsAtOnce())<p class="!mb-0 mt-1 font-semibold text-emerald-700" data-tour="quick-starts-at-once">Prices agreed with this clinic: the job starts at once, no approval needed.</p>@endif
            <p class="!mb-0 mt-1 text-slate-500">Add a service, a discount or change anything else in the full form.</p>
        </div>
    </section>

    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-4">
        <button type="button" wire:click="fullForm" class="ui-button bg-slate-100 px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-200">Edit in full form</button>
        <button type="button" wire:click="acceptQuick" wire:loading.attr="disabled" wire:target="acceptQuick" data-tour="quick-accept"
            class="ui-button bg-teal-700 px-5 py-2 text-xs font-bold text-white hover:bg-teal-800">
            <span wire:loading.remove wire:target="acceptQuick">{{ ! $quoted ? 'Accept & place job ✓' : ($this->startsAtOnce() ? 'Accept & start job ✓' : 'Accept & send quote ✓') }}</span>
            <span wire:loading wire:target="acceptQuick">Checking…</span>
        </button>
    </div>
</div>
