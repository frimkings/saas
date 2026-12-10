{{-- One 80mm thermal docket for $order (used by the single and the multi-order docket pages). --}}
@php
    $details = $order->docketDetails();
    $rx = $order->rx();
    $tenant = app(\App\Support\Tenancy\TenantContext::class);
    // The bench gets the job ticket without prices, payments or the customer's phone.
    $money = \App\Support\OpticalAccess::seesMoneyAndContacts(auth()->user());
    $cur = currency();
@endphp
<div class="slip">
    <div class="center">
        <div class="clinic-name">{{ $tenant->clinic()?->name }}</div>
        @if($tenant->branch())<div class="small">{{ $tenant->branch()->name }}</div>@endif
        <div class="divider"></div>
        <div class="doc-title">Optical Order Docket</div>
        <div class="big">{{ $order->order_id }}</div>
        <div class="small">{{ $order->created_at?->format('d M Y') }}</div>
        <div class="status-box">{{ $order->status }}</div>
    </div>
    <div class="divider"></div>

    <div class="section">
        <div class="label">Customer</div>
        <div class="big wrap">{{ $order->display_customer_name }}</div>
        @php $contact = implode(' · ', array_filter([$order->customer?->pxnumber, $money ? $order->display_customer_phone : null])); @endphp
        @if($contact !== '')<div class="small">{{ $contact }}</div>@endif
        <div class="row-line"><span>Job</span><span>{{ $order->work_type === 'service' ? 'Optical service' : 'Prescription order' }}</span></div>
        <div class="row-line"><span>Pickup</span><span>{{ $order->pickUpDate ? \Carbon\Carbon::parse($order->pickUpDate)->format('d M Y') : '—' }}</span></div>
        @if($order->partner_clinic_name)<div class="row-line"><span>Partner clinic</span><span class="wrap">{{ $order->partner_clinic_name }}</span></div>
        <div class="row-line"><span>Bill to</span><span>{{ $order->bill_to === 'partner' ? 'Clinic' : 'Customer' }}</span></div>@endif
        @if(data_get($details, 'reference'))<div class="row-line"><span>Reference</span><span class="wrap">{{ data_get($details, 'reference') }}</span></div>@endif
    </div>

    @if($order->optical_prescription_id || $order->refraction_id || filled(data_get($rx, 'od.sph')))
        <div class="divider"></div>
        <div class="label">Prescription</div>
        @include('optical.thermal.rx', ['rx' => $rx])
        @if($order->needsFittingHeights())<div class="status-box" style="font-size:12px">Measure fitting heights with the patient's frame</div>@endif
    @endif

    @if($order->serviceLines->isNotEmpty())
        <div class="divider"></div>
        <div class="label">Services requested</div>
        <table>
            <thead><tr><th class="col-item" style="width:{{ $money ? '54%' : '85%' }}">Service</th><th class="col-qty" style="width:15%">Qty</th>@if($money)<th class="col-total" style="width:31%">Amount</th>@endif</tr></thead>
            <tbody>@foreach($order->serviceLines as $line)<tr><td class="col-item">{{ $line->description }}</td><td class="col-qty">{{ $line->quantity }}</td>@if($money)<td class="col-total">{{ number_format((float) $line->line_total, 2) }}</td>@endif</tr>@endforeach</tbody>
        </table>
    @endif

    <div class="divider"></div>
    <div class="label">Frame and lenses</div>
    @if($order->frame_model_number)
        <div class="small wrap"><strong>Frame:</strong> {{ $order->frame_model_number }} @if($order->frameOpticalProduct) ({{ $order->frameOpticalProduct->sku }}) @elseif($order->frameProduct) ({{ $order->frameProduct->name }}) @endif</div>
        <div class="small"><strong>Source:</strong> {{ data_get($details, 'frame_source') === 'customer' ? "Customer's own frame" : (data_get($details, 'frame_source') === 'stock' ? 'Optical branch stock' : 'Custom / special order') }}</div>
    @endif
    @if($order->work_type !== 'service')
        @php
            $coatings = data_get($details, 'lens_details.coatings');
            $coatings = is_array($coatings) ? implode(', ', array_filter($coatings)) : (string) $coatings;
            $lensLine = array_filter([
                trim(data_get($details, 'lens_details.type', '').' '.data_get($details, 'lens_details.stock_form')),
                filled(data_get($details, 'lens_details.index')) ? 'Index '.data_get($details, 'lens_details.index') : null,
                $coatings !== '' ? $coatings : null,
            ]);
        @endphp
        <div class="small wrap"><strong>Lenses:</strong> {{ $lensLine ? implode(' · ', $lensLine) : '—' }}</div>
        @if($order->lensOpticalProduct)<div class="small wrap"><strong>Lens SKU:</strong> {{ $order->lensOpticalProduct->sku }} · {{ $order->lensOpticalProduct->name }}</div>@endif
    @endif
    <div class="small wrap"><strong>Instructions:</strong> {{ data_get($details, 'lab.instructions') ?: '—' }}</div>
    @if(data_get($details, 'notes'))<div class="small wrap"><strong>Notes:</strong> {{ data_get($details, 'notes') }}</div>@endif
    @if($order->remakeOf)<div class="small wrap"><strong>Remake of:</strong> {{ $order->remakeOf->order_id }} · {{ \App\Models\LensOrder::REMAKE_REASONS[$order->remake_reason] ?? $order->remake_reason }} · {{ $order->remake_charge === 'free' ? 'Free of charge' : 'Charged' }}</div>@endif
    @php $warrantyMonths = (int) (\App\Models\OpticalSetting::first()?->warranty_months ?? 0); @endphp
    @if($order->warranty_expires_at)
        <div class="small"><strong>Lens warranty:</strong> until {{ $order->warranty_expires_at->format('d M Y') }}</div>
    @elseif($warrantyMonths > 0 && $order->work_type === 'prescription')
        <div class="small"><strong>Lens warranty:</strong> {{ $warrantyMonths }} months from collection</div>
    @endif

    @if($money)
        <div class="divider"></div>
        <div class="label">Pricing ({{ $cur }})</div>
        <div class="money-row"><span class="left">Frame</span><span class="right">{{ number_format((float) $order->frame_price, 2) }}</span></div>
        @forelse($order->lensLines as $lens)
            <div class="money-row"><span class="left">{{ strtoupper($lens->eye) }} lens · {{ $lens->source === 'stock' ? 'stock' : 'special' }}</span><span class="right">{{ number_format((float) $lens->unit_price, 2) }}</span></div>
        @empty
            <div class="money-row"><span class="left">Lenses</span><span class="right">{{ number_format((float) $order->lens_price, 2) }}</span></div>
        @endforelse
        @if((float) $order->glazing_fee > 0)<div class="money-row"><span class="left">Glazing</span><span class="right">{{ number_format((float) $order->glazing_fee, 2) }}</span></div>@endif
        @foreach($order->serviceLines as $line)<div class="money-row"><span class="left">{{ $line->description }} × {{ $line->quantity }}</span><span class="right">{{ number_format((float) $line->line_total, 2) }}</span></div>@endforeach
        <div class="money-row"><span class="left">Discount</span><span class="right">− {{ number_format((float) $order->discount_amount, 2) }}</span></div>
        <div class="strong-divider"></div>
        <div class="money-row grand-total"><span class="left">TOTAL</span><span class="right">{{ $cur }} {{ number_format($order->total, 2) }}</span></div>
        <div class="money-row"><span class="left">Paid</span><span class="right">{{ number_format((float) $order->paid_amount, 2) }}</span></div>
        <div class="money-row"><strong class="left">BALANCE</strong><strong class="right">{{ $cur }} {{ number_format(max(0, $order->total - (float) $order->paid_amount), 2) }}</strong></div>
    @endif
    <div class="divider"></div>
    <div class="footer">Printed {{ now()->format('d M Y h:i A') }}@if(auth()->user()) by {{ auth()->user()->name }}@endif</div>
</div>
