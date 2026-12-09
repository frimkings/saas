<div data-livewire-root>
<div class="emr-root">

    {{-- Premium Patient Profile Header --}}
    <div class="px-header" data-tour="px-header">
        <div class="px-header__inner">

            {{-- LEFT: Avatar + Identity --}}
            <div class="px-header__identity">
                <div class="px-avatar">{{ strtoupper(substr($patient->name, 0, 1)) }}</div>
                <div class="px-header__name-block">
                    <div class="px-header__name">{{ $patient->name }}</div>
                    <div class="px-header__meta">
                        <span class="px-id">{{ $patient->pxnumber }}</span>
                        <span class="px-divider">·</span>
                        @if($patient->gender === 'Male')
                            <span class="px-badge px-badge--gender"><i class="fas fa-mars"></i> Male</span>
                        @elseif($patient->gender === 'Female')
                            <span class="px-badge px-badge--gender-f"><i class="fas fa-venus"></i> Female</span>
                        @else
                            <span class="px-badge">{{ $patient->gender }}</span>
                        @endif
                        <span class="px-badge px-badge--age">{{ \Carbon\Carbon::parse($patient->dob)->age }} yrs</span>
                        <x-insurance-badge :patient="$patient" width="7.5rem" />
                        @php
                            $hasUnusedClearance = \App\Models\CashierPatientClearance::where('patient_id', $patient->id)
                                ->where('payment_status', 'Paid')
                                ->where('doctor_status', false)
                                ->exists();
                        @endphp
                        @if($hasUnusedClearance)
                            <span class="px-badge px-badge--ready"><i class="fas fa-check-circle"></i> Ready</span>
                        @elseif($clearance && $clearance->payment_status === 'Paid')
                            <span class="px-badge px-badge--used"><i class="fas fa-check-double"></i> Used</span>
                        @elseif($clearance)
                            <span class="px-badge px-badge--warn"><i class="fas fa-exclamation-triangle"></i> Unpaid</span>
                        @else
                            <span class="px-badge px-badge--danger"><i class="fas fa-times-circle"></i> No Clearance</span>
                        @endif
                    </div>
                </div>
            </div>

            {{-- CENTER: Demographics --}}
            <div class="px-header__demographics">
                <div class="px-demo-item">
                    <span class="px-demo-label">DOB</span>
                    <span class="px-demo-value">{{ \Carbon\Carbon::parse($patient->dob)->format('d M, Y') }}</span>
                </div>
                <div class="px-demo-sep"></div>
                <div class="px-demo-item">
                    <span class="px-demo-label">Occupation</span>
                    <span class="px-demo-value"><i class="fas fa-briefcase" style="color:#22C55E;font-size:10px;"></i> {{ $patient->occupation}}</span>
                </div>
                <div class="px-demo-sep"></div>
                <div class="px-demo-item">
                    <span class="px-demo-label">Total Visits</span>
                    <span class="px-demo-value px-demo-value--highlight">{{ $consultationCount }}</span>
                </div>
            </div>

            {{-- RIGHT: Actions --}}
            <div class="px-header__actions" data-tour="px-actions">
                @if($this->canStartConsultation)
                    <button wire:click="startNewConsultation" class="px-btn px-btn--primary">
                        <i class="fas fa-plus"></i> New Visit
                    </button>
                @else
                    <button disabled class="px-btn px-btn--ghost"
                        title="{{ !$clearance ? 'No clearance' : ($clearance->payment_status !== 'Paid' ? 'Payment required' : 'Clearance used') }}">
                        <i class="fas fa-ban"></i> {{ !$clearance ? 'No Clearance' : ($clearance->payment_status !== 'Paid' ? 'Unpaid' : 'Used') }}
                    </button>
                @endif
                @if($clearance && $canClinicalPdfs)
                    <a href="{{ route('doctor.medical-record.pdf', ['patient' => $patient, 'clearance' => $clearance]) }}"
                        class="px-btn px-btn--ghost" title="Download Medical Record PDF">
                        <i class="fas fa-file-pdf"></i> PDF
                    </a>
                @elseif(!$clearance && $canClinicalPdfs)
                    <button disabled class="px-btn px-btn--ghost" title="No clearance available">
                        <i class="fas fa-file-pdf"></i> PDF
                    </button>
                @endif
                @if($consultationID && \App\Services\LicenseService::has(\App\Support\Feature::REFERRALS))
                    {{-- A referral letter filled from this visit: the doctor adds where to and why. --}}
                    <a href="{{ route('doctor.referrals', ['consultation' => $consultationID]) }}"
                        class="px-btn px-btn--ghost" title="Write a referral letter from this visit">
                        <i class="fas fa-paper-plane"></i> Refer
                    </a>
                @endif
                <a href="{{ route('doctor.patient-timeline', $patient) }}"
                    class="px-btn px-btn--icon" title="View Clinical Timeline">
                    <i class="fas fa-stream"></i>
                </a>
            </div>

        </div>
        @if(\App\Support\Clinical\PatientAlerts::enabled())
            {{-- Allergies, drug resistance, chronic conditions: strip on every tab, pop-up once per visit. --}}
            @livewire('patient.patient-alerts-component', ['patientId' => $patient->id, 'mode' => 'header'], key('patient-alerts-'.$patient->id))
        @endif
    </div>

    {{-- Main Content Card --}}
    <div class="emr-main-card">
        <div class="emr-tab-bar" data-tour="emr-tabs">
            <button class="emr-tab {{ $activeTab === 'history' ? 'emr-tab--active' : '' }}"
                wire:click.prevent="switchTab('history')">
                <i class="fas fa-history"></i> Previous Visits
                <span class="emr-tab-badge">{{ $consultationCount }}</span>
            </button>
            <button class="emr-tab {{ $activeTab === 'consultation' ? 'emr-tab--active' : '' }}"
                wire:click.prevent="switchTab('consultation')">
                <i class="fas fa-stethoscope"></i> Consultation
                @if($isEditMode)
                    <span class="emr-tab-dot"></span>
                @endif
            </button>
            <button class="emr-tab {{ $activeTab === 'refraction' ? 'emr-tab--active' : '' }}"
                wire:click.prevent="switchTab('refraction')">
                <i class="fas fa-glasses"></i> Refraction
            </button>
            {{-- Management (the "prescription" tab): glasses and drugs, follow-up and recall, scans and referral, the note to the patient. --}}
            <button class="emr-tab {{ $activeTab === 'prescription' ? 'emr-tab--active' : '' }}" data-tour="emr-tab-management"
                wire:click.prevent="switchTab('prescription')">
                <i class="fas fa-clipboard-list"></i> Management
                @if(count($productsList) + count($outsideDrugs) > 0)
                    <span class="emr-tab-badge emr-tab-badge--red">{{ count($productsList) + count($outsideDrugs) }}</span>
                @endif
            </button>
            @if($canDocuments || $patientDocumentCount > 0)
            <button class="emr-tab {{ $activeTab === 'bills' ? 'emr-tab--active' : '' }}"
                wire:click.prevent="switchTab('bills')">
                <i class="fas fa-folder-open"></i> Clinical Documents
                @if($patientDocumentCount > 0)
                    <span class="emr-tab-badge">{{ $patientDocumentCount }}</span>
                @endif
            </button>
            @endif
            @if($activeTab !== 'history')
                @php
                    $currentVisit = $this->currentVisit;
                    $canStartNewVisit = $this->canStartNewVisit;
                @endphp
                {{-- The visit every tab is working on, and Switch visit to change it without going back to History. --}}
                <div class="consultation-tab-context" data-tour="visit-switch"
                    x-data="{open:false, pos:{top:0,right:0}, toggle(){ this.open=!this.open; if (this.open) { const r=this.$refs.visitBtn.getBoundingClientRect(); this.pos={top:r.bottom+4, right:Math.max(8, window.innerWidth-r.right)}; } }, go(method, ...args){ this.open=false; const run=()=>this.$wire.call(method, ...args); if (window.consultationDirty) { appConfirm('Discard unsaved consultation changes?').then(ok => { if (ok) { window.consultationDirty=false; run(); } }) } else { run(); } }}"
                    @click.outside="open=false" @keydown.escape.window="open=false" @scroll.window="open=false" @resize.window="open=false">
                    <button type="button" class="visit-switch-toggle" x-ref="visitBtn" @click="toggle()" :aria-expanded="open" aria-haspopup="true" title="Switch visit">
                        @if($currentVisit)
                            <strong><i class="fas fa-stethoscope"></i> Visit · {{ $currentVisit->created_at->isToday() ? 'Today' : $currentVisit->created_at->format('j M Y') }} <i class="fas fa-chevron-down visit-switch-caret"></i></strong>
                            <small>
                                @if($isEditMode && $this->consultationFieldsLocked) Read only · addenda only
                                @elseif($isEditMode) Editing
                                @else Saved
                                @endif
                                · {{ $currentVisit->user->name ?? 'N/A' }} · {{ $currentVisit->created_at->format('h:i A') }}
                            </small>
                        @else
                            <strong><i class="fas fa-stethoscope"></i> {{ $canStartNewVisit ? 'New consultation' : 'No visit open' }} <i class="fas fa-chevron-down visit-switch-caret"></i></strong>
                            <small>{{ $canStartNewVisit ? 'Not saved yet' : 'Pick a visit to work on' }}</small>
                        @endif
                    </button>
                    <div class="visit-switch-menu" x-show="open" x-cloak x-transition.opacity role="menu" :style="`top:${pos.top}px;right:${pos.right}px`">
                        <div class="visit-switch-label">Switch visit</div>
                        @if($canStartNewVisit && ($currentVisit || $activeTab !== 'consultation'))
                            <button type="button" role="menuitem" class="visit-switch-item" @click="go('startNewConsultation')"><i class="fas fa-plus"></i><span>New visit<small>Today's service request</small></span></button>
                        @endif
                        @forelse($this->recentVisits as $visit)
                            @php
                                $elsewhere = $visit->seenElsewhere();
                                $isCurrent = $currentVisit && $currentVisit->id === $visit->id;
                            @endphp
                            <button type="button" role="menuitem" class="visit-switch-item {{ $isCurrent ? 'is-current' : '' }}"
                                @if($elsewhere || $isCurrent) disabled @else @click="go('switchVisit', {{ $visit->id }})" @endif>
                                <i class="fas {{ $isCurrent ? 'fa-check' : 'fa-calendar-day' }}"></i>
                                <span>{{ $visit->created_at->isToday() ? 'Today' : $visit->created_at->format('j M Y') }} · {{ $visit->created_at->format('h:i A') }}
                                    @if($elsewhere)<small>Seen at {{ $elsewhere }}</small>@elseif($isCurrent)<small>Open now</small>@endif
                                </span>
                            </button>
                        @empty
                            <div class="visit-switch-empty">No earlier visits</div>
                        @endforelse
                        @if($consultationCount > $this->recentVisits->count())
                            <button type="button" role="menuitem" class="visit-switch-item visit-switch-more" @click="go('switchTab', 'history')"><i class="fas fa-history"></i><span>All {{ $consultationCount }} previous visits</span></button>
                        @endif
                    </div>
                    @if($activeTab === 'consultation')
                        <button type="button" class="visit-switch-cancel" onclick="if (window.consultationDirty) { event.stopImmediatePropagation(); appConfirm('Discard unsaved consultation changes?').then(ok => ok &amp;&amp; Livewire.find(this.closest('[wire\\:id]').getAttribute('wire:id')).cancelAndGoBack()) }" wire:click="cancelAndGoBack"><i class="fas fa-arrow-left"></i> Cancel</button>
                    @endif
                </div>
            @endif
        </div>

        <div class="emr-tab-content">
            <div class="emr-tab-loading" wire:loading.flex wire:target="switchTab" aria-live="polite">
                <div class="emr-tab-loading__spinner"><i class="fas fa-circle-notch fa-spin"></i></div>
                <div><strong>Loading section</strong><span>Fetching only the records needed for this tab…</span></div>
            </div>
            {{-- TAB 1: CONSULTATION HISTORY --}}
            @if($activeTab === 'history')
                <div class="history-tab history-prototype" x-data="{historyView:'overview'}">
                    @includeWhen($canVitals, 'livewire.doctor.partials.vitals-banner', ['vitals' => $latestVitals])

                    {{-- Header + Search --}}
                    <div class="history-header">
                        <div class="history-header__title">
                            <i class="fas fa-clipboard-list" style="color:#2563EB;"></i>
                            Previous Visits
                        </div>
                        <div style="position:relative;display:flex;align-items:center;gap:8px;">
                            <x-guide-tour page="clinic.patient-history" :context="['documents' => $canDocuments, 'hidePrices' => ! \App\Support\Clinical\PrescribingRules::showPricesToMe(), 'deskLens' => \App\Support\Clinical\PrescribingRules::deskPricesLenses(), 'alerts' => \App\Support\Clinical\PatientAlerts::enabled()]" class="ui-button-sm" />
                            <div class="search-box" data-tour="hx-search">
                                <i class="fas fa-search search-box__icon"></i>
                                <input type="text" wire:model.live.debounce.300ms="searchTerm" aria-label="Search past records" class="search-box__input" placeholder="Search records..." @focus="historyView='records'">
                            </div>
                        </div>
                    </div>

                    <div id="clinical-trend-data" data-trends='@json($clinicalTrendData)' style="display:none;"></div>

                    @include('livewire.doctor.partials.history-health-summary')
                    <nav class="history-subnav" data-tour="hx-views" aria-label="Patient history views">
                        <button type="button" :class="{'is-active':historyView==='overview'}" :aria-pressed="historyView==='overview'" @click="historyView='overview'; $nextTick(()=>window.dispatchEvent(new Event('resize')))"><i class="fas fa-chart-line"></i> {{ $canCharts ? 'Charts & Refraction History' : 'Refraction History' }}</button>
                        @if($canDocuments || $patientDocumentCount > 0)<button type="button" :class="{'is-active':historyView==='scans'}" :aria-pressed="historyView==='scans'" @click="historyView='scans'"><i class="fas fa-images"></i> Diagnostic Scans <span>{{ $patientDocumentCount }}</span></button>@endif
                        <button type="button" :class="{'is-active':historyView==='records'}" :aria-pressed="historyView==='records'" @click="historyView='records'"><i class="fas fa-history"></i> Past Encounters & Records <span>{{ $consultationCount }}</span></button>
                        @if($legacyPaymentCount)<button type="button" :class="{'is-active':historyView==='legacy-payments'}" :aria-pressed="historyView==='legacy-payments'" @click="historyView='legacy-payments'"><i class="fas fa-receipt"></i> Previous Software Payments <span>{{ $legacyPaymentCount }}</span></button>@endif
                    </nav>
