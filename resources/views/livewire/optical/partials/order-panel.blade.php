{{-- Order side panel and its dialogs. Needs the ManagesOrderPanel trait on the component. --}}
    @php $viewOrder = $this->panelOrder(); @endphp
    @if($viewOrder)
        @php
            $o = $viewOrder;
            ['total' => $total, 'paid' => $paid, 'balance' => $balance, 'clinicBill' => $clinicBill] = \App\Support\Optical\OrderPresenter::money($o);
            $notifier = app(\App\Services\OpticalCollectionNotifier::class);
            $smsAvailable = \App\Support\Messaging\SmsAvailability::check()['available'];
            [$badgeLabel, $badgeClass] = \App\Support\Optical\OrderPresenter::badge($o->status);
            $isReady = in_array($o->status, ['Ready for Collection', 'Ready'], true);
            $open = ! in_array($o->status, ['Quotation', 'Cancelled', 'Collected'], true);
            $stepKeys = array_keys(\App\Support\Optical\OrderPresenter::STEPS);
            $currentIndex = array_search($o->status === 'Ready' ? 'Ready for Collection' : $o->status, $stepKeys, true);
            $awaited = $o->lensLines->where('source', 'special_order')->where('status', 'ordered');
            $step = \App\Support\Optical\OrderPresenter::nextStep($o, $bench ?? false);
            $onAccount = $o->order_source === 'partner' && $o->partner_billing_terms === 'on_account';
            $isManager = \App\Support\Access\Access::can('optical.manage');
            // Front desk: money, notices, handing over. Bench: lab steps (App\Support\OpticalAccess).
            $deskOk = \App\Support\OpticalAccess::desk(auth()->user());
            $benchOk = \App\Support\OpticalAccess::bench(auth()->user());
            // Prices, payments and the customer's phone are the front desk's; the bench sees the job.
            $money = \App\Support\OpticalAccess::seesMoneyAndContacts(auth()->user());
            $stepIsBench = in_array($o->status, ['Pending', 'Sent to Lab', 'In Production'], true);
            $stepAllowed = $stepIsBench ? $benchOk : $deskOk;
            // Orders store their lab docket as JSON in notes; older or hand-written notes stay plain text.
            $docket = \App\Support\Optical\OrderPresenter::docket($o);
            $rx = $o->rx();
            $hasRx = filled(data_get($rx, 'od.sph')) || filled(data_get($rx, 'os.sph'));
        @endphp
        <div class="oo-overlay" data-sheet-overlay x-data x-on:click="dismissLocal($el.nextElementSibling, $wire, { viewOrderId: null })" aria-hidden="true"></div>
        <aside class="oo-drawer" role="dialog" aria-modal="true" aria-labelledby="oo-drawer-title" tabindex="-1" x-data x-init="$el.focus()" x-on:keydown.escape.window="dismissLocal($el, $wire, { viewOrderId: null })" wire:key="drawer-{{ $o->id }}">
            <header class="oo-drawer-head">
                <div>
                    <h2 id="oo-drawer-title"><span class="oo-id" style="font-size:17px">{{ $o->order_id }}</span></h2>
                    <div class="flex flex-wrap items-center gap-2 text-xs ui-muted">
                        <span class="oo-badge {{ $badgeClass }}">{{ $badgeLabel }}</span>
                        <span><b class="text-slate-800">{{ $o->display_customer_name }}</b>@if($money && $o->display_customer_phone) · {{ $o->display_customer_phone }}@endif</span>
                        <span>· Created {{ $o->created_at?->format('d M Y') }}@if($o->user) by {{ $o->user->name }}@endif</span>
                    </div>
                </div>
                <button type="button" class="oo-x" x-on:click="dismissLocal($el, $wire, { viewOrderId: null })" aria-label="Close">&times;</button>
            </header>

            <div class="oo-drawer-body">
                @if($errors->any())<div class="oo-note red" role="alert">{{ $errors->first() }}</div>@endif

                @if($o->status === 'Cancelled')
                    <div class="oo-note red">Cancelled{{ $o->cancelled_at ? ' on '.$o->cancelled_at->format('d M Y') : '' }}.@if(! $money) @elseif($o->refundLog) Refunded {{ currency() }} {{ number_format((float) $o->refundLog->refunded_amount, 2) }}@if((float) $o->cancellation_fee > 0); fee kept {{ currency() }} {{ number_format((float) $o->cancellation_fee, 2) }}@endif.@elseif((float) $o->cancellation_fee > 0) Deposit kept: {{ currency() }} {{ number_format((float) $o->cancellation_fee, 2) }}.@endif @if($o->cancellation_reason)<span class="block mt-1">{{ $o->cancellation_reason }}</span>@endif</div>
                @elseif($o->status === 'Quotation')
                    <div class="oo-note amber">This is a quotation. Nothing is reserved or charged until it is converted to an order.</div>
                @else
                    <ol class="oo-steps" aria-label="Order progress">
                        @foreach(\App\Support\Optical\OrderPresenter::STEPS as $key => $label)
                            @php $i = array_search($key, $stepKeys, true); @endphp
                            <li class="{{ $currentIndex !== false && $i < $currentIndex ? 'done' : ($i === $currentIndex ? 'current '.($o->status === 'Collected' ? 'done' : '') : '') }}" @if($i === $currentIndex) aria-current="step" @endif>{{ $label }}</li>
                        @endforeach
                    </ol>
                @endif

                @if($money)
                <div class="oo-money">
                    <div><span>Total</span><b>{{ currency() }} {{ number_format($total, 2) }}</b></div>
                    <div><span>Paid</span><b style="color:#047857">{{ currency() }} {{ number_format($paid, 2) }}</b></div>
                    <div><span>Balance</span><b style="color:{{ $balance > 0 && $o->status !== 'Quotation' ? '#b91c1c' : 'inherit' }}">{{ currency() }} {{ number_format($balance, 2) }}</b></div>
                </div>
                @endif

                @foreach($awaited as $line)
                    @php $poLine = $o->purchaseOrderLines->first(fn ($pl) => ($pl->eye === $line->eye || $pl->eye === null) && $pl->purchaseOrder?->status !== 'cancelled'); @endphp
                    <div class="oo-note amber flex flex-wrap items-center justify-between gap-2">
                        @php
                            $po = $poLine?->purchaseOrder;
                            $buying = ! $po ? 'not ordered from a supplier yet'
                                : ($po->status === 'draft' ? 'on supplier order '.$po->po_number.' to '.($po->supplier?->name ?? 'the supplier').', which has not been sent yet'
                                : 'ordered from '.($po->supplier?->name ?? 'the supplier').' on '.($po->ordered_at ?? $po->created_at)->format('j M').($po->expected_date ? ', expected '.$po->expected_date->format('j M') : '').' · '.$po->po_number);
                        @endphp
                        <span>Waiting for the {{ strtoupper($line->eye) }} special-order lens: {{ $buying }}. Glazing can't start until it arrives.</span>
                        @if($open && $benchOk)<button type="button" class="oo-btn warn" wire:click="receiveLens({{ $o->id }}, '{{ $line->eye }}')" wire:confirm="Confirm the {{ strtoupper($line->eye) }} lens has arrived from the supplier?">Mark received</button>@endif
                    </div>
                @endforeach
                @if($clinicBill && $money)
                    <div class="oo-note amber" style="background:#f0f9ff;border-color:#bae6fd;color:#075985">Clinic order: the frame and lenses are paid on the patient's clinic bill ({{ strtolower($clinicBill['label']) }}), so payments are taken at reception or the cashier, not here.</div>
                @endif
                @if($isReady && $balance > 0 && ! $onAccount && $money)
                    <div class="oo-note amber">{{ $clinicBill ? 'The clinic bill still has '.currency().' '.number_format($balance, 2).' to pay for these glasses. Take it at reception or the cashier before handing them over.' : 'Take the remaining '.currency().' '.number_format($balance, 2).' before handing over the glasses.' }}</div>
                @endif

                @php
                    $pendingPartnerChange = $o->order_source === 'partner'
                        ? \App\Models\OpticalPartnerChange::with(['requester:id,name', 'toPartner:id,name'])->where('lens_order_id', $o->id)->where('status', 'pending')->first() : null;
                @endphp
                @if($pendingPartnerChange)
                    <section class="oo-section" data-partner-change style="background:#fffbeb;border:1px solid #fcd34d;border-radius:10px;padding:12px">
                        <h3 style="color:#92400e">Change of partner clinic waiting for a manager</h3>
                        <p class="text-xs text-slate-700" style="margin:0 0 6px">Move from <strong>{{ $pendingPartnerChange->from_partner_name ?: 'its current clinic' }}</strong> to <strong>{{ $pendingPartnerChange->toPartner?->name ?? 'another clinic' }}</strong> · asked by {{ $pendingPartnerChange->requester?->name ?? 'staff' }}, {{ $pendingPartnerChange->created_at->format('d M, H:i') }}</p>
                        <p class="text-xs text-slate-600" style="margin:0 0 8px">Reason: {{ $pendingPartnerChange->reason }}</p>
                        @error('partnerChange')<p class="text-xs text-red-600" style="margin:0 0 6px">{{ $message }}</p>@enderror
                        @if($isManager)
                            @if($rejectingPartnerChangeId === $pendingPartnerChange->id)
                                <form wire:submit.prevent="rejectPartnerChange" class="space-y-2">
                                    <label for="order-panel-partnerrejectreason" class="block text-xs font-semibold">Why reject it? *</label>
                                    <textarea id="order-panel-partnerrejectreason" wire:model="partnerRejectReason" rows="2" maxlength="500" class="ui-input w-full" placeholder="For example: the job is from this clinic after all"></textarea>
                                    @error('partnerRejectReason')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                                    <div class="flex gap-2"><button type="submit" class="oo-btn danger">Reject change</button><button type="button" wire:click="$set('rejectingPartnerChangeId', null)" class="oo-btn">Back</button></div>
                                </form>
                            @else
                                <div class="flex gap-2"><button type="button" wire:click="approvePartnerChange({{ $pendingPartnerChange->id }})" class="oo-btn primary">Approve &amp; move job</button><button type="button" wire:click="startRejectPartnerChange({{ $pendingPartnerChange->id }})" class="oo-btn">Reject</button></div>
                            @endif
                        @else
                            <p class="ui-muted m-0 text-xs">The job stays with its current clinic until a manager approves.</p>
                        @endif
                    </section>
                @endif
                <section class="oo-section">
                    <h3>Details</h3>
                    <dl class="oo-dl">
                        <dt>Work type</dt><dd>{{ ucfirst(str_replace('_', ' ', $o->work_type ?? 'prescription')) }}@if($o->order_source === 'partner') · partner job{{ $o->partnerClinic || $o->partner_clinic_name ? ' for '.($o->partnerClinic?->name ?? $o->partner_clinic_name) : '' }}{{ $onAccount ? ' (on account)' : '' }}@if($deskOk && ! $pendingPartnerChange && ! in_array($o->status, ['Quotation', 'Cancelled'], true)) <button type="button" wire:click="openChangePartner({{ $o->id }})" class="oo-btn" style="padding:1px 8px;font-size:11px;margin-left:4px" title="Entered under the wrong partner clinic? {{ $isManager ? 'Move it to the right one.' : 'Ask a manager to move it.' }}">Change clinic</button>@endif @endif</dd>
                        <dt>Frame</dt><dd>{{ $o->own_frame ? "Customer's own frame" : ($o->frameOpticalProduct?->name ?? $o->frameProduct?->name ?? ($o->frame_model_number ?: '—')) }}@if($money && ! $o->own_frame && (float) $o->frame_price > 0) · {{ currency() }} {{ number_format((float) $o->frame_price, 2) }}@endif</dd>
                        <dt>Pickup date</dt><dd>{{ $o->pickUpDate ? \Carbon\Carbon::parse($o->pickUpDate)->format('D, d M Y') : 'Not set' }}</dd>
                        @if($o->sent_to_lab_at)<dt>Lab</dt><dd>{{ $o->labSupplier?->name ?? 'Outside lab' }} · sent {{ $o->sent_to_lab_at->format('d M') }}{{ $o->expected_back_at ? ' · due back '.$o->expected_back_at->format('d M Y') : '' }}@if($o->status === 'Sent to Lab' && $o->expected_back_at?->lt(today())) <span style="color:#b91c1c">(overdue)</span>@endif</dd>@endif
                        @if($o->status === 'Quotation' && $o->quote_valid_until)<dt>Quote valid</dt><dd>{{ $o->isQuoteExpired() ? 'Expired' : 'Until' }} {{ $o->quote_valid_until->format('d M Y') }}@if($o->isQuoteExpired()) <span style="color:#b91c1c">· choose prices when converting</span>@endif</dd>@endif
                        @if($o->ready_at)<dt>Ready since</dt><dd>{{ $o->ready_at->format('d M Y, H:i') }}@if($o->ready_notified_at) · customer told {{ $o->ready_notified_at->diffForHumans() }}@else · <span style="color:#b91c1c">customer not told yet</span>@endif</dd>@endif
                        @if($o->collected_at)<dt>Collected</dt><dd>{{ $o->collected_at->format('d M Y, H:i') }}</dd>@endif
                        @if($o->warranty_expires_at)<dt>Warranty</dt><dd>{{ $o->isUnderWarranty() ? 'Until' : 'Ended' }} {{ $o->warranty_expires_at->format('d M Y') }}</dd>@endif
                        @if($o->remakeOf)<dt>Remake of</dt><dd>{{ $o->remakeOf->order_id }} · {{ \App\Models\LensOrder::REMAKE_REASONS[$o->remake_reason] ?? 'Other' }} · {{ $o->remake_charge === 'free' ? 'free' : 'charged' }}</dd>@endif
                        @if($docket === null && $o->notes)<dt>Notes</dt><dd style="white-space:pre-line">{{ $o->notes }}</dd>@endif
                    </dl>
                </section>

                {{-- 10 Dec 2026: progressive/bifocal in the patient's own frame: heights are measured with that frame before cutting. --}}
                @if($o->needsFittingHeights() && ($benchOk || $deskOk))
                    <section class="oo-section" data-tour="order-fitting-heights">
                        <div class="oo-note amber" role="note"><b>Measure fitting heights on arrival.</b> {{ data_get($docket, 'lens_details.type') }} lenses go into the frame the patient brings: measure the heights with that frame. The job can't start until they are entered.</div>
                        <form wire:submit="saveFittingHeights({{ $o->id }})" class="mt-2 flex flex-wrap items-end gap-2 text-xs">
                            @foreach(['od' => 'Right height (mm)', 'os' => 'Left height (mm)'] as $eye => $label)
                                <label class="flex flex-col gap-1"><span class="font-semibold">{{ $label }}</span>
                                    <input type="number" step="0.5" min="5" max="60" wire:model="fittingHeights.{{ $eye }}" class="ui-input !w-28 !py-1 text-xs" required>
                                </label>
                            @endforeach
                            <button type="submit" class="oo-btn primary" wire:loading.attr="disabled" wire:target="saveFittingHeights">Save heights</button>
                        </form>
                    </section>
                @endif

                @if($hasRx)
                    <section class="oo-section">
                        <h3>Prescription</h3>
                        <table class="oo-lines oo-rx">
                            <thead><tr><th>Eye</th><th>SPH</th><th>CYL</th><th>AXIS</th><th>ADD</th><th>PD</th><th>HGT</th></tr></thead>
                            <tbody>
                                @foreach(['od' => 'R (OD)', 'os' => 'L (OS)'] as $eye => $label)
                                    <tr><th scope="row">{{ $label }}</th>@foreach(['sph', 'cyl', 'axis', 'add', 'pd', 'hgt'] as $field)<td>{{ filled(data_get($rx, "$eye.$field")) ? data_get($rx, "$eye.$field") : '—' }}</td>@endforeach</tr>
                                @endforeach
                            </tbody>
                        </table>
                        @if(filled(data_get($rx, 'pd')) && blank(data_get($rx, 'od.pd')) && blank(data_get($rx, 'os.pd')))<p class="ui-muted" style="margin:6px 0 0;font-size:12px">PD (both eyes): {{ data_get($rx, 'pd') }}</p>@endif
                    </section>
                @endif

                @if($docket)
                    @php
                        $lens = array_filter([
                            'Lens' => trim(implode(' · ', array_filter([data_get($docket, 'lens_details.category_name'), data_get($docket, 'lens_details.type'), data_get($docket, 'lens_details.stock_form'), data_get($docket, 'lens_details.index') ? 'index '.data_get($docket, 'lens_details.index') : null, data_get($docket, 'lens_details.brand')]))),
                            'Colour' => data_get($docket, 'lens_details.color'),
                            'Coatings' => implode(', ', array_filter(array_merge((array) data_get($docket, 'lens_details.coatings', []), [data_get($docket, 'lens_details.stock_coating')]))),
                        ]);
                        $fit = array_filter(['PD right' => data_get($docket, 'fitting.pd_right'), 'PD left' => data_get($docket, 'fitting.pd_left'), 'Height right' => data_get($docket, 'fitting.hgt_right'), 'Height left' => data_get($docket, 'fitting.hgt_left'), 'Fitting height' => data_get($docket, 'fitting.fitting_height'), 'Segment height' => data_get($docket, 'fitting.segment_height')], fn ($v) => filled($v));
                        $extra = array_filter(['Frame type' => data_get($docket, 'frame_structure'), 'Lab instructions' => data_get($docket, 'lab.instructions'), 'Notes' => data_get($docket, 'notes'), 'Reference' => data_get($docket, 'reference')], fn ($v) => filled($v) && ! is_array($v));
                    @endphp
                    @if($lens || $fit || $extra)
                        <section class="oo-section">
                            <h3>Lab docket</h3>
                            <dl class="oo-dl">
                                @foreach($lens as $label => $value)<dt>{{ $label }}</dt><dd>{{ $value }}</dd>@endforeach
                                @if($fit)<dt>Fitting</dt><dd>{{ collect($fit)->map(fn ($v, $k) => $k.' '.$v)->join(' · ') }}</dd>@endif
                                @foreach($extra as $label => $value)<dt>{{ $label }}</dt><dd style="white-space:pre-line">{{ $value }}</dd>@endforeach
                            </dl>
                        </section>
                    @endif
                @endif

                @if($o->lensLines->isNotEmpty() || $o->serviceLines->isNotEmpty() || (float) $o->lens_price > 0 || (float) $o->glazing_fee > 0)
                    <section class="oo-section">
                        <h3>Items</h3>
                        <table class="oo-lines">
                            <thead><tr><th>Item</th><th>Status</th>@if($money)<th class="oo-num">Amount</th>@endif</tr></thead>
                            <tbody>
                                @foreach($o->lensLines as $line)
                                    <tr><td>{{ strtoupper($line->eye) }} lens{{ $line->power !== null ? ' · '.number_format((float) $line->power, 2) : '' }}<span class="oo-sub">{{ $line->source === 'special_order' ? 'Special order' : 'From stock' }}</span></td><td><span class="oo-badge {{ $line->status === 'ordered' ? 'oo-b-amber' : 'oo-b-grey' }}">{{ ucfirst($line->status ?? '—') }}</span></td>@if($money)<td class="oo-num">{{ $line->unit_price !== null ? currency().' '.number_format((float) $line->unit_price, 2) : '' }}</td>@endif</tr>
                                @endforeach
                                @if($money && $o->lensLines->isEmpty() && (float) $o->lens_price > 0)<tr><td>Lenses</td><td></td><td class="oo-num">{{ currency() }} {{ number_format((float) $o->lens_price, 2) }}</td></tr>@endif
                                @if((float) $o->glazing_fee > 0)<tr><td>Glazing</td>@if(! $money)<td></td></tr>@else<td></td><td class="oo-num">{{ currency() }} {{ number_format((float) $o->glazing_fee, 2) }}</td></tr>@endif @endif
                                @foreach($o->serviceLines as $line)
                                    <tr><td>{{ $line->description }}@if($line->quantity > 1) × {{ $line->quantity }}@endif</td><td></td>@if($money)<td class="oo-num">{{ currency() }} {{ number_format((float) $line->line_total, 2) }}</td>@endif</tr>
                                @endforeach
                                @if($money && (float) $o->discount_amount > 0)<tr><td>Discount</td><td></td><td class="oo-num">− {{ currency() }} {{ number_format((float) $o->discount_amount, 2) }}</td></tr>@endif
                            </tbody>
                        </table>
                    </section>
                @endif

                @if($isReady && $deskOk)
                    @php
                        $kind = $o->ready_notified_at ? \App\Services\OpticalCollectionNotifier::REMINDER : \App\Services\OpticalCollectionNotifier::READY;
                        $whatsApp = $notifier->whatsAppLink($o, $kind);
                        $phone = $notifier->recipient($o)['phone'] ?? null;
                    @endphp
                    <section class="oo-section">
                        <h3>Tell the customer</h3>
                        <div class="flex flex-wrap gap-2">
                            @if($whatsApp)<a href="{{ $whatsApp }}" target="_blank" rel="noopener" wire:click="recordPanelWhatsApp({{ $o->id }}, '{{ $kind }}')" class="oo-btn wa"><i class="fab fa-whatsapp" aria-hidden="true"></i> {{ $o->ready_notified_at ? 'WhatsApp reminder' : 'WhatsApp: glasses ready' }}</a>@endif
                            @if($smsAvailable && $notifier->smsAllowed($o))<button type="button" wire:click="sendCollectionSms({{ $o->id }}, '{{ $kind }}')" wire:confirm="Send an SMS to {{ $phone }}?" class="oo-btn"><i class="fas fa-sms" aria-hidden="true"></i> {{ $o->ready_notified_at ? 'SMS reminder' : 'SMS: glasses ready' }}</button>@endif
                            @if(! $whatsApp && ! ($smsAvailable && $notifier->smsAllowed($o)))<span class="ui-muted">No phone number on this order.</span>@endif
                        </div>
                    </section>
                @endif

                <section class="oo-section">
                    <h3>History</h3>
                    <ol style="list-style:none;margin:0;padding:0;display:grid;gap:8px;font-size:13px">
                        <li><b>Created</b>@if($o->user) by {{ $o->user->name }}@endif<span class="oo-sub">{{ $o->created_at?->format('d M Y, H:i') }}</span></li>
                        @foreach($o->events as $event)
                            <li><b>{{ $event->to_status }}</b>@if($event->from_status) <span class="ui-muted">(was {{ $event->from_status }})</span>@endif · {{ $event->user?->name ?? 'System' }}
                                <span class="oo-sub">{{ $event->created_at?->format('d M Y, H:i') }}@if($event->note) · {{ $event->note }}@endif</span></li>
                        @endforeach
                    </ol>
                    @if($o->events->isEmpty() && ! in_array($o->status, ['Quotation', 'Pending'], true))<p class="ui-muted" style="margin:6px 0 0;font-size:12px">Status changes before this history was added were not recorded.</p>@endif
                </section>

                <section class="oo-section">
                    <h3>Documents</h3>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('optical.orders.docket', $o->id) }}" target="_blank" class="oo-btn">Lab docket</a>
                        {{-- The docket is the printable job sheet (80mm thermal); printing the panel itself left blank pages. --}}
                        <a href="{{ route('optical.orders.docket', ['order' => $o->id, 'print' => 1]) }}" target="_blank" class="oo-btn">Print docket</a>
                        @if($o->sale_id && $o->status !== 'Cancelled')<a href="{{ route('optical.receipt', $o->sale_id) }}" target="_blank" class="oo-btn">Receipt</a>
                            @if(\App\Http\Controllers\Cashier\ReceiptWhatsAppController::enabled())<a href="{{ route('optical.receipt.whatsapp', $o->sale_id) }}" target="_blank" rel="noopener" class="oo-btn" title="Opens WhatsApp on the customer's number with a link to the receipt; press Send there"><i class="fab fa-whatsapp" style="color:#16a34a" aria-hidden="true"></i> WhatsApp receipt</a>@endif
                        @endif
                        @if($o->refundLog)<a href="{{ route('refunds.receipt', $o->refundLog) }}" target="_blank" class="oo-btn">Refund receipt</a>@endif
                        @if($o->status === 'Quotation' && $deskOk)<a href="{{ route('optical.orders.create', ['quotation_id' => $o->id]) }}" class="oo-btn">Edit quote</a>@endif
                    </div>
                </section>

            </div>

            <footer class="oo-drawer-foot">
                {{-- Cancel sits in the footer so it is always in view, not under History and Documents. --}}
                @if(! in_array($o->status, ['Cancelled', 'Collected'], true) && $deskOk)
                    @if((float) $o->paid_amount > 0 && $o->status !== 'Quotation')
                        @if($isManager)
                            <button type="button" wire:click="openRefundModal({{ $o->id }})" class="oo-btn danger" style="margin-right:auto" title="{{ currency() }} {{ number_format((float) $o->paid_amount, 2) }} has been paid, so the order is refunded before it is cancelled">Refund &amp; cancel</button>
                        @else
                            <button type="button" class="oo-btn danger" style="margin-right:auto" disabled title="This order has payments. Ask a manager to refund and cancel it.">Cancel order</button>
                        @endif
                    @else
                        <button type="button" wire:click="confirmDeleteOrder({{ $o->id }})" class="oo-btn danger" style="margin-right:auto">Cancel {{ $o->status === 'Quotation' ? 'quotation' : 'order' }}</button>
                    @endif
                @endif
                @if(in_array($o->status, ['Ready for Collection', 'Ready', 'Collected'], true) && $o->work_type === 'prescription' && $deskOk)
                    <button type="button" wire:click="remake({{ $o->id }})" class="oo-btn" title="Re-do the lenses for this order">Remake</button>
                @endif
                @if($balance > 0 && $o->sale_id && ! in_array($o->status, ['Quotation', 'Cancelled'], true) && $deskOk)
                    <button type="button" x-on:click="openLocal($wire, { paymentOrderId: {{ $o->id }}, paymentAmount: '{{ number_format(max(0, $o->total - (float) $o->paid_amount), 2, '.', '') }}', showPaymentModal: true }, $root.querySelector('[data-payment-form]'))" class="oo-btn {{ $isReady ? 'primary' : 'warn' }}">Record payment</button>
                @endif
                @if($step && ! $stepAllowed)
                    <span class="ui-muted" style="font-size:12px">{{ $stepIsBench ? 'Lab staff move this job on.' : 'The front desk takes it from here.' }}</span>
                @elseif($step && ! ($isReady && $balance > 0 && ! $onAccount))
                    <button type="button" wire:click="{{ $step[1] }}" @if($step[2]) wire:confirm="{{ $step[2] }}" @endif class="oo-btn primary" @if($awaited->isNotEmpty() && $o->status === 'Pending') disabled title="Waiting for a special-order lens" @endif>{{ $step[0] }}</button>
                @endif
            </footer>
        </aside>
    @endif

    {{-- CANCEL CONFIRMATION --}}
    @if($showDeleteOrderModal)
        <div class="oo-modal-wrap" data-sheet>
            <div class="bg-white rounded-xl shadow-xl border border-slate-200 w-full max-w-md p-6 space-y-4" role="alertdialog" aria-modal="true">
                <h3 class="text-base font-bold text-slate-900">Cancel optical order</h3>
                <p class="text-xs text-slate-600">Cancel order <strong class="text-slate-900 font-mono">{{ $orderToDeleteNumber }}</strong>? Reserved stock is returned. Paid orders need a refund first.</p>
                <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
                    <button x-on:click="dismissLocal($el, $wire, { showDeleteOrderModal: false })" type="button" class="oo-btn">No, keep order</button>
                    <button wire:click="deleteOrder" type="button" class="oo-btn danger">Yes, cancel order</button>
                </div>
            </div>
        </div>
    @endif
    @if($showRefundModal)
        <div class="oo-modal-wrap" data-sheet>
            <form wire:submit.prevent="refundOrder" class="bg-white rounded-xl shadow-xl border border-slate-200 w-full max-w-md p-6 space-y-4" role="dialog" aria-modal="true">
                <div>
                    <h3 class="text-base font-bold text-slate-900">Refund &amp; cancel order {{ $refundOrderNumber }}</h3>
                    <p class="text-xs text-slate-600">{{ currency() }} {{ number_format($refundPaid, 2) }} has been paid. Refund all of it, or less to keep a cancellation fee (for example once glazing has started). Reserved frames and held lenses go back to stock; lenses already cut for this job do not.</p>
                </div>
                <div><label for="order-panel-refundamount" class="block text-xs font-semibold mb-1">Amount to refund ({{ currency() }}) *</label><input id="order-panel-refundamount" autocomplete="off" type="number" min="0.01" max="{{ $refundPaid }}" step="0.01" wire:model="refundAmount" class="ui-input w-full font-mono">
                    {{-- Worked out in the browser as the amount is typed. --}}<p class="mt-1 text-xs text-amber-800" x-data="{ paid: {{ (float) $refundPaid }} }" x-show="isNumeric($wire.refundAmount) && num($wire.refundAmount) < paid" x-cloak x-text="'Cancellation fee kept: ' + @js(currency()) + ' ' + money(paid - num($wire.refundAmount))"></p>
                    @error('refundAmount')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="order-panel-refundreasoncode" class="block text-xs font-semibold mb-1">Reason *</label><select id="order-panel-refundreasoncode" wire:model="refundReasonCode" class="ui-input w-full"><option value="">Choose a reason</option>@foreach(\App\Models\RefundLog::REASON_CODES as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
                    @error('refundReasonCode')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="order-panel-refundreason" class="block text-xs font-semibold mb-1">Details *</label><textarea id="order-panel-refundreason" wire:model="refundReason" rows="2" maxlength="500" class="ui-input w-full" placeholder="What happened and what was agreed with the customer"></textarea>
                    @error('refundReason')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div class="flex justify-end gap-2"><button type="button" x-on:click="dismissLocal($el, $wire, { showRefundModal: false })" class="oo-btn">Keep order</button><button type="submit" wire:confirm="Refund this payment and cancel the order? This cannot be undone." class="oo-btn danger">Refund &amp; cancel</button></div>
            </form>
        </div>
    @endif
    @if($showChangePartnerModal)
        @php $approver = $isManager; @endphp
        <div class="oo-modal-wrap" data-sheet>
            <form wire:submit.prevent="changePartner" class="bg-white rounded-xl shadow-xl border border-slate-200 w-full max-w-md p-6 space-y-4" role="dialog" aria-modal="true">
                <div>
                    <h3 class="text-base font-bold text-slate-900">Change partner clinic · {{ $changePartnerOrderNumber }}</h3>
                    <p class="text-xs text-slate-600">For a job entered under the wrong clinic. It moves from <strong class="text-slate-900">{{ $changePartnerFrom ?: 'its current clinic' }}</strong> to the clinic you choose, with its payments, stock and lab progress unchanged. Billing follows the new clinic's terms.</p>
                    @unless($approver)<p class="text-xs text-amber-800" style="margin-top:6px">A manager must approve this. The job stays with its current clinic until then.</p>@endunless
                </div>
                <div><label for="order-panel-changepartnerto" class="block text-xs font-semibold mb-1">Right partner clinic *</label>
                    <select id="order-panel-changepartnerto" wire:model="changePartnerTo" class="ui-input w-full"><option value="">Choose the clinic</option>@foreach(\App\Models\OpticalPartnerClinic::where('is_active', true)->orderBy('name')->get(['id', 'name']) as $partnerOption)@if($partnerOption->name !== $changePartnerFrom)<option value="{{ $partnerOption->id }}">{{ $partnerOption->name }}</option>@endif @endforeach</select>
                    @error('changePartnerTo')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="order-panel-changepartnerreason" class="block text-xs font-semibold mb-1">Reason *</label><textarea id="order-panel-changepartnerreason" wire:model="changePartnerReason" rows="2" maxlength="500" class="ui-input w-full" placeholder="For example: chosen by mistake at the desk; the job is from this clinic"></textarea>
                    @error('changePartnerReason')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div class="flex justify-end gap-2"><button type="button" x-on:click="dismissLocal($el, $wire, { showChangePartnerModal: false })" class="oo-btn">Keep as is</button><button type="submit" class="oo-btn primary">{{ $approver ? 'Move job' : 'Send for approval' }}</button></div>
            </form>
        </div>
    @endif
    @if($showSendToLabModal)
        <div class="oo-modal-wrap" data-sheet>
            <form wire:submit.prevent="sendToLab" class="bg-white rounded-xl shadow-xl border border-slate-200 w-full max-w-md p-6 space-y-4" role="dialog" aria-modal="true" aria-labelledby="send-lab-title">
                <h3 id="send-lab-title" class="text-base font-bold text-slate-900">Send to lab</h3>
                <div><label class="block text-xs font-semibold mb-1" for="lab-supplier">Lab</label>
                    <select id="lab-supplier" wire:model="labSupplierId" x-data x-on:change="const lead = parseInt($event.target.selectedOptions[0]?.dataset.lead, 10); const back = new Date(); back.setDate(back.getDate() + (lead || 0)); $wire.$set('expectedBack', lead ? back.toLocaleDateString('en-CA') : '', false)" class="ui-input w-full"><option value="">Not recorded</option>@foreach(\App\Models\Supplier::where('is_active', true)->orderBy('name')->get() as $lab)<option value="{{ $lab->id }}" data-lead="{{ $lab->lead_time_days }}">{{ $lab->name }}{{ $lab->lead_time_days ? ' · '.$lab->lead_time_days.' '.\Illuminate\Support\Str::plural('day', $lab->lead_time_days) : '' }}</option>@endforeach</select>
                    @error('labSupplierId')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    <button type="button" wire:click="$toggle('managingLabs')" class="mt-1 text-xs text-teal-700 underline" aria-expanded="{{ $managingLabs ? 'true' : 'false' }}">{{ $managingLabs ? 'Done with the lab list' : 'Add or change labs' }}</button></div>
                @if($managingLabs)
                    @php $labs = \App\Models\Supplier::where('is_active', true)->orderBy('name')->get(); @endphp
                    <div class="rounded-lg border border-slate-200 p-3 space-y-3" role="group" aria-label="Labs">
                        <ul class="divide-y divide-slate-100 text-sm max-h-40 overflow-auto">
                            @forelse($labs as $lab)
                                <li wire:key="lab-{{ $lab->id }}" class="flex items-center gap-2 py-1.5">
                                    <span class="flex-1 min-w-0 truncate">{{ $lab->name }}<span class="text-xs text-slate-500">{{ $lab->lead_time_days ? ' · '.$lab->lead_time_days.' '.\Illuminate\Support\Str::plural('day', $lab->lead_time_days) : '' }}</span></span>
                                    <button type="button" wire:click="editLab({{ $lab->id }})" class="text-xs text-amber-700 underline">Edit</button>
                                    <button type="button" wire:click="removeLab({{ $lab->id }})" wire:confirm="Remove {{ $lab->name }} from the labs? Past jobs keep its name." class="text-xs text-red-700 underline">Remove</button>
                                </li>
                            @empty
                                <li class="py-1.5 text-xs text-slate-500">No labs yet. Add the first one below.</li>
                            @endforelse
                        </ul>
                        <div class="space-y-2 border-t border-slate-200 pt-3">
                            <p class="text-xs font-semibold">{{ $labEditingId ? 'Change lab' : 'New lab' }}</p>
                            <div><label class="sr-only" for="lab-name">Lab name</label><input id="lab-name" autocomplete="off" wire:model="labName" wire:keydown.enter.prevent="saveLab" maxlength="255" placeholder="Lab name" class="ui-input w-full">@error('labName')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                            <div class="grid grid-cols-2 gap-2">
                                <div><label class="sr-only" for="lab-lead">Days to get the job back</label><input id="lab-lead" autocomplete="off" type="number" min="0" max="365" step="1" wire:model="labLeadDays" wire:keydown.enter.prevent="saveLab" placeholder="Days to return" class="ui-input w-full">@error('labLeadDays')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                                <div><label class="sr-only" for="lab-phone">Lab phone</label><input id="lab-phone" autocomplete="off" wire:model="labPhone" wire:keydown.enter.prevent="saveLab" maxlength="50" placeholder="Phone (optional)" class="ui-input w-full">@error('labPhone')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                            </div>
                            <div class="flex gap-2"><button type="button" wire:click="saveLab" class="oo-btn">{{ $labEditingId ? 'Save changes' : 'Add lab' }}</button>@if($labEditingId)<button type="button" wire:click="editLab" class="oo-btn">Cancel</button>@endif</div>
                        </div>
                    </div>
                @endif
                <div><label class="block text-xs font-semibold mb-1" for="expected-back">Expected back</label>
                    <input autocomplete="off" id="expected-back" type="date" min="{{ today()->toDateString() }}" wire:model="expectedBack" class="ui-input w-full">
                    <p class="mt-1 text-xs text-slate-500">Filled from the lab lead time. Used for the overdue list in Job Tracking.</p>
                    @error('expectedBack')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                @error('status')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                <div class="flex justify-end gap-2"><button type="button" x-on:click="dismissLocal($el, $wire, { showSendToLabModal: false })" class="oo-btn">Cancel</button><button type="submit" class="oo-btn primary">Send to lab</button></div>
            </form>
        </div>
    @endif
    @if($showConvertModal)
        @php $convertQuote = \App\Models\LensOrder::find($convertOrderId); @endphp
        <div class="oo-modal-wrap" data-sheet>
            <form wire:submit.prevent="confirmConvertQuotation" class="bg-white rounded-xl shadow-xl border border-slate-200 w-full max-w-md p-6 space-y-4" role="dialog" aria-modal="true" aria-labelledby="convert-title">
                <h3 id="convert-title" class="text-base font-bold text-slate-900">Convert quotation {{ $convertQuote?->order_id }}</h3>
                @if($convertQuote)
                    <fieldset class="space-y-2"><legend class="text-xs font-semibold mb-1">@if($convertQuote->isQuoteExpired())This quotation expired on {{ $convertQuote->quote_valid_until->format('d M Y') }}. @endif Charge:</legend>
                        <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model="convertPricing" value="keep"> The quoted prices ({{ currency() }} {{ number_format($convertQuote->total, 2) }})</label>
                        <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model="convertPricing" value="reprice"> Current prices for catalogue items and services</label>
                        @error('convertPricing')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                        @error('quote')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                    </fieldset>
                @endif
                <div><label class="block text-xs font-semibold mb-1" for="convert-deposit">Deposit ({{ currency() }})</label><input autocomplete="off" id="convert-deposit" type="number" min="0" step="0.01" wire:model="convertDeposit" class="ui-input w-full">
                    @error('convertDeposit')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    @error('paid_amount')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label class="block text-xs font-semibold mb-1" for="convert-method">Method</label><select id="convert-method" wire:model="convertMethod" class="ui-input w-full">@foreach(\App\Support\PaymentMethods::active(\App\Support\PaymentMethods::OPTICAL) as $methodKey => $methodLabel)<option value="{{ $methodKey }}">{{ $methodLabel }}</option>@endforeach</select></div>
                @error('order')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                <div class="flex justify-end gap-2"><button type="button" x-on:click="dismissLocal($el, $wire, { showConvertModal: false })" class="oo-btn">Cancel</button><button type="submit" class="oo-btn primary">Convert to order</button></div>
            </form>
        </div>
    @endif
    {{-- Always in the page: Take payment opens it in the browser (openLocal); only Record payment calls the server. --}}
        <div class="oo-modal-wrap" data-sheet data-keep data-payment-form x-show="$wire.showPaymentModal" x-cloak>
            <form wire:submit.prevent="recordPayment" class="bg-white rounded-xl shadow-xl border border-slate-200 w-full max-w-md p-6 space-y-4" role="dialog" aria-modal="true">
                <h3 class="text-base font-bold text-slate-900">Record order payment</h3>
                <div><label for="order-panel-paymentamount" class="block text-xs font-semibold mb-1">Amount ({{ currency() }})</label><input id="order-panel-paymentamount" autocomplete="off" type="number" min="0.01" step="0.01" wire:model="paymentAmount" class="ui-input w-full">@error('paymentAmount')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="order-panel-paymentmethod" class="block text-xs font-semibold mb-1">Method</label><select id="order-panel-paymentmethod" wire:model="paymentMethod" class="ui-input w-full">@foreach(\App\Support\PaymentMethods::active(\App\Support\PaymentMethods::OPTICAL) as $methodKey => $methodLabel)<option value="{{ $methodKey }}">{{ $methodLabel }}</option>@endforeach</select></div>
                <div class="flex justify-end gap-2"><button type="button" x-on:click="dismissLocal($el, $wire, { showPaymentModal: false })" class="oo-btn">Cancel</button><button type="submit" class="oo-btn primary">Record payment</button></div>
            </form>
        </div>
