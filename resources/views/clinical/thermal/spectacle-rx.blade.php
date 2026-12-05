{{--
    Front desk spectacle prescription on 80mm thermal paper, laid out like the optical job card and the POS
    receipt (cashier/partials/thermal-styles): black, bold, no logo. The A5 slip (pdf/refraction-slip) stays for
    the doctor. Needs $consultation, $refraction, $patient, $settings, $isCopy.
--}}
@php
    $slip = \App\Support\Clinical\Slip::class;
    $rows = ['od' => $slip::rx($refraction, 'od'), 'os' => $slip::rx($refraction, 'os')];
    $legacy = collect($rows)->contains(fn ($r) => $r['text'] !== null);
    $age = $patient?->dob ? \Carbon\Carbon::parse($patient->dob)->age : null;
    $notes = trim((string) ($refraction->refractionnotes ?: $refraction->subjective_notes));
    $doctorName = $consultation->doctor->name ?? $consultation->user->name ?? null;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Spectacle Rx - {{ $patient->name ?? 'Patient' }}</title>
    @include('cashier.partials.thermal-styles')
    <style>
        .rx-table th, .rx-table td { text-align: center; }
        .rx-table th:first-child, .rx-table td:first-child { text-align: left; }
        .rx-table td { font-size: 12px; }
        .patient-name { font-size: 14px; font-weight: 900; }
        .sign-line { border-top: 2px solid #000; margin-top: 26px; padding-top: 3px; }
    </style>
</head>
<body>
    <div class="center">
        <div class="clinic-name">{{ $settings->clinic_name ?? config('app.name') }}</div>
        @if(!empty($settings->clinic_address))<div class="small">{{ $settings->clinic_address }}</div>@endif
        @if(!empty($settings->clinic_contact))<div class="small">Tel: {{ $settings->clinic_contact }}</div>@endif
        @if(!empty($settings->clinic_email))<div class="small">{{ $settings->clinic_email }}</div>@endif
        <div class="divider"></div>
        <div class="doc-title">Spectacle Prescription</div>
        <div class="small"><strong>REF: RF-{{ $refraction->id }}</strong></div>
        <div class="small">Examined {{ $consultation->created_at->format('M d, Y') }}</div>
        @if($isCopy)<div class="status-box">Copy</div>@endif
    </div>
    <div class="divider"></div>

    <div class="section">
        <div class="label">Patient</div>
        <div class="patient-name">{{ $patient->name ?? '—' }}</div>
        <div class="small">ID: {{ $patient?->pxnumber ?: 'N/A' }}</div>
        <div class="small">Age / Sex: {{ $age !== null ? $age.' yrs' : '—' }} / {{ $patient?->gender ?: '—' }}</div>
    </div>
    <div class="divider"></div>

    <div class="label">Prescription (Rx)</div>
    @if($legacy)
        <table class="rx-table">
            <thead><tr><th style="width:14%">EYE</th><th style="width:50%">RX</th><th style="width:18%">VA</th><th style="width:18%">ADD</th></tr></thead>
            <tbody>
                @foreach($rows as $eye => $r)
                    <tr><td>{{ strtoupper($eye) }}</td><td>{{ $r['text'] ?? '—' }}</td><td>{{ $r['va'] ?? '—' }}</td><td>{{ $r['add'] ?? '—' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @else
        <table class="rx-table">
            <thead><tr><th style="width:13%">EYE</th><th style="width:20%">SPH</th><th style="width:20%">CYL</th><th style="width:15%">AXIS</th><th style="width:16%">ADD</th><th style="width:16%">VA</th></tr></thead>
            <tbody>
                @foreach($rows as $eye => $r)
                    <tr><td>{{ strtoupper($eye) }}</td><td>{{ $r['sph'] ?? '—' }}</td><td>{{ $r['cyl'] ?? '—' }}</td><td>{{ $r['axis'] ?? '—' }}</td><td>{{ $r['add'] ?? '—' }}</td><td>{{ $r['va'] ?? '—' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if($rows['od']['near'] || $rows['os']['near'])
        <div class="row-line small"><span>NEAR VA</span><span>OD {{ $rows['od']['near'] ?? '—' }} · OS {{ $rows['os']['near'] ?? '—' }}</span></div>
    @endif
    <div class="strong-divider"></div>

    <div class="row-line"><span>PD (mm)</span><span>{{ $refraction->pd ?: '—' }}</span></div>
    <div class="row-line"><span>LENS</span><span style="text-align:right">{{ $refraction->lensType ?: '—' }}</span></div>

    @if($notes !== '')
        <div class="divider"></div>
        <div class="label">Notes for the lab</div>
        <div class="small">{{ $notes }}</div>
    @endif
    <div class="divider"></div>

    <div class="footer">
        <div class="sign-line">{{ $doctorName ?: 'Doctor' }} · Signature / stamp</div>
        <div style="margin-top:6px"><strong>Valid until {{ $slip::spectaclesValidUntil($consultation->created_at, $age)->format('M d, Y') }}</strong></div>
        <div class="divider"></div>
        <div>Printed {{ now()->format('M d, Y h:i A') }}@if(auth()->user()) by {{ auth()->user()->name }}@endif</div>
    </div>

    @include('clinical.thermal.auto-print')
</body>
</html>
