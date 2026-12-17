{{-- Redesigned Refraction (agreed 10 Dec 2026): one worksheet in exam order (current glasses → objective → subjective),
     the Final Rx with the change from the current glasses, and dispensing beside it. Same fields and saving as the
     classic structured-refraction-fields partial. --}}
@php
    $vaOptions = \App\Livewire\Doctor\PatientRecordsComponent::vaLogMarTable();
    $nearVaOptions = \App\Livewire\Doctor\PatientRecordsComponent::nearVisualAcuityOptions();
    $legacyRefraction = filled($state['refractionOD'] ?? null) && blank($state['subjective_od_sphere'] ?? null);
    $savedRefraction = $consultation?->refraction;
    $dispensingStatus = $savedRefraction?->lensOrder
        ? 'Order created: '.$savedRefraction->lensOrder->order_id
        : (($state['dispensing_required'] ?? false) ? 'Awaiting spectacle order' : 'Clinical record only');
    $previousRefraction = $this->getPreviousRefractionProperty();
    $completeness = $this->refractionCompleteness;
    $preview = $this->refractionPreview;
    $eyes = ['od' => 'OD', 'os' => 'OS'];
    $num = fn ($v) => is_numeric($v) ? (float) $v : null;
    // Minus- and plus-cylinder forms of a sphere/cyl/axis (transposition), for the Final Rx switch.
    $rxText = function ($s, $c, $a, $add, bool $plus) use ($num) {
        $s = $num($s); $c = $num($c); $a = is_numeric($a) ? (int) $a : null; $add = $num($add);
        if ($s === null && $c === null) return '—';
        $s ??= 0.0;
        if ($plus && $c) { $s += $c; $c = -$c; $a = $a ? ($a > 90 ? $a - 90 : $a + 90) : null; }
        $fmt = fn ($v) => abs($v) < 0.001 ? 'plano' : sprintf('%+.2f', $v);
        $text = $c ? $fmt($s).' / '.sprintf('%+.2f', $c).' × '.($a ? str_pad((string) $a, 3, '0', STR_PAD_LEFT) : '—') : ($s ? $fmt($s).' DS' : 'plano');
        return $text.($add ? '  ADD '.sprintf('%+.2f', $add) : '');
    };
    $change = function (string $eye) use ($previousRefraction, $num, $state) {
        if (! $previousRefraction || ! $previousRefraction->hasStructuredSubjective()) return null;
        $parts = [];
        foreach (['sphere' => 'sphere', 'cylinder' => 'cyl', 'add' => 'ADD'] as $field => $label) {
            $now = $num($state["subjective_{$eye}_{$field}"] ?? null);
            $was = $num($previousRefraction->{"subjective_{$eye}_{$field}"});
            if ($now === null && $was === null) continue;
            $d = ($now ?? 0) - ($was ?? 0);
            if (abs($d) >= 0.125) $parts[] = $label.' '.sprintf('%+.2f', $d);
        }
        return $parts ? implode(', ', $parts) : 'no change';
    };
    $se = fn (string $eye) => $num($state["subjective_{$eye}_sphere"] ?? null) === null ? null
        : $num($state["subjective_{$eye}_sphere"]) + ($num($state["subjective_{$eye}_cylinder"] ?? null) ?? 0) / 2;
    $aniso = ($se('od') !== null && $se('os') !== null) ? abs($se('od') - $se('os')) : 0;
    $age = $patient->dob ? \Carbon\Carbon::parse($patient->dob)->age : null;
    $addChips = match (true) {
        $age === null || $age < 40 => [],
        $age < 45 => ['+0.75', '+1.00', '+1.25'],
        $age < 50 => ['+1.00', '+1.25', '+1.50'],
        $age < 55 => ['+1.50', '+1.75', '+2.00'],
        $age < 60 => ['+2.00', '+2.25', '+2.50'],
        default => ['+2.25', '+2.50', '+2.75', '+3.00'],
    };
    $hasAdd = filled($state['subjective_od_add'] ?? null) || filled($state['subjective_os_add'] ?? null);
    $lensHint = $hasAdd
        ? 'ADD '.sprintf('%+.2f', (float) (($state['subjective_od_add'] ?? null) ?: ($state['subjective_os_add'] ?? 0))).': bifocal or progressive'
            .($previousRefraction?->lensType ? ' (last glasses: '.$previousRefraction->lensType.')' : '').'.'
        : ($previousRefraction?->lensType ? 'Last glasses: '.$previousRefraction->lensType.'.' : null);
