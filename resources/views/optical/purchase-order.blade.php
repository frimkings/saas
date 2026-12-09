@php $settings = \App\Models\Setting::getSettings(); @endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $order->po_number }}</title>
    @include('optical.thermal.head')
</head>
<body>
    <div class="no-print"><span class="small">80mm thermal</span><button type="button" onclick="window.print()">Print</button></div>
    <div class="center">
        <div class="clinic-name">{{ $settings->clinic_name ?? '' }}</div>
        @if(!empty($settings->clinic_contact))<div class="small">Tel: {{ $settings->clinic_contact }}</div>@endif
        <div class="divider"></div>
        <div class="doc-title">Purchase order</div>
        <div class="big">{{ $order->po_number }}</div>
        <div class="small">{{ $order->ordered_at?->format('d M Y') ?? 'Draft' }}</div>
    </div>
    <div class="divider"></div>
    <div class="label">Supplier</div>
    <div class="big wrap">{{ $order->supplier?->name }}</div>
    @if($order->supplier?->contact_person)<div class="small">{{ $order->supplier->contact_person }}</div>@endif
    @if($order->supplier?->phone)<div class="small">{{ $order->supplier->phone }}</div>@endif
    @if($order->expected_date)<div class="row-line"><span>Needed by</span><span>{{ $order->expected_date->format('d M Y') }}</span></div>@endif
    @if($order->notes)<div class="small wrap"><strong>Notes:</strong> {{ $order->notes }}</div>@endif
    <div class="divider"></div>
    <table>
        <thead><tr><th class="col-item" style="width:50%">Item</th><th class="col-qty" style="width:12%">Qty</th><th class="col-price" style="width:19%">Unit</th><th class="col-total" style="width:19%">Total</th></tr></thead>
        <tbody>
            {{-- Stock lenses are listed in pairs (per pair cost), as manufacturers supply them. --}}
            @foreach($order->supplierLines() as $row)
                <tr><td class="col-item">{{ $row['description'] }}</td><td class="col-qty">{{ $row['quantity'] }}</td><td class="col-price">{{ number_format($row['unit_cost'], 2) }}</td><td class="col-total">{{ number_format($row['total'], 2) }}</td></tr>
            @endforeach
        </tbody>
    </table>
    <div class="strong-divider"></div>
    <div class="money-row grand-total"><span class="left">TOTAL</span><span class="right">{{ currency() }} {{ number_format($order->totalCost(), 2) }}</span></div>
    <div class="divider"></div>
    <div class="footer">Printed {{ now()->format('d M Y h:i A') }}@if(auth()->user()) by {{ auth()->user()->name }}@endif</div>
</body>
</html>
