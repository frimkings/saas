{{-- Redesigned patient folder: the tabs read as the steps of a visit, each with a tick once done, and the visit picker
     says plainly whether the open visit can be edited. --}}
@php
    $ff = $folderFacts ?? [];
    $tabSteps = [
        ['history', 'fa-history', 'Previous Visits', ['count', $consultationCount]],
        ['consultation', 'fa-stethoscope', 'Consultation', [($ff['consultationSaved'] ?? false) ? 'ok' : 'todo', null]],
        ['refraction', 'fa-glasses', 'Refraction', [($ff['refractionSaved'] ?? false) ? 'ok' : 'todo', null]],
        ['prescription', 'fa-clipboard-list', 'Management', [($ff['managementItems'] ?? 0) > 0 ? 'part' : 'todo', ($ff['managementItems'] ?? 0) ?: null]],
    ];
    if ($canDocuments || $patientDocumentCount > 0) {
        $tabSteps[] = ['bills', 'fa-folder-open', 'Clinical Documents', ['count', $patientDocumentCount ?: null]];
    }
@endphp
        <div class="emr-tab-bar fx-tabbar" data-tour="emr-tabs">
            @foreach($tabSteps as $i => [$key, $icon, $label, $state])
                @if($i > 0)<span class="fx-tab-arrow" aria-hidden="true"><i class="fas fa-chevron-right"></i></span>@endif
                <button class="emr-tab {{ $activeTab === $key ? 'emr-tab--active' : '' }}" wire:click.prevent="switchTab('{{ $key }}')"
                    @if($key === 'prescription') data-tour="emr-tab-management" @endif>
                    <i class="fas {{ $icon }}"></i> {{ $label }}
                    @if($state[0] === 'ok')
                        <span class="fx-step fx-step--ok" title="Saved for this visit"><i class="fas fa-check"></i></span>
                    @elseif($state[0] === 'part' && $state[1])
                        <span class="fx-step fx-step--part" title="{{ $state[1] }} {{ Str::plural('item', $state[1]) }} on the prescription">{{ $state[1] }}</span>
                    @elseif($state[0] === 'count' && $state[1])
                        <span class="emr-tab-badge">{{ $state[1] }}</span>
                    @elseif($state[0] === 'todo' && $key !== 'history')
                        <span class="fx-step fx-step--todo" title="Not saved yet"></span>
                    @endif
                </button>
            @endforeach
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
@if($activeTab !== 'history' && $isEditMode && $consultation && $this->consultationFieldsLocked)
    {{-- An older visit: say so once, above every tab, instead of only inside the form. --}}
    <div class="fx-locked" role="status" data-tour="folder-locked">
        <i class="fas fa-lock" aria-hidden="true"></i>
        <span>You are looking at the visit of <strong>{{ $consultation->created_at->format('j M Y') }}</strong>{{ $consultation->user?->name ? ' by '.$consultation->user->name : '' }}.
            It is locked: later findings go in as a signed addendum, refraction changes as a correction with a reason.</span>
        @if($this->canStartNewVisit)
            <button type="button" wire:click="startNewConsultation" class="ui-button ui-button-sm ui-button-primary ml-auto">New visit for today</button>
        @endif
    </div>
@endif
