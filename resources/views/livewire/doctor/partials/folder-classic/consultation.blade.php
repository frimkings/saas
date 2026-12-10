{{-- Classic patient folder: Consultation tab. --}}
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