@endphp

@if($legacyRefraction)
<div class="rounded-lg border px-3 text-sm border-amber-200 bg-amber-50 text-amber-900 py-2 mb-2">
    <strong><i class="fas fa-history mr-1"></i> Previous-format refraction.</strong>
    Verify before entering structured measurements. <strong>OD:</strong> {{ $state['refractionOD'] ?? '—' }} · <strong>OS:</strong> {{ $state['refractionOS'] ?? '—' }}
</div>
@endif

{{-- What you need before you start, from the consultation --}}
<div class="fx-rf-context" data-tour="rf-context">
    <span class="fx-k">Unaided VA</span><span><b class="fx-od">OD</b> {{ ($state['vaOD6m'] ?? null) ?: '—' }} · <b class="fx-os">OS</b> {{ ($state['vaOS6m'] ?? null) ?: '—' }}</span>
    @if(filled($state['vaODph'] ?? null) || filled($state['vaOSph'] ?? null))
        <span class="fx-k">Pinhole</span><span><b class="fx-od">OD</b> {{ ($state['vaODph'] ?? null) ?: '—' }} · <b class="fx-os">OS</b> {{ ($state['vaOSph'] ?? null) ?: '—' }}</span>
    @endif
    @if(filled($state['chiefComplaint'] ?? null))
        <span class="fx-k">Complaint</span><span class="fx-ellipsis">{{ Str::limit($state['chiefComplaint'], 70) }}</span>
    @endif
    <span class="fx-rf-status">
        <span class="fx-pill">{{ $dispensingStatus }}</span>
        @if($savedRefraction?->dispensingAuthorizedBy)<small>Authorized by {{ $savedRefraction->dispensingAuthorizedBy->name }} · {{ $savedRefraction->dispensing_authorized_at?->format('d M Y H:i') }}</small>@endif
    </span>
</div>

<style>
    .refraction-control { padding-left: .4rem !important; padding-right: .4rem !important; -moz-appearance: textfield; appearance: textfield; text-align: center; }
    .refraction-control::-webkit-outer-spin-button, .refraction-control::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
</style>

