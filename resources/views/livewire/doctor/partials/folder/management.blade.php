{{-- Redesigned Management tab (agreed 10 Dec 2026): one bar with the visit's progress and Save, a line from the consultation,
     the prescription written as a prescription pad (name, strength, form — dose, eye, how often, how long · quantity),
     note | follow-up side by side, scans and referral on one row, and what the patient takes home.
     Same data and actions as the classic tab (partials/folder-classic/management). --}}
@php
    $showPrices = \App\Support\Clinical\PrescribingRules::showPricesToMe();
    $eyeWords = [\App\Enums\EyeLaterality::BOTH->value => 'OU (both eyes)', \App\Enums\EyeLaterality::OD->value => 'OD (right eye)', \App\Enums\EyeLaterality::OS->value => 'OS (left eye)'];
    $freqOptions = \App\Enums\ProductFrequency::options();
    $durationText = function ($line) {
        $unit = $line['duration_unit'] ?? 'days';
        if ($unit === 'until_finished') return 'until finished';
        $value = $line['duration_value'] ?? null;
        return $value ? 'for '.$value.' '.($value == 1 ? rtrim($unit, 's') : $unit) : null;
    };
    $lineState = function ($item) {
        $isDispensed = $item['is_dispensed'] ?? false;
        $isPurchased = $item['purchased'] ?? false;
        $isRefunded = $item['is_refunded'] ?? false;
        $isOthers = (bool) ($item['others_line'] ?? (filled($item['added_by'] ?? null) && (int) $item['added_by'] !== (int) auth()->id()));
        return compact('isDispensed', 'isPurchased', 'isRefunded', 'isOthers') + [
            'isLocked' => $isDispensed || $isPurchased || $isRefunded || $isOthers,
            'isSettled' => $isDispensed || $isPurchased || $isRefunded,
        ];
    };
    $items = collect($productsList);
    $refundedCount = $items->filter(fn ($i) => ($i['status'] ?? null) === 'refunded')->count();
    $dispensedCount = $items->where('is_dispensed', true)->filter(fn ($i) => ($i['status'] ?? null) !== 'refunded')->count();
    $heldCount = $items->where('purchased', true)->where('is_dispensed', false)->filter(fn ($i) => ($i['status'] ?? null) !== 'refunded')->count();
    $pendingCount = count($productsList) - $dispensedCount - $heldCount - $refundedCount;
    $missingData = count($productsList) ? $this->incompleteLines : 0;
    $lineCount = count($productsList) + count($outsideDrugs);
    $noteWritten = trim((string) $managementNote) !== '';
    $followSet = $upcomingAppointment || $patient->next_exam_due_on;
    $todayDiagnoses = $consultation?->diagnoses?->pluck('name')->all() ?? [];
    $todayRefraction = $consultation?->refraction;
    // "Repeat from last visit": the most recent earlier visit's items that are on the product list.
    $repeatDate = $previousMedications->first()['date'] ?? null;
    $repeatMeds = $repeatDate
        ? $previousMedications->filter(fn ($m) => $m['product_id'] && ($m['date']?->isSameDay($repeatDate)))->take(6)
        : collect();
