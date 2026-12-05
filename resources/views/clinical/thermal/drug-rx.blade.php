{{--
    Front desk drug prescription on 80mm thermal paper, laid out like the optical job card and the POS receipt
    (cashier/partials/thermal-styles): black, bold, no logo. Only the drugs to buy at a pharmacy, no diagnosis;
    the A5 slip (pdf/prescription-slip) stays for the doctor. Needs $consultation, $outsideItems, $patient,
    $settings, $doctor, $isCopy.
--}}
@php
    $slip = \App\Support\Clinical\Slip::class;
    $lines = collect($outsideItems)->map(fn ($item) => [
        'name' => trim((string) $item->name),
        'eye' => $slip::eye($item->eye),
        'how' => \App\Support\Clinical\DrugCourse::directions($item, false),
        'total' => ($units = \App\Support\Clinical\DrugCourse::units($item)) ? $units . ' ' . \App\Support\Clinical\DrugCourse::form($item)->unitPlural() : null,
        'taper' => (bool) $item->taper,
        'note' => \App\Support\Clinical\DrugInstructions::clean($item->instructions),
    ])->values();
    $age = $patient?->dob ? \Carbon\Carbon::parse($patient->dob)->age : null;
    $doctorName = $doctor->name ?? $consultation->user->name ?? null;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Drug Rx - {{ $patient->name ?? 'Patient' }}</title>
    @include('cashier.partials.thermal-styles')
    <style>
        .patient-name { font-size: 14px; font-weight: 900; }
        .drug { margin: 6px 0; }
        .drug-name { font-size: 13px; font-weight: 900; }
        .tag { border: 2px solid #000; font-size: 11px; font-weight: 900; padding: 0 3px; margin-left: 4px; white-space: nowrap; }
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
        <div class="doc-title">Prescription</div>
        <div class="small"><strong>REF: RX-{{ $consultation->id }}</strong></div>
        <div class="small">Prescribed {{ $consultation->created_at->format('M d, Y') }}</div>
        @if($isCopy)<div class="status-box">Copy</div>@endif
    </div>
    <div class="divider"></div>

    <div class="section">
        <div class="label">Patient</div>
        <div class="patient-name">{{ $patient->name ?? '—' }}</div>
        <div class="small">ID: {{ $patient?->pxnumber ?: 'N/A' }}</div>
        <div class="small">Age / Sex: {{ $age !== null ? $age.' yrs' : '—' }} / {{ $patient?->gender ?: '—' }}</div>
        <div class="small">Allergies: Not recorded</div>
    </div>
    <div class="divider"></div>

    <div class="label">Medicines to buy at a pharmacy</div>
    @foreach($lines as $i => $line)
        <div class="drug">
            <div class="drug-name">{{ $i + 1 }}. {{ $line['name'] }}@if($line['eye'])<span class="tag">{{ $line['eye'] }}</span>@endif @if($line['taper'])<span class="tag">TAPER</span>@endif</div>
            <div>{{ $line['how'] !== '' ? ucfirst(strtolower($line['how'])) : 'As directed' }}</div>
            @if($line['total'])<div class="small">Total: {{ $line['total'] }}</div>@endif
            @if($line['note'])<div class="small muted">{{ $line['note'] }}</div>@endif
        </div>
        @if(! $loop->last)<div class="divider"></div>@endif
    @endforeach
    <div class="strong-divider"></div>

    <div class="footer">
        <div class="sign-line">{{ $doctorName ?: 'Doctor' }} · Signature / stamp</div>
        <div style="margin-top:6px"><strong>Valid until {{ $slip::drugsValidUntil($consultation->created_at)->format('M d, Y') }}</strong></div>
        <div class="divider"></div>
        <div>Printed {{ now()->format('M d, Y h:i A') }}@if(auth()->user()) by {{ auth()->user()->name }}@endif</div>
    </div>

    @include('clinical.thermal.auto-print')
</body>
</html>
