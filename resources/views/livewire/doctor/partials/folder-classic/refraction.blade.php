{{-- Classic patient folder: Refraction tab. --}}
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