{{-- One worksheet, top to bottom in exam order --}}
<div class="ui-panel mb-4 fx-ws-panel" data-tour="rf-worksheet">
    <div class="ui-section-heading">
        <h6 class="mb-0 font-semibold"><i class="fas fa-table mr-1 text-teal-700"></i> Refraction worksheet</h6>
        <div class="fx-ws-ticks">
            <x-guide-tour page="clinic.refraction" :context="['deskLens' => \App\Support\Clinical\PrescribingRules::deskPricesLenses(), 'lensPlaces' => count(app(\App\Services\Optical\DoctorLensAvailability::class)->sources()) > 0]" replay="tour-replay-rf" class="ui-button-sm" />
            <span class="fx-tick {{ $completeness['objective'] ? 'is-ok' : '' }}">Objective {{ $completeness['objective'] ? '✓' : '○' }}</span>
            <span class="fx-tick {{ $completeness['subjective'] ? 'is-ok' : '' }}">Subjective {{ $completeness['subjective'] ? '✓' : '○' }}</span>
            <span class="fx-tick {{ $completeness['dispensing'] ? 'is-ok' : 'is-warn' }}">Dispensing {{ ($state['dispensing_required'] ?? false) ? ($completeness['dispensing'] ? '✓' : 'needed') : 'optional' }}</span>
        </div>
    </div>
    <div class="ui-table-wrap">
    <table class="fx-ws">
        <thead><tr><th>Step</th><th></th><th>Sphere</th><th>Cylinder</th><th>Axis</th><th>ADD</th><th>Distance VA</th><th>Near VA</th><th></th></tr></thead>
        <tbody>
        {{-- Current glasses: the last refraction on the chart (read only) --}}
        @if($previousRefraction)
            @foreach($eyes as $eye => $label)
                <tr class="fx-ws-read {{ $loop->first ? 'fx-ws-grp' : '' }}">
                    @if($loop->first)<td class="fx-ws-src" rowspan="2">Current glasses<small>last Rx · {{ $previousRefraction->created_at?->format('j M Y') }}{{ $previousRefraction->lensType ? ' · '.$previousRefraction->lensType : '' }}</small></td>@endif
                    <td class="fx-ws-eye fx-{{ $eye }}">{{ $label }}</td>
                    @if($previousRefraction->hasStructuredSubjective())
                        <td>{{ \App\Models\Refractions::formatPower($previousRefraction->{"subjective_{$eye}_sphere"}) ?? '—' }}</td>
                        <td>{{ \App\Models\Refractions::formatPower($previousRefraction->{"subjective_{$eye}_cylinder"}) ?? '—' }}</td>
                        <td>{{ $previousRefraction->{"subjective_{$eye}_axis"} ?: '—' }}</td>
                        <td>{{ \App\Models\Refractions::formatPower($previousRefraction->{"subjective_{$eye}_add"}) ?? '—' }}</td>
                        <td>{{ $previousRefraction->{"subjective_{$eye}_bcva"} ?: '—' }}</td>
                        <td>{{ $previousRefraction->{'refraction'.strtoupper($eye).'_near_va'} ?: '—' }}</td>
                    @else
                        <td colspan="6" class="text-left">{{ $previousRefraction->subjectiveRx($eye) ?: '—' }}</td>
                    @endif
                    @if($loop->first)<td rowspan="2" class="fx-ws-act">
                        <button type="button" wire:click="copyPreviousRefraction" class="ui-button ui-button-sm ui-button-secondary" @disabled(! $previousRefraction->hasStructuredSubjective()) title="Copy into the subjective row as a starting point">Start from these</button>
                    </td>@endif
                </tr>
            @endforeach
        @endif

        {{-- Objective --}}
        @foreach($eyes as $eye => $label)
            <tr class="{{ $loop->first ? 'fx-ws-grp' : '' }}">
                @if($loop->first)<td class="fx-ws-src" rowspan="2">Objective
                    <select wire:model.live="state.objective_method" class="ui-input ui-input-sm fx-ws-method" aria-label="Objective refraction method">
                        <option value="">Method not recorded</option><option value="auto_refraction">Auto refraction</option><option value="retinoscopy">Retinoscopy</option><option value="cycloplegic_refraction">Cycloplegic</option><option value="other">Other</option>
                    </select></td>@endif
                <td class="fx-ws-eye fx-{{ $eye }}">{{ $label }}</td>
                <td><input type="text" inputmode="decimal" autocomplete="off" wire:model.blur="state.objective_{{ $eye }}_sphere" aria-label="{{ $label }} objective sphere" class="ui-input ui-input-sm refraction-control" placeholder="0.00"></td>
                <td><input type="text" inputmode="decimal" autocomplete="off" wire:model.blur="state.objective_{{ $eye }}_cylinder" aria-label="{{ $label }} objective cylinder" class="ui-input ui-input-sm refraction-control" placeholder="0.00"></td>
                <td><input type="number" min="1" max="180" step="1" wire:model.live.debounce.300ms="state.objective_{{ $eye }}_axis" aria-label="{{ $label }} objective axis" class="ui-input ui-input-sm refraction-control" placeholder="1–180" @disabled(blank($state['objective_'.$eye.'_cylinder'] ?? null) || (float) ($state['objective_'.$eye.'_cylinder'] ?? 0) === 0.0)></td>
                <td class="fx-ws-na">—</td>
                <td><select wire:model.live="state.objective_{{ $eye }}_va" aria-label="{{ $label }} objective visual acuity" class="ui-input ui-input-sm"><option value="">—</option>@foreach($vaOptions as $l => $lm)<option value="{{ $l }}">{{ $l }}</option>@endforeach</select></td>
                <td class="fx-ws-na">—</td>
                @if($loop->first)<td rowspan="2" class="fx-ws-act">
                    <button type="button" wire:click="copyObjectiveToSubjective" class="ui-button ui-button-sm ui-button-secondary" title="Copy into the subjective row">Start from these</button>
                    <button type="button" wire:click="copyRightEyeToLeft('objective')" class="fx-ws-copy" title="Copy OD to OS"><i class="fas fa-arrow-down"></i> OD→OS</button>
                </td>@endif
            </tr>
        @endforeach

        {{-- Subjective: what the patient accepts --}}
        @foreach($eyes as $eye => $label)
            <tr class="fx-ws-subj {{ $loop->first ? 'fx-ws-grp' : '' }}">
                @if($loop->first)<td class="fx-ws-src" rowspan="2">Subjective<small>what the patient accepts</small></td>@endif
                <td class="fx-ws-eye fx-{{ $eye }}">{{ $label }}</td>
                <td><input type="text" inputmode="decimal" autocomplete="off" wire:model.blur="state.subjective_{{ $eye }}_sphere" aria-label="{{ $label }} subjective sphere" class="ui-input ui-input-sm refraction-control" placeholder="0.00"></td>
                <td><input type="text" inputmode="decimal" autocomplete="off" wire:model.blur="state.subjective_{{ $eye }}_cylinder" aria-label="{{ $label }} subjective cylinder" class="ui-input ui-input-sm refraction-control" placeholder="0.00"></td>
                <td><input type="number" min="1" max="180" step="1" wire:model.live.debounce.300ms="state.subjective_{{ $eye }}_axis" aria-label="{{ $label }} subjective axis" class="ui-input ui-input-sm refraction-control" placeholder="1–180" @disabled(blank($state['subjective_'.$eye.'_cylinder'] ?? null) || (float) ($state['subjective_'.$eye.'_cylinder'] ?? 0) === 0.0)></td>
                <td><input type="text" inputmode="decimal" autocomplete="off" wire:model.blur="state.subjective_{{ $eye }}_add" aria-label="{{ $label }} near addition" class="ui-input ui-input-sm refraction-control" placeholder="None"></td>
                <td><select wire:model.live="state.subjective_{{ $eye }}_bcva" aria-label="{{ $label }} best corrected visual acuity" class="ui-input ui-input-sm"><option value="">{{ ($state['dispensing_required'] ?? false) ? 'Select *' : 'Select' }}</option>@foreach($vaOptions as $l => $lm)<option value="{{ $l }}">{{ $l }}</option>@endforeach</select></td>
                <td><select wire:model="state.refraction{{ strtoupper($eye) }}_near_va" aria-label="{{ $label }} near visual acuity" class="ui-input ui-input-sm"><option value="">—</option>@foreach($nearVaOptions as $nearVa)<option value="{{ $nearVa }}">{{ $nearVa }}</option>@endforeach</select></td>
                @if($loop->first)<td rowspan="2" class="fx-ws-act">
                    <button type="button" wire:click="copyRightEyeToLeft('subjective')" class="fx-ws-copy" title="Copy OD to OS"><i class="fas fa-arrow-down"></i> OD→OS</button>
                </td>@endif
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    <div class="fx-ws-tools">
        <span><span class="fx-k">Quick</span>
            <button type="button" class="fx-chip" wire:click="applyRefractionPreset('plano')">Plano OU</button>
            <button type="button" class="fx-chip" wire:click="applyRefractionPreset('no_cylinder')">No cylinder</button>
            <button type="button" class="fx-chip" wire:click="applyRefractionPreset('no_add')">No ADD</button>
            <button type="button" class="fx-chip" wire:click="applyRefractionPreset('equal_add')">Equal ADD OU</button>
            <button type="button" class="fx-chip" wire:click="copyOdAddToOs">Copy OD ADD to OS</button>
            <button type="button" class="fx-chip" wire:click="copyOdNearVaToOs">Copy OD near VA to OS</button>
        </span>
        @if($addChips)
            <span data-tour="rf-add-age"><span class="fx-k">ADD for age {{ $age }}</span>
                @foreach($addChips as $chip)
                    <button type="button" class="fx-chip {{ ($state['subjective_od_add'] ?? null) !== null && sprintf('%+.2f', (float) ($state['subjective_od_add'] ?? 0)) === $chip ? 'is-on' : '' }}" wire:click="setAddBoth('{{ $chip }}')">{{ $chip }}</button>
                @endforeach
            </span>
        @endif
    </div>
    <div class="fx-ws-notes">
        <details @if(filled($state['objective_notes'] ?? null)) open @endif><summary>{{ filled($state['objective_notes'] ?? null) ? 'Objective notes' : '+ Objective notes' }}</summary><textarea wire:model="state.objective_notes" aria-label="Objective refraction notes" class="ui-input ui-input-sm mt-1" rows="2" placeholder="Retinoscopy, cycloplegic result, keratometry or reliability notes"></textarea></details>
        <details @if(filled($state['subjective_notes'] ?? null)) open @endif><summary>{{ filled($state['subjective_notes'] ?? null) ? 'Subjective notes' : '+ Subjective notes (duochrome, balance)' }}</summary><textarea wire:model="state.subjective_notes" aria-label="Subjective refraction notes" class="ui-input ui-input-sm mt-1" rows="2" placeholder="Duochrome, binocular balance, patient acceptance or adaptation advice"></textarea></details>
    </div>
