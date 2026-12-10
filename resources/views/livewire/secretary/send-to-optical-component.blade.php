<div>
    @if($open && $refraction)
        @php
            $patient = $refraction->consultation?->patient;
            $preview = new \App\Models\OpticalOrderRequest(['rx' => $rx]);
        @endphp
        <x-ui.modal title="Send to Optical Centre" state="open" size="wide">
            <form wire:submit="send" class="space-y-3 p-4">
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
                    <p class="!mb-1"><b>{{ $patient?->name }}</b> <span class="text-slate-500">· {{ $patient?->pxnumber }}</span></p>
                    <p class="!mb-0 tabular-nums">R {{ $preview->eyeLine('od') }} · L {{ $preview->eyeLine('os') }} · PD {{ data_get($rx, 'pd') ?: '—' }}@if($refraction->lensType) · {{ $refraction->lensType }}@endif</p>
                </div>
                <p class="!mb-0 text-xs text-slate-500">The optical centre receives only the patient's name, phone number and this prescription. You charge the patient here; the optical centre bills your clinic.</p>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <x-ui.search-select label="Optical centre" name="partnerId" placeholder="Type a centre's name…" :options="$targets->mapWithKeys(fn ($p) => [$p->id => $p->clinic?->name.(\App\Services\OpticalLinks\OpticalLinkTermsService::overLimit($p) ? ' (credit limit reached)' : ($p->hasTradeTerms() ? ' · trade '.$p->tradeSummary() : ''))])->all()" :required="true" />
                @if($paidFrame !== null)
                    <x-ui.field label="Frame" name="frameChoice" wire:model="frameChoice" :options="$this->frameChoices()" required disabled title="The frame is on the patient's paid POS bill" />
                @else
                    <x-ui.field label="Frame" name="frameChoice" wire:model.live="frameChoice" :options="$this->frameChoices()" required />
                @endif
                <x-ui.field label="Urgency" name="urgency" wire:model="urgency" :options="['normal' => 'Normal', 'urgent' => 'Urgent']" />
                </div>
                @if($frameChoice !== 'patient_chooses')
                    <x-ui.field label="Frame details" name="frameNotes" wire:model="frameNotes" placeholder="Brand, model, colour or condition of the patient's frame" />
                    @if($frameChoice === 'clinic_frame')<p class="!mb-0 -mt-1 text-xs text-emerald-700">Chosen because the frame is on the patient's paid POS bill. The optical centre fits it and does not charge for a frame.</p>@endif
                @endif

                {{-- Lens wanted (10 Dec 2026): one of the centre's own lens lines, chosen from the doctor's lens type; its stock is
                     checked at once. A stock lens of that line is held until the centre accepts; none in stock means a special order. --}}
                <div class="rounded-lg border border-slate-200 p-3" data-tour="send-check-lenses">
                    <div class="flex flex-wrap items-end gap-2">
                        @if($lensLines)
                            <div class="min-w-[16rem] flex-1">
                                <label for="send-lens-line" class="mb-1 block text-xs font-semibold text-slate-700">Lens wanted</label>
                                <select id="send-lens-line" wire:model.live="lensLine" class="ui-input w-full text-sm">
                                    <option value="">Not sure: the optical centre chooses</option>
                                    @foreach(collect($lensLines)->groupBy(fn ($label, $key) => explode('|', $key)[0], true) as $design => $lines)
                                        <optgroup label="{{ $design }}">
                                            @foreach($lines as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                                @if($refraction->lensType)<p class="!mb-0 mt-1 text-[11px] text-slate-500">The doctor wrote: {{ $refraction->lensType }}</p>@endif
                            </div>
                        @else
                            <div class="flex-1">
                                <p class="!mb-0 text-sm font-semibold">Lenses at the optical centre</p>
                                <p class="!mb-0 text-xs text-slate-500">{{ $partnerId ? 'Pick a stock lens and it is held for this patient until the centre accepts the order.' : 'Choose the optical centre to see its lenses.' }}</p>
                            </div>
                        @endif
                        @if($partnerId)
                            <x-ui.button wire:click="checkLenses" wire:loading.attr="disabled" wire:target="checkLenses,partnerId,lensLine">
                                <i class="fas fa-search mr-1" wire:loading.remove wire:target="checkLenses,lensLine"></i><i class="fas fa-spinner fa-spin mr-1" wire:loading wire:target="checkLenses,lensLine"></i>{{ $lensChecked ? 'Check again' : 'Check lenses' }}
                            </x-ui.button>
                        @endif
                    </div>
                    @if($lensChecked)
                        @php
                            $lineOptions = $this->lineOptions();
                            $lineLabel = $lensLines[$lensLine] ?? null;
                        @endphp
                        @if($lineLabel && $lineOptions === [])
                            <p class="!mb-0 mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800" data-lens-stock="order_in"><i class="fas fa-truck mr-1"></i><b>{{ $lineLabel }}</b> is not in stock at this centre for this prescription. Send anyway: it is a special order, and the centre quotes the price and the days it takes.</p>
                        @elseif($lineOptions === [])
                            <p class="!mb-0 mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">No stock lens fits this prescription at this centre. Send anyway: the centre orders the lenses in and quotes them.</p>
                        @else
                            @if($lineLabel)<p class="!mb-0 mt-2 text-xs font-semibold text-emerald-700" data-lens-stock="in_stock"><i class="fas fa-check mr-1"></i>{{ $lineLabel }} is in stock at this centre.</p>@endif
                            <div class="mt-2 max-h-56 space-y-1 overflow-y-auto">
                                <label class="flex cursor-pointer items-center gap-2 rounded-md border px-3 py-1.5 text-sm {{ $lensKey === '' ? 'border-blue-300 bg-blue-50' : 'border-slate-200' }}">
                                    <input type="radio" wire:model.live="lensKey" value="" class="!m-0">
                                    <span class="flex-1">Don't hold a lens: the centre chooses</span>
                                </label>
                                @foreach($lineOptions as $option)
                                    <label class="flex cursor-pointer flex-wrap items-center gap-2 rounded-md border px-3 py-1.5 text-sm {{ $lensKey === $option['key'] ? 'border-blue-300 bg-blue-50' : 'border-slate-200' }}" wire:key="lens-{{ md5($option['key']) }}">
                                        <input type="radio" wire:model.live="lensKey" value="{{ $option['key'] }}" class="!m-0">
                                        <span class="min-w-0 flex-1">{{ $option['label'] }}</span>
                                        @foreach(['od' => 'R', 'os' => 'L'] as $eye => $side)
                                            <span class="rounded px-1.5 py-0.5 text-[11px] font-medium {{ $option[$eye] === 'In stock' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">{{ $side }} {{ strtolower($option[$eye]) }}</span>
                                        @endforeach
                                        <span class="w-24 text-right tabular-nums text-slate-600">{{ $option['price'] !== null ? $lensCurrency.' '.number_format($option['price'], 2) : 'Price on quote' }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @if($lensKey !== '')<p class="!mb-0 mt-2 text-xs text-emerald-700"><i class="fas fa-lock mr-1"></i>Held on Send: {{ collect($lineOptions)->firstWhere('key', $lensKey)['label'] ?? '' }}. Prices are per pair, after your trade terms.</p>@endif
                        @endif
                    @endif
                    @error('lens_choice')<p class="!mb-0 mt-2 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <x-ui.field label="Lens notes" name="lensNotes" type="textarea" rows="2" wire:model="lensNotes" placeholder="e.g. photochromic, blue filter, 1.67 index" />
                <x-ui.field label="Other notes" name="notes" type="textarea" rows="2" wire:model="notes" />
                </div>

                <div class="flex items-center justify-end gap-2">
                    <x-ui.button wire:click="$set('open', false)">Cancel</x-ui.button>
                    <x-ui.button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="send"><i class="fas fa-paper-plane mr-1"></i>Send</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif
</div>
