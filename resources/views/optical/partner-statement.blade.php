@php $settings = \App\Models\Setting::getSettings(); @endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Statement · {{ $partner->name }}</title>
    @include('optical.thermal.head')
</head>
<body>
    <div class="no-print"><span class="small">80mm thermal</span><button type="button" onclick="window.print()">Print</button></div>
    <div class="center">
        <div class="clinic-name">{{ $settings->clinic_name ?? '' }}</div>
        @if(!empty($settings->clinic_address))<div class="small">{{ $settings->clinic_address }}</div>@endif
        @if(!empty($settings->clinic_contact))<div class="small">Tel: {{ $settings->clinic_contact }}</div>@endif
        <div class="divider"></div>
        <div class="doc-title">Statement of account</div>
        <div class="small">{{ $fromDate->format('d M Y') }} – {{ $toDate->format('d M Y') }}</div>
    </div>
    <div class="divider"></div>
    <div class="label">To</div>
    <div class="big wrap">{{ $partner->name }}</div>
    @if($partner->contact_person)<div class="small">{{ $partner->contact_person }}</div>@endif
    @if($partner->address)<div class="small wrap">{{ $partner->address }}</div>@endif
    <div class="divider"></div>

    {{-- One line per entry: date and details, then charged / paid and the running balance under it. --}}
    <div class="money-row"><span class="left">{{ $fromDate->format('d M Y') }} Opening</span><span class="right">{{ number_format($statement['opening'], 2) }}</span></div>
    @forelse($statement['lines'] as $line)
        <div class="section" style="border-top:1px dashed #000;padding-top:3px">
            <div class="small wrap">{{ $line['date']->format('d M Y') }} · {{ $line['description'] }}</div>
            <div class="money-row"><span class="left">{{ $line['type'] === 'payment' ? 'Paid' : 'Charged' }} {{ $line['type'] === 'payment' ? '−' : '' }}{{ number_format($line['amount'], 2) }}</span><span class="right">Bal {{ number_format($line['balance'], 2) }}</span></div>
        </div>
    @empty
        <div class="small center" style="margin:6px 0">No jobs or payments in this period.</div>
    @endforelse
    <div class="strong-divider"></div>
    <div class="money-row"><span class="left">Charged</span><span class="right">{{ number_format($statement['charges'], 2) }}</span></div>
    <div class="money-row"><span class="left">Paid</span><span class="right">{{ number_format($statement['payments'], 2) }}</span></div>
    <div class="money-row grand-total"><span class="left">Closing {{ $toDate->format('d M') }}</span><span class="right">{{ currency() }} {{ number_format($statement['closing'], 2) }}</span></div>
    <div class="divider"></div>

    <div class="label">Balance due today</div>
    <div class="status-box">{{ currency() }} {{ number_format($balance, 2) }}</div>
    @foreach(\App\Services\OpticalPartnerAccountService::AGING as $key => $label)
        <div class="money-row"><span class="left">{{ $label }}</span><span class="right">{{ number_format($aging[$key], 2) }}</span></div>
    @endforeach
    <div class="divider"></div>
    <div class="footer">Printed {{ now()->format('d M Y h:i A') }}@if(auth()->user()) by {{ auth()->user()->name }}@endif</div>
</body>
</html>
