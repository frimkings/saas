<div class="clinic-ui ui-page space-y-5">
    @include('livewire.optical.partials.order-ui')

    <div class="ui-heading flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-bold text-slate-900">Optical Order Management</h1>
            <p class="ui-muted text-sm">Track order lifecycle, lab progress, payments, collections, and remakes.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <x-guide-tour page="optical.orders" class="oo-btn" />
            <button wire:click="openCreateOrderModal" type="button" data-tour="opt-new-order" class="oo-btn primary" style="padding:9px 16px;font-size:13px">+ New order</button>
        </div>
    </div>

    <x-ui.flash />
    @if($errors->any() && ! $viewOrderId) <div class="oo-note red" role="alert">{{ $errors->first() }}</div> @endif

    <div class="ui-panel bg-white">
        <div class="oo-toolbar">
            <input autocomplete="off" type="search" data-tour="opt-order-search" wire:model.live.debounce.300ms="searchTerm" placeholder="Search order ID, customer, phone, frame or service…" class="ui-input text-sm" aria-label="Search orders">
            <span class="ui-muted" wire:loading.delay wire:target="searchTerm,setFilter,datePreset,dateFrom,dateTo,dateField,sourceFilter,partnerFilter,creatorFilter,clearFilters">Updating…</span>
        </div>
        <div class="oo-filters" data-tour="opt-order-filters">
            <label class="oo-f"><span>Date</span>
                <select wire:model.live="dateField" class="ui-input text-sm"><option value="created">Ordered on</option><option value="pickup">Pickup date</option></select>
            </label>
            <div class="oo-f" style="width:auto"><span>Dates</span><x-date-range from="dateFrom" to="dateTo" :presets="$dateField === 'pickup' ? 'upcoming' : 'activity'" max="none" clearable wire:key="orders-dates-{{ $dateField }}" /></div>
            <label class="oo-f"><span>Order source</span>
                <select wire:model.live="sourceFilter" class="ui-input text-sm"><option value="">All sources</option>@foreach(\App\Livewire\Optical\OpticalOrdersComponent::SOURCES as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
            </label>
            @if($sourceFilter === 'partner')
                <label class="oo-f"><span>Partner clinic</span>
                    <select wire:model.live="partnerFilter" class="ui-input text-sm"><option value="">All partner clinics</option>@foreach($partners as $partner)<option value="{{ $partner->id }}">{{ $partner->name }}{{ $partner->is_active ? '' : ' (inactive)' }}</option>@endforeach</select>
                </label>
            @endif
            <label class="oo-f"><span>Created by</span>
                <select wire:model.live="creatorFilter" class="ui-input text-sm"><option value="">All staff</option>@foreach($creators as $creator)<option value="{{ $creator->id }}">{{ $creator->name }}</option>@endforeach</select>
            </label>
            @if($narrowed || $statusFilter)<div class="oo-presets"><button type="button" class="oo-link" style="color:#b91c1c" wire:click="clearFilters">Clear all</button></div>@endif
        </div>
        <div class="oo-chips" data-tour="opt-order-status" style="padding:12px 16px;border-bottom:1px solid var(--clinic-line)" role="group" aria-label="Filter by status">
            @foreach(\App\Livewire\Optical\OpticalOrdersComponent::FILTERS as $key => $label)
                <button type="button" wire:click="setFilter('{{ $key }}')" class="oo-chip {{ $statusFilter === $key ? 'active' : '' }}" aria-pressed="{{ $statusFilter === $key ? 'true' : 'false' }}">{{ $label }}@if($filterCounts[$key] !== null)<b>{{ $filterCounts[$key] }}</b>@endif</button>
            @endforeach
            {{-- Awaiting Collection left the menu: its reminders and partner messages open from here. --}}
            <a href="{{ route('optical.collections') }}" wire:navigate data-tour="opt-collections" class="oo-link" style="margin-left:auto">Awaiting collection &amp; reminders →</a>
        </div>

        <div class="px-4 pt-3 space-y-2" data-tour="opt-order-bulk">
            @include('livewire.optical.partials.bulk-report', ['report' => $bulkReport])
            @if($ticked->isNotEmpty())
                @php $waiting = $ticked->where('status', 'Pending')->count(); @endphp
                <div class="oo-bulkbar" role="region" aria-label="Ticked orders">
                    <b>{{ $ticked->count() }} ticked</b>
                    <a href="{{ route('optical.orders.dockets', ['ids' => implode(',', $ticked->pluck('id')->all()), 'print' => 1]) }}" target="_blank" class="oo-btn" title="One A5 docket per page. Choose 2 pages per sheet in the print dialog to fit two on an A4.">Print dockets ({{ $ticked->count() }})</a>
                    @if($canBench)<button type="button" class="oo-btn primary" wire:click="openBulkSendToLab" @disabled(! $waiting)>Send to lab ({{ $waiting }})</button>@endif
                    <button type="button" class="oo-btn ml-auto" wire:click="clearSelection">Clear</button>
                </div>
            @endif
        </div>
        <div class="overflow-x-auto" data-tour="opt-order-list">
            <table class="oo-table w-full">
                <colgroup><col style="width:40px"><col class="c-order"><col class="c-cust"><col class="c-work"><col class="c-amt"><col class="c-pick"><col class="c-status"><col class="c-act"></colgroup>
                <thead>
                    <tr>
                        <th><input type="checkbox" class="oo-check" aria-label="Tick every order on this page"
                                   x-data="{ ids: @js($orders->pluck('id')->map(fn ($id) => (string) $id)->values()) }"
                                   x-bind:checked="ids.length && ids.every(id => $wire.selected.includes(id))"
                                   x-on:change="$wire.selected = $event.target.checked ? [...new Set([...$wire.selected, ...ids])] : $wire.selected.filter(id => ! ids.includes(id))"></th>
                        <th>Order</th>
                        <th>Customer</th>
                        <th>Work</th>
                        <th class="oo-num">Amount</th>
                        <th>Pickup</th>
                        <th>Status</th>
                        <th class="!text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($orders as $ord)
                        @php
                            $total = $ord->total;
                            $clinicBill = $clinicBills[$ord->id] ?? null;
                            $balance = $clinicBill ? (float) $clinicBill['balance'] : max(0, $total - (float) $ord->paid_amount);
                            [$badgeLabel, $badgeClass] = \App\Support\Optical\OrderPresenter::badge($ord->status);
                            $isReady = in_array($ord->status, ['Ready for Collection', 'Ready'], true);
                            $pickup = $ord->pickUpDate ? \Carbon\Carbon::parse($ord->pickUpDate) : null;
                            $late = $pickup && $pickup->lt(today()) && in_array($ord->status, ['Pending', 'Sent to Lab', 'In Production'], true);
                            $awaiting = $ord->lensLines->where('source', 'special_order')->where('status', 'ordered')->count();
                            $step = \App\Support\Optical\OrderPresenter::nextStep($ord);
                            $blocked = $isReady && $balance > 0 && ! ($ord->order_source === 'partner' && $ord->partner_billing_terms === 'on_account');
                            $canTakePayment = $ord->sale_id && ! in_array($ord->status, ['Quotation', 'Cancelled'], true);
                        @endphp
                        <tr wire:key="order-{{ $ord->id }}" class="{{ $viewOrderId === $ord->id ? 'oo-active' : '' }}" wire:click="openOrder({{ $ord->id }})">
                            <td onclick="event.stopPropagation()"><input type="checkbox" class="oo-check" value="{{ $ord->id }}" wire:model.live="selected" aria-label="Tick {{ $ord->order_id }}"></td>
                            <td>
                                <span class="oo-id" style="{{ $ord->status === 'Quotation' ? 'color:#6b21a8' : '' }}">{{ $ord->order_id }}</span>
                                <span class="oo-sub">{{ $ord->created_at?->format('d M Y') }}@if($ord->user) · by {{ $ord->user->name }}@endif @if($ord->remakeOf) · <span style="color:#92400e;font-weight:700">Remake</span>@endif</span>
                            </td>
                            <td><b>{{ $ord->display_customer_name }}</b>@if($ord->display_customer_phone)<span class="oo-sub">{{ $ord->display_customer_phone }}</span>@endif @if($ord->order_source === 'partner')<span class="oo-sub" style="color:#6b21a8;font-weight:700">Partner · {{ $ord->partnerClinic?->name ?? $ord->partner_clinic_name ?? '—' }}</span>@elseif($ord->order_source === 'walk_in')<span class="oo-sub">Walk-in</span>@endif</td>
                            <td><span style="display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">{{ $ord->frame_model_number ?: ($ord->serviceLines->pluck('description')->join(', ') ?: '—') }}</span></td>
                            <td class="oo-num">
                                <b>{{ currency() }} {{ number_format($total, 2) }}</b>
                                @if(in_array($ord->status, ['Quotation', 'Cancelled'], true))
                                @elseif($balance > 0)<span class="oo-sub" style="color:#b91c1c;font-weight:700">Due {{ currency() }} {{ number_format($balance, 2) }}</span>@if($clinicBill)<span class="oo-sub">on clinic bill</span>@endif
                                @elseif($clinicBill && $clinicBill['status'] === 'none')<span class="oo-sub">Not on clinic bill</span>
                                @else<span class="oo-sub" style="color:#047857;font-weight:700">Paid</span>@endif
                            </td>
                            <td style="white-space:nowrap">{{ $pickup?->format('d M Y') ?? '—' }}@if($late)<span class="oo-sub" style="color:#b91c1c;font-weight:700">Late</span>@elseif($isReady && $ord->ready_at)<span class="oo-sub">Waiting {{ (int) $ord->ready_at->diffInDays(now()) }}d</span>@endif</td>
                            <td>
                                <span class="oo-badge {{ $badgeClass }}">{{ $badgeLabel }}</span>
                                @if($ord->lab_branch_id && ($labLine = \App\Services\Optical\BranchLabService::label($ord)))<span class="oo-sub" style="color:#4338ca;font-weight:700">{{ $labLine }}</span>@endif
                                @if($awaiting)<span class="oo-sub" style="color:#92400e;font-weight:700">Awaiting {{ $awaiting }} {{ $awaiting === 1 ? 'lens' : 'lenses' }}</span>@endif
                            </td>
                            <td onclick="event.stopPropagation()">
                                <div class="oo-row-actions">
                                    @php $whatsApp = $isReady ? $notifier->whatsAppLink($ord, $ord->ready_notified_at ? \App\Services\OpticalCollectionNotifier::REMINDER : \App\Services\OpticalCollectionNotifier::READY) : null; @endphp
                                    @if($whatsApp)
                                        <a href="{{ $whatsApp }}" target="_blank" rel="noopener" wire:click="recordPanelWhatsApp({{ $ord->id }}, '{{ $ord->ready_notified_at ? \App\Services\OpticalCollectionNotifier::REMINDER : \App\Services\OpticalCollectionNotifier::READY }}')" title="Tell the customer on WhatsApp" aria-label="WhatsApp the customer" class="oo-btn wa wa-icon"><i class="fab fa-whatsapp" aria-hidden="true"></i></a>
                                    @else<span class="oo-slot"></span>@endif
                                    @if($blocked && $canTakePayment)
                                        <button type="button" x-on:click="openLocal($wire, { paymentOrderId: {{ $ord->id }}, paymentAmount: '{{ number_format(max(0, $ord->total - (float) $ord->paid_amount), 2, '.', '') }}', showPaymentModal: true }, $root.querySelector('[data-payment-form]'))" class="oo-btn warn">Take payment</button>
                                    @elseif($blocked)
                                        <span class="oo-btn warn cursor-default" title="This clinic order is paid on the patient's clinic bill. Take the payment at reception or the cashier.">Pay at clinic</span>
                                    @elseif($step && ! $awaiting && \App\Support\OpticalAccess::canMoveTo(auth()->user(), in_array($ord->status, ['Pending', 'Sent to Lab', 'In Production'], true) ? 'Sent to Lab' : 'Collected'))
                                        <button type="button" wire:click="{{ $step[1] }}" @if($step[2]) wire:confirm="{{ $step[2] }}" @endif class="oo-btn primary">{{ $step[0] }}</button>
                                    @else<span class="oo-slot"></span>@endif
                                    <button type="button" wire:click="openOrder({{ $ord->id }})" class="oo-btn">View</button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="ui-empty"><p class="ui-muted text-sm">No orders match these filters.</p>@if($narrowed || $statusFilter)<button type="button" class="oo-btn" wire:click="clearFilters">Clear filters</button>@endif</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-3 border-t border-slate-200">{{ $orders->links() }}</div>
    </div>

    @include('livewire.optical.partials.bulk-send-to-lab', ['count' => $ticked->where('status', 'Pending')->count()])
    @include('livewire.optical.partials.order-panel')
</div>
