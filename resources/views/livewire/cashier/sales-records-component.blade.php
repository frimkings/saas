@php
    $label = 'mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500';
    $chip = 'inline-flex items-center whitespace-nowrap rounded-md px-2 py-1 text-xs font-semibold';
    $refundTone = $filterRefunded === null ? 'ui-button-secondary' : ($filterRefunded === 1 ? 'ui-button-danger' : 'ui-button-primary');
@endphp
<div class="clinic-ui ui-page space-y-5">
<x-ui.flash />

    <div class="ui-heading">
        <div>
            <h1>{{ ucfirst($businessLine) }} sales records</h1>
            <p class="ui-muted">Viewing records for period: {{ $fromDate }} to {{ $toDate }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <x-guide-tour page="clinic.sales" :context="['previous' => $hasLegacyPayments, 'scans' => $showScanFilter, 'old' => $oldBalancesCollected > 0, 'whatsapp' => \App\Http\Controllers\Cashier\ReceiptWhatsAppController::enabled(), 'earnedRefunds' => \App\Models\Sales::earnedServiceRefundsAllowed()]" />
                @if($hasLegacyPayments)<x-ui.button :href="route('admin.sales-records.previous')" data-tour="sales-previous">Previous software payments</x-ui.button>@endif
            </div>
        </div>
        <div class="flex flex-wrap gap-2" data-tour="sales-totals">
            @if($totalDiscounts > 0)
                <div class="rounded-xl border border-violet-200 bg-violet-50 px-6 py-2 text-violet-900">
                    <p class="text-xs font-semibold uppercase tracking-wide text-violet-700">Discounts given</p>
                    <p class="text-xl font-semibold">{{ currency() }} {{ number_format($totalDiscounts, 2) }}</p>
                </div>
            @endif
            @if($oldBalancesCollected > 0)
                <div class="rounded-xl border border-amber-200 bg-amber-50 px-6 py-2 text-amber-900" data-tour="sales-old-balances" title="Paid in these dates on balances brought in from the previous software. Not in Total sales: those bills were made before Nexus.">
                    <p class="text-xs font-semibold uppercase tracking-wide text-amber-700">Old balances collected</p>
                    <p class="text-xl font-semibold">{{ currency() }} {{ number_format($oldBalancesCollected, 2) }}</p>
                </div>
            @endif
            <div class="rounded-xl bg-teal-700 px-6 py-2 text-white">
                <p class="text-xs font-semibold uppercase tracking-wide text-teal-100">Total sales (not refunded){{ ['only' => ' · scans only', 'exclude' => ' · without scans'][$scanFilter] ?? '' }}</p>
                <p class="text-xl font-semibold">{{ currency() }} {{ number_format($totalSales, 2) }}</p>
            </div>
        </div>
    </div>

    <div class="ui-panel grid items-end gap-2 px-6 py-6 sm:grid-cols-2 {{ $showScanFilter ? 'lg:grid-cols-[3fr_3fr_2fr_4fr_2fr]' : 'lg:grid-cols-[3fr_3fr_4fr_2fr]' }}" data-tour="sales-filters">
        <div>
            <label for="sales-search" class="{{ $label }}">Live search</label>
            <input id="sales-search" wire:model.live.debounce.300ms="searchTerm" type="search" class="ui-input" placeholder="Name or TXN ID">
        </div>
        <div>
            <span class="{{ $label }}">Date range</span>
            <x-date-range from="fromDate" to="toDate" presets="finance" />
        </div>
        @if($showScanFilter)
            <div data-tour="sales-scan-filter">
                <label for="sales-scan-filter" class="{{ $label }}">Diagnostic scans</label>
                <select id="sales-scan-filter" wire:model.live="scanFilter" class="ui-input">
                    <option value="">All sales</option>
                    <option value="only">Scans only</option>
                    <option value="exclude">Without scans</option>
                </select>
            </div>
        @endif
        <div>
            <span class="{{ $label }}">Status &amp; export</span>
            <div class="flex gap-1">
                <button type="button" wire:click="toggleRefundFilter" class="ui-button {{ $refundTone }} flex-1" title="Show all, refunded or not refunded sales">
                    @if($filterRefunded === null) All @elseif($filterRefunded === 1) Refunded @else Not refunded @endif
                </button>
                <button type="button" wire:click="sortBy('total_amount')" class="ui-button ui-button-secondary flex-1">
                    Amount @if($sortColumn === 'total_amount')<i class="fas fa-sort-{{ $sortDirection === 'asc' ? 'up' : 'down' }}" aria-hidden="true"></i>@endif
                </button>
                @if(\App\Services\LicenseService::has(\App\Support\Feature::SALES_EXPORT))<button type="button" wire:click="exportCSV" class="ui-button ui-button-secondary flex-1"><i class="fas fa-file-csv" aria-hidden="true"></i>CSV</button>@endif
            </div>
        </div>
        <button type="button" wire:click="resetFilters" class="ui-button ui-button-secondary w-full">Reset</button>
    </div>

    <section class="ui-panel" data-tour="sales-list">
        <div class="ui-table-wrap">
            <table class="ui-table">
                <thead>
                    <tr>
                        <th>Date / TXN ID</th>
                        <th>Patient</th>
                        <th class="ui-number">Amount</th>
                        <th class="text-center">Status</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($sales as $sale)
                        <tr>
                            <td>
                                <span class="block font-semibold">{{ $sale->created_at->format('M d, Y') }}</span>
                                <span class="font-mono text-xs text-teal-800">{{ $sale->transaction_id }}</span>
                                @if($sale->isOldBalance())<span class="{{ $chip }} ml-1 bg-amber-100 text-amber-800" title="A balance brought in from the previous software. It is not in Total sales.">Old balance</span>@endif
                                @if(isset($scanOrders[$sale->id]))<span class="{{ $chip }} ml-1 bg-sky-100 text-sky-800" title="Diagnostic scan sale, Scan Desk order {{ $scanOrders[$sale->id] }}">Scan · {{ $scanOrders[$sale->id] }}</span>@endif
                            </td>
                            <td>
                                <span class="block font-semibold">{{ $sale->customer_display_name }}</span>
                                <span class="text-xs text-slate-500">{{ $sale->isOldBalance() ? 'From previous software' : 'By: '.($sale->user->name ?? 'N/A') }}</span>
                            </td>
                            <td class="ui-number">
                                <span class="block font-semibold">{{ currency() }} {{ number_format($sale->total_amount, 2) }}</span>
                                @if((float) $sale->discount_amount > 0)
                                    <span class="block text-xs text-violet-700" title="{{ $sale->approvedBy ? 'Approved by '.$sale->approvedBy->name : '' }}">
                                        after {{ currency() }} {{ number_format($sale->discount_amount, 2) }} discount{{ $sale->discount_type === 'percentage' ? ' ('.rtrim(rtrim(number_format((float) $sale->discount_value, 2), '0'), '.').'%)' : '' }}
                                    </span>
                                @endif
                            </td>
                            <td class="text-center">
                                @if($sale->is_refunded)
                                    <span class="{{ $chip }} bg-red-100 text-red-800">Refunded</span>
                                @else
                                    @if($sale->payment_status === 'partial')
                                        <span class="{{ $chip }} bg-amber-100 text-amber-800" title="The patient still owes part of this bill">Part paid</span>
                                    @elseif($sale->payment_status === 'unpaid')
                                        <span class="{{ $chip }} bg-amber-100 text-amber-800">Unpaid</span>
                                    @else
                                        <span class="{{ $chip }} bg-green-100 text-green-800">Paid</span>
                                    @endif
                                @endif
                            </td>
                            <td>
                                <div class="flex items-center justify-end gap-1">
                                    <button type="button" onclick="viewSaleDetails('sale-{{ $sale->id }}')" class="ui-button ui-button-secondary" title="View items" aria-label="View items in {{ $sale->transaction_id }}">
                                        <i class="fas fa-eye" aria-hidden="true"></i>
                                    </button>
                                    @if(!$sale->is_refunded && !$sale->isOldBalance())
                                        @if($sale->pendingRefundLog)
                                            <span class="{{ $chip }} bg-amber-100 text-amber-800" title="Refund awaiting approval"><i class="fas fa-clock mr-1" aria-hidden="true"></i>{{ ucfirst($sale->pendingRefundLog->status) }}</span>
                                        @else
                                            <button type="button" wire:click="initiateRefund({{ $sale->id }})" class="ui-button ui-button-danger" title="Request refund" aria-label="Request refund for {{ $sale->transaction_id }}">
                                                <i class="fas fa-undo" aria-hidden="true"></i>
                                            </button>
                                        @endif
                                    @endif
                                </div>

                                {{-- Sale data read by the View button --}}
                                <div id="sale-{{ $sale->id }}" class="hidden">
                                    <div class="patient">{{ $sale->customer_display_name }}</div>
                                    <div class="transaction-id">{{ $sale->transaction_id }}</div>
                                    <div class="total">{{ number_format($sale->total_amount, 2) }}</div>
                                    <div class="gross">{{ number_format((float) $sale->total_amount + (float) $sale->discount_amount, 2) }}</div>
                                    <div class="discount">{{ (float) $sale->discount_amount > 0 ? number_format($sale->discount_amount, 2) : '' }}</div>
                                    <div class="discount-note">{{ (float) $sale->discount_amount > 0 ? trim(($sale->discount_type === 'percentage' ? rtrim(rtrim(number_format((float) $sale->discount_value, 2), '0'), '.').'%' : '').($sale->approvedBy ? ' · approved by '.$sale->approvedBy->name : ''), ' ·') : '' }}</div>
                                    <div class="items">
                                        @if($sale->isOldBalance() && $sale->items->reject->is_empty_line->isEmpty())
                                            <div class="item">
                                                <span class="product-name">Balance from previous software, invoice #{{ $sale->old_invoice_number }}</span>
                                                <span class="quantity">1</span>
                                                <span class="subtotal">{{ number_format($sale->total_amount, 2) }}</span>
                                            </div>
                                        @endif
                                        @foreach($sale->items->reject->is_empty_line as $item)
                                            <div class="item">
                                                <span class="product-name">{{ $item->display_product_name }}{{ $item->is_on_hold ? ' (on hold until paid)' : '' }}</span>
                                                <span class="quantity">{{ $item->shown_quantity }}</span>
                                                <span class="subtotal">{{ number_format($item->shown_subtotal, 2) }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="ui-empty italic text-slate-500">No sales found matching your criteria.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-slate-200 px-6 py-2">{{ $sales->links() }}</div>
    </section>

    {{-- Sale details (filled by viewSaleDetails) --}}
    <div id="viewSaleModal" wire:ignore.self class="fixed inset-0 z-[1060] hidden items-center justify-center bg-slate-900/50 px-6 py-6" onclick="if (event.target === this) closeSaleDetails()">
        <div class="ui-panel flex max-h-[90vh] w-full max-w-lg flex-col bg-white shadow-xl" role="dialog" aria-modal="true" aria-labelledby="sale-details-title">
            <div class="ui-panel-heading shrink-0">
                <h2 id="sale-details-title">Sale details</h2>
                <button type="button" class="ui-button ui-button-secondary" onclick="closeSaleDetails()" aria-label="Close dialog">Close</button>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto px-6 py-4" id="modalContent"></div>
            <div class="flex shrink-0 flex-wrap justify-end gap-2 border-t border-slate-200 bg-slate-50 px-6 py-2">
                <button type="button" class="ui-button ui-button-secondary" onclick="closeSaleDetails()">Close</button>
                @if($businessLine === 'clinic' && \App\Services\Visits\PatientVisits::enabled())
                    <button type="button" onclick="printVisitReceipt()" class="ui-button ui-button-secondary"><i class="fas fa-file-invoice" aria-hidden="true"></i>Visit receipt</button>
                @endif
                @if(\App\Http\Controllers\Cashier\ReceiptWhatsAppController::enabled())
                    <button type="button" onclick="whatsAppCurrentReceipt()" class="ui-button ui-button-secondary" title="Opens WhatsApp on the patient's number with a link to this receipt; press Send there"><i class="fab fa-whatsapp text-green-600" aria-hidden="true"></i>WhatsApp</button>
                @endif
                <button type="button" onclick="printCurrentReceipt()" class="ui-button ui-button-primary" id="printBtn"><i class="fas fa-print" aria-hidden="true"></i>Print receipt</button>
            </div>
        </div>
    </div>

    {{-- Request refund --}}
    <div id="initiateRefundModal" wire:ignore.self class="fixed inset-0 z-[1060] hidden items-center justify-center bg-slate-900/50 px-6 py-6">
        {{-- Fits a laptop screen: header and buttons stay put, only the middle scrolls. --}}
        <div class="ui-panel flex max-h-[90vh] w-full max-w-lg flex-col bg-white shadow-xl" role="dialog" aria-modal="true" aria-labelledby="refund-dialog-title">
            <div class="ui-panel-heading shrink-0 bg-amber-50">
                <h2 id="refund-dialog-title"><i class="fas fa-undo mr-2 text-amber-700" aria-hidden="true"></i>Request refund</h2>
                <button type="button" class="ui-button ui-button-secondary" wire:click="cancelRefundInitiation" aria-label="Close dialog">Close</button>
            </div>
            <div class="min-h-0 flex-1 space-y-3 overflow-y-auto px-6 py-4">
                @if($initiatingRefundSale)
                    <p class="rounded-md bg-sky-50 px-2 py-1 text-xs text-sky-900">
                        <strong>#{{ $initiatingRefundSale->transaction_id }}</strong> ({{ currency() }} {{ number_format($initiatingRefundSale->total_amount, 2) }}) · a manager approves it first.@if($refundFeeExcluded)
                        <span class="text-amber-800"><i class="fas fa-lock" aria-hidden="true"></i> The consultation fee is not included (consultation saved).</span>@endif
                    </p>
                    @php($preview = $this->refundPreview())
                    <fieldset data-tour="sales-refund-lines">
                        <legend class="{{ $label }}">Items to refund</legend>
                        <ul class="max-h-40 divide-y divide-slate-200 overflow-y-auto rounded-md border border-slate-200 text-sm">
                            @foreach($preview['lines'] as $line)
                                <li class="flex items-center gap-2 px-2 py-1 {{ $line['refundable'] ? '' : 'bg-slate-50 text-slate-500' }}" wire:key="refund-line-{{ $line['id'] }}">
                                    @if($line['refundable'])
                                        <input type="checkbox" id="refund-line-{{ $line['id'] }}" value="{{ $line['id'] }}" wire:model.live="initiateRefundItemIds">
                                    @else
                                        <i class="fas fa-lock w-[13px] text-slate-400" aria-hidden="true"></i>
                                    @endif
                                    <label for="refund-line-{{ $line['id'] }}" class="min-w-0 flex-1 truncate" @if($line['why']) title="{{ $line['why'] }}" @endif>
                                        {{ $line['name'] }} &times; {{ $line['quantity'] }}@if($line['held'])<span class="ml-1 text-xs text-amber-700">(on hold)</span>@endif
                                        @if($line['why'])<span class="ml-1 text-xs">· {{ $line['short'] }}</span>@endif
                                        @if($line['note'] ?? null)<span class="ml-1 text-xs text-amber-700">· {{ $line['note'] }}</span>@endif
                                    </label>
                                    <span class="ui-number whitespace-nowrap">{{ currency() }} {{ number_format($line['amount'], 2) }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @error('initiateRefundItemIds')<p class="ui-error" role="alert">Tick at least one item to refund.</p>@enderror
                    </fieldset>
                    @if($preview['money'] && $initiateRefundItemIds)
                        @php($money = $preview['money'])
                        <div class="rounded-md border border-slate-200 px-2 py-1 text-sm" data-tour="sales-refund-money">
                            <p class="flex justify-between gap-2"><span>Value of the ticked items</span><span class="ui-number">{{ currency() }} {{ number_format($money['value'], 2) }}</span></p>
                            @if($money['insurer'] > 0)
                                <p class="flex justify-between gap-2 text-slate-600"><span>Insurer's share (off its claim)</span><span class="ui-number">{{ currency() }} {{ number_format($money['insurer'], 2) }}</span></p>
                            @endif
                            <p class="flex justify-between gap-2 font-semibold"><span>Money back to the patient</span><span class="ui-number">{{ currency() }} {{ number_format($money['cash'], 2) }}</span></p>
                            @if($money['reduces_bill'])
                                <p class="text-xs text-slate-600" title="The ticked items come off the bill, and only what was paid above the new bill goes back.">
                                    Part paid: {{ currency() }} {{ number_format($money['owing'], 2) }} still owed; the items come off the bill. Owed afterwards: <strong>{{ currency() }} {{ number_format($money['balance_after'], 2) }}</strong>.
                                </p>
                            @endif
                        </div>
                    @endif
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div>
                            <label for="refund-type" class="{{ $label }}">Request type</label>
                            <select id="refund-type" wire:model="initiateRefundType" class="ui-input" title="A void cancels a sale entered by mistake today, before the day is closed. The owner approves it." aria-invalid="{{ $errors->has('initiateRefundType') ? 'true' : 'false' }}">
                                <option value="refund">Refund</option>
                                <option value="void">Void (today's mistake)</option>
                            </select>
                            @error('initiateRefundType')<p class="ui-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="refund-code" class="{{ $label }}">Reason code</label>
                            <select id="refund-code" wire:model="initiateRefundReasonCode" class="ui-input" aria-invalid="{{ $errors->has('initiateRefundReasonCode') ? 'true' : 'false' }}">
                                <option value="">Select a reason</option>
                                @foreach(\App\Models\RefundLog::REASON_CODES as $code => $reasonLabel)
                                    <option value="{{ $code }}">{{ $reasonLabel }}</option>
                                @endforeach
                            </select>
                            @error('initiateRefundReasonCode')<p class="ui-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <div>
                        <label for="refund-reason" class="{{ $label }}">Reason <span class="text-red-600">*</span> <span class="font-normal normal-case tracking-normal" id="refund-reason-hint">(at least 10 characters)</span></label>
                        <textarea id="refund-reason" wire:model="initiateRefundReason" class="ui-input" rows="2" placeholder="Describe why the customer is requesting a refund…"
                                  aria-invalid="{{ $errors->has('initiateRefundReason') ? 'true' : 'false' }}" aria-describedby="refund-reason-hint"></textarea>
                        @error('initiateRefundReason')<p class="ui-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endif
            </div>
            <div class="flex shrink-0 justify-end gap-2 border-t border-slate-200 bg-slate-50 px-6 py-2">
                <button type="button" class="ui-button ui-button-secondary" wire:click="cancelRefundInitiation">Cancel</button>
                <button type="button" class="ui-button ui-button-primary" wire:click="submitRefundRequest"><i class="fas fa-paper-plane" aria-hidden="true"></i>Submit request</button>
            </div>
        </div>
    </div>

    <script>
        // Closing tags in strings are written <\/…> so HTML parsers don't end the script early
        // (Livewire's one-root check parses the component with DOMDocument).
        let currentSaleId = null;

        function escapeHtml(value) {
            const div = document.createElement('div');
            div.textContent = value ?? '';
            return div.innerHTML;
        }

        function salesDialog(id, open) {
            const dialog = document.getElementById(id);
            if (!dialog) return;
            dialog.classList.toggle('hidden', !open);
            dialog.classList.toggle('flex', open);
        }

        function closeSaleDetails() { salesDialog('viewSaleModal', false); }

        function viewSaleDetails(saleDataId) {
            const saleDiv = document.getElementById(saleDataId);
            if (!saleDiv) {
                window.appAlert('Sale not found', 'This sale could not be shown. Refresh the page and try again.', 'error');
                return;
            }

            const patient = escapeHtml(saleDiv.querySelector('.patient').textContent);
            const transactionId = escapeHtml(saleDiv.querySelector('.transaction-id').textContent);
            const total = escapeHtml(saleDiv.querySelector('.total').textContent);
            const gross = escapeHtml(saleDiv.querySelector('.gross').textContent);
            const discount = escapeHtml(saleDiv.querySelector('.discount').textContent.trim());
            const discountNote = escapeHtml(saleDiv.querySelector('.discount-note').textContent.trim());
            currentSaleId = saleDataId.replace('sale-', '');

            let rows = '';
            saleDiv.querySelectorAll('.item').forEach(item => {
                rows += `<tr>
                    <td>${escapeHtml(item.querySelector('.product-name').textContent)}<\/td>
                    <td class="text-center">${escapeHtml(item.querySelector('.quantity').textContent)}<\/td>
                    <td class="ui-number">{{ currency() }} ${escapeHtml(item.querySelector('.subtotal').textContent)}<\/td>
                <\/tr>`;
            });

            document.getElementById('modalContent').innerHTML = `
                <div class="mb-2 flex justify-between gap-2 text-sm text-slate-600">
                    <span><strong>Patient:<\/strong> ${patient}<\/span>
                    <span><strong>ID:<\/strong> ${transactionId}<\/span>
                <\/div>
                <div class="ui-table-wrap"><table class="ui-table">
                    <thead><tr><th>Item<\/th><th class="text-center">Qty<\/th><th class="ui-number">Subtotal<\/th><\/tr><\/thead>
                    <tbody>${rows}<\/tbody>
                <\/table><\/div>
                ${discount ? `<div class="mt-2 space-y-0.5 text-right text-sm text-slate-600">
                    <p>Subtotal: {{ currency() }} ${gross}<\/p>
                    <p class="text-violet-700">Discount${discountNote ? ` (${discountNote})` : ''}: −{{ currency() }} ${discount}<\/p>
                <\/div>` : ''}
                <p class="mt-2 text-right text-lg font-semibold text-teal-800">Grand total: {{ currency() }} ${total}<\/p>`;

            salesDialog('viewSaleModal', true);
        }

        function openReceiptWindow(url) {
            const printWindow = window.open(url, '_blank', 'width=302,height=600');
            if (!printWindow) {
                window.appAlert('Pop-up blocked', 'Please allow pop-ups for this site to print receipts.', 'warning');
            }
            return printWindow;
        }

        /** The whole visit this sale belongs to, on one receipt. */
        function printVisitReceipt() {
            if (currentSaleId) openReceiptWindow(`{{ url('/cashier/visit-receipt/sale') }}/${currentSaleId}`);
        }

        /** Saves the receipt PDF and opens WhatsApp on the patient's number with its link (owner switch). */
        function whatsAppCurrentReceipt() {
            if (!currentSaleId) return;
            window.open(`{{ $businessLine === 'optical' ? url('/optical/receipt') : url('/cashier/receipt') }}/${currentSaleId}/whatsapp`, '_blank', 'noopener');
        }

        function printCurrentReceipt() {
            if (!currentSaleId) return;
            const printWindow = openReceiptWindow(`{{ $businessLine === 'optical' ? url('/optical/receipt') : url('/cashier/receipt') }}/${currentSaleId}?change=0`);
            if (printWindow) {
                printWindow.onload = function () {
                    setTimeout(() => { printWindow.focus(); printWindow.print(); }, 250);
                };
            }
        }

        window.addEventListener('show-initiateRefundModal', () => salesDialog('initiateRefundModal', true));
        window.addEventListener('hide-initiateRefundModal', () => salesDialog('initiateRefundModal', false));
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            const refund = document.getElementById('initiateRefundModal');
            if (refund && !refund.classList.contains('hidden')) @this.cancelRefundInitiation();
            else closeSaleDetails();
        });
    </script>
</div>