<div x-show="historyView==='overview'">
@if($canCharts)
<div class="history-charts-grid">
                        {{-- VA Trend Chart --}}
                        <div class="metrics-card">
                            <div class="metrics-card__header">
                                <div class="metrics-card__title">
                                    <i class="fas fa-chart-line" style="color:#2563EB;"></i>
                                    Visual Acuity Trend
                                </div>
                                <span class="metrics-card__subtitle">6m decimal equivalent · LogMAR scale</span>
                            </div>
                            <div class="metrics-card__body--chart">
                                @if($clinicalTrendData['summary']['hasVaData'] ?? false)
                                    <canvas id="visualAcuityTrendChart" wire:ignore></canvas>
                                @else
                                    <div class="chart-empty">
                                        <i class="fas fa-eye"></i>
                                        <span>No visual acuity data recorded yet</span>
                                    </div>
                                @endif
                            </div>
                        <div class="history-chart-stats"><div class="history-eye-od">Latest OD VA<strong>{{ $clinicalTrendData['summary']['latestVaOd'] ?? '—' }}</strong></div><div class="history-eye-os">Latest OS VA<strong>{{ $clinicalTrendData['summary']['latestVaOs'] ?? '—' }}</strong></div></div></div>                    {{-- IOP Trend --}}
                    <div class="metrics-card">
                        <div class="metrics-card__header">
                            <div class="metrics-card__title">
                                <i class="fas fa-chart-area" style="color:#22C55E;"></i>
                                IOP Trend
                            </div>
                            <span class="metrics-card__subtitle">mmHg · Normal &lt; 21</span>
                        </div>
                        <div class="metrics-card__body--chart">
                            @if($clinicalTrendData['summary']['hasIopData'] ?? false)
                                <canvas id="iopTrendChart" wire:ignore></canvas>
                            @else
                                <div class="chart-empty">
                                    <i class="fas fa-chart-line"></i>
                                    <span>No IOP data recorded yet</span>
                                </div>
                            @endif
                        </div>
                    <div class="history-chart-stats"><div class="history-eye-od">Latest OD IOP<strong>{{ $clinicalTrendData['summary']['latestIopOd'] ?? '—' }} <small>mmHg</small></strong></div><div class="history-eye-os">Latest OS IOP<strong>{{ $clinicalTrendData['summary']['latestIopOs'] ?? '—' }} <small>mmHg</small></strong></div></div></div></div>@endif
@include('livewire.doctor.partials.history-refraction-table')
                    {{-- Eye Disease Risk Flags --}}
                    @if($canCharts)
                    <div class="section-card mb-section">
                        <div class="section-card__header">
                            <div class="section-card__title">
                                <i class="fas fa-flag" style="color:#EF4444;"></i>
                                Eye Disease Risk Flags
                            </div>
                            <span class="metrics-card__subtitle">Calculated from recent visits</span>
                        </div>
                        <div class="section-card__body">
                            <div class="risk-grid">
                                @foreach($eyeDiseaseRiskFlags as $flag)
                                    <div class="risk-card risk-card--{{ $flag['level'] }}">
                                        <div class="risk-card__head">
                                            <span class="risk-card__name">
                                                @if($flag['name'] === 'Glaucoma')
                                                    <i class="fas fa-eye"></i>
                                                @elseif($flag['name'] === 'Cataract')
                                                    <i class="fas fa-circle-notch"></i>
                                                @else
                                                    <i class="fas fa-tint"></i>
                                                @endif
                                                {{ $flag['name'] }}
                                            </span>
                                            @if($flag['level'] === 'warning')
                                                <span class="risk-badge risk-badge--review">Review</span>
                                            @elseif($flag['level'] === 'urgent')
                                                <span class="risk-badge risk-badge--urgent">Urgent</span>
                                            @else
                                                <span class="risk-badge risk-badge--clear">No flag</span>
                                            @endif
                                        </div>
                                        @if(!empty($flag['reasons']))
                                            <ul class="risk-card__reasons">
                                                @foreach($flag['reasons'] as $reason)
                                                    <li>{{ $reason }}</li>
                                                @endforeach
                                            </ul>
                                        @else
                                            <p class="risk-card__empty">No obvious risk marker found in recorded data.</p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    @endif