@endphp
<div class="tab-content-wrapper fx-mg">
    {{-- 1. One bar for the whole plan --}}
    <div class="fx-mg-bar" data-tour="mg-bar">
        <span class="fx-mg-step {{ $lineCount ? 'is-done' : 'is-need' }}"><b>1</b><span>Prescription<small>{{ $lineCount ? $lineCount.' '.Str::plural('item', $lineCount).($pendingCount > 0 ? ' · '.$pendingCount.' to send' : '') : 'Nothing yet' }}</small></span></span>
        <i class="fas fa-chevron-right fx-mg-sep" aria-hidden="true"></i>
        <span class="fx-mg-step {{ $noteWritten ? 'is-done' : 'is-need' }}"><b>2</b><span>Note to patient<small>{{ $noteWritten ? 'Written' : 'Not written' }}</small></span></span>
        <i class="fas fa-chevron-right fx-mg-sep" aria-hidden="true"></i>
        <span class="fx-mg-step {{ $followSet ? 'is-done' : 'is-need' }}"><b>3</b><span>Follow-up<small>{{ $upcomingAppointment ? $upcomingAppointment->scheduled_at->format('j M Y') : ($patient->next_exam_due_on ? 'Recall '.$patient->next_exam_due_on->format('M Y') : 'Not set') }}</small></span></span>
        <span class="fx-mg-bar__actions">
            <x-guide-tour page="clinic.management" :context="['hidePrices' => ! $showPrices]" replay="tour-replay-mg" class="ui-button-sm" />
            @if($consultationID && collect($outsideDrugs)->contains(fn ($d) => !empty($d['id'])))
                <a href="{{ route('doctor.prescription.print', $consultationID) }}" target="_blank" rel="noopener" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-print mr-1"></i> Print slip</a>
            @endif
            @if($lineCount > 0)
                <button wire:click="savePrescription" class="ui-button ui-button-sm ui-button-primary" wire:loading.attr="disabled" data-tour="mg-save">
                    <span wire:loading.remove wire:target="savePrescription"><i class="fas fa-paper-plane mr-1"></i> Save &amp; send to cashier</span>
                    <span wire:loading wire:target="savePrescription"><i class="fas fa-spinner fa-spin mr-1"></i> Saving...</span>
                </button>
            @endif
            @if($consultationID)
                <button type="button" wire:click="finishVisit" class="ui-button ui-button-sm {{ $lineCount ? 'ui-button-secondary' : 'ui-button-primary' }}" data-tour="mg-finish">
                    {{ ($canDocuments ?? false) ? 'Finish: Clinical Documents' : 'Finish visit' }} <i class="fas fa-arrow-right ml-1"></i>
                </button>
            @endif
        </span>
    </div>

    @if(! $consultationID)
        <div class="rounded-lg border px-3 py-2 text-sm border-sky-200 bg-sky-50 text-sky-900 mb-3"><i class="fas fa-info-circle"></i> Save the consultation first, or pick a visit: the prescription belongs to a visit.</div>
    @else
        {{-- 2. Why we're treating: from the consultation --}}
        <div class="fx-mg-ctx">
            <span class="fx-k">Today</span>
            @forelse($todayDiagnoses as $dx)<span class="fx-pill fx-pill--dx">{{ $dx }}</span>@empty<span class="text-slate-500">No diagnosis yet</span>@endforelse
            @if(filled($consultation?->IOPOD) || filled($consultation?->IOPOS))
                <span>IOP <b class="fx-od">OD</b> <b class="{{ (float) $consultation->IOPOD > 21 ? 'text-red-700' : '' }}">{{ $consultation->IOPOD ?? '—' }}</b> <b class="fx-os">OS</b> <b class="{{ (float) $consultation->IOPOS > 21 ? 'text-red-700' : '' }}">{{ $consultation->IOPOS ?? '—' }}</b></span>
            @endif
            @if($todayRefraction && ($todayRefraction->subjectiveRx('od') || $todayRefraction->subjectiveRx('os')))
                <span>Glasses Rx today: <b>R {{ $todayRefraction->subjectiveRx('od') ?: '—' }}</b> · <b>L {{ $todayRefraction->subjectiveRx('os') ?: '—' }}</b></span>
            @endif
        </div>
    @endif

    {{-- 3. The prescription pad --}}
    <div class="ui-panel mb-4 fx-rx" data-tour="mg-rx">
        <div class="ui-section-heading">
            <h6 class="mb-0 font-semibold"><span class="fx-rx-sym">℞</span> Prescription</h6>
            <div class="flex flex-wrap items-center gap-1">
                @if(count($productsList) > 0)
                    @if($dispensedCount)<span class="fx-tag fx-tag--paid">{{ $dispensedCount }} paid</span>@endif
                    @if($pendingCount)<span class="fx-tag fx-tag--new">{{ $pendingCount }} new</span>@endif
                    @if($heldCount)<span class="fx-tag fx-tag--hold">{{ $heldCount }} on hold</span>@endif
                    @if($refundedCount)<span class="fx-tag fx-tag--ref">{{ $refundedCount }} refunded</span>@endif
                    @if($missingData)<span class="fx-tag fx-tag--ref"><i class="fas fa-exclamation-triangle"></i> {{ $missingData }} incomplete</span>@endif
                    <button wire:click="refreshPrescriptionStatus" class="fx-icon-btn" title="Refresh status" wire:loading.attr="disabled"><i class="fas fa-sync-alt" wire:loading.class="fa-spin" wire:target="refreshPrescriptionStatus"></i></button>
                @endif
                @if($lineCount > 0 && $consultationID)
                    <button wire:click="clearPrescription" wire:confirm="Clear the unsaved prescription items?" class="fx-icon-btn" title="Clear unsaved items"><i class="fas fa-eraser"></i></button>
                @endif
            </div>
        </div>
        <div class="fx-rx-search">
                        @php $showPrices = \App\Support\Clinical\PrescribingRules::showPricesToMe(); @endphp
                        @if($alertWarning)
                            {{-- Patient alerts: this drug matches an allergy or resistance on the patient. --}}
                            <div class="pa-drug-warning" role="alert" data-tour="mg-alert-check">
                                <div><i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                                    <strong>{{ $alertWarning['name'] }}</strong> matches <strong>{{ implode(', ', $alertWarning['matches']) }}</strong>.</div>
                                <div class="flex w-full flex-wrap items-start gap-2">
                                    <input type="text" wire:model="alertOverrideReason" maxlength="255" aria-label="Reason to add it anyway"
                                        class="ui-input ui-input-sm flex-1 @error('alertOverrideReason') is-invalid @enderror" placeholder="Reason to add it anyway, e.g. tolerated in 2025">
                                    <button type="button" wire:click="confirmAlertOverride" class="ui-button ui-button-sm ui-button-secondary">Add anyway</button>
                                    <button type="button" wire:click="dismissAlertWarning" class="ui-button ui-button-sm ui-button-primary">Choose another</button>
                                </div>
                                @error('alertOverrideReason') <div class="ui-error w-full">{{ $message }}</div> @enderror
                            </div>
                        @endif
                        <div class="relative mb-2">
                            <input type="text" wire:model.live.debounce.400ms="productSearch" aria-label="Search drugs and items"
                                class="ui-input ui-input-sm" placeholder="Search stock by name, or type a drug to buy at a pharmacy"
                                autocomplete="off">
                            <i class="fas fa-search absolute"
                                style="right: 10px; top: 8px; color: #999; font-size: 12px;"></i>

                            {{-- Search Results --}}
                            @if($productSearch && strlen($productSearch) >= 2)
                                <div class="search-results-dropdown">
                                    @if($searchResults->count() > 0)
                                        <ul>
                                            @foreach($searchResults as $product)
                                                <li class="list-group-item flex items-center justify-between gap-2 border-b border-slate-100 text-left last:border-b-0 hover:bg-teal-50"
                                                    wire:click="selectProduct({{ $product->id }})" style="cursor: pointer;">
                                                    <div class="min-w-0 leading-tight">
                                                        <span class="block truncate text-xs font-semibold text-slate-800" title="{{ $product->name }}">{{ $product->name }}</span>
                                                        <span class="text-[11px] {{ !$product->made_to_order && $product->quantity <= 0 ? 'text-red-600' : 'text-slate-500' }}">
                                                            Stock: {{ $product->made_to_order ? 'Made to order' : $product->quantity }}
                                                        </span>
                                                    </div>
                                                    @if($showPrices)
                                                    <span class="shrink-0 whitespace-nowrap text-xs font-semibold text-teal-700">
                                                        {{ currency() }} {{ number_format($product->selling_price, 2) }}
                                                    </span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    @elseif(collect($outOfStockResults)->isEmpty())
                                        <div class="search-no-results">
                                            <p class="text-slate-500 mb-0 text-center py-2" style="font-size: 12px;">
                                                <i class="fas fa-search"></i> No products in stock
                                            </p>
                                        </div>
                                    @endif
                                    {{-- Not in stock: the patient buys it at a pharmacy (never billed here). --}}
                                    <ul>
                                        @foreach($outOfStockResults as $product)
                                            <li class="list-group-item flex items-center justify-between gap-2 border-b border-slate-100 text-left hover:bg-amber-50"
                                                wire:click="addOutsideDrug({{ $product->id }})" style="cursor: pointer;" wire:key="oos-{{ $product->id }}">
                                                <div class="min-w-0 leading-tight">
                                                    <span class="block truncate text-xs font-semibold text-slate-800" title="{{ $product->name }}">{{ $product->name }}</span>
                                                    <span class="text-[11px] text-red-600">Out of stock</span>
                                                </div>
                                                <span class="shrink-0 whitespace-nowrap text-[11px] font-semibold text-amber-800">Buy outside</span>
                                            </li>
                                        @endforeach
                                        <li class="list-group-item flex items-center gap-2 bg-slate-50 text-left hover:bg-amber-50"
                                            wire:click="addOutsideDrug" style="cursor: pointer;">
                                            <i class="fas fa-store text-amber-700" style="font-size: 11px;" aria-hidden="true"></i>
                                            <span class="min-w-0 text-xs leading-tight text-slate-700">Prescribe "<span class="font-semibold">{{ \Illuminate\Support\Str::limit($productSearch, 40) }}</span>" to buy at a pharmacy</span>
                                        </li>
                                    </ul>
                                </div>
                            @endif
                        </div>
            @if($repeatMeds->isNotEmpty())
                <div class="fx-rx-repeat" data-tour="mg-repeat">
                    <span class="fx-k">Repeat from {{ $repeatDate->format('j M Y') }}</span>
                    @foreach($repeatMeds as $med)
                        <button type="button" class="fx-chip" wire:click="repeatMedication('{{ $med['source'] }}', {{ $med['id'] }})" wire:loading.attr="disabled"><i class="fas fa-redo"></i> {{ Str::limit($med['item'], 30) }}</button>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="fx-rx-lines">
            @foreach($productsList as $index => $item)
                @php
                    extract($lineState($item));
                    $categoryName = strtolower(trim($item['category_name'] ?? ''));
                    $isDrug = ($item['is_drug'] ?? false) || in_array($categoryName, ['drug', 'drugs'], true);
                    $lineForm = $isDrug ? \App\Support\Clinical\DrugCourse::form($item) : null;
                    $eyeMode = \App\Enums\DosageForm::eyeMode($lineForm);
                    $billableLineTotal = $isSettled ? 0 : (float) ($item['total'] ?? 0);
                    $freqEnum = \App\Enums\ProductFrequency::tryFrom((string) ($item['frequency'] ?? ''));
                @endphp
                <div class="fx-rx-line {{ $isLocked ? 'is-locked' : '' }}" wire:key="rx-line-{{ $item['cart_id'] ?? 'new' }}-{{ $index }}">
                    <span class="fx-rx-n">{{ $loop->iteration }}.</span>
                    <div class="fx-rx-body">
                        <div class="fx-rx-text">
                            <b>{{ $item['name'] }}</b>
                            @if($lineForm)<span class="fx-rx-form">{{ strtolower($lineForm->label()) }}</span>
                            @elseif(!$isDrug && ($item['category_name'] ?? false))<span class="fx-rx-form">{{ strtolower($item['category_name']) }}</span>@endif
                            @if($isDrug && ($item['taper'] ?? false))<span class="fx-tag fx-tag--hold">TAPER</span>@endif
                            @if($isDrug)
                                <span class="fx-rx-dash">—</span>
                                @if($isLocked)
                                    <span class="fx-rx-how">
                                        @if($eyeMode === 'none'){{ $lineForm?->route() }}@elseif($item['eye'] ?? false){{ $eyeWords[$item['eye']] ?? $item['eye'] }}@endif{{ ($eyeMode === 'none' || ($item['eye'] ?? false)) ? ',' : '' }}
                                        {{ $freqEnum ? strtolower($freqEnum->value) : ($item['frequency'] ?? 'how often not set') }}@if($durationText($item)), {{ $durationText($item) }}@endif
                                    </span>
                                @else
                                    @if($eyeMode === 'none')
                                        <span class="fx-rx-how">{{ $lineForm?->route() ?? 'not for the eye' }},</span>
                                    @else
                                        <select class="fx-inline {{ ($item['eye'] ?? '') === '' && $eyeMode !== 'optional' ? 'is-missing' : '' }}" wire:change="updateEye({{ $index }}, $event.target.value)" aria-label="Which eye for {{ $item['name'] ?? 'this drug' }}">
                                            <option value="">{{ $eyeMode === 'optional' ? 'not for the eye' : 'which eye?' }}</option>
                                            @foreach(\App\Enums\EyeLaterality::cases() as $eye)
                                                <option value="{{ $eye->value }}" @selected(($item['eye'] ?? '') === $eye->value)>{{ $eyeWords[$eye->value] ?? $eye->label() }}</option>
                                            @endforeach
                                        </select>,
                                    @endif
                                    <select class="fx-inline {{ blank($item['frequency'] ?? null) ? 'is-missing' : '' }}" wire:change="updateFrequency({{ $index }}, $event.target.value)" aria-label="How often to take {{ $item['name'] ?? 'this drug' }}">
                                        <option value="">how often?</option>
                                        @foreach($freqOptions as $value => $label)
                                            <option value="{{ $value }}" @selected(($item['frequency'] ?? '') === $value)>{{ strtolower($label) }}</option>
                                        @endforeach
                                    </select>,
                                    @if(($item['duration_unit'] ?? 'days') !== 'until_finished')
                                        for <input type="number" min="1" wire:model.blur="productsList.{{ $index }}.duration_value" class="fx-inline fx-inline-num" aria-label="How long to take {{ $item['name'] ?? 'it' }}">
                                    @endif
                                    <select wire:model.live="productsList.{{ $index }}.duration_unit" class="fx-inline" aria-label="Duration unit">
                                        <option value="days">days</option><option value="weeks">weeks</option><option value="months">months</option><option value="until_finished">until finished</option>
                                    </select>
                                @endif
                            @endif
                            <span class="fx-rx-qty">· Qty:
                                @if(!$isLocked)
                                    <input type="number" min="1" wire:model.blur="productsList.{{ $index }}.quantity" wire:change="updateProductQuantity({{ $index }}, $event.target.value)" class="fx-inline fx-inline-num" aria-label="Quantity of {{ $item['name'] ?? 'item' }}">
                                @else
                                    {{ $item['quantity'] }}
                                @endif
                                @if($lineForm?->soldByStrip()) strips @if(($units = \App\Support\Clinical\DrugCourse::units($item)) && !empty($item['pack_size'])) ({{ $units }} {{ $lineForm->unitPlural() }})@elseif(empty($item['pack_size']))<span class="text-amber-700" title="Set {{ $lineForm->unitPlural() }} per strip on the Products page to have the strips worked out"> · strip size not set</span>@endif @endif
                            </span>
                            @if($showPrices)<span class="fx-rx-price">· {{ currency() }} {{ number_format($isLocked ? ($item['total'] ?? 0) : $billableLineTotal, 2) }}</span>@elseif(! $isSettled)<span class="fx-rx-price">· To pay at the front desk</span>@endif
                        </div>
                        @if($isDrug)
                            @include('livewire.doctor.partials.folder.drug-note-line', ['list' => 'products', 'index' => $index, 'line' => $item, 'locked' => $isLocked])
                        @endif
                    </div>
                    <div class="fx-rx-status">
                        @if($isOthers && ! $isSettled)
                            <span class="fx-tag" title="Only the doctor who prescribed it can change or remove it">Another doctor's</span>
                        @elseif($isRefunded)
                            <span class="fx-tag fx-tag--ref"><i class="fas fa-undo"></i> Refunded</span>
                        @elseif($isDispensed)
                            <span class="fx-tag fx-tag--paid">Paid <i class="fas fa-lock"></i></span>
                        @elseif($isPurchased)
                            <span class="fx-tag fx-tag--hold">On hold <i class="fas fa-lock"></i></span>
                        @else
                            <span class="fx-tag fx-tag--new">New</span>
                            <button wire:click="removeProduct({{ $index }})" wire:confirm="Remove this item?" class="fx-x" title="Remove" aria-label="Remove {{ $item['name'] }}">×</button>
                        @endif
                    </div>
                </div>
            @endforeach

            {{-- Drugs to buy at a pharmacy: not billed, not taken from stock (OutsidePrescription). --}}
            @foreach($outsideDrugs as $index => $drug)
                @php
                    $outsideForm = \App\Support\Clinical\DrugCourse::form($drug);
                    $mine = !(filled($drug['prescribed_by'] ?? null) && (int) $drug['prescribed_by'] !== (int) auth()->id());
                @endphp
                <div class="fx-rx-line is-outside" wire:key="outside-drug-{{ $drug['id'] ?? 'new-' . $index }}-{{ $index }}">
                    <span class="fx-rx-n">{{ count($productsList) + $loop->iteration }}.</span>
                    <div class="fx-rx-body">
                        <div class="fx-rx-text">
                            <b>{{ $drug['name'] }}</b>
                            @if($outsideForm)<span class="fx-rx-form">{{ strtolower($outsideForm->label()) }}</span>@endif
                            <span class="fx-rx-dash">—</span>
                            @if(\App\Enums\DosageForm::eyeMode($outsideForm) === 'none')
                                <span class="fx-rx-how">{{ $outsideForm->route() }},</span>
                            @else
                                <select wire:model="outsideDrugs.{{ $index }}.eye" class="fx-inline" aria-label="Which eye for {{ $drug['name'] }}">
                                    <option value="">not for the eye</option>
                                    @foreach(\App\Enums\EyeLaterality::cases() as $eye)<option value="{{ $eye->value }}">{{ $eyeWords[$eye->value] ?? $eye->label() }}</option>@endforeach
                                </select>,
                            @endif
                            <select wire:model="outsideDrugs.{{ $index }}.frequency" class="fx-inline" aria-label="How often to take {{ $drug['name'] }}">
                                <option value="">how often?</option>
                                @foreach($freqOptions as $value => $label)<option value="{{ $value }}">{{ strtolower($label) }}</option>@endforeach
                            </select>,
                            @if(($drug['duration_unit'] ?? 'days') !== 'until_finished')
                                for <input type="number" min="1" max="999" wire:model.blur="outsideDrugs.{{ $index }}.duration_value" class="fx-inline fx-inline-num" aria-label="How long to take {{ $drug['name'] }}">
                            @endif
                            <select wire:model.live="outsideDrugs.{{ $index }}.duration_unit" class="fx-inline" aria-label="Duration unit">
                                <option value="days">days</option><option value="weeks">weeks</option><option value="months">months</option><option value="until_finished">until finished</option>
                            </select>
                            <span class="fx-tag fx-tag--out">To buy at a pharmacy · {{ $drug['product_id'] ? 'out of stock' : 'not stocked' }}</span>
                        </div>
                        @include('livewire.doctor.partials.folder.drug-note-line', ['list' => 'outside', 'index' => $index, 'line' => $drug, 'locked' => false])
                    </div>
                    <div class="fx-rx-status">
                        @if($mine)
                            <button type="button" wire:click="removeOutsideDrug({{ $index }})" class="fx-x" title="Remove {{ $drug['name'] }}" aria-label="Remove {{ $drug['name'] }}">×</button>
                        @else
                            <span class="fx-tag" title="Only the doctor who prescribed it can remove it">Another doctor's</span>
                        @endif
                    </div>
                </div>
            @endforeach

            @if($lineCount === 0)
                <div class="fx-rx-empty"><i class="fas fa-prescription"></i> Nothing prescribed yet. Search above, or repeat a drug from the last visit.</div>
            @endif
        </div>
        @if($showPrices && count($productsList) > 0)
            <div class="fx-rx-total">New prescription total: <b>{{ currency() }} {{ number_format($this->calculateTotal(), 2) }}</b></div>
        @endif
    </div>

    {{-- 4–5. Note to the patient | Follow-up --}}
    <div class="fx-two">
        <div>
                <div class="ui-panel mb-4" data-tour="mg-note">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold"><i class="fas fa-comment-medical text-teal-700"></i> Note to the patient</h6>
                        @if($consultationID && $this->managementNoteLocked)
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700"><i class="fas fa-lock mr-1"></i> Locked</span>
                        @endif
                    </div>
                    <div class="p-5">
                        @if(! $consultationID)
                            <div class="text-sm text-slate-500">Save the consultation first: the note belongs to the visit.</div>
                        @elseif($this->managementNoteLocked)
                            {{-- Locked after 24 hours: the note stays as written; later advice is a signed, dated addendum (styled as the Clinical Notes addendum). --}}
                            <div class="clinical-notes-active">
                                <label class="font-semibold">
                                    Management Notes
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800 ml-2"><i class="fas fa-plus-circle"></i> Addendum</span>
                                </label>
                                @if($managementNote !== '')
                                    <div class="clinical-addendum-item clinical-addendum-item--original mb-2">
                                        <div class="clinical-addendum-item__meta"><span><i class="fas fa-file-medical"></i> Original note</span></div>
                                        <div class="clinical-addendum-item__note">{{ $managementNote }}</div>
                                    </div>
                                @endif
                                @if(($managementGroups = $this->groupedManagementAddenda)->isNotEmpty())
                                    <div class="clinical-addenda-list mb-4">
                                        @foreach($managementGroups as $addendumGroup)
                                            <div class="clinical-addendum-item" wire:key="mg-addendum-{{ $addendumGroup['addenda']->first()->id }}">
                                                <div class="clinical-addendum-item__meta">
                                                    <span><i class="fas fa-user-md"></i> {{ $addendumGroup['user']->name ?? 'Unknown user' }}</span>
                                                    <span>
                                                        {{ $addendumGroup['started_at']->format('d M Y h:i A') }}
                                                        @if($addendumGroup['started_at']->ne($addendumGroup['ended_at']))
                                                            &ndash; {{ $addendumGroup['ended_at']->format('d M Y h:i A') }}
                                                        @endif
                                                    </span>
                                                </div>
                                                <div class="clinical-addendum-group">
                                                    @foreach($addendumGroup['addenda'] as $addendum)
                                                        <div class="clinical-addendum-item__note">{{ $addendum->note }}</div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                                <textarea wire:model="managementAddendum" aria-label="Management addendum" rows="5" maxlength="2000"
                                    class="ui-input clinical-notes-textarea @error('managementAddendum') is-invalid @enderror"
                                    placeholder="Add a signed addendum, advice change, or follow-up note..."></textarea>
                                @error('managementAddendum') <div class="ui-error">{{ $message }}</div> @enderror
                                <div class="flex items-center justify-between mt-1 gap-2">
                                    <small class="text-green-700">Stored separately with the author and timestamp; the original note cannot be overwritten.</small>
                                    <button type="button" wire:click="addManagementAddendum" wire:loading.attr="disabled" wire:target="addManagementAddendum" class="ui-button ui-button-sm ui-button-primary shrink-0">
                                        <i class="fas fa-plus-circle"></i> Add addendum
                                    </button>
                                </div>
                            </div>
                        @else
                            <textarea wire:model="managementNote" aria-label="Management note" rows="4" maxlength="2000"
                                class="ui-input @error('managementNote') is-invalid @enderror"
                                placeholder="What the patient was told, e.g. Advised lubricants four times a day, review in 3 months."></textarea>
                            @error('managementNote') <div class="ui-error">{{ $message }}</div> @enderror
                            <div class="fx-phrases" x-data="{ add(t){ const v=($wire.get('managementNote')||'').trim(); $wire.set('managementNote', v ? v.replace(/\.?$/, '. ') + t : t, false) } }">
                                @foreach(['Use the drops as prescribed, every day', 'Pressure is high: do not miss any drops', 'Wear the new glasses full time', 'Come back at once if there is pain or sudden loss of vision', 'Check blood pressure with your physician', 'Lubricants four times a day'] as $phrase)
                                    <button type="button" class="fx-chip" @click="add(@js($phrase))">{{ $phrase }}</button>
                                @endforeach
                            </div>
                            <div class="flex items-center justify-between mt-2 gap-2">
                                <small class="text-slate-500">Printed on the visit card.</small>
                                <button type="button" wire:click="saveManagementNote" wire:loading.attr="disabled" wire:target="saveManagementNote" class="ui-button ui-button-sm ui-button-primary">
                                    <i class="fas fa-save"></i> Save note
                                </button>
                            </div>
                        @endif
                    </div>
                </div>
        </div>
        <div data-tour="mg-followup">
                @if($canAppointments)
                {{-- The patient's next booked appointment --}}
                <div class="ui-panel mb-4">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold">
                            <i class="fas fa-calendar-check text-teal-700"></i> Upcoming Appointment
                        </h6>
                    </div>
                    <div class="p-5">
                        @if($upcomingAppointment)
                            <div class="flex justify-between items-start">
                                <div>
                                    <div class="font-semibold text-slate-900">{{ $upcomingAppointment->title }}</div>
                                    <div class="text-sm text-slate-500">
                                        {{ $upcomingAppointment->scheduled_at->format('M d, Y') }} at {{ $upcomingAppointment->scheduled_at->format('h:i A') }}
                                    </div>
                                    @if($upcomingAppointment->notes)
                                        <div class="text-sm text-slate-500 mt-2">{{ $upcomingAppointment->notes }}</div>
                                    @endif
                                </div>
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800">{{ $upcomingAppointment->status }}</span>
                            </div>
                        @else
                            <div class="text-slate-500 text-sm">No upcoming appointment booked for this patient.</div>
                        @endif
                    </div>
                </div>
                @endif
                <div class="ui-panel mb-4">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold"><i class="fas fa-calendar-alt text-teal-700"></i> Next Routine Eye Exam</h6>
                        @if($patient->next_exam_due_on)
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800">Due {{ $patient->next_exam_due_on->format('d M Y') }}</span>
                        @endif
                    </div>
                    <div class="p-5">
                        <div class="flex flex-wrap items-center">
                            <input type="date" wire:model="nextExamDueOn" aria-label="Next examination due on" min="{{ today()->addDay()->toDateString() }}"
                                   class="ui-input ui-input-sm mr-2 mb-2 @error('nextExamDueOn') is-invalid @enderror" style="max-width:170px" aria-label="Next eye exam due">
                            <button type="button" wire:click="saveNextExamDue" class="ui-button ui-button-sm ui-button-primary mr-2 mb-2"><i class="fas fa-save"></i> Save</button>
                            <span class="text-sm text-slate-500 mr-2 mb-2">or in</span>
                            @foreach([6 => '6 months', 12 => '1 year', 24 => '2 years'] as $months => $label)
                                <button type="button" wire:click="setNextExamIn({{ $months }})" class="ui-button ui-button-sm ui-button-secondary mr-1 mb-2">{{ $label }}</button>
                            @endforeach
                            @if($patient->next_exam_due_on)
                                <button type="button" wire:click="clearNextExamDue" class="ui-button ui-button-sm ui-button-link text-red-700 mb-2">Clear</button>
                            @endif
                        </div>
                        @error('nextExamDueOn') <div class="text-red-700 text-sm">{{ $message }}</div> @enderror
                        <div class="text-sm text-slate-500">
                            @if($patient->next_exam_due_on && $patient->clinical_recall_sent_for?->equalTo($patient->next_exam_due_on))
                                <i class="fas fa-check text-green-700"></i> Recall text sent for this date.
                            @else
                                The patient is texted before this date if the clinic has "Eye Exam Due" switched on in SMS templates, unless they are already booked.
                            @endif
                        </div>
                    </div>
                </div>
                @if($canAppointments)
                <div class="border-t border-slate-200 pt-4" x-data="{showAppointment:@js($showAppointmentSection || ! $upcomingAppointment)}">
                    <div class="mb-2">
                        <button type="button" @click="showAppointment=!showAppointment" :class="showAppointment?'ui-button-secondary':'ui-button-secondary'" class="ui-button ui-button-sm w-full font-semibold shadow-sm ui-button-secondary">
                            <i class="fas" :class="showAppointment?'fa-minus-circle':'fa-calendar-plus'"></i><span x-text="showAppointment?'Hide Appointment Form':'Schedule Follow-up Appointment'"></span>
                        </button>
                    </div>

                        <template x-if="showAppointment"><div class="border border-slate-200 rounded-md p-4 bg-slate-50" style="animation:slideDown .3s ease-out;">
                                @include('components.appointment-quick-followup')
                        </div></template>
                </div>
                @endif
        </div>
    </div>

    {{-- 6. Scans and referral --}}
    <div data-tour="mg-referral" class="fx-mg-slim">
                @if(\App\Livewire\Scans\ConsultationScansComponent::allowed())
                    <livewire:scans.consultation-scans-component :patient-id="$patient->id" :consultation-id="$consultationID ? (int) $consultationID : null" :key="'consult-scans-'.$patient->id" />
                @endif
                    @if($canReferrals && $consultationID)
                        <div class="ui-panel mb-4">
                            <div class="ui-section-heading">
                                <h6 class="mb-0 font-semibold"><i class="fas fa-share-square text-teal-700"></i> Referral</h6>
                            </div>
                            <div class="p-5 flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm text-slate-500">A referral letter filled in from this visit: add where to and why.</span>
                                <a href="{{ route('doctor.referrals', ['consultation' => $consultationID]) }}" class="ui-button ui-button-sm ui-button-secondary">
                                    <i class="fas fa-paper-plane"></i> Write referral letter
                                </a>
                            </div>
                        </div>
                    @endif
    </div>

    {{-- 7. What the patient takes home --}}
    @if($consultationID)
        <div class="ui-panel mb-4 fx-vc" data-tour="mg-preview">
            <div class="ui-section-heading">
                <h6 class="mb-0 font-semibold"><i class="fas fa-id-card text-teal-700 mr-1"></i> Visit card preview</h6>
                <small class="text-slate-500">What prints on the visit card, as saved</small>
            </div>
            <div class="p-5 fx-vc__body">
                <div><b>{{ $patient->name }}</b> · {{ $consultation?->created_at?->format('j M Y') }} · {{ $consultation?->user?->name }}</div>
                <div><b>Diagnosis:</b> {{ $todayDiagnoses ? implode(', ', $todayDiagnoses) : '—' }}</div>
                <div><b>Medicines:</b>
                    @php
                        $vcLines = collect($productsList)->filter(fn ($i) => ($i['is_drug'] ?? false) || in_array(strtolower(trim($i['category_name'] ?? '')), ['drug', 'drugs'], true))
                            ->map(fn ($i) => trim($i['name'].' '.(isset($i['eye']) && $i['eye'] ? ($eyeWords[$i['eye']] ?? $i['eye']) : '').' '.strtolower((string) ($i['frequency'] ?? '')).' '.($durationText($i) ?? '')))
                            ->merge(collect($outsideDrugs)->map(fn ($d) => trim($d['name'].' '.strtolower((string) ($d['frequency'] ?? '')).' '.($durationText($d) ?? '')).' (buy at a pharmacy)'));
                    @endphp
                    @if($vcLines->isEmpty()) — @else
                        <ol class="fx-vc__list">@foreach($vcLines as $l)<li>{{ $l }}</li>@endforeach</ol>
                    @endif
                </div>
                <div><b>Advice:</b> {{ $noteWritten ? $managementNote : '—' }}</div>
                <div><b>Next visit:</b> {{ $upcomingAppointment ? $upcomingAppointment->scheduled_at->format('j M Y').($upcomingAppointment->title ? ' · '.$upcomingAppointment->title : '') : ($patient->next_exam_due_on ? 'Routine eye exam due '.$patient->next_exam_due_on->format('j M Y') : '—') }}</div>
            </div>
        </div>
    @endif

    @include('livewire.doctor.partials.previous-medications')
</div>
