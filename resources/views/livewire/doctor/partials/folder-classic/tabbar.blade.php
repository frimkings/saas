{{-- Classic patient folder: tab bar and visit switch. --}}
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
