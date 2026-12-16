{{-- Redesigned Clinical Documents (agreed 10 Dec 2026): is this visit finished, everything to print for it, uploads with
     type and eye (the title writes itself), and the patient's files as pictures by visit with side-by-side compare.
     Same uploads and files as the classic tab (partials/folder-classic/documents). --}}
@php
    $ff = $folderFacts ?? [];
    $visit = $consultationID ? $consultation : null;
    $pendingScans = $visit
        ? \App\Models\ScanOrder::where('consultation_id', $visit->id)->whereNull('cancelled_at')
            ->whereDoesntHave('documents')->count()
        : 0;
    $hasOutsideSaved = $visit && \App\Models\OutsidePrescription::where('consultation_id', $visit->id)->exists();
    $checks = $visit ? array_values(array_filter([
        ['Consultation', $ff['consultationSaved'] ?? false, 'consultation'],
        ['Refraction', $ff['refractionSaved'] ?? false, 'refraction'],
        [($ff['managementItems'] ?? 0) ? ($ff['managementItems'].' on the prescription') : 'Prescription', ($ff['managementItems'] ?? 0) > 0, 'prescription'],
        [$upcomingAppointment ? 'Follow-up '.$upcomingAppointment->scheduled_at->format('j M Y') : ($patient->next_exam_due_on ? 'Recall '.$patient->next_exam_due_on->format('M Y') : 'Follow-up'), (bool) ($upcomingAppointment || $patient->next_exam_due_on), 'prescription'],
        $pendingScans ? [$pendingScans.' '.Str::plural('scan', $pendingScans).' ordered, results not uploaded', false, null] : null,
    ])) : [];
    $types = ['fundus_photo' => 'Fundus photo', 'oct' => 'OCT', 'visual_field' => 'Visual field', 'topography' => 'Topography', 'referral_letter' => 'Referral / letter', 'lab_result' => 'Lab result', 'other' => 'Other'];
    $filterOf = fn ($t) => in_array($t, ['fundus_photo', 'oct', 'visual_field'], true) ? $t : 'doc';
    $docsByVisit = $patientDocuments->groupBy(fn ($d) => $d->consultation?->created_at ? $d->consultation->created_at->format('Y-m-d') : 'general');