</div>
@if($legacyPaymentCount)
<div x-show="historyView==='legacy-payments'" x-cloak>
@include('livewire.doctor.partials.history-legacy-payments')
</div>
@endif
<div x-show="historyView==='scans'" x-cloak>
@include('livewire.doctor.partials.history-scans')
</div>
<div x-show="historyView==='records'" x-cloak>
                    {{-- Consultation Visits --}}
                    <div class="section-card mb-section">
                        <div class="section-card__header">
                            <div class="section-card__title">
                                <i class="fas fa-list" style="color:#2563EB;"></i>
                                Consultation Visits
                                <span class="section-badge">{{ $patientRecords->total() }}</span>
                            </div>
                            <div class="section-card__actions">
                                @if($canClinicalPdfs)
                                @php $selectedSummaryIds = collect($selectedVisitSummaries)->filter()->implode(','); @endphp
                                <a href="{{ $selectedSummaryIds ? route('doctor.visit-summaries.download', ['ids' => $selectedSummaryIds]) : '#' }}"
                                    class="px-btn px-btn--ghost {{ $selectedSummaryIds ? '' : 'disabled' }}"
                                    title="Download selected visit summaries">
                                    <i class="fas fa-file-download"></i> Download Selected
                                    @if(count($selectedVisitSummaries) > 0)
                                        <span class="section-badge">{{ count($selectedVisitSummaries) }}</span>
                                    @endif
                                </a>
                                @endif

                            </div>
                        </div>
                        <div id="consultationHistoryCollapse">
                            @include('livewire.doctor.partials.history-encounters')
                        </div>
                    </div>

                    {{-- Audit Trail --}}
                    <div class="section-card" x-data="{auditOpen:false}">
                        <div class="section-card__header">
                            <div class="section-card__title">
                                <i class="fas fa-history" style="color:#F59E0B;"></i>
                                Recent Audit Trail
                                <span class="section-badge">{{ $auditTrails->count() }}</span>
                            </div>
                            <button class="px-btn px-btn--ghost" type="button" @click="auditOpen=!auditOpen" :aria-expanded="auditOpen">
                                <i class="fas" :class="auditOpen?'fa-chevron-up':'fa-chevron-down'"></i> <span x-text="auditOpen?'Hide':'Show'"></span>
                            </button>
                        </div>
                        <template x-if="auditOpen"><div id="recentAuditTrailCollapse">
                            <div class="audit-timeline">
                                @forelse($auditTrails as $audit)
                                    <div class="audit-item">
                                        <div class="audit-icon">
                                            @if($audit->event === 'created') <i class="fas fa-plus"></i>
                                            @elseif($audit->event === 'updated') <i class="fas fa-pen"></i>
                                            @elseif($audit->event === 'deleted') <i class="fas fa-trash"></i>
                                            @else <i class="fas fa-circle" style="font-size:6px;"></i>
                                            @endif
                                        </div>
                                        <div class="audit-body">
                                            <div class="audit-meta">
                                                <span class="audit-user">{{ $audit->user->name ?? 'System' }}</span>
                                                <span class="audit-event">{{ $audit->event }}</span>
                                                <span class="audit-time">{{ $audit->created_at->format('d M Y · h:i A') }}</span>
                                            </div>
                                            <div class="audit-desc">{{ $audit->description }}</div>
                                        </div>
                                    </div>
                                @empty
                                    <div class="audit-empty">No audit activity recorded yet.</div>
                                @endforelse
                                @if($auditLimit < 25 && $auditTrails->count() >= $auditLimit)
                                    <div class="text-center p-2"><button type="button" wire:click="loadMoreAuditTrail" class="px-btn px-btn--ghost"><i class="fas fa-plus"></i> Load more activity</button></div>
                                @endif
                            </div>
                        </div></template>
                    </div>
                    </div>

                </div>
            @endif

            {{-- TAB 2: CONSULTATION FORM --}}
            @if($activeTab === 'consultation')
                @php
                    $consultationFieldsLocked = $this->consultationFieldsLocked;
                    $consultationEditLockReason = $this->consultationEditLockReason;
                @endphp
                <div class="tab-content-wrapper">
                    {{-- Consultation Form (NEW or EDIT) - ALWAYS ACCESSIBLE --}}
                    <div class="consultation-titlebar hidden">
                        <div>
                            <h5 class="mb-1 text-teal-700 font-semibold">
                                <i class="fas fa-stethoscope"></i>
                                {{ $isEditMode ? 'Edit Consultation Record' : 'New Consultation Record' }}
                            </h5>
                            @if($isEditMode && $consultation)
                                <small class="text-slate-500">
                                    Created by {{ $consultation->user->name ?? 'N/A' }} on {{ $consultation->created_at->format('d M Y h:i A') }}
                                </small>
                            @else
                                <small class="text-slate-500">Capture complaint, exam findings, diagnosis, and management plan.</small>
                            @endif
                        </div>
                        <button wire:click="cancelAndGoBack" class="ui-button ui-button-secondary">
                            <i class="fas fa-arrow-left"></i> Cancel
                        </button>
                    </div>

                    @if($consultationFieldsLocked)
                        <div class="consultation-lock-panel mb-4">
                            <div class="flex items-start">
                                <div class="consultation-lock-icon">
                                    <i class="fas fa-lock"></i>
                                </div>
                                <div>
                                    <div class="font-semibold">Limited editing mode</div>
                                    <div>{{ $consultationEditLockReason }}</div>
                                    <small>Original clinical fields stay unchanged. Add a signed clinical addendum instead.</small>
                                </div>
                            </div>
                        </div>
                    @endif

                    @php
                        $urgentReferralReasons = $this->urgentReferralReasons;
                    @endphp

                    @if(!empty($urgentReferralReasons))
                        <div class="urgent-referral-panel mb-4">
                            <div class="flex justify-between items-start flex-wrap">
                                <div class="mb-2">
                                    <div class="font-semibold">
                                        <i class="fas fa-exclamation-triangle"></i> Urgent referral red flag detected
                                    </div>
                                    <div class="text-sm">Detected: {{ implode(', ', $urgentReferralReasons) }}</div>
                                </div>
                                @if($canReferrals)
                                <button type="button"
                                    wire:click="createUrgentReferralDraft"
                                    wire:loading.attr="disabled"
                                    wire:target="createUrgentReferralDraft"
                                    class="ui-button ui-button-danger ui-button-sm">
                                    <span wire:loading.remove wire:target="createUrgentReferralDraft">
                                        <i class="fas fa-paper-plane"></i> Create Urgent Referral Draft
                                    </span>
                                    <span wire:loading wire:target="createUrgentReferralDraft">
                                        <i class="fas fa-spinner fa-spin"></i> Creating
                                    </span>
                                </button>
                                @endif
                            </div>
                        </div>
                    @endif

                    @php
                        $historyHasErrors = $errors->has('chiefComplaint') || $errors->has('state.chiefComplaint');
                        $examinationHasErrors = $errors->has('IOPOD') || $errors->has('IOPOS') || $errors->has('state.IOPOD') || $errors->has('state.IOPOS');
                        $managementHasErrors = $errors->has('diagnoses') || $errors->has('selectedDiagnoses');
                        $consultationErrorCount = $errors->count();
                    @endphp
                    @if($newVisitBlock = $this->newVisitBlock)
                        {{-- No service request for a new visit today: the form is not offered; earlier visits open from History. --}}
                        <div class="consultation-lock-panel mb-4" role="status" data-new-visit-block>
                            <div class="flex items-start">
                                <div class="consultation-lock-icon"><i class="fas fa-lock"></i></div>
                                <div>
                                    <div class="font-semibold">{{ $newVisitBlock['title'] }}</div>
                                    <div>{{ $newVisitBlock['body'] }}</div>
                                    @if($consultationCount > 0)
                                        <button type="button" wire:click="switchTab('history')" class="ui-button ui-button-secondary ui-button-sm mt-2"><i class="fas fa-history mr-1"></i>Open an earlier visit</button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @else
                    <form wire:submit="{{ $isEditMode ? 'updateConsultation' : 'createConsultation' }}" x-data="{dirty:false,saving:false,destroy(){window.consultationDirty=false}}" @consultation-form-clean.window="dirty=false; saving=false; window.consultationDirty=false" @input.capture="dirty=true" @change.capture="dirty=true" @submit="saving=true" x-init="$watch('dirty',v=>window.consultationDirty=v); window.consultationDirty=false">
                        <nav class="consultation-step-nav" data-tour="cx-steps" aria-label="Consultation sections">
                            <a href="#consultation-section-history" class="{{ $historyHasErrors ? 'has-error' : '' }}"><span>1</span> Complaints @if($historyHasErrors)<i class="fas fa-exclamation-circle"></i>@endif</a>
                            <a href="#consultation-section-examination" class="{{ $examinationHasErrors ? 'has-error' : '' }}"><span>2</span> Examination @if($examinationHasErrors)<i class="fas fa-exclamation-circle"></i>@endif</a>
                            <a href="#consultation-section-management" class="{{ $managementHasErrors ? 'has-error' : '' }}"><span>3</span> Diagnosis @if($managementHasErrors)<i class="fas fa-exclamation-circle"></i>@endif</a>
                            <a href="#consultation-section-review" class="{{ $consultationErrorCount ? 'has-error' : '' }}"><span>4</span> Review @if($consultationErrorCount)<b>{{ $consultationErrorCount }}</b>@endif</a>
                            <strong x-show="dirty" x-cloak><i class="fas fa-circle"></i> Unsaved changes</strong>
                            {{-- Its own tour: it waits until the Consultation tab is open before starting itself. --}}
                            <x-guide-tour page="clinic.consultation" :context="['documents' => $canDocuments]" :when-shown="true" replay="tour-replay-consult" class="ui-button-sm ml-auto" />
                        </nav>
                        @includeWhen($canVitals, 'livewire.doctor.partials.vitals-banner', ['vitals' => $latestVitals])
                        {{-- Chief Complaint & History --}}
                        <div id="consultation-section-history" data-tour="cx-history" class="card overflow-hidden rounded-xl border border-slate-200 bg-white border border-slate-200 mb-4 consultation-section {{ $consultationFieldsLocked ? 'consultation-section-locked' : '' }}">
                            <div class="ui-section-heading">
                                <h6 class="mb-0 font-semibold">
                                    Complaints
                                    @if($consultationFieldsLocked)
                                        <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700 ml-2"><i class="fas fa-lock"></i> Locked</span>
                                    @endif
                                </h6>
                            </div>
                            <div class="p-5">
                                <div class="flex flex-wrap -mx-2 consultation-history-grid">
                                    <div class="w-full md:w-6/12 px-2 mb-4 order-1 consultation-history-chief">
                                        <label class="font-semibold">Chief Complaint <span
                                                class="text-red-700">*</span></label>
                                        <textarea id="consultation-chief-complaint" wire:model="state.chiefComplaint" aria-label="Chief complaint" aria-describedby="chief-complaint-error"
                                            class="ui-input {{ $historyHasErrors ? 'is-invalid' : '' }}"
                                            rows="3" placeholder="Enter patient's main complaint"
                                            {{ $consultationFieldsLocked ? 'disabled' : '' }}></textarea>
                                        @if($historyHasErrors)<div id="chief-complaint-error" class="ui-error block"><i class="fas fa-exclamation-circle mr-1"></i>{{ $errors->first('chiefComplaint') ?: $errors->first('state.chiefComplaint') }}</div>@endif
                                    </div>
                                    <div class="w-full md:w-6/12 px-2 mb-4 order-3 consultation-history-other">
                                        <label for="patient-reco-state-others" class="font-semibold">Other History</label>
                                        <textarea id="patient-reco-state-others" wire:model="state.others" class="ui-input" rows="3"
                                            placeholder="Additional medical history"
                                            {{ $consultationFieldsLocked ? 'disabled' : '' }}></textarea>
                                    </div>
                                    <div class="w-full md:w-6/12 px-2 mb-4 order-2 consultation-history-odq" wire:ignore>
                                        @php
                                            $odqOptions = [
                                                'Discharge',
                                                'Tearing',
                                                'Itching',
                                                'Eye Pain',
                                                'Redness',
                                                'Photophobia',
                                                'Blurred Vision',
                                                'Sudden Vision Loss',
                                                'Trauma',
                                                'Headache',
                                                'Floaters',
                                                'Flashes',
                                                'Double Vision',
                                                'Foreign Body Sensation',
                                                'Dry Eyes',
                                            ];
                                            $selectedOdq = collect($state['odq'] ?? [])->filter()->values()->toArray();
                                            $allOdqOptions = collect($odqOptions)->merge($selectedOdq)->unique()->values();
                                            $odqDetailKeys = $allOdqOptions->mapWithKeys(fn($option) => [$option => md5(mb_strtolower($option))]);
                                        @endphp
                                        <div x-data="{selected:$wire.entangle('state.odq'),details:$wire.entangle('state.odq_details'),options:@js($allOdqOptions->all()),keys:@js($odqDetailKeys->all()),custom:'',locked:@js($consultationFieldsLocked),init(){if(!Array.isArray(this.selected))this.selected=[];if(!this.details||Array.isArray(this.details))this.details={};this.selected.forEach(s=>this.ensure(s))},key(s){return this.keys[s]||('custom_'+encodeURIComponent(s.toLowerCase()).replaceAll('.','%2E'))},ensure(s){const k=this.key(s);if(!this.details[k])this.details[k]={symptom:s,severity:'',eye:''};this.details[k].symptom=s},toggle(s,on){if(on){if(!this.selected.includes(s))this.selected.push(s);this.ensure(s)}else this.selected=this.selected.filter(v=>v!==s)},add(){const s=this.custom.trim();if(!s||s.length>100)return;const found=this.options.find(v=>v.toLowerCase()===s.toLowerCase());const value=found||s;if(!found)this.options.push(value);if(!this.selected.includes(value))this.selected.push(value);this.ensure(value);this.custom=''}}" x-cloak>
                                            <label class="font-semibold">Ocular Symptoms <span class="text-slate-500 font-normal">(ODQ)</span></label>
                                            <div class="odq-chip-picker"><template x-for="option in options" :key="option"><label class="odq-chip" :class="{'is-selected':selected.includes(option)}"><input type="checkbox" :checked="selected.includes(option)" @change="toggle(option,$event.target.checked)" :disabled="locked"><span x-text="option"></span></label></template></div>
                                            <div class="odq-detail-list mt-2" x-show="selected.length"><template x-for="symptom in selected" :key="key(symptom)"><div class="odq-detail-row"><strong x-text="symptom"></strong><select x-model="details[key(symptom)].severity" aria-label="Severity" class="ui-input ui-input-sm" :disabled="locked"><option value="">No grade</option><option value="+">+ Mild</option><option value="++">++ Moderate</option><option value="+++">+++ Severe</option></select><select x-model="details[key(symptom)].eye" aria-label="Which eye" class="ui-input ui-input-sm" :disabled="locked"><option value="">Eye not specified</option><option value="OD">OD — Right</option><option value="OS">OS — Left</option><option value="OU">OU — Both</option></select></div></template></div>
                                            <div class="flex items-stretch mt-2 odq-custom-entry" x-show="!locked"><input type="text" x-model="custom" @keydown.enter.prevent="add()" aria-label="Add another symptom" class="ui-input" maxlength="100" placeholder="Add another ocular symptom"><div class="flex"><button type="button" @click="add()" class="ui-button ui-button-secondary"><i class="fas fa-plus mr-1"></i>Add</button></div></div>
                                            <small class="text-slate-500">Select symptoms, then optionally record severity and eye. Changes save with the consultation.</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Examination --}}
                        <div class="flex flex-wrap -mx-2 consultation-exam-management">
                        <div class="w-full lg:w-6/12 px-2">
                        <div id="consultation-section-examination" data-tour="cx-exam" class="card overflow-hidden rounded-xl border border-slate-200 bg-white border border-slate-200 mb-4 consultation-section {{ $consultationFieldsLocked ? 'consultation-section-locked' : '' }}" x-data="{
                            exam: $wire.entangle('state'), normals:{lids:'Normal',conjunctiva:'White and quiet',cornea:'Clear',iris:'Normal pattern',pupil:'Round, regular and reactive',ac:'Deep and quiet',lens:'Clear',vitreous:'Clear',fundus:'Normal'},
                            suffixes(eye){return eye==='od'?['OD']:(eye==='os'?['OS']:['OD','OS'])}, fill(eye){this.suffixes(eye).forEach(s=>Object.entries(this.normals).forEach(([k,v])=>{const key=k+s;if(!String(this.exam[key]||'').trim())this.exam[key]=v}))}, clear(eye){this.suffixes(eye).forEach(s=>Object.keys(this.normals).forEach(k=>this.exam[k+s]=''))},
                            findingClass(key){const value=String(this.exam[key]??'').trim();if(!value)return '';const base=key.replace(/OD$|OS$/,'');return this.normals[base]&&value.toLowerCase()===this.normals[base].toLowerCase()?'exam-field--normal':'exam-field--recorded'}
                        }">
                            <div class="ui-section-heading">
                                <h6 class="mb-0 font-semibold">
                                    Examination
                                    @if($consultationFieldsLocked)
                                        <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700 ml-2"><i class="fas fa-lock"></i> Locked</span>
                                    @endif
                                </h6>
                                @unless($consultationFieldsLocked)
                                    <div class="exam-toolbar">
                                        @if($lastVisit = $this->previousVisit)
                                            {{-- Like Copy previous on Refraction: the last visit's findings into the empty fields, never V/A or IOP. --}}
                                            <button type="button" class="ui-button ui-button-sm ui-button-secondary" data-tour="cx-copy-last"
                                                wire:click="copyPreviousExamination" @click="dirty=true" wire:loading.attr="disabled" wire:target="copyPreviousExamination"
                                                title="Copy the findings of {{ $lastVisit->created_at->format('j M Y') }} into the empty fields (V/A and IOP are measured again)">
                                                <i class="fas fa-copy"></i> Copy last visit
                                            </button>
                                        @endif
                                        <div class="exam-toolbar__group" role="group" aria-label="Fill normal examination findings">
                                            <button type="button" class="ui-button ui-button-sm exam-action exam-action--ou ui-button-secondary"
                                                @click="fill('both')" title="Fill empty normal findings for both eyes">
                                                <i class="fas fa-check-double"></i> Fill Normal
                                            </button>
                                            <button type="button" class="ui-button ui-button-sm exam-action exam-action--od ui-button-secondary"
                                                @click="fill('od')" title="Fill empty normal findings for the right eye">OD</button>
                                            <button type="button" class="ui-button ui-button-sm exam-action exam-action--os ui-button-secondary"
                                                @click="fill('os')" title="Fill empty normal findings for the left eye">OS</button>
                                        </div>
                                        <div class="exam-toolbar__group" role="group" aria-label="Clear examination findings">
                                            <button type="button" class="ui-button ui-button-sm ui-button-danger"
                                                @click="appConfirm('Clear examination findings for both eyes?').then(ok => ok && clear('both'))" title="Clear descriptive findings for both eyes">
                                                <i class="fas fa-eraser"></i> Clear
                                            </button>
                                            <button type="button" class="ui-button ui-button-sm ui-button-danger"
                                                @click="appConfirm('Clear OD examination findings?').then(ok => ok && clear('od'))" title="Clear descriptive findings for the right eye">OD</button>
                                            <button type="button" class="ui-button ui-button-sm ui-button-danger"
                                                @click="appConfirm('Clear OS examination findings?').then(ok => ok && clear('os'))" title="Clear descriptive findings for the left eye">OS</button>
                                        </div>
                                    </div>
                                @endunless
                            </div>
                            <div class="p-5">
                                <div class="examination-legend"><span><i class="exam-legend-dot exam-legend-dot--od"></i> OD — Right</span><span><i class="exam-legend-dot exam-legend-dot--os"></i> OS — Left</span><span><i class="exam-legend-dot exam-legend-dot--normal"></i> Normal preset</span><span><i class="exam-legend-dot exam-legend-dot--attention"></i> Review finding</span><span><i class="exam-legend-dot exam-legend-dot--urgent"></i> Validation/urgent</span></div>
                                <div class="flex flex-wrap -mx-2 mb-2 font-semibold examination-eye-headings">
                                    <div class="w-full md:w-2/12 px-2"></div>
                                    <div class="w-full md:w-5/12 px-2 text-center examination-eye-heading examination-eye-heading--od">● OD — Right Eye</div>
                                    <div class="w-full md:w-5/12 px-2 text-center examination-eye-heading examination-eye-heading--os">● OS — Left Eye</div>
                                </div>

                                @php
                                    $examMap = [
                                        'vaOD6m' => 'vaOS6m',
                                        'IOPOD' => 'IOPOS',
                                        'lidsOD' => 'lidsOS',
                                        'conjunctivaOD' => 'conjunctivaOS',
                                        'corneaOD' => 'corneaOS',
                                        'irisOD' => 'irisOS',
                                        'pupilOD' => 'pupilOS',
                                        'acOD' => 'acOS',
                                        'lensOD' => 'lensOS',
                                        'vitreousOD' => 'vitreousOS',
                                        'fundusOD' => 'fundusOS',
                                        'cdrOD' => 'cdrOS'
                                    ];
                                    $examLabels = [
                                        'vaOD6m' => 'V/A (6m)',
                                        'lidsOD' => 'Lids',
                                        'conjunctivaOD' => 'Conjunctiva',
                                        'corneaOD' => 'Cornea',
                                        'irisOD' => 'Iris',
                                        'pupilOD' => 'Pupil',
                                        'acOD' => 'Anterior chamber',
                                        'lensOD' => 'Lens',
                                        'vitreousOD' => 'Vitreous',
                                        'fundusOD' => 'Fundus',
                                        'cdrOD' => 'C.D.R',
                                        'IOPOD' => 'IOP'
                                    ];
                                    $examGroups = ['vaOD6m' => ['Vision & Pressure','Visual acuity and intraocular pressure'], 'lidsOD' => ['Anterior Segment','External eye and anterior chamber'], 'vitreousOD' => ['Posterior Segment','Vitreous, fundus and optic disc']];
                                @endphp
                                @foreach($examMap as $odKey => $osKey)
                                    @if(isset($examGroups[$odKey]))<div class="examination-group-heading"><strong>{{ $examGroups[$odKey][0] }}</strong><span>{{ $examGroups[$odKey][1] }}</span></div>@endif
                                    @if($odKey === 'vaOD6m')
                                        {{-- Visual acuity, three ways per eye: unaided, pinhole, with the patient's own glasses --}}
                                        @php
                                            $vaOptions = \App\Livewire\Doctor\PatientRecordsComponent::vaLogMarTable($vaNotation);
                                            $vaColumns = ['6m' => 'Unaided', 'ph' => 'Pinhole', 'cc' => 'Glasses'];
                                        @endphp
                                        <div class="exam-va-grid" data-tour="consultation-va-grid" role="group" aria-label="Visual acuity ({{ $vaNotation }})">
                                            <div class="exam-va-grid__corner">V/A <small>({{ $vaNotation }})</small></div>
                                            @foreach($vaColumns as $vaLabel)
                                                <div class="exam-va-grid__head">{{ $vaLabel }}</div>
                                            @endforeach
                                            @foreach(['OD' => 'Right eye', 'OS' => 'Left eye'] as $eyeCode => $eyeName)
                                                <div class="exam-va-grid__eye exam-va-grid__eye--{{ strtolower($eyeCode) }}" title="{{ $eyeName }}">{{ $eyeCode }}</div>
                                                @foreach($vaColumns as $suffix => $vaLabel)
                                                    @php $vaKey = 'va'.$eyeCode.$suffix; @endphp
                                                    <div class="exam-va-grid__cell examination-eye-cell examination-eye-cell--{{ strtolower($eyeCode) }}" data-va-label="{{ $vaLabel }}">
                                                        <select x-model="exam['{{ $vaKey }}']" aria-label="V/A {{ strtolower($vaLabel) }}, {{ strtolower($eyeName) }} ({{ $eyeCode }})" :class="findingClass('{{ $vaKey }}')"
                                                            class="ui-input ui-input-sm"
                                                            {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                                                            <option value="">—</option>
                                                            @foreach($vaOptions as $label => $logmar)
                                                                <option value="{{ $label }}">{{ $label }}{{ $logmar !== null ? ' ('.($logmar >= 0 ? '+' : '').$logmar.')' : ' (NM)' }}</option>
                                                            @endforeach
                                                        </select>
                                                    </div>
                                                @endforeach
                                            @endforeach
                                        </div>
                                        @continue
                                    @endif
                                    <div class="flex flex-wrap -mx-2 mb-2">
                                        <div class="w-full md:w-2/12 px-2 text-right flex items-center justify-end">
                                            <small class="font-semibold">{{ $examLabels[$odKey] }}</small>
                                        </div>

                                        {{-- Right Eye (OD) --}}
                                        <div class="w-full md:w-5/12 px-2 examination-eye-cell examination-eye-cell--od">
                                            @if(Str::contains($odKey, 'IOP'))
                                                <input type="number" step="0.1" min="0" max="80"
                                                    id="consultation-iop-od"
                                                    x-model="exam['{{ $odKey }}']" aria-label="{{ $examLabels[$odKey] }}, right eye (OD)" :class="findingClass('{{ $odKey }}')"
                                                    class="ui-input ui-input-sm {{ ($odKey === 'IOPOD' && $examinationHasErrors) ? 'is-invalid' : '' }}"
                                                    placeholder="mmHg"
                                                    {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                                            @elseif(Str::startsWith($odKey, 'va'))
                                                <select x-model="exam['{{ $odKey }}']" aria-label="{{ $examLabels[$odKey] }}, right eye (OD)" :class="findingClass('{{ $odKey }}')"
                                                    class="ui-input ui-input-sm"
                                                    {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                                                    <option value="">— select —</option>
                                                    @foreach(\App\Livewire\Doctor\PatientRecordsComponent::vaLogMarTable($vaNotation) as $label => $logmar)
                                                        <option value="{{ $label }}">{{ $label }}{{ $logmar !== null ? ' ('.($logmar >= 0 ? '+' : '').$logmar.')' : ' (NM)' }}</option>
                                                    @endforeach
                                                </select>
                                            @else
                                                <input type="text" x-model="exam['{{ $odKey }}']" aria-label="{{ $examLabels[$odKey] }}, right eye (OD)" :class="findingClass('{{ $odKey }}')"
                                                    class="ui-input ui-input-sm"
                                                    {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                                            @endif
                                        </div>

                                        {{-- Left Eye (OS) --}}
                                        <div class="w-full md:w-5/12 px-2 examination-eye-cell examination-eye-cell--os">
                                            @if(Str::contains($osKey, 'IOP'))
                                                <input type="number" step="0.1" min="0" max="80"
                                                    id="consultation-iop-os"
                                                    x-model="exam['{{ $osKey }}']" aria-label="{{ $examLabels[$odKey] }}, left eye (OS)" :class="findingClass('{{ $osKey }}')"
                                                    class="ui-input ui-input-sm {{ ($osKey === 'IOPOS' && $examinationHasErrors) ? 'is-invalid' : '' }}"
                                                    placeholder="mmHg"
                                                    {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                                            @elseif(Str::startsWith($osKey, 'va'))
                                                <select x-model="exam['{{ $osKey }}']" aria-label="{{ $examLabels[$odKey] }}, left eye (OS)" :class="findingClass('{{ $osKey }}')"
                                                    class="ui-input ui-input-sm"
                                                    {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                                                    <option value="">— select —</option>
                                                    @foreach(\App\Livewire\Doctor\PatientRecordsComponent::vaLogMarTable($vaNotation) as $label => $logmar)
                                                        <option value="{{ $label }}">{{ $label }}{{ $logmar !== null ? ' ('.($logmar >= 0 ? '+' : '').$logmar.')' : ' (NM)' }}</option>
                                                    @endforeach
                                                </select>
                                            @else
                                                <input type="text" x-model="exam['{{ $osKey }}']" aria-label="{{ $examLabels[$odKey] }}, left eye (OS)" :class="findingClass('{{ $osKey }}')"
                                                    class="ui-input ui-input-sm"
                                                    {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        </div>
                        <div class="w-full lg:w-6/12 px-2">
<div id="consultation-section-management" class="ui-panel mb-4">
    <div class="ui-section-heading">
        <h6 class="mb-0 font-semibold">Diagnosis</h6>
    </div>
    <div class="p-5">
        <div class="flex flex-wrap -mx-2">

            {{-- Diagnosis Search, Selected Tags & Clinical Notes --}}
            <div class="w-full px-2">
                {{-- Diagnosis Section --}}
                <div id="consultation-diagnosis-picker" data-tour="cx-diagnosis" class="mb-4 {{ $managementHasErrors ? 'consultation-field-error' : '' }} {{ $consultationFieldsLocked ? 'consultation-section-locked rounded-md p-2' : '' }}" x-data="{selected:$wire.entangle('selectedDiagnoses'),open:true,edit:null,add(id,name){if(!this.selected.some(d=>Number(d.id)===Number(id)))this.selected.push({id:id,name:name});this.open=false},remove(i){this.selected.splice(i,1)},
                    startEdit(id,name,count){this.edit={id:id,name:name,count:count};this.open=false;if(count===null)$wire.diagnosisUseCount(id).then(c=>{if(this.edit&&this.edit.id===id)this.edit.count=c});this.$nextTick(()=>this.$refs.diagEdit?.focus())},
                    saveEdit(){const e=this.edit;if(!e)return;$wire.renameDiagnosis(e.id,e.name).then(ok=>{if(ok)this.edit=null})}}">
                    <label class="font-semibold">
                        Final Diagnoses <span class="text-red-700">*</span>
                        @if($consultationFieldsLocked)
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700 ml-2"><i class="fas fa-lock"></i> Locked</span>
                        @endif
                    </label>

                    <div class="flex items-stretch mb-2">
                        <div class="flex">
                            <span class="flex items-center border border-slate-300 px-2 text-sm text-slate-600 bg-white"><i class="fas fa-search"></i></span>
                        </div>
                        <input type="text" class="ui-input" placeholder="Search for a diagnosis..."
                            wire:model.live.debounce.400ms="diagnosisSearch" aria-label="Search diagnoses"
                            @input="open=true" @keydown.enter.prevent="$wire.pickOrCreateDiagnosis()"
                            {{ $consultationFieldsLocked ? 'disabled' : '' }}>
                    </div>

                    @php
                        $lastDiagnoses = $consultationFieldsLocked ? collect() : ($this->previousVisit?->diagnoses ?? collect());
                    @endphp
                    @if($lastDiagnoses->isNotEmpty())
                        {{-- Long-standing conditions carry over: add the last visit's diagnoses not picked yet. --}}
                        <div class="diagnosis-last-visit" data-last-diagnoses
                            x-show="{{ $lastDiagnoses->pluck('id')->map(fn ($id) => (int) $id)->toJson() }}.some(id => !selected.some(d => Number(d.id) === id))">
                            <span><i class="fas fa-history"></i> Last visit ({{ $this->previousVisit->created_at->format('j M Y') }}): {{ $lastDiagnoses->pluck('name')->join(', ') }}</span>
                            <button type="button" @click="@js($lastDiagnoses->map(fn ($d) => ['id' => (int) $d->id, 'name' => $d->name])->values()).forEach(d => add(d.id, d.name)); dirty=true">Add these</button>
                        </div>
                    @endif

                    {{-- Search Results Dropdown (Floating) --}}
                    @if(!empty($diagnosisSearch) && !$consultationFieldsLocked)
                        <div x-show="open" class="overflow-hidden rounded-md border border-slate-200 bg-white absolute w-full shadow-lg"
                            style="z-index: 1000; max-height: 200px; overflow-y: auto; left: 15px; width: calc(100% - 30px);">
                            @php $diagExact = collect($this->diagnosisResults)->contains(fn ($d) => mb_strtolower($d->name) === mb_strtolower(trim($diagnosisSearch))); @endphp
                            @forelse($this->diagnosisResults as $diag)
                                <div class="diag-result flex items-stretch border-b border-slate-100">
                                    <button type="button"
                                        @click="add({{ $diag->id }}, @js($diag->name))"
                                        class="flex-1 px-3 py-2 text-left hover:bg-slate-50 flex justify-between items-center">
                                        {{ $diag->name }}
                                        <i class="fas fa-plus-circle text-green-700"></i>
                                    </button>
                                    <button type="button" class="diag-rename px-3 text-slate-400 hover:text-slate-700 hover:bg-slate-50" title="Fix this name"
                                        aria-label="Rename {{ $diag->name }}" @click="startEdit({{ $diag->id }}, @js($diag->name), {{ (int) $diag->consultations_count }})">
                                        <i class="fas fa-pen"></i>
                                    </button>
                                </div>
                            @empty
                                <div class="list-group-item block w-full border-b border-slate-100 px-3 py-2 text-left text-slate-500">No diagnosis called "{{ trim($diagnosisSearch) }}".</div>
                            @endforelse
                            @if(! $diagExact && mb_strlen(trim($diagnosisSearch)) >= 3)
                                <button type="button" wire:click="createDiagnosis" class="diag-add w-full px-3 py-2 text-left flex justify-between items-center bg-sky-50 text-sky-800 hover:bg-sky-100">
                                    <span><i class="fas fa-plus mr-1"></i> Add "{{ trim($diagnosisSearch) }}" as a new diagnosis</span>
                                    @if(collect($this->diagnosisResults)->isEmpty())<small class="text-sky-700">Enter</small>@endif
                                </button>
                            @endif
                        </div>
                    @endif

                    {{-- Selected Diagnoses Tags Area --}}
                    <div class="mt-2 flex flex-wrap" style="gap: 5px;">
                        <template x-for="(diag,index) in selected" :key="diag.id"><span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800 p-2 shadow-sm"><i class="fas fa-stethoscope mr-1"></i><span x-text="diag.name"></span>@unless($consultationFieldsLocked)<button type="button" class="diag-chip-rename ml-2 text-sky-600 hover:text-sky-900" title="Fix this name" :aria-label="'Rename ' + diag.name" @click="startEdit(diag.id, diag.name, null)"><i class="fas fa-pen"></i></button>@endunless<button type="button" @click="remove(index)" class="ui-button ui-button-sm text-white ml-2 p-0 ui-button-secondary" style="line-height:1" {{ $consultationFieldsLocked ? 'disabled' : '' }}><i class="fas fa-times-circle"></i></button></span></template>
                    </div>
                    @error('diagnosisSearch')<small class="consultation-inline-error"><i class="fas fa-exclamation-circle mr-1"></i>{{ $message }}</small>@enderror
                    @unless($consultationFieldsLocked)
                        <div class="diag-edit mt-2 rounded-md border border-sky-200 bg-sky-50 p-2" x-show="edit" x-cloak>
                            <div class="flex items-center" style="gap:6px;">
                                <input type="text" class="ui-input ui-input-sm flex-1" x-ref="diagEdit" :value="edit ? edit.name : ''" @input="edit && (edit.name = $event.target.value)"
                                    @keydown.enter.prevent="saveEdit()" @keydown.escape="edit=null" aria-label="Diagnosis name">
                                <button type="button" class="ui-button ui-button-sm ui-button-primary" @click="saveEdit()">Save</button>
                                <button type="button" class="ui-button ui-button-sm ui-button-secondary" @click="edit=null">Cancel</button>
                            </div>
                            <small class="block mt-1 text-amber-700"><i class="fas fa-exclamation-triangle mr-1"></i>
                                <span x-text="edit && edit.count !== null ? 'Renames it on all ' + edit.count + ' visit' + (edit.count === 1 ? '' : 's') + ' that use it.' : 'Renames it on every visit that uses it.'"></span>
                                For a different condition, add a new diagnosis instead.</small>
                        </div>
                    @endunless
                    @if($managementHasErrors)<small class="consultation-inline-error"><i class="fas fa-exclamation-circle mr-1"></i>{{ $errors->first('diagnoses') ?: $errors->first('selectedDiagnoses') }}</small>@endif
                </div>

                {{-- Clinical Notes - Under Diagnosis --}}
                <div class="mb-0 clinical-notes-active">
                    <label class="font-semibold">
                        Clinical Notes
                        @if($consultationFieldsLocked)
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800 ml-2"><i class="fas fa-plus-circle"></i> Addendum</span>
                        @endif
                    </label>
                    @if($consultationFieldsLocked)
                        @if($consultation && filled($consultation->notes))
                            <div class="clinical-addendum-item clinical-addendum-item--original mb-2">
                                <div class="clinical-addendum-item__meta">
                                    <span><i class="fas fa-file-medical"></i> Original note</span>
                                    <span>{{ $consultation->created_at?->format('d M Y h:i A') }}</span>
                                </div>
                                <div class="clinical-addendum-item__note">{{ $consultation->notes }}</div>
                            </div>
                        @endif
                        @if($consultation && $consultation->addendaOf(\App\Models\ConsultationNote::CLINICAL)->isNotEmpty())
                            <div class="clinical-addenda-list mb-4">
                                @foreach($this->groupedClinicalAddenda as $addendumGroup)
                                    <div class="clinical-addendum-item">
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

                        <textarea wire:model="clinicalAddendum" aria-label="Clinical addendum"
                            class="ui-input clinical-notes-textarea @error('clinicalAddendum') is-invalid @enderror"
                            rows="5" placeholder="Add a signed addendum, management update, or follow-up note..."></textarea>
                        @error('clinicalAddendum') <div class="ui-error">{{ $message }}</div> @enderror
                        <small class="text-green-700">Stored separately with the author and timestamp; the original note cannot be overwritten.</small>
                    @else
                        <textarea wire:model="state.notes" aria-label="Consultation notes" class="ui-input clinical-notes-textarea" rows="8"
                            placeholder="Clinical observations and reasoning. What the patient is told goes in the Management note on the Management tab."></textarea>
                    @endif
                </div>
            </div>


        </div>
    </div>
</div>

                        <div id="consultation-section-review" data-tour="cx-review" class="ui-panel mb-4" x-data="{ state:$wire.entangle('state'), diagnoses:$wire.entangle('selectedDiagnoses'), filled(v){return String(v??'').trim().length>0}, get historyReady(){return this.filled(this.state.chiefComplaint)}, get examinationReady(){return ['vaOD6m','vaOS6m','lidsOD','lidsOS','corneaOD','corneaOS','IOPOD','IOPOS'].some(k=>this.filled(this.state[k]))}, get diagnosisReady(){return Array.isArray(this.diagnoses)&&this.diagnoses.length>0}, get ready(){return this.historyReady&&this.diagnosisReady} }">
                            <div class="ui-section-heading"><h6 class="mb-0 font-semibold"><i class="fas fa-clipboard-check text-teal-700 mr-1"></i> Clinical Review</h6><span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold" :class="ready?'bg-green-100 text-green-800':'bg-amber-100 text-amber-800'" x-text="ready?'Ready to save':'Needs attention'"></span></div>
                            <div class="p-5"><div class="consultation-review-grid">
                                <a href="#consultation-section-history" :class="historyReady?'is-complete':'is-missing'"><i class="fas" :class="historyReady?'fa-check-circle':'fa-exclamation-circle'"></i><span><strong>Complaints</strong><small x-text="historyReady?'Chief complaint recorded':'Chief complaint required'"></small></span></a>
                                <a href="#consultation-section-examination" :class="examinationReady?'is-complete':'is-optional'"><i class="fas" :class="examinationReady?'fa-check-circle':'fa-info-circle'"></i><span><strong>Examination</strong><small x-text="examinationReady?'Findings recorded':'No findings recorded'"></small></span></a>
                                <a href="#consultation-section-management" :class="diagnosisReady?'is-complete':'is-missing'"><i class="fas" :class="diagnosisReady?'fa-check-circle':'fa-exclamation-circle'"></i><span><strong>Diagnosis</strong><small x-text="diagnosisReady?diagnoses.length+' selected':'Diagnosis required'"></small></span></a>
                            </div></div>
                            <div class="consultation-review-alerts" x-show="{{ !empty($urgentReferralReasons) ? 'true' : 'false' }}">
                                @if(!empty($urgentReferralReasons))<a href="#consultation-section-history" class="is-urgent"><i class="fas fa-ambulance"></i> Urgent: {{ implode(', ', $urgentReferralReasons) }}</a>@endif
                            </div>
                            @if($consultationErrorCount)
                                <div class="consultation-review-errors" role="alert">
                                    <strong><i class="fas fa-exclamation-circle"></i> Required corrections</strong>
                                    @if($historyHasErrors)<a href="#consultation-chief-complaint">Chief complaint is required <span>Go to History <i class="fas fa-arrow-right"></i></span></a>@endif
                                    @if($examinationHasErrors)<a href="#consultation-section-examination">Check the recorded eye pressure <span>Go to Examination <i class="fas fa-arrow-right"></i></span></a>@endif
                                    @if($managementHasErrors)<a href="#consultation-diagnosis-picker">Select at least one diagnosis <span>Go to Diagnosis <i class="fas fa-arrow-right"></i></span></a>@endif
                                </div>
                            @endif
                        </div>

                        </div>
                        </div>

                        @if($consultationErrorCount)
                            <aside class="consultation-error-toast" role="alert" aria-live="assertive" x-data="{open:true}" x-show="open" x-cloak x-init="setTimeout(()=>window.focusFirstConsultationError?.(),150)">
                                <div class="consultation-error-toast__icon"><i class="fas fa-exclamation-triangle"></i></div>
                                <div><strong>Consultation not saved</strong><span>{{ $consultationErrorCount }} {{ Str::plural('item', $consultationErrorCount) }} need attention.</span><button type="button" @click="window.focusFirstConsultationError()">Review errors</button></div>
                                <button type="button" class="consultation-error-toast__close" @click="open=false" aria-label="Dismiss validation notification"><i class="fas fa-times"></i></button>
                            </aside>
                        @endif
                        <div class="consultation-actions text-right">
                            <button type="button" onclick="if (window.consultationDirty) { event.stopImmediatePropagation(); appConfirm('Discard unsaved consultation changes?').then(ok => ok &amp;&amp; Livewire.find(this.closest('[wire\\:id]').getAttribute('wire:id')).cancelAndGoBack()) }" wire:click="cancelAndGoBack" class="ui-button ui-button-secondary px-6">
                                <i class="fas fa-times"></i> Cancel
                            </button>
                            <button type="submit" class="ui-button {{ $consultationFieldsLocked ? 'ui-button-primary' : 'ui-button-primary' }} px-12" wire:loading.attr="disabled">
                                <span wire:loading.remove
                                    wire:target="{{ $isEditMode ? 'updateConsultation' : 'createConsultation' }}">
                                    <i class="fas fa-save"></i>
                                    {{ $consultationFieldsLocked ? 'Add Clinical Addendum' : ($isEditMode ? 'Update' : 'Save') . ' Consultation' }}
                                </span>
                                <span wire:loading
                                    wire:target="{{ $isEditMode ? 'updateConsultation' : 'createConsultation' }}">
                                    <i class="fas fa-spinner fa-spin"></i> Saving...
                                </span>
                            </button>
                        </div>
                    </form>
                    @endif
                </div>
            @endif


   {{-- TAB 4: MANAGEMENT (tab key "prescription"): glasses and drugs, then follow-up, scans, referral and the note to the patient --}}
@if($activeTab === 'prescription')
    <div class="tab-content-wrapper">
        {{-- Compact Header --}}
        <div class="flex justify-between items-center mb-2">
            <div>
                <h6 class="mb-0 text-teal-700 font-semibold">
                    <i class="fas fa-clipboard-list"></i> Management
                </h6>
                @if($consultationID)
                    <small class="text-green-700" style="font-size: 11px;">
                        <i class="fas fa-check-circle"></i> Linked to Consultation #{{ $consultationID }}
                    </small>
                @else
                    <small class="text-slate-500" style="font-size: 11px;">
                        <i class="fas fa-info-circle"></i> Create or select a consultation to link prescription
                    </small>
                @endif
            </div>
            @if(count($productsList) > 0 && $consultationID)
                <button wire:click="clearPrescription" wire:confirm="Clear all prescription items?"
                    class="ui-button ui-button-sm ui-button-danger">
                    <i class="fas fa-trash"></i> Clear All
                </button>
            @endif
        </div>

        {{-- 2-COLUMN LAYOUT: Compact Search Left, List Right --}}
        <div class="flex flex-wrap -mx-2">
            {{-- LEFT COLUMN: Compact Search Bar (25%) --}}
            <div class="w-full md:w-3/12 px-2">
                {{-- The search results drop down outside the card: .ui-panel clips (overflow hidden), so let it overflow,
                     and lift the sticky card above the prescription table's sticky header beside it. --}}
                <div class="ui-panel sticky top-0" style="top: 10px; overflow: visible; z-index: 30;">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold" style="font-size: 13px;">
                            <i class="fas fa-search"></i> Quick Add Product
                        </h6>
                    </div>
                    <div class="p-5">
                        {{-- Product Search --}}
                        {{-- Owner switch (Settings → Prescribing): doctors may prescribe without seeing prices. --}}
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
                                class="ui-input ui-input-sm" placeholder="Type product name..."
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

                        {{-- Compact Hint --}}
                        <small class="text-slate-500 block text-center" style="font-size: 10px;">
                            <i class="fas fa-lightbulb text-amber-600"></i> Search &amp; click to add product. Not in stock? Prescribe it to buy at a pharmacy.
                        </small>
                    </div>
                </div>
            </div>

            {{-- RIGHT COLUMN: Products List with Eye & Frequency (75%) --}}
            <div class="w-full md:w-9/12 px-2">
                <div class="ui-panel">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold">
                            <i class="fas fa-list-alt"></i> Prescription Items
                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-teal-100 text-teal-800 ml-2">{{ count($productsList) }}</span>
                        </h6>

                        @if(count($productsList) > 0)
                            <div>
                                @php
                                    $refundedCount  = collect($productsList)->filter(fn($i) => ($i['status'] ?? null) === 'refunded')->count();
                                    $dispensedCount = collect($productsList)->where('is_dispensed', true)->filter(fn($i) => ($i['status'] ?? null) !== 'refunded')->count();
                                    $heldCount = collect($productsList)->where('purchased', true)->where('is_dispensed', false)->filter(fn($i) => ($i['status'] ?? null) !== 'refunded')->count();
                                    $pendingCount = count($productsList) - $dispensedCount - $heldCount - $refundedCount;
                                    $missingData = $this->incompleteLines;
                                @endphp

                                <span class="inline-flex items-center rounded text-xs font-semibold bg-green-100 text-green-800 px-2 py-1">
                                    <i class="fas fa-check"></i> {{ $dispensedCount }} Dispensed
                                </span>
                                <span class="inline-flex items-center rounded text-xs font-semibold bg-amber-100 text-amber-800 px-2 py-1 ml-1">
                                    <i class="fas fa-clock"></i> {{ $pendingCount }} Pending
                                </span>
                                @if($heldCount > 0)
                                    <span class="inline-flex items-center rounded text-xs font-semibold bg-sky-100 text-sky-800 px-2 py-1 ml-1">
                                        <i class="fas fa-pause-circle"></i> {{ $heldCount }} On Hold
                                    </span>
                                @endif
                                @if($refundedCount > 0)
                                    <span class="inline-flex items-center rounded text-xs font-semibold bg-red-100 text-red-800 px-2 py-1 ml-1">
                                        <i class="fas fa-undo"></i> {{ $refundedCount }} Refunded
                                    </span>
                                @endif
                                @if($missingData > 0)
                                    <span class="inline-flex items-center rounded text-xs font-semibold bg-red-100 text-red-800 px-2 py-1 ml-1">
                                        <i class="fas fa-exclamation-triangle"></i> {{ $missingData }} Incomplete
                                    </span>
                                @endif

                                {{-- Refresh button --}}
                                <button wire:click="refreshPrescriptionStatus"
                                    class="ui-button ui-button-sm ui-button-secondary ml-1" title="Refresh status"
                                    wire:loading.attr="disabled">
                                    <span wire:loading.remove wire:target="refreshPrescriptionStatus">
                                        <i class="fas fa-sync-alt"></i>
                                    </span>
                                    <span wire:loading wire:target="refreshPrescriptionStatus">
                                        <i class="fas fa-spinner fa-spin"></i>
                                    </span>
                                </button>
                            </div>
                        @endif
                    </div>
                          <div class="">
                        @php $showPrices ??= \App\Support\Clinical\PrescribingRules::showPricesToMe(); @endphp
                        @if(count($productsList) > 0)
                            <div class="ui-table-wrap" style="max-height: 260px; overflow-y: auto;">
                                <table class="ui-table ui-table-sm mb-0" style="font-size: 12px;">
                                    <thead class="sticky top-0 z-20" style="top: 0; z-index: 10;">
                                        <tr>
                                            <th width="3%" class="py-1">#</th>
                                            <th width="26%" class="py-1">Product</th>
                                            <th width="6%" class="py-1">Qty</th>
                                            <th width="14%" class="py-1">Eye <small class="text-slate-500">(Drugs)</small></th>
                                            <th width="17%" class="py-1">Frequency <small class="text-slate-500">(Drugs)</small></th>
                                            <th width="15%" class="py-1">Duration <small class="text-slate-500">(Drugs)</small></th>
                                            @if($showPrices)
                                            <th width="10%" class="py-1">Price</th>
                                            <th width="16%" class="py-1">Total</th>
                                            @else
                                            <th width="16%" class="py-1">Status</th>
                                            @endif
                                            <th width="5%" class="py-1 text-center">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($productsList as $index => $item)
                                            @php
                                                $isDispensed = $item['is_dispensed'] ?? false;
                                                $isPurchased = $item['purchased'] ?? false;
                                                $isRefunded  = $item['is_refunded'] ?? false;
                                                // Another doctor's line: seen here, changed or removed only by them (lines the desk added are open to any doctor).
                                                $isOthers    = (bool) ($item['others_line'] ?? (filled($item['added_by'] ?? null) && (int) $item['added_by'] !== (int) auth()->id()));
                                                $isLocked    = $isDispensed || $isPurchased || $isRefunded || $isOthers;
                                                $isEditingFreq = $editingFrequencyIndex === $index;
                                                $categoryName = strtolower(trim($item['category_name'] ?? ''));
                                                $isDrug = ($item['is_drug'] ?? false) || in_array($categoryName, ['drug', 'drugs'], true);
                                                $lineForm = $isDrug ? \App\Support\Clinical\DrugCourse::form($item) : null;
                                                $eyeMode = \App\Enums\DosageForm::eyeMode($lineForm);
                                                $isSettled = $isDispensed || $isPurchased || $isRefunded;
                                                $billableLineTotal = $isSettled ? 0 : (float) ($item['total'] ?? 0);
                                            @endphp
                                            <tr class="prescription-row {{ $isLocked ? 'prescription-row--dispensed table-secondary' : '' }}">
                                                <td class="text-center py-1 px-1 align-middle">{{ $index + 1 }}</td>
                                                
                                                {{-- PRODUCT NAME --}}
                                                <td class="py-1 px-2 align-middle">
                                                    <strong class="{{ $isLocked ? 'text-slate-500' : '' }} block" style="font-size: 12px; line-height: 1.1;">{{ $item['name'] }}</strong>
                                                    @if($isDrug && ($item['taper'] ?? false))
                                                        <span class="inline-flex items-center rounded px-1.5 py-0.5 font-bold bg-amber-100 text-amber-800" style="font-size: 9px; padding: 1px 4px;">TAPER</span>
                                                    @endif
                                                    @if($item['category_name'] ?? false)
                                                        <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-50 text-slate-600 border border-slate-200" style="font-size: 9px; padding: 1px 4px;">{{ $item['category_name'] }}</span>
                                                    @endif
                                                </td>
                                                
                                                {{-- QUANTITY --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isLocked)
                                                        <input type="number"
                                                            wire:model.blur="productsList.{{ $index }}.quantity" aria-label="Quantity of {{ $item['name'] ?? 'item' }}"
                                                            wire:change="updateProductQuantity({{ $index }}, $event.target.value)"
                                                            class="ui-input ui-input-sm text-center" min="1"
                                                            style="width: 48px;">
                                                        @if($lineForm?->soldByStrip())
                                                            @php $units = \App\Support\Clinical\DrugCourse::units($item); @endphp
                                                            <small class="block leading-tight text-slate-500" style="font-size: 9px;">
                                                                strips
                                                                @if($units && !empty($item['pack_size']))
                                                                    · {{ $units }} {{ $lineForm->unitPlural() }}
                                                                @elseif(empty($item['pack_size']))
                                                                    <span class="block text-amber-700" title="Set {{ $lineForm->unitPlural() }} per strip on the Products page to have the strips worked out">strip size not set</span>
                                                                @endif
                                                            </small>
                                                        @endif
                                                    @else
                                                        <span class="inline-flex items-center rounded text-xs font-semibold bg-slate-100 text-slate-700 px-1 py-0.5" style="font-size: 10px;">
                                                            {{ $item['quantity'] }}
                                                        </span>
                                                    @endif
                                                </td>
                                                
                                                {{-- ⭐ EYE LATERALITY COLUMN --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isDrug)
                                                        <small class="text-slate-500" style="font-size: 10px;">Not applicable</small>
                                                    @elseif($eyeMode === 'none')
                                                        <small class="text-slate-600" style="font-size: 10px;">{{ $lineForm?->route() ?? 'Not for the eye' }}</small>
                                                    @elseif(!$isLocked)
                                                        <select class="ui-input ui-input-sm" style="min-width: 112px;"
                                                                wire:change="updateEye({{ $index }}, $event.target.value)" aria-label="Which eye for {{ $item['name'] ?? 'this drug' }}">
                                                            <option value="">{{ $eyeMode === 'optional' ? 'Not for the eye' : '-- Eye --' }}</option>
                                                            @foreach(\App\Enums\EyeLaterality::cases() as $eye)
                                                                <option value="{{ $eye->value }}" {{ ($item['eye'] ?? '') === $eye->value ? 'selected' : '' }}>
                                                                    {{ $eye->label() }}
                                                                </option>
                                                            @endforeach
                                                        </select>
                                                    @else
                                                        @if($item['eye'] ?? false)
                                                            @php
                                                                $eyeEnum = \App\Enums\EyeLaterality::tryFrom($item['eye']);
                                                            @endphp
                                                            @if($eyeEnum)
                                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold {{ $eyeEnum->badgeClass() }} px-1.5 py-0.5" style="font-size: 10px;">
                                                                    {{ $eyeEnum->abbreviation() }}
                                                                </span>
                                                            @else
                                                                <small class="text-slate-500" style="font-size: 10px;">{{ $item['eye'] }}</small>
                                                            @endif
                                                        @else
                                                            @if(!$isLocked)
                                                                <button type="button" 
                                                                        wire:click="editFrequency({{ $index }})"
                                                                        class="ui-button ui-button-sm ui-button-secondary py-0 px-1" style="font-size: 10px;">
                                                                    <i class="fas fa-eye"></i> Set
                                                                </button>
                                                            @else
                                                                <small class="text-slate-500 fst-italic" style="font-size: 10px;">N/A</small>
                                                            @endif
                                                        @endif
                                                    @endif
                                                </td>
                                                
                                                {{-- ⭐ FREQUENCY COLUMN --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isDrug)
                                                        <small class="text-slate-500" style="font-size: 10px;">Not applicable</small>
                                                    @elseif(!$isLocked)
                                                        <div class="flex items-center">
                                                            <select class="ui-input ui-input-sm mr-1" style="min-width: 110px;"
                                                                    wire:change="updateFrequency({{ $index }}, $event.target.value)" aria-label="How often to take {{ $item['name'] ?? 'this drug' }}">
                                                                <option value="">-- Select --</option>
                                                                @foreach(\App\Enums\ProductFrequency::options() as $value => $label)
                                                                    <option value="{{ $value }}" {{ ($item['frequency'] ?? '') === $value ? 'selected' : '' }}>
                                                                        {{ $label }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                            <button type="button" 
                                                                    wire:click="cancelFrequencyEdit"
                                                                    class="ui-button ui-button-sm ui-button-secondary py-0 px-1">
                                                                <i class="fas fa-times"></i>
                                                            </button>
                                                        </div>
                                                    @else
                                                        @if($item['frequency'] ?? false)
                                                            @php
                                                                $freqEnum = \App\Enums\ProductFrequency::tryFrom($item['frequency']);
                                                            @endphp
                                                            @if($freqEnum)
                                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold {{ $freqEnum->badgeClass() }} px-1.5 py-0.5" style="font-size: 10px;">
                                                                    {{ $freqEnum->abbreviation() }}
                                                                </span>
                                                            @else
                                                                <small class="text-slate-500" style="font-size: 10px;">{{ $item['frequency'] }}</small>
                                                            @endif
                                                        @else
                                                            @if(!$isLocked)
                                                                <button type="button" 
                                                                        wire:click="editFrequency({{ $index }})"
                                                                        class="ui-button ui-button-sm ui-button-secondary py-0 px-1" style="font-size: 10px;">
                                                                    <i class="fas fa-plus-circle"></i> Set
                                                                </button>
                                                            @else
                                                                <small class="text-slate-500 fst-italic" style="font-size: 10px;">Not set</small>
                                                            @endif
                                                        @endif
                                                    @endif
                                                </td>

                                                {{-- TREATMENT DURATION --}}
                                                <td class="py-1 px-1 align-middle">
                                                    @if(!$isDrug)
                                                        <small class="text-slate-500" style="font-size: 10px;">Not applicable</small>
                                                    @elseif($isLocked)
                                                        <small class="text-slate-500" style="font-size: 10px;">
                                                            {{ ($item['duration_unit'] ?? null) === 'until_finished'
                                                                ? 'Until finished'
                                                                : (($item['duration_value'] ?? null) ? $item['duration_value'].' '.($item['duration_unit'] ?? 'days') : 'Not set') }}
                                                        </small>
                                                    @else
                                                        <div class="flex items-center" style="gap: 3px;">
                                                            @if(($item['duration_unit'] ?? 'days') !== 'until_finished')
                                                                <input type="number" min="1"
                                                                    wire:model.blur="productsList.{{ $index }}.duration_value" aria-label="How long to take {{ $item['name'] ?? 'it' }}"
                                                                    class="ui-input ui-input-sm text-center"
                                                                    style="width: 48px;">
                                                            @endif
                                                            <select wire:model.live="productsList.{{ $index }}.duration_unit" aria-label="Duration unit"
                                                                class="ui-input ui-input-sm"
                                                                style="min-width: 84px;">
                                                                <option value="days">Days</option>
                                                                <option value="weeks">Weeks</option>
                                                                <option value="months">Months</option>
                                                                <option value="until_finished">Until finished</option>
                                                            </select>
                                                        </div>
                                                    @endif
                                                </td>
                                                
                                                @if($showPrices)
                                                <td class="py-1 px-1 align-middle"><small class="font-semibold" style="font-size: 11px;">{{ currency() }} {{ number_format($item['price'], 2) }}</small></td>
                                                @endif
                                                <td class="py-1 px-1 align-middle">
                                                    @if($isOthers && ! $isSettled)
                                                        @if($showPrices)<strong class="text-teal-700 font-semibold" style="font-size: 12px;">{{ currency() }} {{ number_format($billableLineTotal, 2) }}</strong>@endif
                                                        <small class="block text-slate-500" style="font-size: 9px;" title="Only the doctor who prescribed it can change or remove it">Another doctor's</small>
                                                    @elseif($isLocked)
                                                        @if($isRefunded)
                                                            <span class="inline-flex items-center rounded text-xs font-semibold bg-red-100 text-red-800 px-1.5 py-0.5" style="font-size: 9px;"><i class="fas fa-undo"></i> Refunded</span>
                                                        @elseif($isDispensed)
                                                            <span class="inline-flex items-center rounded text-xs font-semibold bg-green-100 text-green-800 px-1.5 py-0.5" style="font-size: 9px;"><i class="fas fa-check-circle"></i> Paid / Dispensed</span>
                                                        @elseif($isPurchased)
                                                            <span class="inline-flex items-center rounded text-xs font-semibold bg-sky-100 text-sky-800 px-1.5 py-0.5" style="font-size: 9px;"><i class="fas fa-pause-circle"></i> On Hold</span>
                                                        @endif
                                                        @if($showPrices)<small class="block text-slate-500" style="font-size: 9px;">({{ currency() }} {{ number_format($item['total'] ?? 0, 2) }})</small>@endif
                                                    @elseif($showPrices)
                                                        <strong class="text-teal-700 font-semibold" style="font-size: 12px;">{{ currency() }} {{ number_format($billableLineTotal, 2) }}</strong>
                                                    @else
                                                        <small class="text-slate-500" style="font-size: 10px;">To pay at the front desk</small>
                                                    @endif
                                                </td>
                                                
                                                {{-- ACTION --}}
                                                <td class="text-center py-1 px-1 align-middle">
                                                    @if(!$isLocked)
                                                        <button wire:click="removeProduct({{ $index }})"
                                                            class="ui-button ui-button-sm ui-button-danger py-0 px-1"
                                                            wire:confirm="Remove this product?" title="Remove item">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    @else
                                                        <i class="fas fa-lock text-slate-500" style="font-size: 11px;" title="{{ $isRefunded ? 'Refunded' : ($isDispensed ? 'Dispensed' : 'On hold') }}"></i>
                                                    @endif
                                                </td>
                                            </tr>
                                            @if($isDrug)
                                                @include('livewire.doctor.partials.drug-note-row', ['list' => 'products', 'index' => $index, 'line' => $item, 'locked' => $isLocked, 'colspan' => $showPrices ? 8 : 7])
                                            @endif
                                        @endforeach
                                    </tbody>
                                    @if($showPrices)
                                    <tfoot class="bg-slate-50 sticky-bottom" style="bottom: 0;">
                                        <tr>
                                            <th colspan="7" class="text-right py-1 align-middle" style="font-size: 11px;">New Prescription Total:</th>
                                            <th colspan="2" class="py-1 align-middle">
                                                <strong class="text-green-700 font-semibold" style="font-size: 13px;">
                                                    {{ currency() }} {{ number_format($this->calculateTotal(), 2) }}
                                                </strong>
                                            </th>
                                        </tr>
                                    </tfoot>
                                    @endif
                                </table>
                            </div>
                        @elseif(empty($outsideDrugs))
                            <div class="text-center py-4">
                                <i class="fas fa-prescription-bottle fa-2x text-slate-500 mb-2"></i>
                                <h6 class="text-slate-500 mb-1" style="font-size: 13px;">No prescription items yet</h6>
                                <p class="text-slate-500 mb-0" style="font-size: 11px;">Search for products on the left and click to add</p>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Drugs for the patient to buy at a pharmacy: not billed, not taken from stock (OutsidePrescription). --}}
                @if(count($outsideDrugs) > 0)
                    <div class="ui-panel mt-2">
                        <div class="ui-section-heading">
                            <h6 class="mb-0 font-semibold">
                                <i class="fas fa-store"></i> To buy at a pharmacy
                                <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800 ml-2">{{ count($outsideDrugs) }}</span>
                            </h6>
                            <small class="text-slate-500">Printed on the prescription slip. Not billed here.</small>
                        </div>
                        <div class="ui-table-wrap">
                            <table class="ui-table ui-table-sm mb-0" style="font-size: 12px;">
                                <thead>
                                    <tr>
                                        <th width="3%" class="py-1">#</th>
                                        <th width="32%" class="py-1">Drug</th>
                                        <th width="18%" class="py-1">Eye</th>
                                        <th width="22%" class="py-1">Frequency</th>
                                        <th width="20%" class="py-1">Duration</th>
                                        <th width="5%" class="py-1 text-center"><span class="sr-only">Remove</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($outsideDrugs as $index => $drug)
                                        <tr wire:key="outside-drug-{{ $drug['id'] ?? 'new-' . $index }}-{{ $index }}">
                                            <td class="text-center py-1 px-1 align-middle">{{ $index + 1 }}</td>
                                            <td class="py-1 px-2 align-middle">
                                                <strong class="block" style="font-size: 12px; line-height: 1.1;">{{ $drug['name'] }}</strong>
                                                <span class="inline-flex items-center rounded px-1.5 py-0.5 font-semibold bg-amber-50 text-amber-800" style="font-size: 9px;">{{ $drug['product_id'] ? 'Out of stock' : 'Not stocked' }} · buy outside</span>
                                            </td>
                                            <td class="py-1 px-1 align-middle">
                                                @php $outsideForm = \App\Support\Clinical\DrugCourse::form($drug); @endphp
                                                @if(\App\Enums\DosageForm::eyeMode($outsideForm) === 'none')
                                                    <small class="text-slate-600" style="font-size: 10px;">{{ $outsideForm->route() }}</small>
                                                @else
                                                <select wire:model="outsideDrugs.{{ $index }}.eye" class="ui-input ui-input-sm" style="min-width: 112px;" aria-label="Which eye for {{ $drug['name'] }}">
                                                    <option value="">Not for the eye</option>
                                                    @foreach(\App\Enums\EyeLaterality::cases() as $eye)
                                                        <option value="{{ $eye->value }}">{{ $eye->label() }}</option>
                                                    @endforeach
                                                </select>
                                                @endif
                                            </td>
                                            <td class="py-1 px-1 align-middle">
                                                <select wire:model="outsideDrugs.{{ $index }}.frequency" class="ui-input ui-input-sm" style="min-width: 110px;" aria-label="How often to take {{ $drug['name'] }}">
                                                    <option value="">-- Select --</option>
                                                    @foreach(\App\Enums\ProductFrequency::options() as $value => $label)
                                                        <option value="{{ $value }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td class="py-1 px-1 align-middle">
                                                <div class="flex items-center" style="gap: 3px;">
                                                    @if(($drug['duration_unit'] ?? 'days') !== 'until_finished')
                                                        <input type="number" min="1" max="999" wire:model.blur="outsideDrugs.{{ $index }}.duration_value"
                                                            class="ui-input ui-input-sm text-center" style="width: 48px;" aria-label="How long to take {{ $drug['name'] }}">
                                                    @endif
                                                    <select wire:model.live="outsideDrugs.{{ $index }}.duration_unit" class="ui-input ui-input-sm" style="min-width: 84px;" aria-label="Duration unit">
                                                        <option value="days">Days</option>
                                                        <option value="weeks">Weeks</option>
                                                        <option value="months">Months</option>
                                                        <option value="until_finished">Until finished</option>
                                                    </select>
                                                </div>
                                            </td>
                                            <td class="text-center py-1 px-1 align-middle">
                                                @if(filled($drug['prescribed_by'] ?? null) && (int) $drug['prescribed_by'] !== (int) auth()->id())
                                                    <span class="text-xs text-slate-500" title="Only the doctor who prescribed it can remove it">Another doctor's</span>
                                                @else
                                                <button type="button" wire:click="removeOutsideDrug({{ $index }})" class="ui-button ui-button-sm ui-button-danger py-0 px-1" title="Remove {{ $drug['name'] }}" aria-label="Remove {{ $drug['name'] }}">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                                @endif
                                            </td>
                                        </tr>
                                        @include('livewire.doctor.partials.drug-note-row', ['list' => 'outside', 'index' => $index, 'line' => $drug, 'locked' => false, 'colspan' => 5])
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Compact Action Buttons --}}
                @if(count($productsList) > 0 || count($outsideDrugs) > 0)
                    <div class="mt-2 flex justify-between items-center gap-2 bg-white p-2 border border-slate-200 rounded-md shadow-xs">
                        <button wire:click="clearPrescription" wire:confirm="Clear all prescription items?"
                            class="ui-button ui-button-sm ui-button-danger font-semibold">
                            <i class="fas fa-trash mr-1"></i> Clear Unsaved Items
                        </button>
                        @if($consultationID && collect($outsideDrugs)->contains(fn ($d) => !empty($d['id'])))
                            <a href="{{ route('doctor.prescription.print', $consultationID) }}" target="_blank" rel="noopener"
                                class="ui-button ui-button-sm ui-button-secondary ml-auto">
                                <i class="fas fa-print mr-1"></i> Print slip
                            </a>
                        @endif
                        <button wire:click="savePrescription" class="ui-button ui-button-sm ui-button-primary px-6 font-semibold shadow-xs"
                            wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="savePrescription">
                                <i class="fas fa-paper-plane mr-1"></i> Save &amp; Send to Pharmacy / Cashier
                            </span>
                            <span wire:loading wire:target="savePrescription">
                                <i class="fas fa-spinner fa-spin mr-1"></i> Saving...
                            </span>
                        </button>
                    </div>
                @endif
            </div>
        </div>
        @include('livewire.doctor.partials.previous-medications')

        {{-- The rest of the plan (9 Dec 2026): moved here from the Consultation tab, so it stays open after the consultation locks. --}}
        <div class="mg-plan-grid">
            <div class="mg-plan-col">
                {{-- Management note: what the patient was told, printed on the visit card --}}
                <div class="ui-panel mb-4" data-tour="mg-note">
                    <div class="ui-section-heading">
                        <h6 class="mb-0 font-semibold"><i class="fas fa-comment-medical text-teal-700"></i> Management note</h6>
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
                            <div class="flex items-center justify-between mt-2 gap-2">
                                <small class="text-slate-500">Printed on the visit card.</small>
                                <button type="button" wire:click="saveManagementNote" wire:loading.attr="disabled" wire:target="saveManagementNote" class="ui-button ui-button-sm ui-button-primary">
                                    <i class="fas fa-save"></i> Save note
                                </button>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Investigations and referral --}}
                <div data-tour="mg-referral">
                {{-- Diagnostic Scans add-on: order scans; they wait at the Scan Desk to be paid --}}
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
            </div>

            {{-- Follow-up and recall --}}
            <div class="mg-plan-col" data-tour="mg-followup">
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

                {{-- Next routine eye exam: the recall SMS goes out ahead of it (when the clinic switches it on) --}}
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
                <div class="border-t border-slate-200 pt-4" x-data="{showAppointment:@js($showAppointmentSection)}">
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

        {{-- End of the visit --}}
        @if($consultationID)
            <div class="mg-finish" data-tour="mg-finish">
                <span class="text-sm text-slate-600"><i class="fas fa-check-circle text-green-700"></i> Prescription, follow-up and note done?</span>
                <button type="button" wire:click="finishVisit" class="ui-button ui-button-sm ui-button-primary">
                    {{ ($canDocuments ?? false) ? 'Finish: Clinical Documents' : 'Finish visit' }} <i class="fas fa-arrow-right ml-1"></i>
                </button>
            </div>
        @endif
    </div>
@endif


            {{-- TAB 4: REFRACTION --}}
            @if($activeTab === 'refraction')
                <div class="tab-content-wrapper">
                    <div class="flex justify-between items-center mb-6">
                        <h5 class="mb-0 text-teal-700 font-semibold">
                            <i class="fas fa-glasses"></i> Refraction Details
                        </h5>
                        <button wire:click="cancelAndGoBack" class="ui-button ui-button-secondary">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                    </div>

                    @if(!$consultationID)
                        <div class="rounded-lg border px-3 py-2 text-sm border-sky-200 bg-sky-50 text-sky-900">
                            <i class="fas fa-info-circle"></i>
                            <strong>Tip:</strong> Select a consultation from history to load or save refraction data.
                        </div>
                    @else
                        {{-- Said before anything is typed (PatientRecordsComponent::getRefractionModeProperty). --}}
                        @php($refractionMode = $this->refractionMode)
                        @if($refractionMode === 'locked')
                            <div class="mb-3 rounded-lg border px-3 py-2 text-sm border-amber-200 bg-amber-50 text-amber-900" role="status">
                                <i class="fas fa-lock mr-1" aria-hidden="true"></i>
                                <strong>View only.</strong> The glasses made from this refraction have been sent to the lab, so it can no longer be changed. Use a clinical addendum for later findings.
                            </div>
                        @elseif($refractionMode === 'correction')
                            <div class="mb-3 rounded-lg border px-3 py-2 text-sm border-amber-200 bg-amber-50 text-amber-900" role="status">
                                <i class="fas fa-pen mr-1" aria-hidden="true"></i>
                                <strong>Changes are saved as a correction.</strong> {{ $this->refractionAuthorLine }}
                                Give the reason below; the earlier values are kept in the history.
                            </div>
                        @endif
                    @endif

                    <form wire:submit="saveRefraction" novalidate>
                        @include('livewire.doctor.partials.structured-refraction-fields')

                        @if($consultationID && ($refractionMode ?? null) === 'correction')
                            <div class="mb-3">
                                <label for="refraction-correction-reason" class="mb-1 block text-sm font-semibold text-slate-700">Reason for the correction <span class="text-red-600">*</span></label>
                                <textarea id="refraction-correction-reason" wire:model="refractionCorrectionReason" rows="2" maxlength="1000"
                                    class="ui-input {{ $errors->has('refractionCorrectionReason') ? 'border-red-500' : '' }}"
                                    placeholder="OD cylinder entered as -0.50, measured -0.75"></textarea>
                                @error('refractionCorrectionReason')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                            </div>
                        @endif

                        @if($errors->any())
                            <div class="rounded-lg border px-3 py-2 text-sm border-red-200 bg-red-50 text-red-800" role="alert">
                                <strong>Refraction was not saved. Please correct:</strong>
                                <ul class="mb-0">
                                    @foreach($errors->all() as $message)
                                        <li>{{ $message }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        <div class="text-right">
                            @if($consultationID)
                                <button type="button" wire:click="resetRefractionChanges"
                                    class="ui-button ui-button-secondary px-6"
                                    wire:confirm="Discard unsaved refraction changes and reload the saved values?">
                                    <i class="fas fa-undo"></i> Reset Changes
                                </button>
                            @endif
                            <button type="button" wire:click="cancelAndGoBack" class="ui-button ui-button-secondary px-6">
                                <i class="fas fa-times"></i> Cancel
                            </button>
                            @if($consultationID)
                                {{-- On to the plan; for a drug-only visit with no refraction to record. --}}
                                <button type="button" wire:click="switchTab('prescription')" data-tour="rf-skip" class="ui-button ui-button-secondary px-6">
                                    {{ ($refractionMode ?? null) === 'new' ? 'No refraction today' : 'Next' }}: Management <i class="fas fa-arrow-right ml-1"></i>
                                </button>
                            @endif
                            @if($consultationID && ($refractionMode ?? null) === 'locked')
                                <span class="ml-2 inline-flex items-center text-sm text-amber-800"><i class="fas fa-lock mr-1" aria-hidden="true"></i> Refraction locked</span>
                            @elseif($consultationID)
                                <button type="submit" class="ui-button ui-button-primary px-12" wire:loading.attr="disabled" wire:target="saveRefraction">
                                    <span wire:loading.remove wire:target="saveRefraction"><i class="fas fa-save"></i> {{ ($refractionMode ?? null) === 'correction' ? 'Save correction' : 'Save Refraction' }}</span>
                                    <span wire:loading wire:target="saveRefraction"><i class="fas fa-spinner fa-spin"></i> Saving...</span>
                                </button>
                            @else
                                <button type="button" disabled class="ui-button ui-button-secondary px-12" title="Select a consultation first">
                                    <i class="fas fa-save"></i> Save Refraction
                                </button>
                            @endif
                        </div>
                    </form>

                    {{-- Earlier corrections of this refraction (RefractionCorrection), newest first. --}}
                    @if($consultationID && ($corrections = $this->refractionCorrections)->isNotEmpty())
                        <div class="ui-panel mt-4" aria-labelledby="refraction-corrections-title">
                            <div class="ui-section-heading">
                                <h6 class="mb-0 font-semibold" id="refraction-corrections-title"><i class="fas fa-history"></i> Correction history</h6>
                                <small class="text-slate-500">{{ $this->refractionAuthorLine }}</small>
                            </div>
                            <ul class="divide-y divide-slate-100">
                                @foreach($corrections as $correction)
                                    <li class="px-5 py-3 text-sm" wire:key="refraction-correction-{{ $correction->id }}">
                                        <div class="font-semibold text-slate-800">{{ $correction->created_at->format('d M Y, h:i A') }} · {{ $correction->user?->name ?? 'Former staff member' }}</div>
                                        <div class="text-slate-700">Reason: {{ $correction->reason }}</div>
                                        <div class="text-slate-500">{{ implode(' · ', $correction->changes()) }}</div>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            @endif

            {{-- TAB 5: BILLS --}}
            @if($activeTab === 'bills')
                <div class="tab-content-wrapper">
                    <div class="flex justify-between items-center mb-4">
                        <div>
                            <h5 class="mb-1 text-teal-700 font-semibold">
                                <i class="fas fa-file-medical"></i> Clinical Documents
                            </h5>
                            <small class="text-slate-500">Upload and review fundus photos, OCT, visual fields, referral letters, and reports.</small>
                        </div>
                        <span class="inline-flex items-center rounded text-xs font-semibold bg-slate-100 text-slate-700 px-4 py-2">{{ $patientDocumentCount }} files</span>
                    </div>

                    <div class="flex flex-wrap -mx-2">
                        {{-- Uploading needs Feature::CLINICAL_DOCUMENTS; scans from before a downgrade stay viewable --}}
                        @if($canDocuments)
                        <div class="w-full lg:w-5/12 px-2 mb-4">
                            <div class="ui-panel h-full">
                                <div class="ui-section-heading">
                                    <h6 class="mb-0 font-semibold">
                                        <i class="fas fa-paperclip text-teal-700"></i> Attach Clinical Document 
                                    </h6>
                                </div>
                                <div class="p-5">
                                    <form wire:submit="uploadPatientDocument">
                                        <div class="flex flex-wrap -mx-2">
                                            <div class="w-full md:w-6/12 px-2 mb-4">
                                                <label for="patient-reco-documenttype" class="font-semibold text-sm">Document Type</label>
                                                <select id="patient-reco-documenttype" wire:model.live="documentType" class="ui-input ui-input-sm">
                                                    <option value="fundus_photo">Fundus Photo</option>
                                                    <option value="oct">OCT</option>
                                                    <option value="visual_field">Visual Field</option>
                                                    <option value="referral_letter">Referral Letter</option>
                                                    <option value="other">Other</option>
                                                </select>
                                                @error('documentType') <small class="text-red-700">{{ $message }}</small> @enderror
                                            </div>
                                            <div class="w-full md:w-6/12 px-2 mb-4">
                                                <label for="patient-reco-documentconsultationid" class="font-semibold text-sm">Visit</label>
                                                <select id="patient-reco-documentconsultationid" wire:model.live="documentConsultationId" class="ui-input ui-input-sm">
                                                    <option value="">General patient file</option>
                                                    @foreach($documentVisits as $record)
                                                        <option value="{{ $record->id }}">{{ $record->created_at->format('d M Y') }}{{ (int) $record->id === (int) $consultationID ? ' (this visit)' : '' }}</option>
                                                    @endforeach
                                                </select>
                                                @error('documentConsultationId') <small class="text-red-700">{{ $message }}</small> @enderror
                                            </div>
                                        </div>

                                        <div class="mb-4">
                                            <label for="patient-reco-documenttitle" class="font-semibold text-sm">Title</label>
                                            <input id="patient-reco-documenttitle" type="text" wire:model="documentTitle" class="ui-input ui-input-sm"
                                                placeholder="e.g. Left eye OCT macula">
                                            @error('documentTitle') <small class="text-red-700">{{ $message }}</small> @enderror
                                        </div>

                                        <div class="mb-4">
                                            <label for="patient-reco-documentfiles" class="font-semibold text-sm">File</label>
                                            <input id="patient-reco-documentfiles" type="file" data-max-kb="{{ \App\Support\UploadLimits::CLINIC_KB }}"
                                                wire:model.live="documentFiles"
                                                wire:key="patient-document-upload-{{ $documentUploadKey }}"
                                                class="ui-input ui-input-sm"
                                                accept=".jpg,.jpeg,.png,.pdf,.doc,.docx"
                                                multiple>
                                            <small class="text-slate-500">Select one or more JPG, PNG, PDF, DOC, DOCX files. Max {{ \App\Support\UploadLimits::label() }} each, 10 files per upload.</small>
                                            @error('documentFiles') <div><small class="text-red-700">{{ $message }}</small></div> @enderror
                                            @error('documentFiles.*') <div><small class="text-red-700">{{ $message }}</small></div> @enderror
                                        </div>

                                        <div class="mb-4">
                                            <label for="patient-reco-documentnotes" class="font-semibold text-sm">Notes</label>
                                            <textarea id="patient-reco-documentnotes" wire:model="documentNotes" class="ui-input ui-input-sm" rows="2"></textarea>
                                            @error('documentNotes') <small class="text-red-700">{{ $message }}</small> @enderror
                                        </div>

                                        <button type="submit" class="ui-button ui-button-primary ui-button-sm"
                                            wire:loading.attr="disabled" wire:target="uploadPatientDocument,documentFiles">
                                            <span wire:loading.remove wire:target="uploadPatientDocument,documentFiles">
                                                <i class="fas fa-upload"></i> Upload
                                            </span>
                                            <span wire:loading wire:target="uploadPatientDocument,documentFiles">
                                                <i class="fas fa-spinner fa-spin"></i> Uploading
                                            </span>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        @endif

                        <div class="w-full lg:w-7/12 px-2 mb-4">
                            <div class="ui-panel h-full">
                                <div class="ui-section-heading">
                                    <h6 class="mb-0 font-semibold">
                                        <i class="fas fa-folder-open text-green-700"></i> Attached Images & Documents
                                    </h6>
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700">{{ $patientDocumentCount }}</span>
                                </div>
                                <div class="">
                                    <div class="ui-table-wrap">
                                        <table class="ui-table ui-table-sm mb-0">
                                            <thead class="">
                                                <tr>
                                                    <th>Type</th>
                                                    <th>Title</th>
                                                    <th>Visit</th>
                                                    <th>Uploaded</th>
                                                    <th class="text-center">Action</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($patientDocuments as $document)
                                                    <tr>
                                                        <td><span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-sky-100 text-sky-800">{{ ucwords(str_replace('_', ' ', $document->document_type)) }}</span></td>
                                                        <td>
                                                            <a href="{{ $document->url }}" target="_blank" class="font-semibold">
                                                                {{ $document->title }}
                                                            </a>
                                                            <small class="block text-slate-500">{{ $document->original_name }}</small>
                                                        </td>
                                                        <td>
                                                            {{ optional($document->consultation)->created_at ? $document->consultation->created_at->format('d M Y') : 'General' }}
                                                        </td>
                                                        <td>
                                                            <small>{{ $document->created_at->format('d M Y') }}</small>
                                                            <small class="block text-slate-500">{{ $document->uploadedBy->name ?? 'System' }}</small>
                                                        </td>
                                                        <td class="text-center">
                                                            <a href="{{ $document->url }}" target="_blank" class="ui-button ui-button-sm ui-button-secondary">
                                                                <i class="fas fa-eye"></i>
                                                            </a>
                                                            @if(\App\Support\Access\Access::can('records.delete'))
                                                                <button wire:click="deletePatientDocument({{ $document->id }})"
                                                                    wire:confirm="Delete this document?"
                                                                    class="ui-button ui-button-sm ui-button-danger">
                                                                    <i class="fas fa-trash"></i>
                                                                </button>
                                                            @else
                                                                <button type="button" class="ui-button ui-button-sm ui-button-secondary" disabled
                                                                    title="Only the Owner can delete uploads">
                                                                    <i class="fas fa-lock"></i>
                                                                </button>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="5" class="text-center text-slate-500 py-6">
                                                            No attached documents yet.
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                                @if($patientDocuments->hasPages())
                                    <div class="border-t border-slate-200 px-4 bg-white py-2">{{ $patientDocuments->links() }}</div>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>


{{-- Modern EMR Design System --}}

</div>