</div>

@if(count($this->refractionWarnings))
<div class="rounded-lg border px-3 text-sm refraction-verification py-2 mb-4" role="alert"><strong><i class="fas fa-exclamation-triangle mr-1"></i>Please verify:</strong> {{ implode(' ', $this->refractionWarnings) }}</div>
@endif

<div class="fx-rf-bottom">
    {{-- Final Rx, with the change from the current glasses --}}
    <div class="fx-final" data-tour="rf-final" x-data="{ plus: false }">
        <div class="fx-final__head">
            <span>Final Rx · for the slip and the optical order</span>
            <span class="fx-final__seg" role="group" aria-label="Cylinder form">
                <button type="button" :class="!plus && 'is-on'" @click="plus=false">Minus cyl</button>
                <button type="button" :class="plus && 'is-on'" @click="plus=true">Plus cyl</button>
            </span>
        </div>
        @if($preview['od'] || $preview['os'])
            @foreach($eyes as $eye => $label)
                <div class="fx-final__rx"><span>{{ $label }}</span>
                    <b x-show="!plus">{{ $rxText($state["subjective_{$eye}_sphere"] ?? null, $state["subjective_{$eye}_cylinder"] ?? null, $state["subjective_{$eye}_axis"] ?? null, $state["subjective_{$eye}_add"] ?? null, false) }}</b>
                    <b x-show="plus" x-cloak>{{ $rxText($state["subjective_{$eye}_sphere"] ?? null, $state["subjective_{$eye}_cylinder"] ?? null, $state["subjective_{$eye}_axis"] ?? null, $state["subjective_{$eye}_add"] ?? null, true) }}</b>
                </div>
            @endforeach
            <div class="fx-final__chg">
                @if($change('od') !== null)
                    <b>Change from current glasses</b><br>
                    <span>OD {{ $change('od') }}</span><br><span>OS {{ $change('os') }}</span>
                @else
                    <span>No earlier structured refraction to compare with.</span>
                @endif
                @if($aniso >= 2)
                    <div class="fx-final__warn"><i class="fas fa-exclamation-triangle"></i> The eyes differ by {{ number_format($aniso, 2) }} D: check the patient tolerates it.</div>
                @endif
            </div>
        @else
            <div class="fx-final__empty">Enter the subjective sphere for each eye: the final prescription appears here.</div>
        @endif
    </div>

    {{-- Dispensing --}}
    <div class="ui-panel mb-4" id="dispensing-refraction-panel" data-tour="rf-dispensing">
        <div class="ui-section-heading">
            <h6 class="mb-0 font-semibold"><i class="fas fa-glasses mr-1 text-teal-700"></i> Dispensing</h6>
            <label class="flex items-center gap-2 text-sm font-semibold" for="dispensing-required">
                <input type="checkbox" class="rounded border-slate-300 text-teal-700" id="dispensing-required" wire:model.live="state.dispensing_required"> Glasses needed
            </label>
        </div>
        <div class="p-5">
            @if($state['dispensing_required'] ?? false)
                @php
                    $deskPricesLens = \App\Support\Clinical\PrescribingRules::deskPricesLenses();
                    $showLensPrices = \App\Support\Clinical\PrescribingRules::showInHouseLensPricesToMe();
                    $familyOnly = $deskPricesLens ? \App\Models\LensOption::FAMILIES : [];
                    // 14 Dec 2026: the doctor picks the lens itself from one list, with its stock (InHouseLensService).
                    $lensChoices = $deskPricesLens ? collect() : app(\App\Services\Optical\InHouseLensService::class)->choices();
                    $pickOneLens = $lensChoices->isNotEmpty();
                    $lensWantedValue = $refractionLensProductId ? 'p'.$refractionLensProductId : (filled($state['lensType'] ?? null) ? 't'.$state['lensType'] : '');
                @endphp
                <div class="flex flex-wrap -mx-2">
                    <div class="w-full md:w-4/12 px-2 mb-3">
                        <label for="structured-r-state-pd" class="font-semibold text-sm">P.D. (mm) <span class="text-red-700">*</span></label>
                        <input id="structured-r-state-pd" type="number" min="35" max="85" step="0.1" wire:model="state.pd" class="ui-input @error('state.pd') is-invalid @enderror" placeholder="e.g. 62.0">
                    </div>
                    @if($pickOneLens)
                    @include('livewire.doctor.partials.lens-wanted', ['wrapClass' => 'mb-3', 'lensHint' => $lensHint ?? null])
                    @else
                    <div class="w-full md:w-8/12 px-2 mb-3">
                        <label for="structured-r-state-lenstype" class="font-semibold text-sm">Lens type &amp; coating <span class="text-red-700">*</span></label>
                        <select id="structured-r-state-lenstype" wire:model.live="state.lensType" class="ui-input @error('state.lensType') is-invalid @enderror">
                            <option value="">Select lens type and coating...</option>
                            @if(filled($state['lensType'] ?? null) && !$lensOptions->flatten()->contains('display_name', $state['lensType']) && !in_array($state['lensType'], $familyOnly, true))
                                <option value="{{ $state['lensType'] }}">{{ $state['lensType'] }} (Existing)</option>
                            @endif
                            @if($familyOnly)
                                <optgroup label="Lens type only — front desk chooses the lens">
                                    @foreach($familyOnly as $family)<option value="{{ $family }}">{{ $family }}</option>@endforeach
                                </optgroup>
                            @endif
                            @foreach($lensOptions as $family => $familyOptions)
                                <optgroup label="{{ $family }}">
                                    @foreach($familyOptions as $lensOption)<option value="{{ $lensOption->display_name }}">{{ $lensOption->display_name }}</option>@endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @if($lensHint)<small class="mt-1 block text-xs text-amber-800"><i class="fas fa-lightbulb mr-1"></i>{{ $lensHint }}</small>@endif
                        @if($deskPricesLens)
                            <small class="mt-1 block text-xs text-slate-500" data-tour="rx-desk-lens">The front desk chooses the lens and its price with the patient at the till.</small>
                        @endif
                        @if($lensOptions->isEmpty() && !$deskPricesLens)
                            <small class="mt-1 block text-xs text-amber-700">No lens types yet.
                                @if(\App\Support\Access\Access::can('inventory.manage'))<a href="{{ route('admin.product', ['lenses' => 1]) }}" target="_blank" class="underline font-semibold">Open the Lens catalog</a> and press "Add common lens types", then come back and pick one.
                                @else Ask the owner or a manager to open Products → Lens catalog and press "Add common lens types".@endif</small>
                        @endif
                    </div>
                    @endif
                </div>
                @include('livewire.doctor.partials.lens-availability')
                @if(count($lensProducts) > 0 && !$deskPricesLens && !$pickOneLens)
                    <div class="mb-3">
                        <label for="structured-r-available-lens-product" class="font-semibold text-sm">Available lens product <small class="font-normal text-slate-500">(optional)</small></label>
                        <select id="structured-r-available-lens-product" class="ui-input" wire:change="selectLensProduct($event.target.value)">
                            <option value="">Choose a stocked lens to add to the prescription...</option>
                            @foreach($lensProducts as $product)
                                <option value="{{ $product->id }}" @selected((string) $refractionLensProductId === (string) $product->id)>{{ $product->name }}@if($showLensPrices) — {{ currency() }} {{ number_format($product->selling_price, 2) }}@endif ({{ $product->stockLabel() }})</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            @else
                <div class="text-sm text-slate-600 mb-3"><i class="fas fa-info-circle mr-1"></i>Saved as a clinical record. Tick "Glasses needed" when the final Rx should go on to an optical order.</div>
            @endif
            <div x-data="{ add(t){ const v=($wire.get('state.refractionnotes')||'').trim(); $wire.set('state.refractionnotes', v ? v.replace(/\.?$/, '. ') + t : t, false) } }">
                <label for="structured-r-state-refractionnotes" class="font-semibold text-sm">Notes</label>
                <textarea id="structured-r-state-refractionnotes" wire:model="state.refractionnotes" class="ui-input" rows="2" style="resize:vertical;" placeholder="Adaptation advice, wear time, review interval"></textarea>
                <div class="mt-1">
                    @foreach(['Full-time wear', 'Reading only', 'Distance only', 'Progressive adaptation: 1–2 weeks', 'Review in 1 year'] as $phrase)
                        <button type="button" class="fx-chip" @click="add(@js($phrase))">{{ $phrase }}</button>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>
