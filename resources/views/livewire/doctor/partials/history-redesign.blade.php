{{-- Previous Visits, redesigned 10 Dec 2026: the last visit first (with IOP/VA trend lines), key facts on one line,
     one row per visit. Charts open first for glaucoma patients. The earlier layout is history-classic (Settings → Prescribing). --}}
@php
    $last = $latestHistoryVisit;
    $trend = $clinicalTrendData ?? [];
    $summary = $trend['summary'] ?? [];
    $flags = collect($eyeDiseaseRiskFlags ?? []);
    $glaucomaFlag = $flags->firstWhere('name', 'Glaucoma');
    $chartsFirst = $canCharts && (in_array($glaucomaFlag['level'] ?? null, ['warning', 'urgent'], true) || ($summary['highIopCount'] ?? 0) > 0);
    $iopDelta = function ($now, $before) {
        if ($now === null || $before === null) return '';
        $d = (int) round((float) $now - (float) $before);
        if ($d === 0) return '<span class="hx2-delta">=</span>';
        return $d < 0 ? '<span class="hx2-delta hx2-delta--down">↓'.abs($d).'</span>' : '<span class="hx2-delta hx2-delta--up">↑'.$d.'</span>';
    };
    $iopCell = fn ($v) => $v === null || $v === '' ? '<span class="hx2-muted">—</span>' : (is_numeric($v) && (float) $v > 21 ? '<span class="hx2-high">'.e($v + 0).'</span>' : e(is_numeric($v) ? $v + 0 : $v));
    $isEmptyVisit = fn ($r) => $r->diagnoses->isEmpty() && $r->IOPOD === null && $r->IOPOS === null
        && (blank($r->chiefComplaint) || Str::startsWith(Str::lower($r->chiefComplaint), 'not recorded'));
    $sparkIopOd = array_slice($trend['iop']['od'] ?? [], -7);
    $sparkIopOs = array_slice($trend['iop']['os'] ?? [], -7);
    $sparkVaOd = array_slice($trend['va']['od'] ?? [], -7);
    $sparkVaOs = array_slice($trend['va']['os'] ?? [], -7);
    $hasIopSpark = count(array_filter(array_merge($sparkIopOd, $sparkIopOs), fn ($v) => $v !== null)) >= 2;
    $hasVaSpark = count(array_filter(array_merge($sparkVaOd, $sparkVaOs), fn ($v) => $v !== null)) >= 2;
    $alerts = \App\Support\Clinical\PatientAlerts::enabled()
        ? \App\Models\PatientAlert::where('patient_id', $patient->id)->active()->latest('id')->get()
        : collect();
    $vitalsToday = $latestVitals && $latestVitals->recorded_at?->isToday();
    $filters = ['' => 'All', 'glaucoma' => 'Glaucoma', 'high_iop' => 'IOP over 21', 'rx' => 'Glasses Rx', 'hide_empty' => 'Hide empty imports'];
