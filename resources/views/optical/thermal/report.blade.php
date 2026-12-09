{{-- An optical report (end of day, sales by category, aged receivables) on 80mm thermal paper. The PDF download stays A4. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('optical.thermal.head')
    <style>
        .rep-heading { font-size: 12px; font-weight: 900; text-transform: uppercase; border-bottom: 2px solid #000; margin: 9px 0 3px; }
        .rep-total { border-top: 2px solid #000; padding-top: 2px; }
        .rep-final { border: 3px solid #000; padding: 3px; font-size: 14px; }
        .rep-note { font-size: 11px; font-style: italic; }
    </style>
</head>
<body>
    <div class="no-print"><span class="small">80mm thermal</span><button type="button" onclick="window.print()">Print</button></div>
    <div class="center">
        <div class="clinic-name">{{ $clinicSettings->clinic_name }}</div>
        @if($clinicSettings->clinic_contact)<div class="small">Tel: {{ $clinicSettings->clinic_contact }}</div>@endif
        <div class="divider"></div>
        <div class="doc-title">{{ $title }}</div>
        <div class="small">{{ \Carbon\Carbon::parse($from)->format('M d, Y') }}@if($to !== $from) to {{ \Carbon\Carbon::parse($to)->format('M d, Y') }}@endif</div>
        @if(!empty($status))<div class="status-box">{{ $status }}</div>@endif
    </div>
    <div class="label" style="text-align:right;margin-top:6px">{{ currency() }}</div>
    @foreach($rows as $row)
        @if($row['type'] === 'heading')
            <div class="rep-heading">{{ $row['label'] }}</div>
        @else
            <div class="{{ $row['type'] === 'total' ? 'rep-total' : ($row['type'] === 'final' ? 'rep-final' : '') }}">
                <div class="money-row" style="margin:2px 0"><span class="left wrap" style="width:64%">{{ $row['label'] }}</span><span class="right" style="width:36%">{{ isset($row['amount']) ? (($row['amount'] < 0 ? '− ' : '').number_format(abs($row['amount']), 2)) : '' }}</span></div>
                @if(!empty($row['note']))<div class="rep-note wrap">{{ $row['note'] }}</div>@endif
            </div>
        @endif
    @endforeach
    @if(!empty($notes))
        <div class="divider"></div>
        @foreach($notes as $note)<div class="rep-note wrap">{{ $note }}</div>@endforeach
    @endif
    <div class="divider"></div>
    <div class="footer">Printed {{ $generated_at->format('M d, Y h:i A') }} by {{ $generated_by }}</div>
</body>
</html>
