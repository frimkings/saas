{{-- Redesigned patient folder (Dec 2026): who the patient is and what matters clinically, at a glance.
     The classic header is partials/folder-classic/header; "Classic layout" in the ••• menu switches. --}}
@php
    $hasUnusedClearance = \App\Models\CashierPatientClearance::where('patient_id', $patient->id)
        ->where('payment_status', 'Paid')->where('doctor_status', false)->exists();
    $payState = $hasUnusedClearance ? ['ok', 'fa-circle-check', 'Paid for today']
        : ($clearance && $clearance->payment_status === 'Paid' ? ['used', 'fa-check-double', "Today's visit used"]
        : ($clearance ? ['warn', 'fa-exclamation-triangle', 'Not paid yet'] : ['danger', 'fa-times-circle', 'No service request']));
    $age = $patient->dob ? \Carbon\Carbon::parse($patient->dob)->age : null;
    $lastVisit = $folderFacts['lastVisit'] ?? null;
@endphp
<div class="fx-header" data-tour="px-header">
    <div class="fx-header__inner">
        <div class="fx-avatar">{{ strtoupper(substr($patient->name, 0, 1)) }}</div>

        <div class="fx-who">
            <div class="fx-name">{{ $patient->name }}</div>
            <div class="fx-sub">
                @if($patient->gender)<span>{{ $patient->gender }}@if($age !== null), {{ $age }}@endif</span>
                @elseif($age !== null)<span>{{ $age }} yrs</span>@endif
                <span class="fx-dot">·</span><span class="fx-id">{{ $patient->pxnumber }}</span>
                @if(filled($patient->occupation))<span class="fx-dot">·</span><span>{{ $patient->occupation }}</span>@endif
                <x-insurance-badge :patient="$patient" width="7.5rem" />
            </div>
        </div>

        <div class="fx-facts">
            <div class="fx-fact">
                <div class="fx-fact__k">Main diagnosis</div>
                <div class="fx-fact__v">
                    @if(!empty($folderFacts['diagnoses']))
                        {{ implode(', ', $folderFacts['diagnoses']) }}@if(($folderFacts['moreDiagnoses'] ?? 0) > 0) <small>+{{ $folderFacts['moreDiagnoses'] }}</small>@endif
                    @else <span class="fx-muted">None yet</span>@endif
                </div>
            </div>
            <div class="fx-fact">
                <div class="fx-fact__k">Last visit</div>
                <div class="fx-fact__v">
                    @if($lastVisit){{ $lastVisit->created_at->format('j M Y') }} <small>· {{ $lastVisit->created_at->diffForHumans(null, true, true) }} ago</small>
                    @else <span class="fx-muted">First visit</span>@endif
                </div>
            </div>
            <div class="fx-fact">
                <div class="fx-fact__k">Visits</div>
                <div class="fx-fact__v">{{ $consultationCount }}</div>
            </div>
            @if($canAppointments)
            <div class="fx-fact">
                <div class="fx-fact__k">Next appointment</div>
                <div class="fx-fact__v">
                    @if($upcomingAppointment){{ $upcomingAppointment->scheduled_at->format('j M Y') }}@if($upcomingAppointment->title) <small>· {{ Str::limit($upcomingAppointment->title, 28) }}</small>@endif
                    @else <span class="fx-muted">None booked</span>@endif
                </div>
            </div>
            @endif
        </div>

        <div class="fx-actions" data-tour="px-actions">
            <span class="fx-pay fx-pay--{{ $payState[0] }}"><i class="fas {{ $payState[1] }}"></i> {{ $payState[2] }}</span>
            @if($this->canStartConsultation)
                <button wire:click="startNewConsultation" class="ui-button ui-button-sm ui-button-primary"><i class="fas fa-plus"></i> New visit</button>
            @endif
            @if($consultationID && \App\Services\LicenseService::has(\App\Support\Feature::REFERRALS))
                <a href="{{ route('doctor.referrals', ['consultation' => $consultationID]) }}" class="ui-button ui-button-sm ui-button-secondary" title="Write a referral letter from this visit">
                    <i class="fas fa-paper-plane"></i> Refer
                </a>
            @endif
            <div class="fx-menu" x-data="{open:false}" @click.outside="open=false" @keydown.escape.window="open=false">
                <button type="button" class="ui-button ui-button-sm ui-button-secondary" @click="open=!open" :aria-expanded="open" aria-haspopup="true" title="More" data-tour="folder-menu">
                    <i class="fas fa-ellipsis-h"></i><span class="sr-only">More</span>
                </button>
                <div class="fx-menu__list" x-show="open" x-cloak x-transition.opacity role="menu">
                    @if($canClinicalPdfs)
                        @if($clearance)
                            <a role="menuitem" href="{{ route('doctor.medical-record.pdf', ['patient' => $patient, 'clearance' => $clearance]) }}"><i class="fas fa-file-pdf"></i> Medical record PDF</a>
                        @else
                            <span role="menuitem" class="is-disabled" title="No clearance available"><i class="fas fa-file-pdf"></i> Medical record PDF</span>
                        @endif
                    @endif
                    <a role="menuitem" href="{{ route('doctor.patient-timeline', $patient) }}"><i class="fas fa-stream"></i> Clinical timeline</a>
                    <button type="button" role="menuitem" wire:click="toggleClassicFolder" @click="open=false" data-tour="folder-classic-switch">
                        <i class="fas fa-columns"></i> Classic layout <small>switch to the earlier screens</small>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @if(\App\Support\Clinical\PatientAlerts::enabled())
        {{-- Allergies, drug resistance, chronic conditions: a blinking bar on every tab, pop-up once per visit. --}}
        @livewire('patient.patient-alerts-component', ['patientId' => $patient->id, 'mode' => 'bar'], key('patient-alerts-bar-'.$patient->id))
    @endif
</div>
