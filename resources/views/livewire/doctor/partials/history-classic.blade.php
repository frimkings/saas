{{-- The Previous Visits layout before the 10 Dec 2026 redesign, kept for clinics that tick "Use the classic Previous Visits layout" in Settings → Prescribing. --}}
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
@include('livewire.doctor.partials.history-charts')
@include('livewire.doctor.partials.history-refraction-table')
@include('livewire.doctor.partials.history-risk-flags')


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
