{{-- Classic patient folder (before the Dec 2026 redesign): header and alerts strip. Kept for users who switch back. --}}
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