@endphp
<div class="history-tab history-prototype hx2" x-data="{historyView: @js($chartsFirst ? 'overview' : 'records')}">
    @if($canVitals && $vitalsToday)
        @include('livewire.doctor.partials.vitals-banner', ['vitals' => $latestVitals])
    @endif

    <div class="history-header">
        <div class="history-header__title"><i class="fas fa-clipboard-list" style="color:#2563EB;"></i> Previous Visits</div>
        <div style="position:relative;display:flex;align-items:center;gap:8px;">
            <x-guide-tour page="clinic.patient-history" :context="['documents' => $canDocuments, 'hidePrices' => ! \App\Support\Clinical\PrescribingRules::showPricesToMe(), 'deskLens' => \App\Support\Clinical\PrescribingRules::deskPricesLenses(), 'alerts' => \App\Support\Clinical\PatientAlerts::enabled(), 'redesign' => true, 'charts' => $canCharts]" class="ui-button-sm" />
            <div class="search-box" data-tour="hx-search">
                <i class="fas fa-search search-box__icon"></i>
                <input type="text" wire:model.live.debounce.300ms="searchTerm" aria-label="Search past visits" class="search-box__input" placeholder="Search complaints and notes" @focus="historyView='records'">
            </div>
        </div>
    </div>

    <div id="clinical-trend-data" data-layout="new" data-trends='@json($clinicalTrendData)' style="display:none;"></div>

    {{-- 1. Last visit --}}
    @if($last)
        @php
            $lastElsewhere = $last->seenElsewhere();
            $lastIop = [$last->IOPOD, $last->IOPOS];
        @endphp
        <section class="hx2-last" data-tour="hx-last-visit">
            <header class="hx2-last__head">
                <div><i class="fas fa-clock-rotate-left"></i> <strong>Last visit</strong>
                    <span>· {{ $last->created_at->format('d M Y') }} · {{ $last->created_at->diffForHumans(['parts' => 1]) }} · {{ $last->user?->name ?: 'Doctor not recorded' }}@if($lastElsewhere) · Seen at {{ $lastElsewhere }}@endif</span>
                </div>
                @if($upcomingAppointment)
                    <span class="hx2-chip hx2-chip--amber"><i class="far fa-calendar"></i> {{ $upcomingAppointment->title ?: 'Review' }} {{ $upcomingAppointment->scheduled_at->format('d M Y') }} · {{ $upcomingAppointment->scheduled_at->diffForHumans(['parts' => 1]) }}</span>
                @endif
            </header>
            <div class="hx2-last__grid">
                <div><div class="hx2-lbl">Complaint</div>{{ $last->chiefComplaint ?: 'Not recorded' }}</div>
                <div><div class="hx2-lbl">Diagnosis</div>@forelse($last->diagnoses as $d)<span class="diag-chip">{{ $d->name }}</span>@empty<span class="hx2-muted">None recorded</span>@endforelse</div>
                <div @if($canCharts && $hasIopSpark) class="hx2-spark-cell" role="button" tabindex="0" title="Open the IOP chart" @click="historyView='overview'; $nextTick(()=>window.dispatchEvent(new Event('resize')))" @keydown.enter="historyView='overview'" @endif>
                    <div class="hx2-lbl">IOP mmHg @if($previousIopVisit && ($last->IOPOD !== null || $last->IOPOS !== null))<span class="hx2-lbl-note">vs {{ $previousIopVisit->created_at->format('d M y') }}</span>@endif</div>
                    <span class="num"><span class="history-eye-od">OD</span> {!! $iopCell($last->IOPOD) !!} {!! $iopDelta($last->IOPOD, $previousIopVisit?->IOPOD) !!}
                        &nbsp; <span class="history-eye-os">OS</span> {!! $iopCell($last->IOPOS) !!} {!! $iopDelta($last->IOPOS, $previousIopVisit?->IOPOS) !!}</span>
                    @if($canCharts && $hasIopSpark)
                        @include('livewire.doctor.partials.history-sparkline', ['series' => [[$sparkIopOd, '#2563eb'], [$sparkIopOs, '#16a34a']], 'min' => 5, 'max' => 40, 'ref' => 21, 'reverse' => false])
                        <div class="hx2-spark-cap">Last {{ max(count($sparkIopOd), count($sparkIopOs)) }} readings · dashed = 21</div>
                    @endif
                </div>
                <div @if($canCharts && $hasVaSpark) class="hx2-spark-cell" role="button" tabindex="0" title="Open the VA chart" @click="historyView='overview'; $nextTick(()=>window.dispatchEvent(new Event('resize')))" @keydown.enter="historyView='overview'" @endif>
                    <div class="hx2-lbl">VA (distance)</div>
                    <span><span class="history-eye-od">OD</span> {{ $last->vaOD6m ?: '—' }} &nbsp; <span class="history-eye-os">OS</span> {{ $last->vaOS6m ?: '—' }}</span>
                    @if($last->vaODph || $last->vaOSph)<div class="hx2-sub">Pinhole: {{ $last->vaODph ?: '—' }} · {{ $last->vaOSph ?: '—' }}</div>@endif
                    @if($canCharts && $hasVaSpark)
                        @include('livewire.doctor.partials.history-sparkline', ['series' => [[$sparkVaOd, '#2563eb'], [$sparkVaOs, '#16a34a']], 'min' => -0.3, 'max' => 2.0, 'reverse' => true])
                        <div class="hx2-spark-cap">Higher = better</div>
                    @endif
                </div>
            </div>
            <div class="hx2-last__grid hx2-last__grid--two">
                <div><div class="hx2-lbl">Prescribed</div>
                    @forelse($lastVisitItems as $item)
                        <span class="hx2-chip" title="{{ $item['directions'] }}">{{ $item['name'] }}@if($item['directions']) <small>· {{ Str::limit($item['directions'], 30) }}</small>@endif @if(! empty($item['outside']))<small>(pharmacy)</small>@endif</span>
                    @empty
                        <span class="hx2-muted">Nothing prescribed</span>
                    @endforelse
                </div>
                <div><div class="hx2-lbl">{{ filled($last->management_note) || blank($last->notes) ? 'Management note' : 'Notes' }}</div>{{ $last->management_note ?: ($last->notes ? Str::limit($last->notes, 220) : 'Not recorded') }}</div>
            </div>
            @unless($lastElsewhere)
                <footer class="hx2-last__foot">
                    <button type="button" class="px-btn px-btn--primary" wire:click="editConsultation({{ $last->id }})"><i class="fas fa-edit"></i> Open consultation</button>
                    @if($canClinicalPdfs)<a href="{{ route('doctor.visit-summary.print', $last) }}" target="_blank" rel="noopener" class="px-btn px-btn--ghost"><i class="fas fa-eye"></i> Full record</a>@endif
                    <a href="{{ route('doctor.prescription.print', $last) }}" target="_blank" rel="noopener" class="px-btn px-btn--ghost"><i class="fas fa-prescription"></i> Drug prescription</a>
                    @if($last->refraction)<a href="{{ route('refraction.print', $last) }}" target="_blank" rel="noopener" class="px-btn px-btn--ghost"><i class="fas fa-print"></i> Print refraction</a>@endif
                </footer>
            @endunless
        </section>
    @else
        <section class="hx2-last hx2-last--empty">
            <i class="fas fa-notes-medical"></i>
            <div><strong>First visit</strong><span>No earlier visits for this patient. Their visits will appear here once a consultation is saved.</span></div>
        </section>
    @endif

    {{-- 2. Key facts --}}
    <div class="hx2-facts" data-tour="hx-summary">
        <span class="hx2-lbl">Key facts</span>
        @foreach($flags->whereIn('level', ['warning', 'urgent']) as $flag)
            <span class="hx2-chip {{ $flag['level'] === 'urgent' ? 'hx2-chip--red' : 'hx2-chip--amber' }}" title="{{ implode(' · ', $flag['reasons'] ?? []) }}">@php $why = collect($flag['reasons'] ?? [])->first(fn ($r) => ! Str::contains(Str::lower($r), Str::lower($flag['name']))); @endphp<i class="fas fa-triangle-exclamation"></i> {{ $flag['name'] }}@if($why) · {{ Str::limit($why, 48) }}@endif</span>
        @endforeach
        @if(($summary['highIopCount'] ?? 0) > 0 && ! $flags->where('name', 'Glaucoma')->whereIn('level', ['warning', 'urgent'])->count())
            <span class="hx2-chip hx2-chip--red"><i class="fas fa-gauge-high"></i> {{ $summary['highIopCount'] }} {{ Str::plural('visit', $summary['highIopCount']) }} with IOP over 21</span>
        @endif
        @foreach($alerts as $alert)
            <span class="hx2-chip {{ in_array($alert->type, ['allergy', 'resistance'], true) ? 'hx2-chip--red' : 'hx2-chip--amber' }}"><i class="fas fa-ban"></i> {{ $alert->shortLabel() }}</span>
        @endforeach
        @if($alerts->whereIn('type', ['allergy', 'resistance'])->isEmpty())
            <span class="hx2-chip hx2-chip--green"><i class="fas fa-check"></i> No allergies recorded</span>
        @endif
        @if(filled($last?->others))
            <span class="hx2-chip" title="{{ $last->others }}"><i class="fas fa-heart-pulse"></i> {{ Str::limit($last->others, 60) }}</span>
        @endif
        @if($canVitals && ! $vitalsToday)
            <span class="hx2-chip"><i class="fas fa-heart-pulse"></i> No vitals today</span>
        @endif
    </div>

    <nav class="history-subnav" data-tour="hx-views" aria-label="Patient history views">
        <button type="button" :class="{'is-active':historyView==='records'}" :aria-pressed="historyView==='records'" @click="historyView='records'"><i class="fas fa-list"></i> Visits <span>{{ $consultationCount }}</span></button>
        @if($canCharts)<button type="button" :class="{'is-active':historyView==='overview'}" :aria-pressed="historyView==='overview'" @click="historyView='overview'; $nextTick(()=>window.dispatchEvent(new Event('resize')))"><i class="fas fa-chart-line"></i> Charts</button>@endif
        <button type="button" :class="{'is-active':historyView==='rx'}" :aria-pressed="historyView==='rx'" @click="historyView='rx'"><i class="fas fa-glasses"></i> Glasses Rx <span>{{ $historyRefractions->count() }}</span></button>
        @if($canDocuments || $patientDocumentCount > 0)<button type="button" :class="{'is-active':historyView==='scans'}" :aria-pressed="historyView==='scans'" @click="historyView='scans'"><i class="fas fa-images"></i> Diagnostic Scans <span>{{ $patientDocumentCount }}</span></button>@endif
        @if($legacyPaymentCount)<button type="button" :class="{'is-active':historyView==='legacy-payments'}" :aria-pressed="historyView==='legacy-payments'" @click="historyView='legacy-payments'"><i class="fas fa-receipt"></i> Previous Software Payments <span>{{ $legacyPaymentCount }}</span></button>@endif
    </nav>

    {{-- 3. One row per visit --}}
    <div x-show="historyView==='records'" @if($chartsFirst) x-cloak @endif>
        <section class="hx2-card" data-tour="hx-visits">
            <div class="hx2-card__head">
                <h3>Visits <span class="hx2-muted">{{ $patientRecords->total() }}</span></h3>
                <div class="hx2-filters" role="group" aria-label="Filter visits">
                    @foreach($filters as $value => $label)
                        <button type="button" wire:click="$set('historyFilter', '{{ $value }}')" class="hx2-filter {{ $historyFilter === $value ? 'is-on' : '' }}" aria-pressed="{{ $historyFilter === $value ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
                @if($canClinicalPdfs)
                    @php $selectedSummaryIds = collect($selectedVisitSummaries)->filter()->implode(','); @endphp
                    <a href="{{ $selectedSummaryIds ? route('doctor.visit-summaries.download', ['ids' => $selectedSummaryIds]) : '#' }}" class="px-btn px-btn--ghost {{ $selectedSummaryIds ? '' : 'disabled' }}" title="Tick visits below, then download their summaries">
                        <i class="fas fa-file-download"></i> Download @if(count($selectedVisitSummaries) > 0)<span class="section-badge">{{ count($selectedVisitSummaries) }}</span>@endif
                    </a>
                @endif
            </div>
            <div class="hx2-row hx2-row--head" aria-hidden="true"><span></span><span>Date</span><span>Complaint · diagnosis</span><span>IOP OD / OS</span><span>VA OD / OS</span><span>Doctor</span><span></span></div>
            @php $year = null; @endphp
            @forelse($patientRecords as $record)
                @php
                    $elsewhere = $record->seenElsewhere();
                    $empty = $isEmptyVisit($record);
                    $items = $visitItems[$record->id] ?? [];
                @endphp
                @if($record->created_at->year !== $year)
                    @php $year = $record->created_at->year; @endphp
                    <div class="hx2-year">{{ $year }}</div>
                @endif
                <div x-data="{open:false}" wire:key="hx2-visit-{{ $record->id }}" class="hx2-visit" :class="{'is-open':open}">
                    <div class="hx2-row {{ $empty ? 'hx2-row--empty' : '' }}" @click="open=!open" role="button" tabindex="0" @keydown.enter.prevent="open=!open" :aria-expanded="open">
                        <span @click.stop>@if($canClinicalPdfs)<input type="checkbox" class="modern-checkbox" wire:model.live="selectedVisitSummaries" value="{{ $record->id }}" aria-label="Select visit {{ $record->created_at->format('d M Y') }} for download">@endif</span>
                        <span class="num"><strong>{{ $record->created_at->format('d M') }}</strong><small>{{ $record->created_at->diffForHumans(['parts' => 1]) }}</small></span>
                        <span class="hx2-row__main">
                            <span class="hx2-row__title">
                                @if($empty)<em class="hx2-muted">Imported visit · nothing recorded</em>@else{{ $record->chiefComplaint ?: 'No complaint recorded' }}@endif
                                @if($record->refraction)<span class="hx2-tag hx2-tag--teal">Glasses Rx</span>@endif
                                @if($items)<span class="hx2-tag">{{ count($items) }} {{ Str::plural('item', count($items)) }}</span>@endif
                                @if($elsewhere)<span class="hx2-tag hx2-tag--indigo">Seen at {{ $elsewhere }}</span>@endif
                            </span>
                            @if($record->diagnoses->isNotEmpty())<span class="hx2-row__dx">@foreach($record->diagnoses as $d)<span class="diag-chip">{{ $d->name }}</span>@endforeach</span>@endif
                        </span>
                        <span class="num">{!! $iopCell($record->IOPOD) !!} / {!! $iopCell($record->IOPOS) !!}</span>
                        <span>{{ $record->vaOD6m ?: '—' }} · {{ $record->vaOS6m ?: '—' }}</span>
                        <span class="hx2-muted">{{ $record->user?->name ? Str::limit($record->user->name, 18) : '—' }}</span>
                        <i class="fas" :class="open ? 'fa-chevron-up' : 'fa-chevron-down'" aria-hidden="true"></i>
                    </div>
                    <div class="hx2-detail" x-show="open" x-cloak>
                        <div><div class="hx2-lbl">Findings</div>
                            <p>VA: OD {{ $record->vaOD6m ?: '—' }} · OS {{ $record->vaOS6m ?: '—' }}@if($record->vaODph || $record->vaOSph) · Pinhole {{ $record->vaODph ?: '—' }} · {{ $record->vaOSph ?: '—' }}@endif @if($record->vaODcc || $record->vaOScc) · With glasses {{ $record->vaODcc ?: '—' }} · {{ $record->vaOScc ?: '—' }}@endif</p>
                            <p>{{ $record->notes ? Str::limit($record->notes, 400) : 'No notes recorded.' }}</p>
                        </div>
                        <div><div class="hx2-lbl">Prescribed</div>
                            @forelse($items as $item)<p>{{ $item['name'] }}@if($item['directions']) <span class="hx2-muted">· {{ $item['directions'] }}</span>@endif @if(! empty($item['outside']))<span class="hx2-muted">(pharmacy)</span>@endif</p>@empty<p class="hx2-muted">Nothing prescribed.</p>@endforelse
                            @if($record->refraction)<p>Glasses: OD {{ $record->refraction->subjectiveRx('od') ?: '—' }} · OS {{ $record->refraction->subjectiveRx('os') ?: '—' }}@if($record->refraction->lensOrder) · Order {{ $record->refraction->lensOrder->order_id }}@endif</p>@endif
                        </div>
                        <div><div class="hx2-lbl">Plan</div><p>{{ $record->management_note ?: 'Not recorded' }}</p></div>
                        <div class="hx2-detail__actions">
                            @unless($elsewhere)
                                <button type="button" class="px-btn px-btn--ghost" wire:click="editConsultation({{ $record->id }})"><i class="fas fa-edit"></i> Open consultation</button>
                                <button type="button" class="px-btn px-btn--ghost" wire:click="loadRefractionData({{ $record->id }})"><i class="fas fa-glasses"></i> Refraction</button>
                            @endunless
                            @if($canClinicalPdfs)<a href="{{ route('doctor.visit-summary.print', $record) }}" target="_blank" rel="noopener" class="px-btn px-btn--ghost"><i class="fas fa-eye"></i> Full record</a>@endif
                            <a href="{{ route('refraction.print', $record) }}" target="_blank" rel="noopener" class="px-btn px-btn--ghost"><i class="fas fa-print"></i> Print refraction</a>
                            <a href="{{ route('doctor.prescription.print', $record) }}" target="_blank" rel="noopener" class="px-btn px-btn--ghost"><i class="fas fa-prescription"></i> Drug prescription</a>
                        </div>
                    </div>
                </div>
            @empty
                <div class="table-empty" style="padding:18px">{{ $historyFilter !== '' || $searchTerm ? 'No visits match this filter.' : 'No consultation records found.' }}</div>
            @endforelse
            <div class="pagination-wrap">{{ $patientRecords->links() }}</div>
        </section>

        {{-- Audit trail, as before --}}
        <div class="section-card" x-data="{auditOpen:false}">
            <div class="section-card__header">
                <div class="section-card__title"><i class="fas fa-history" style="color:#F59E0B;"></i> Recent Audit Trail <span class="section-badge">{{ $auditTrails->count() }}</span></div>
                <button class="px-btn px-btn--ghost" type="button" @click="auditOpen=!auditOpen" :aria-expanded="auditOpen"><i class="fas" :class="auditOpen?'fa-chevron-up':'fa-chevron-down'"></i> <span x-text="auditOpen?'Hide':'Show'"></span></button>
            </div>
            <template x-if="auditOpen"><div class="audit-timeline">
                @forelse($auditTrails as $audit)
                    <div class="audit-item">
                        <div class="audit-icon"><i class="fas {{ ['created' => 'fa-plus', 'updated' => 'fa-pen', 'deleted' => 'fa-trash'][$audit->event] ?? 'fa-circle' }}"></i></div>
                        <div class="audit-body">
                            <div class="audit-meta"><span class="audit-user">{{ $audit->user->name ?? 'System' }}</span><span class="audit-event">{{ $audit->event }}</span><span class="audit-time">{{ $audit->created_at->format('d M Y · h:i A') }}</span></div>
                            <div class="audit-desc">{{ $audit->description }}</div>
                        </div>
                    </div>
                @empty
                    <div class="audit-empty">No audit activity recorded yet.</div>
                @endforelse
                @if($auditLimit < 25 && $auditTrails->count() >= $auditLimit)
                    <div class="text-center p-2"><button type="button" wire:click="loadMoreAuditTrail" class="px-btn px-btn--ghost"><i class="fas fa-plus"></i> Load more activity</button></div>
                @endif
            </div></template>
        </div>
    </div>

    {{-- Charts: first for glaucoma patients --}}
    @if($canCharts)
        <div x-show="historyView==='overview'" @unless($chartsFirst) x-cloak @endunless>
            @include('livewire.doctor.partials.history-charts')
            @include('livewire.doctor.partials.history-risk-flags')
        </div>
    @endif

    {{-- 4. Glasses prescriptions with what changed --}}
    <div x-show="historyView==='rx'" x-cloak>
        @include('livewire.doctor.partials.history-rx-changes')
    </div>

    @if($legacyPaymentCount)
        <div x-show="historyView==='legacy-payments'" x-cloak>@include('livewire.doctor.partials.history-legacy-payments')</div>
    @endif
    <div x-show="historyView==='scans'" x-cloak>@include('livewire.doctor.partials.history-scans')</div>
</div>