@endphp
<div class="tab-content-wrapper fx-docs">
    {{-- 1. Is this visit finished? --}}
    @if($visit)
        <div class="fx-doc-check" data-tour="doc-checklist">
            <span class="fx-k">{{ $visit->created_at->isToday() ? "Today's visit" : 'Visit of '.$visit->created_at->format('j M Y') }}</span>
            @foreach($checks as [$label, $ok, $tab])
                @if($tab)
                    <button type="button" wire:click="switchTab('{{ $tab }}')" class="fx-doc-check__it {{ $ok ? 'is-ok' : 'is-open' }}"><i class="fas {{ $ok ? 'fa-check' : 'fa-circle-exclamation' }}"></i> {{ $label }}</button>
                @else
                    <span class="fx-doc-check__it is-open"><i class="fas fa-circle-exclamation"></i> {{ $label }}</span>
                @endif
            @endforeach
            <a href="{{ route('doctor.patient-awaiting') }}" class="ui-button ui-button-sm ui-button-primary ml-auto" data-tour="doc-finish"><i class="fas fa-flag-checkered mr-1"></i> Finish visit: next patient</a>
        </div>
    @endif

    <div class="fx-doc-grid">
        <div>
            {{-- 2. Everything to print for this visit --}}
            @if($visit)
                <div class="ui-panel mb-4" data-tour="doc-prints">
                    <div class="ui-section-heading"><h6 class="mb-0 font-semibold"><i class="fas fa-print text-teal-700 mr-1"></i> Print for this visit</h6><small class="text-slate-500">A4 / A5 as set in Settings</small></div>
                    <div class="fx-doc-prints">
                        @if($canClinicalPdfs)
                            <div class="fx-doc-print"><div><b>Visit card</b><small>A4 · findings, diagnosis, medicines, advice, next visit</small></div>
                                <a href="{{ route('doctor.visit-summary.print', $visit) }}" target="_blank" rel="noopener" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-print"></i> Print</a></div>
                        @endif
                        <div class="fx-doc-print {{ ($ff['refractionSaved'] ?? false) ? '' : 'is-off' }}"><div><b>Spectacle prescription</b><small>{{ ($ff['refractionSaved'] ?? false) ? 'A5 · final Rx, PD, lens type' : 'No refraction saved for this visit' }}</small></div>
                            @if($ff['refractionSaved'] ?? false)<a href="{{ route('refraction.print', $visit) }}" target="_blank" rel="noopener" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-print"></i> Print</a>
                            @else<button type="button" wire:click="switchTab('refraction')" class="fx-doc-link">Go to Refraction</button>@endif</div>
                        <div class="fx-doc-print {{ $hasOutsideSaved ? '' : 'is-off' }}"><div><b>Drug prescription</b><small>{{ $hasOutsideSaved ? 'A5 · drugs to buy at a pharmacy' : 'No drugs to buy at a pharmacy' }}</small></div>
                            @if($hasOutsideSaved)<a href="{{ route('doctor.prescription.print', $visit) }}" target="_blank" rel="noopener" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-print"></i> Print</a>@endif</div>
                        @if($canReferrals)
                            <div class="fx-doc-print"><div><b>Referral letter</b><small>Filled in from this visit: add where to and why</small></div>
                                <a href="{{ route('doctor.referrals', ['consultation' => $visit->id]) }}" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-pen"></i> Write</a></div>
                        @endif
                        @if($canClinicalPdfs && $clearance)
                            <div class="fx-doc-print"><div><b>Full medical record</b><small>A4 · all visits, for the patient or another clinic</small></div>
                                <a href="{{ route('doctor.medical-record.pdf', ['patient' => $patient, 'clearance' => $clearance]) }}" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-file-pdf"></i> PDF</a></div>
                        @endif
                    </div>
                </div>
            @endif

            {{-- 3. Upload: type, eye, and the title writes itself --}}
            @if($canDocuments)
                <div class="ui-panel mb-4" data-tour="doc-upload"
                    x-data="{ type: $wire.entangle('documentType'), eye: $wire.entangle('documentEye'), labels: @js($types),
                        get auto(){ return [this.labels[this.type] || 'Document', this.eye || null, @js(now()->format('j M Y'))].filter(Boolean).join(' · ') } }">
                    <div class="ui-section-heading"><h6 class="mb-0 font-semibold"><i class="fas fa-cloud-upload-alt text-teal-700 mr-1"></i> Add images or reports</h6></div>
                    <form wire:submit="uploadPatientDocument" class="p-5">
                        <div class="fx-k mb-1">Type</div>
                        <div class="fx-doc-types">
                            @foreach($types as $value => $label)
                                <button type="button" class="fx-chip" :class="type === '{{ $value }}' && 'is-on'" @click="type = '{{ $value }}'">{{ $label }}</button>
                            @endforeach
                        </div>
                        @error('documentType') <small class="text-red-700">{{ $message }}</small> @enderror
                        <div class="fx-doc-row">
                            <div>
                                <div class="fx-k mb-1">Eye</div>
                                <div class="fx-seg" role="group" aria-label="Which eye">
                                    @foreach(['OD' => 'OD', 'OS' => 'OS', 'OU' => 'Both', '' => 'n/a'] as $value => $label)
                                        <button type="button" :class="eye === '{{ $value }}' && 'is-on'" @click="eye = '{{ $value }}'">{{ $label }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <div class="flex-1">
                                <label for="fx-doc-title" class="fx-k mb-1 block">Title</label>
                                <input id="fx-doc-title" type="text" wire:model="documentTitle" class="ui-input ui-input-sm" :placeholder="auto">
                                @error('documentTitle') <small class="text-red-700">{{ $message }}</small> @enderror
                            </div>
                        </div>
                        <label class="fx-drop" for="fx-doc-files">
                            <i class="fas fa-images"></i>
                            <span><b>Choose files</b> or drop them here · on a tablet you can take a photo</span>
                            <small>JPG, PNG, PDF, DOC, DOCX · {{ \App\Support\UploadLimits::label() }} each · up to 10</small>
                            <input id="fx-doc-files" type="file" data-max-kb="{{ \App\Support\UploadLimits::CLINIC_KB }}" wire:model.live="documentFiles"
                                wire:key="patient-document-upload-{{ $documentUploadKey }}" accept=".jpg,.jpeg,.png,.pdf,.doc,.docx,image/*" multiple>
                        </label>
                        @if(!empty($documentFiles))<small class="block text-teal-700 mt-1"><i class="fas fa-paperclip"></i> {{ count($documentFiles) }} {{ Str::plural('file', count($documentFiles)) }} ready</small>@endif
                        @error('documentFiles') <div><small class="text-red-700">{{ $message }}</small></div> @enderror
                        @error('documentFiles.*') <div><small class="text-red-700">{{ $message }}</small></div> @enderror
                        <div class="fx-doc-row mt-2">
                            <select wire:model.live="documentConsultationId" class="ui-input ui-input-sm" aria-label="Which visit it goes with" style="max-width: 190px">
                                <option value="">General patient file</option>
                                @foreach($documentVisits as $record)
                                    <option value="{{ $record->id }}">{{ $record->created_at->format('d M Y') }}{{ (int) $record->id === (int) $consultationID ? ' (this visit)' : '' }}</option>
                                @endforeach
                            </select>
                            <input type="text" wire:model="documentNotes" class="ui-input ui-input-sm flex-1" placeholder="Note (optional)" aria-label="Note">
                            <button type="submit" class="ui-button ui-button-sm ui-button-primary" wire:loading.attr="disabled" wire:target="uploadPatientDocument,documentFiles">
                                <span wire:loading.remove wire:target="uploadPatientDocument,documentFiles"><i class="fas fa-upload"></i> Upload</span>
                                <span wire:loading wire:target="uploadPatientDocument,documentFiles"><i class="fas fa-spinner fa-spin"></i> Uploading</span>
                            </button>
                        </div>
                        @error('documentNotes') <small class="text-red-700">{{ $message }}</small> @enderror
                    </form>
                </div>
            @endif
        </div>

        @include('livewire.scans.partials.patient-scan-orders', ['scanOrders' => $patientScanOrders])

        {{-- 4. Files as pictures, by visit, with side-by-side compare --}}
        <div class="ui-panel mb-4 fx-gal-panel" data-tour="doc-gallery" x-data="{ filter: '', picked: [], pick(id){ if (this.picked.includes(id)) { this.picked = this.picked.filter(x => x !== id) } else { if (this.picked.length === 2) this.picked.shift(); this.picked.push(id) } } }">
            <div class="ui-section-heading">
                <h6 class="mb-0 font-semibold"><i class="fas fa-folder-open text-teal-700 mr-1"></i> Patient files <span class="fx-tag">{{ $patientDocumentCount }}</span></h6>
                <div class="fx-doc-filters">
                    <x-guide-tour page="clinic.documents" replay="tour-replay-doc" class="ui-button-sm mr-2" />
                    @foreach(['' => 'All', 'fundus_photo' => 'Fundus', 'oct' => 'OCT', 'visual_field' => 'Visual field', 'doc' => 'Letters & reports'] as $value => $label)
                        <button type="button" class="fx-chip" :class="filter === '{{ $value }}' && 'is-on'" @click="filter = '{{ $value }}'">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            @forelse($docsByVisit as $day => $docs)
                <div class="fx-gal-day">{{ $day === 'general' ? 'GENERAL PATIENT FILE' : strtoupper(\Carbon\Carbon::parse($day)->isToday() ? 'Today · '.\Carbon\Carbon::parse($day)->format('j M Y') : \Carbon\Carbon::parse($day)->format('j M Y')) }}</div>
                <div class="fx-gal">
                    @foreach($docs as $document)
                        @php $isImage = str_starts_with((string) $document->mime_type, 'image/'); @endphp
                        <div class="fx-gal-item" x-show="!filter || filter === '{{ $filterOf($document->document_type) }}'" :class="picked.includes({{ $document->id }}) && 'is-picked'" wire:key="doc-{{ $document->id }}">
                            @if($document->eye)<span class="fx-gal-eye">{{ $document->eye }}</span>@endif
                            <a href="{{ $document->url }}" target="_blank" rel="noopener" class="fx-gal-thumb" title="Open {{ $document->title }}">
                                @if($isImage)<img src="{{ $document->url }}" alt="{{ $document->title }}" loading="lazy">
                                @else<i class="fas {{ str_contains((string) $document->mime_type, 'pdf') ? 'fa-file-pdf' : 'fa-file-alt' }}"></i>@endif
                            </a>
                            <div class="fx-gal-cap">
                                <b title="{{ $document->title }}">{{ $document->title }}</b>
                                <small>{{ $types[$document->document_type] ?? ucwords(str_replace('_', ' ', $document->document_type)) }} · {{ $document->uploadedBy->name ?? 'System' }}</small>
                                <span class="fx-gal-acts">
                                    @if($isImage)<label class="fx-gal-cmp"><input type="checkbox" :checked="picked.includes({{ $document->id }})" @change="pick({{ $document->id }})"> Compare</label>@endif
                                    @if(\App\Support\Access\Access::can('records.delete'))
                                        <button type="button" wire:click="deletePatientDocument({{ $document->id }})" wire:confirm="Delete this document?" class="fx-x" title="Delete">×</button>
                                    @endif
                                </span>
                            </div>
                            <template x-if="false"><span data-src="{{ $document->url }}" data-cap="{{ $document->title }} · {{ $document->created_at->format('j M Y') }}"></span></template>
                        </div>
                    @endforeach
                </div>
            @empty
                <div class="fx-rx-empty"><i class="fas fa-images"></i> No files yet. Fundus photos, OCT scans, visual fields and letters you upload show here.</div>
            @endforelse
            @php
                $imageMap = $patientDocuments->filter(fn ($d) => str_starts_with((string) $d->mime_type, 'image/'))
                    ->mapWithKeys(fn ($d) => [$d->id => ['src' => $d->url, 'cap' => $d->title.' · '.$d->created_at->format('j M Y')]]);
            @endphp
            <div class="fx-cmp-hint" x-show="picked.length < 2"><i class="fas fa-info-circle"></i> <span x-text="picked.length ? 'Tick one more image to compare.' : 'Tick Compare on two images to see them side by side.'"></span></div>
            <div class="fx-cmp" x-show="picked.length === 2" x-cloak x-data="{ images: @js($imageMap) }">
                <template x-for="id in picked" :key="id">
                    <figure><img :src="images[id]?.src" alt=""><figcaption x-text="images[id]?.cap"></figcaption></figure>
                </template>
                <button type="button" class="fx-cmp-close" @click="picked = []">Close compare</button>
            </div>
            @if($patientDocuments->hasPages())
                <div class="border-t border-slate-200 px-4 bg-white py-2">{{ $patientDocuments->links() }}</div>
            @endif
        </div>
    </div>
</div>
