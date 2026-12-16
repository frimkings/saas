{{-- Classic patient folder: Clinical Documents tab. --}}
                <div class="tab-content-wrapper">
                    @include('livewire.scans.partials.patient-scan-orders', ['scanOrders' => $patientScanOrders])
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
