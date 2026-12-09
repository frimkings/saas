<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lab Bench Sheet</title>
    @include('optical.thermal.head')
    <style>
        .job { border-top: 3px solid #000; padding-top: 5px; margin-top: 8px; break-inside: avoid; page-break-inside: avoid; }
        .checks { margin-top: 5px; padding-top: 4px; border-top: 2px dashed #000; font-size: 11px; }
        .checks div { margin: 3px 0; }
    </style>
</head>
<body>
@php
    $tenant = app(\App\Support\Tenancy\TenantContext::class);
    $filters = array_filter([$typeFilter ? 'Type: '.$typeFilter : null, $searchTerm !== '' ? 'Search: "'.$searchTerm.'"' : null]);
    $contacts = \App\Support\OpticalAccess::seesMoneyAndContacts(auth()->user());
@endphp
<div class="no-print">
    <a href="{{ route('optical.lab-workbench', array_filter(['stage' => request('stage'), 'typeFilter' => $typeFilter, 'searchTerm' => $searchTerm])) }}">← Lab Workbench</a>
    <button type="button" onclick="window.print()">Print bench sheet</button>
</div>
<div class="center">
    <div class="clinic-name">{{ $tenant->clinic()?->name }}</div>
    @if($tenant->branch())<div class="small">{{ $tenant->branch()->name }}</div>@endif
    <div class="divider"></div>
    <div class="doc-title">Lab Bench Sheet · {{ $stageLabel }}</div>
    @if($filters)<div class="small">{{ implode(' · ', $filters) }}</div>@endif
    <div class="big">{{ $total }} {{ \Illuminate\Support\Str::plural('job', $total) }}</div>
    <div class="small">Printed {{ now()->format('d M Y H:i') }} by {{ auth()->user()?->name }}</div>
</div>
@if($total > $orders->count())<div class="status-box" style="font-size:11px;letter-spacing:0;text-transform:none">Showing the first {{ $orders->count() }} of {{ $total }} jobs, most urgent first. Narrow the workbench filters to print the rest.</div>@endif

@forelse($orders as $order)
    @php
        $details = $order->docketDetails();
        $rx = $order->rx();
        $hasRx = $order->optical_prescription_id || $order->refraction_id || filled(data_get($rx, 'od.sph')) || filled(data_get($rx, 'os.sph'));
        $due = $order->pickUpDate ? \Carbon\Carbon::parse($order->pickUpDate) : null;
        $late = $due && $due->lt(today()) && in_array($order->status, \App\Livewire\Optical\OpticalLabWorkbenchComponent::STAGES['active'][1], true);
        $frameSource = match (data_get($details, 'frame_source')) { 'customer' => "Customer's own frame", 'stock' => 'Branch stock', 'custom' => 'Custom / special order', default => null };
    @endphp
    <div class="job">
        <div class="row-line"><span class="big">{{ $order->order_id }}</span><span>{{ $order->status }}{{ $order->remakeOf ? ' · REMAKE' : '' }}</span></div>
        <div class="row-line"><span>Due</span><span>@if($due){{ $due->format('D d M Y') }}{{ $late ? ' · LATE' : '' }}@else — @endif</span></div>
        <div class="small wrap"><strong>Customer:</strong> {{ $order->display_customer_name }}@if($order->display_customer_phone && $contacts) · {{ $order->display_customer_phone }}@endif</div>
        <div class="small wrap"><strong>Work:</strong> {{ $order->work_type === 'service' ? 'Optical service' : 'Prescription glasses' }}@if($order->serviceLines->isNotEmpty()) · {{ $order->serviceLines->map(fn ($line) => $line->description.($line->quantity > 1 ? ' × '.$line->quantity : ''))->implode(', ') }}@endif</div>
        @if($order->partner_clinic_name)<div class="small wrap"><strong>Partner clinic:</strong> {{ $order->partner_clinic_name }}</div>@endif
        @if(data_get($details, 'reference'))<div class="small wrap"><strong>Reference:</strong> {{ data_get($details, 'reference') }}</div>@endif

        @if($hasRx)@include('optical.thermal.rx', ['rx' => $rx])@endif

        @if($order->frame_model_number)
            <div class="small wrap"><strong>Frame:</strong> {{ $order->frame_model_number }}@if($order->frameOpticalProduct) ({{ $order->frameOpticalProduct->sku }})@elseif($order->frameProduct) ({{ $order->frameProduct->name }})@endif{{ $frameSource ? ' · '.$frameSource : '' }}</div>
        @endif
        @if($order->work_type !== 'service')
            @php $coatings = data_get($details, 'lens_details.coatings'); $coatings = is_array($coatings) ? implode(', ', array_filter($coatings)) : (string) $coatings; @endphp
            <div class="small wrap"><strong>Lenses:</strong> {{ trim(data_get($details, 'lens_details.type', '—').' '.data_get($details, 'lens_details.stock_form')) }} · Index {{ data_get($details, 'lens_details.index', '—') }} · {{ $coatings !== '' ? $coatings : '—' }}</div>
            @foreach($order->lensLines as $lens)
                <div class="small"><strong>{{ strtoupper($lens->eye) }} lens:</strong> {{ $lens->source === 'stock' ? 'From branch stock' : 'Special order' }}@if($lens->source !== 'stock' && ! $lens->received_at) · NOT YET RECEIVED @endif</div>
            @endforeach
            @if($order->lensOpticalProduct)<div class="small wrap"><strong>Lens SKU:</strong> {{ $order->lensOpticalProduct->sku }}</div>@endif
        @endif
        @if(data_get($details, 'lab.instructions'))<div class="small wrap"><strong>Instructions:</strong> {{ data_get($details, 'lab.instructions') }}</div>@endif
        @if(data_get($details, 'notes'))<div class="small wrap"><strong>Notes:</strong> {{ data_get($details, 'notes') }}</div>@endif
        @if($order->remakeOf)<div class="small wrap"><strong>Remake of:</strong> {{ $order->remakeOf->order_id }} · {{ \App\Models\LensOrder::REMAKE_REASONS[$order->remake_reason] ?? $order->remake_reason }}</div>@endif

        <div class="checks">
            <div><span class="box"></span>Started &nbsp; <span class="box"></span>Glazed / done &nbsp; <span class="box"></span>QC passed</div>
            <div>Technician: ______________________</div>
        </div>
    </div>
@empty
    <div class="divider"></div>
    <div class="center">No jobs match these workbench filters.</div>
@endforelse
<div class="divider"></div>
</body>
</html>
