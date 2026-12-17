<section>
<div x-data="{
    checkoutInProgress: false,
    pendingCartsOpen: false,
    darkMode: false,
    initTheme() {
        const saved = localStorage.getItem('posDarkMode');
        this.darkMode = saved === null ? false : saved === '1';
    },
    toggleDarkMode() {
        this.darkMode = !this.darkMode;
        localStorage.setItem('posDarkMode', this.darkMode ? '1' : '0');
    },
    handleConfirmCheckout() { @this.checkout(); },
    handleSellWithoutPendingDiscount() { @this.sellWithoutPendingDiscount(); }
}"
x-init="initTheme()"
@confirm-checkout.window="handleConfirmCheckout()"
@sell-without-pending-discount.window="handleSellWithoutPendingDiscount()"
x-on:show-pending-carts.window="pendingCartsOpen = true"
@close-pending-carts-modal.window="pendingCartsOpen = false"
@pos-cart-loaded.window="$nextTick(() => document.querySelector('.pos-checkout')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))"
>

{{-- ===================================================================
     RECEIPT MODAL
     =================================================================== --}}
@if($showReceipt && $receiptData)
<div class="pos-overlay" style="z-index:9999;">
    <div class="pos-receipt-dialog">
        <div class="pos-receipt-header">
            <span><i class="fas fa-check-circle mr-2"></i>Sale Complete — Receipt Ready</span>
            <button wire:click="dismissReceipt"><i class="fas fa-times"></i></button>
        </div>
        <div class="pos-receipt-body">
            <div class="pos-receipt-paper">
                <div style="text-align:center; padding-bottom:8px; border-bottom:2px dashed #333; margin-bottom:8px;">
                    @if(!empty($receiptData['clinic_logo']))
                        <img src="{{ $receiptData['clinic_logo'] }}" style="max-width:110px; max-height:58px; object-fit:contain; margin-bottom:5px;" alt="Clinic Logo">
                    @endif
                    <div style="font-size:14px; font-weight:900;">{{ $receiptData['clinic_name'] }}</div>
                    @if($receiptData['clinic_address'])<div style="font-size:10px; color:#555;">{{ $receiptData['clinic_address'] }}</div>@endif
                    @if($receiptData['clinic_contact'])<div style="font-size:10px;">Tel: {{ $receiptData['clinic_contact'] }}</div>@endif
                    @if($receiptData['clinic_email'])<div style="font-size:10px;">{{ $receiptData['clinic_email'] }}</div>@endif
                    <div style="margin-top:6px; font-size:10px;"><strong>TXN#: {{ $receiptData['transaction_id'] }}</strong></div>
                    <div style="font-size:10px; color:#555;">{{ $receiptData['created_at'] }}</div>
                </div>
                @if($receiptData['patient'])
                    <div style="font-size:10px; padding-bottom:6px; border-bottom:1px dashed #999; margin-bottom:6px;">
                        <div style="font-weight:bold; margin-bottom:2px;">PATIENT:</div>
                        <div>{{ $receiptData['patient']['name'] }}</div>
                        <div>Tel: {{ $receiptData['patient']['contact'] }}</div>
                        <div>ID: {{ $receiptData['patient']['pxnumber'] }}</div>
                    </div>
                @elseif(!empty($receiptData['customer_name']))
                    <div style="font-size:10px; padding-bottom:6px; border-bottom:1px dashed #999; margin-bottom:6px;">
                        <div style="font-weight:bold; margin-bottom:2px;">CUSTOMER:</div>
                        <div>{{ $receiptData['customer_name'] }}</div>
                    </div>
                @endif
                <table style="width:100%; border-collapse:collapse; margin-bottom:6px;">
                    <thead><tr style="border-bottom:1px solid #333;">
                        <th style="text-align:left; padding:3px 2px; font-size:10px; width:46%;">ITEM</th>
                        <th style="text-align:center; padding:3px 2px; font-size:10px; width:10%;">QTY</th>
                        <th style="text-align:right; padding:3px 2px; font-size:10px; width:22%;">PRICE</th>
                        <th style="text-align:right; padding:3px 2px; font-size:10px; width:22%;">TOTAL</th>
                    </tr></thead>
                    <tbody>
                        @foreach($receiptData['items'] as $item)
                            <tr style="border-bottom:1px dotted #eee;">
                                <td style="padding:3px 2px; font-size:10px; vertical-align:top; overflow-wrap:anywhere;">{{ $item['name'] }}</td>
                                <td style="text-align:center; padding:3px 2px; font-size:10px;">{{ $item['quantity'] }}</td>
                                <td style="text-align:right; padding:3px 2px; font-size:10px;">{{ currency() }} {{ number_format($item['selling_price'], 2) }}</td>
                                <td style="text-align:right; padding:3px 2px; font-size:10px;">{{ currency() }} {{ number_format($item['subtotal'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div style="border-top:2px solid #333; padding-top:6px; margin-top:4px;">
                    @if(isset($receiptData['discount_amount']) && $receiptData['discount_amount'] > 0)
                        <div style="display:flex; justify-content:space-between; font-size:11px; color:#777; margin-bottom:2px;"><span>SUBTOTAL</span><span>{{ currency() }} {{ number_format($receiptData['gross_amount'], 2) }}</span></div>
                        <div style="display:flex; justify-content:space-between; font-size:11px; color:#e67e22; font-weight:bold; margin-bottom:4px;">
                            <span>DISCOUNT ({{ $receiptData['discount_type'] === 'percentage' ? number_format($receiptData['discount_value'], 0).'%' : currency().' '.number_format($receiptData['discount_value'], 2) }})</span>
                            <span>-{{ currency() }} {{ number_format($receiptData['discount_amount'], 2) }}</span>
                        </div>
                    @endif
                    <div style="display:flex; justify-content:space-between; font-size:13px; font-weight:900;"><span>TOTAL</span><span>{{ currency() }} {{ number_format($receiptData['total_amount'], 2) }}</span></div>
                    @if(!empty($receiptData['insurer_name']) && (float) ($receiptData['insurer_amount'] ?? 0) > 0)
                        <div style="display:flex; justify-content:space-between; font-size:11px; margin-top:3px;"><span>BILLED TO {{ strtoupper($receiptData['insurer_name']) }}</span><span>{{ currency() }} {{ number_format($receiptData['insurer_amount'], 2) }}</span></div>
                    @endif
                    @if(!empty($receiptData['payments']))
                        @foreach($receiptData['payments'] as $p)
                            <div style="display:flex; justify-content:space-between; font-size:11px; margin-top:3px;">
                                <span>PAID <span style="font-size:9px; color:#777; text-transform:uppercase;">({{ $p['method'] }})</span></span>
                                <span>{{ currency() }} {{ number_format($p['amount'], 2) }}</span>
                            </div>
                        @endforeach
                        @if(count($receiptData['payments']) > 1)
                            <div style="display:flex; justify-content:space-between; font-size:11px; margin-top:2px; font-weight:bold; border-top:1px dashed #ccc; padding-top:2px;"><span>TOTAL PAID</span><span>{{ currency() }} {{ number_format($receiptData['amount_paid'], 2) }}</span></div>
                        @endif
                    @elseif(isset($receiptData['amount_paid']) && $receiptData['amount_paid'] > 0)
                        <div style="display:flex; justify-content:space-between; font-size:11px; margin-top:3px;"><span>PAID</span><span>{{ currency() }} {{ number_format($receiptData['amount_paid'], 2) }}</span></div>
                    @endif
                    @if($receiptData['change'] > 0)
                        <div style="display:flex; justify-content:space-between; font-size:11px; margin-top:2px; font-weight:bold; color:#1a7a4a;"><span>CHANGE</span><span>{{ currency() }} {{ number_format($receiptData['change'], 2) }}</span></div>
                    @endif
                    @if(isset($receiptData['balance']) && $receiptData['balance'] > 0)
                        <div style="display:flex; justify-content:space-between; font-size:11px; margin-top:4px; font-weight:bold; color:#c0392b; border-top:1px dashed #ccc; padding-top:4px;"><span>BALANCE DUE</span><span>{{ currency() }} {{ number_format($receiptData['balance'], 2) }}</span></div>
                    @endif
                </div>
                <div style="text-align:center; margin-top:10px; padding-top:6px; border-top:1px dashed #999; font-size:9px; color:#555;">
                    <div>Thank you for your business!</div>
                    <div>Please keep this receipt for your records.</div>
                    <div style="margin-top:4px;">Served by: <strong>{{ $receiptData['served_by'] }}</strong></div>
                    <div>{{ now()->format('M d, Y h:i A') }}</div>
                </div>
            </div>
        </div>
        @php
            $printData = array_merge($receiptData, ['printed_at' => now()->format('M d, Y h:i A')]);
            $encodedPrintData = base64_encode(json_encode($printData));
        @endphp
        @if(!empty($receiptData['sale_id']) && \App\Http\Controllers\Cashier\ReceiptWhatsAppController::enabled())
            @php
                $waPhone = $receiptData['patient']['contact'] ?? '';
                $waPhone = ($waPhone === 'N/A' || trim((string) $waPhone) === '') ? ($receiptData['customer_phone'] ?? '') : $waPhone;
                $waBase = route('cashier.receipt.whatsapp', ['saleId' => $receiptData['sale_id'], 'change' => $receiptData['change'] ?? 0]);
            @endphp
            <div class="pos-receipt-wa" x-data="{ phone: @js((string) $waPhone), base: @js($waBase) }">
                <label for="pos-wa-phone"><i class="fab fa-whatsapp"></i> Send to</label>
                <input id="pos-wa-phone" type="tel" x-model="phone" placeholder="Patient's phone" autocomplete="off">
                <a class="pos-btn pos-btn--wa" target="_blank" rel="noopener"
                   :href="base + '&phone=' + encodeURIComponent(phone.trim())"
                   title="Opens WhatsApp with a link to this receipt; press Send there">
                    <i class="fab fa-whatsapp mr-1"></i>WhatsApp
                </a>
            </div>
        @endif
        <div class="pos-receipt-footer" id="receipt-modal-footer" data-receipt="{{ $encodedPrintData }}">
            <button type="button" class="pos-btn pos-btn--success pos-btn--lg" onclick="return printReceiptFromDom(event)">
                <i class="fas fa-print mr-2"></i>Print Receipt
            </button>
            @if(!empty($receiptData['sale_id']))
                <a class="pos-btn pos-btn--pdf pos-btn--lg"
                   href="{{ route('cashier.receipt.pdf', ['saleId' => $receiptData['sale_id'], 'change' => $receiptData['change'] ?? 0]) }}"
                   target="_blank"
                   rel="noopener">
                    <i class="fas fa-file-pdf mr-2"></i>Save PDF
                </a>
            @endif
            <button type="button" class="pos-btn pos-btn--ghost" wire:click="dismissReceipt">
                <i class="fas fa-times mr-1"></i>Close
            </button>
        </div>
    </div>
</div>
@endif

{{-- Hidden print iframe --}}
<iframe id="receipt-iframe" style="display:none; position:fixed; top:0; left:0; width:0; height:0; border:none; visibility:hidden;"></iframe>

{{-- ===================================================================
     PRINT FUNCTIONS (unchanged)
     =================================================================== --}}
<script>
window.buildAndPrint = function(d) {
    if (!d) { alert('Receipt data not ready. Please try again.'); return; }
    var itemRows = '';
    d.items.forEach(function(item) {
        var name  = item.name; // printed in full; a long name wraps within its column
        var price = '{{ currency() }} ' + parseFloat(item.selling_price).toFixed(2);
        var total = '{{ currency() }} ' + parseFloat(item.subtotal).toFixed(2);
        itemRows += '<tr style="vertical-align:top;"><td style="padding:3px 2px;font-size:12px;font-weight:bold;overflow-wrap:anywhere;">' + name + '</td><td style="text-align:center;padding:3px 2px;">' + item.quantity + '</td><td style="text-align:right;padding:3px 2px;">' + price + '</td><td style="text-align:right;padding:3px 2px;">' + total + '</td></tr>';
    });
    var patientBlock = '';
    if (d.patient) {
        patientBlock = '<div style="font-size:11px;padding-bottom:6px;border-bottom:1px dashed #000;margin-bottom:6px;"><strong>PATIENT:</strong><br>' + d.patient.name + '<br>Tel: ' + d.patient.contact + '<br>ID: ' + d.patient.pxnumber + '</div>';
    } else if (d.customer_name) {
        patientBlock = '<div style="font-size:11px;padding-bottom:6px;border-bottom:1px dashed #000;margin-bottom:6px;"><strong>CUSTOMER:</strong><br>' + d.customer_name + '</div>';
    }
    var subtotalRow = '', discountRow = '';
    if (d.discount_amount && parseFloat(d.discount_amount) > 0) {
        subtotalRow = '<div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:2px;"><span>SUBTOTAL</span><span>{{ currency() }} ' + parseFloat(d.gross_amount).toFixed(2) + '</span></div>';
        var discLabel = d.discount_type === 'percentage' ? 'DISCOUNT (' + parseFloat(d.discount_value).toFixed(0) + '%)' : 'DISCOUNT ({{ currency() }} ' + parseFloat(d.discount_value).toFixed(2) + ')';
        discountRow = '<div style="display:flex;justify-content:space-between;font-size:12px;font-weight:bold;margin-bottom:4px;"><span>' + discLabel + '</span><span>-{{ currency() }} ' + parseFloat(d.discount_amount).toFixed(2) + '</span></div>';
    }
    var paidRow = '';
    if (d.payments && d.payments.length > 0) {
        d.payments.forEach(function(p) {
            paidRow += '<div style="display:flex;justify-content:space-between;font-size:12px;margin-top:3px;"><span>PAID <span style="font-size:11px;text-transform:uppercase;">(' + p.method + ')</span></span><span>{{ currency() }} ' + parseFloat(p.amount).toFixed(2) + '</span></div>';
        });
        if (d.payments.length > 1) {
            paidRow += '<div style="display:flex;justify-content:space-between;font-size:12px;margin-top:2px;font-weight:bold;border-top:1px dashed #000;padding-top:2px;"><span>TOTAL PAID</span><span>{{ currency() }} ' + parseFloat(d.amount_paid).toFixed(2) + '</span></div>';
        }
    } else if (parseFloat(d.amount_paid) > 0) {
        paidRow = '<div style="display:flex;justify-content:space-between;font-size:12px;margin-top:3px;"><span>PAID</span><span>{{ currency() }} ' + parseFloat(d.amount_paid).toFixed(2) + '</span></div>';
    }
    var changeRow  = parseFloat(d.change) > 0 ? '<div style="display:flex;justify-content:space-between;font-size:12px;margin-top:2px;font-weight:bold;"><span>CHANGE</span><span>{{ currency() }} ' + parseFloat(d.change).toFixed(2) + '</span></div>' : '';
    var insurerRow = d.insurer_name && parseFloat(d.insurer_amount) > 0 ? '<div style="display:flex;justify-content:space-between;font-size:12px;margin-top:3px;"><span>BILLED TO ' + String(d.insurer_name).toUpperCase() + '</span><span>{{ currency() }} ' + parseFloat(d.insurer_amount).toFixed(2) + '</span></div>' : '';
    var balanceRow = d.balance && parseFloat(d.balance) > 0 ? '<div style="display:flex;justify-content:space-between;font-size:12px;margin-top:4px;font-weight:bold;border-top:1px dashed #000;padding-top:4px;"><span>BALANCE DUE</span><span>{{ currency() }} ' + parseFloat(d.balance).toFixed(2) + '</span></div>' : '';
    var contactLines = '';
    if (d.clinic_contact) contactLines += '<div>Tel: ' + d.clinic_contact + '</div>';
    if (d.clinic_email)   contactLines += '<div>' + d.clinic_email + '</div>';
    var addressLine = d.clinic_address ? '<div style="font-size:11px;">' + d.clinic_address + '</div>' : '';
    var logoLine = ''; // no logo on thermal paper: it prints as a dotted smudge
    var printedAt = d.printed_at || new Date().toLocaleString();
    var receiptContent =
        '<div style="text-align:center;">' + logoLine + '<div style="font-size:18px;font-weight:900;">' + d.clinic_name + '</div>' + addressLine + contactLines + '</div>'
        + '<div style="border-top:2px dashed #000;margin:6px 0;"></div>'
        + '<div style="text-align:center;"><strong>TXN#: ' + d.transaction_id + '</strong><br><span style="font-size:12px;">' + d.created_at + '</span></div>'
        + '<div style="border-top:1px dashed #000;margin:6px 0;"></div>'
        + patientBlock
        + '<table style="width:100%;border-collapse:collapse;"><thead><tr style="border-bottom:1px solid #000;"><th style="padding:4px 2px;font-size:11px;text-align:left;width:48%;">ITEM</th><th style="padding:4px 2px;font-size:11px;text-align:center;width:10%;">QTY</th><th style="padding:4px 2px;font-size:11px;text-align:right;width:21%;">PRICE</th><th style="padding:4px 2px;font-size:11px;text-align:right;width:21%;">TOTAL</th></tr></thead><tbody>' + itemRows + '</tbody></table>'
        + '<div style="border-top:2px solid #000;padding-top:6px;margin-top:4px;">' + subtotalRow + discountRow + '<div style="display:flex;justify-content:space-between;margin:3px 0;font-size:14px;font-weight:bold;"><span>TOTAL</span><span>{{ currency() }} ' + parseFloat(d.total_amount).toFixed(2) + '</span></div>' + insurerRow + paidRow + changeRow + balanceRow + '</div>'
        + '<div style="text-align:center;font-size:11px;border-top:1px dashed #000;padding-top:6px;margin-top:10px;"><p>Thank you for your business!</p><p>Please keep this receipt for your records.</p><br><p>Served by: <strong>' + d.served_by + '</strong></p><p>' + printedAt + '</p></div>';

    ['__pos_receipt_print__', '__pos_receipt_print_style__'].forEach(function(id) {
        var el = document.getElementById(id); if (el) el.remove();
    });
    var printStyle = document.createElement('style');
    printStyle.id = '__pos_receipt_print_style__';
    printStyle.textContent = '@media print { @page { size: 80mm auto; margin: 0; } html, body { width: 80mm !important; margin: 0 !important; background: #fff !important; } body > *:not(#__pos_receipt_print__) { display: none !important; visibility: hidden !important; } #__pos_receipt_print__ { display: block !important; visibility: visible !important; position: static !important; width: 80mm !important; margin: 0 !important; background: #fff !important; color: #000 !important; } }';
    document.head.appendChild(printStyle);
    var printDiv = document.createElement('div');
    printDiv.id = '__pos_receipt_print__';
    printDiv.style.cssText = 'display:block; position:fixed; left:-10000px; top:0; width:80mm; background:#fff; color:#000; z-index:-1;';
    printDiv.innerHTML = '<div style="font-family:Arial,Helvetica,sans-serif;font-weight:700;font-size:12px;line-height:1.45;color:#000;background:#fff;width:80mm;padding:4mm;">' + receiptContent + '</div>';
    document.body.appendChild(printDiv);
    setTimeout(function() {
        printDiv.style.left = '0';
        printDiv.style.position = 'static';
        window.print();
        setTimeout(function() {
            var el = document.getElementById('__pos_receipt_print__');
            var st = document.getElementById('__pos_receipt_print_style__');
            if (el) el.remove();
            if (st) st.remove();
        }, 1000);
    }, 300);
};
window.printReceiptFromDom = function(event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    var footer = document.getElementById('receipt-modal-footer');
    if (!footer) { window.buildAndPrint(window._receiptData); return false; }
    var raw = footer.getAttribute('data-receipt');
    if (!raw)   { window.buildAndPrint(window._receiptData); return false; }
    try {
        window.buildAndPrint(JSON.parse(atob(raw)));
    } catch(e) {
        console.error('Receipt data parse error:', e);
        window.buildAndPrint(window._receiptData);
    }
    return false;
};
</script>

{{-- ===================================================================
     MAIN POS SHELL
     =================================================================== --}}
<div class="pos-shell" :class="darkMode ? 'pos-shell--dark' : 'pos-shell--light'">

    {{-- TOP BAR --}}
    <div class="pos-topbar">
        <div class="pos-topbar__brand">
            <span class="pos-topbar__title">Point of Sale</span>
            <span class="pos-topbar__sub">Cashier Desk</span>
        </div>
        <div class="pos-topbar__actions">
            <div class="pos-chip"><i class="fas fa-user-circle"></i> {{ Auth::user()->name }}</div>
            <div class="pos-chip"><i class="fas fa-clock"></i> <span id="currentTime"></span></div>
            <x-guide-tour page="clinic.pos" :context="['raise' => $this->canRaisePrices(), 'deskLens' => \App\Support\Clinical\PrescribingRules::deskPricesLenses(), 'deskAddsRx' => \App\Support\Clinical\PrescribingRules::deskAddsRxItems(), 'deskChangesLens' => \App\Support\Clinical\PrescribingRules::deskChangesDoctorLens(), 'whatsapp' => \App\Http\Controllers\Cashier\ReceiptWhatsAppController::enabled()]" />
            <button class="pos-topbtn" data-tour="pos-doctor-carts" wire:click="loadAllPendingCarts" {{ $purchaseMode === 'direct' ? 'disabled' : '' }}>
                <i class="fas fa-layer-group"></i>
                <span>Doctor Carts</span>
                @if(($pendingPrescriptionCartCount ?? 0) > 0)
                    <strong class="pos-topbtn__badge">{{ $pendingPrescriptionCartCount }}</strong>
                @endif
            </button>
            <button class="pos-topbtn" wire:click="loadApprovedDiscounts">
                <i class="fas fa-tags"></i>
                <span>Approved Discounts</span>
                @if(($approvedDiscountCount ?? 0) > 0)
                    <strong class="pos-topbtn__badge pos-topbtn__badge--success">{{ $approvedDiscountCount }}</strong>
                @endif
            </button>
            <button type="button" class="pos-topbtn" @click="toggleDarkMode()" :title="darkMode ? 'Switch to light mode' : 'Switch to dark mode'">
                <i class="fas" :class="darkMode ? 'fa-sun' : 'fa-moon'"></i>
                <span x-text="darkMode ? 'Light Mode' : 'Dark Mode'"></span>
            </button>
            <button class="pos-topbtn pos-topbtn--danger" wire:click="clearCart" {{ count($cart) == 0 ? 'disabled' : '' }}>
                <i class="fas fa-trash-alt"></i>
                <span>Clear Cart</span>
            </button>
        </div>
    </div>

    {{-- BODY --}}
    <div class="pos-body">

        {{-- ==================== LEFT: PATIENTS WAITING TO PAY ==================== --}}
        <aside class="pos-queue" data-tour="pos-queue" aria-label="Patients waiting to pay"
               x-data="{ closing: null, name: '', consultation: null, reason: '', other: '',
                         ask(id, who, visit) { this.closing = id; this.name = who; this.consultation = visit; this.reason = ''; this.other = ''; },
                         confirm() { $wire.markNotBought(this.closing, this.consultation, this.reason === 'other' ? this.other : this.reason); this.closing = null; } }">
            <div class="pos-queue__head">
                <span>Waiting to pay · today {{ count($waitingQueue) }}</span>
                <button type="button" class="pos-icon-btn pos-icon-btn--ghost" wire:click="$refresh" title="Refresh the queue" aria-label="Refresh the queue"><i class="fas fa-sync-alt"></i></button>
            </div>
            <div class="pos-queue__search" data-tour="pos-queue-search">
                <i class="fas fa-search" aria-hidden="true"></i>
                <input type="search" wire:model.live.debounce.300ms="queueSearch" placeholder="Find an unpaid bill from another day" aria-label="Find an unpaid bill from another day">
            </div>

            {{-- Didn't buy: close a bill the patient will not pay (the reason is optional) --}}
            <div class="pos-queue__dialog" x-show="closing !== null" x-cloak role="dialog" aria-modal="false" aria-labelledby="pos-not-bought-title">
                <p id="pos-not-bought-title" class="pos-queue__dialog-title">Didn't buy: <span x-text="name"></span></p>
                <p class="pos-queue__dialog-text">The bill leaves the list. The doctor's prescription stays in the patient's file, and opening the bill again brings it back.</p>
                <fieldset>
                    <legend>Reason (optional)</legend>
                    <label><input type="radio" value="Bought elsewhere" x-model="reason"> Bought elsewhere</label>
                    <label><input type="radio" value="Too expensive" x-model="reason"> Too expensive</label>
                    <label><input type="radio" value="Will come back later" x-model="reason"> Will come back later</label>
                    <label><input type="radio" value="other" x-model="reason"> Other</label>
                    <input type="text" x-show="reason === 'other'" x-model="other" maxlength="250" placeholder="Type the reason" aria-label="Other reason">
                </fieldset>
                <div class="pos-queue__dialog-actions">
                    <button type="button" class="pos-queue__dialog-btn" @click="closing = null">Keep waiting</button>
                    <button type="button" class="pos-queue__dialog-btn pos-queue__dialog-btn--danger" @click="confirm()">Didn't buy</button>
                </div>
            </div>

            @if(!empty($lastNotBought['ids']))
                <div class="pos-queue__undo" role="status">
                    <span>{{ $lastNotBought['name'] ?? 'Bill' }}: didn't buy.</span>
                    <button type="button" wire:click="undoNotBought">Undo</button>
                </div>
            @endif

            <div class="pos-queue__list">
                @php $queueSearching = mb_strlen(trim($queueSearch)) >= 2; @endphp
                @if($queueSearching)
                    <div class="pos-queue__label">Other days · {{ count($earlierQueue) }}</div>
                    @forelse($earlierQueue as $waiting)
                        @include('livewire.partials.pos-queue-item', ['waiting' => $waiting, 'earlier' => true])
                    @empty
                        <p class="pos-queue__none">No unpaid bill from another day matches.</p>
                    @endforelse
                    <div class="pos-queue__label">Today</div>
                @endif
                @forelse($waitingQueue as $waiting)
                    @include('livewire.partials.pos-queue-item', ['waiting' => $waiting, 'earlier' => false])
                @empty
                    <div class="pos-queue__empty"><i class="fas fa-mug-hot"></i><br>No one is waiting today. Bills the doctors send appear here; search above for one from another day.</div>
                @endforelse
            </div>
            <div class="pos-queue__foot">
                <button type="button" class="pos-queue__btn" wire:click="startWalkIn"><i class="fas fa-walking mr-1"></i> Walk-in sale</button>
                <button type="button" class="pos-queue__btn" wire:click="selectPatientPurchaseMode" @click="$nextTick(() => document.querySelector('.pos-patient-wrap input')?.focus())"><i class="fas fa-user-plus mr-1"></i> Find a patient</button>
            </div>
        </aside>

        {{-- ==================== MIDDLE: THE BILL ==================== --}}
        <div class="pos-checkout pos-bill" x-data="{ picker: {{ count($cart) > 0 ? 'false' : 'true' }}, frame: false }"
             x-on:pos-open-picker.window="picker = true" x-on:pos-cart-loaded.window="picker = false">

            {{-- Purchase mode / customer --}}
            <div class="pos-co-section pos-patient-section" data-tour="pos-patient">
                <div class="pos-co-label"><i class="fas fa-user-circle"></i> Customer</div>
                <div class="pos-mode-switch">
                    <button type="button"
                            class="pos-mode-btn {{ $purchaseMode === 'patient' ? 'pos-mode-btn--active' : '' }}"
                            wire:click="selectPatientPurchaseMode">
                        <i class="fas fa-user-injured"></i> Registered Patient
                    </button>
                    <button type="button"
                            class="pos-mode-btn {{ $purchaseMode === 'direct' ? 'pos-mode-btn--active pos-mode-btn--direct' : '' }}"
                            wire:click="selectDirectPurchaseMode">
                        <i class="fas fa-shopping-bag"></i> Direct Purchase
                    </button>
                </div>

                @if($purchaseMode === 'direct')
                    <div class="pos-direct-panel">
                        <div class="pos-direct-panel__status">
                            <i class="fas fa-check-circle"></i>
                            <span>Direct Purchase</span>
                        </div>
                        <input aria-label="Customer name (optional)" class="pos-co-input"
                               type="text"
                               maxlength="150"
                               placeholder="Customer name (optional)"
                               wire:model="directCustomerName"
                               autocomplete="off">
                        <div class="pos-direct-panel__hint">
                            Leave blank for Walk-in. No patient record or Doctor Cart will be used.
                        </div>
                        @error('directCustomerName')
                            <div class="pos-direct-panel__error">{{ $message }}</div>
                        @enderror
                    </div>
                @elseif(!$patientId)
                    <div class="pos-patient-wrap" style="position:relative;">
                        <input aria-label="Search by name or contact" class="pos-co-input"
                               type="text"
                               placeholder="Search by name or contact…"
                               wire:model.live.debounce.300ms="patientSearchTerm"
                               autocomplete="off">
                        @if($showPatientDropdown && count($searchResults) > 0)
                            <div class="pos-patient-drop">
                                @foreach($searchResults as $patient)
                                    <div class="pos-patient-row" wire:click="selectPatient({{ $patient['id'] }})">
                                        <div class="pos-patient-row__name">{{ $patient['name'] }}</div>
                                        <div class="pos-patient-row__meta">{{ $patient['contact'] }} &middot; {{ $patient['pxnumber'] }}</div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @else
                    <div class="pos-patient-selected">
                        <div class="pos-patient-selected__info">
                            <i class="fas fa-user-check pos-patient-selected__icon"></i>
                            <div>
                                <div class="pos-patient-selected__name">{{ $patientSearchTerm }}</div>
                                <div class="pos-patient-selected__sub">Patient selected</div>
                            </div>
                        </div>
                        <button class="pos-icon-btn pos-icon-btn--danger" wire:click="clearPatient">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                @endif
            </div>

            {{-- One receipt per visit: print it when the patient leaves (or any time) --}}
            @php
                $visitUrl = $visitReceiptUrl ?: ($patientVisit ? route('cashier.visit-receipt.show', $patientVisit) : null);
                $visitNo  = $visitReceiptNumber ?: $patientVisit?->visit_number;
            @endphp
            @if($visitUrl)
                <div class="pos-co-section">
                    <button type="button" class="pos-btn pos-btn--add w-full"
                            onclick="window.open('{{ $visitUrl }}','_blank','width=302,height=600')">
                        <i class="fas fa-file-invoice mr-1"></i> Print visit receipt ({{ $visitNo }})
                    </button>
                    @if(\App\Http\Controllers\Cashier\ReceiptWhatsAppController::enabled())
                        {{-- The same visit receipt by WhatsApp link (owner switch); the show URL has no query, so /whatsapp follows it. --}}
                        <a class="pos-btn pos-btn--wa w-full mt-2" href="{{ $visitUrl }}/whatsapp" target="_blank" rel="noopener"
                           title="Opens WhatsApp on the patient's number with a link to the visit receipt; press Send there">
                            <i class="fab fa-whatsapp mr-1"></i> WhatsApp visit receipt
                        </a>
                    @endif
                </div>
            @endif

            {{-- Cart --}}
            <div class="pos-co-section pos-cart-section" data-tour="pos-cart">
                <div class="pos-co-label">
                    <span><i class="fas fa-shopping-basket"></i> Cart</span>
                    <span class="pos-badge">{{ count($cart) }}</span>
                </div>

                @if(count($cart) > 0)
                    <div class="pos-cart-list">
                        @php $repeatServices = $this->repeatServices(); @endphp
                        @foreach($cart as $cartKey => $cartItem)
                            @php
                                $productId = is_array($cartItem) && !empty($cartItem['product_id'])
                                    ? $cartItem['product_id']
                                    : (is_numeric($cartKey) ? $cartKey : null);
                                $product         = $cartProducts[$productId] ?? null;
                                $quantity        = is_array($cartItem) ? $cartItem['quantity'] : $cartItem;
                                $frequency       = is_array($cartItem) ? ($cartItem['frequency'] ?? null) : null;
                                $eye             = is_array($cartItem) ? ($cartItem['eye'] ?? null) : null;
                                $wireCartKey     = addslashes((string) $cartKey);
                                $linePrice       = $linePrices[$cartKey] ?? null;
                                $unitPrice       = $linePrice['unit'] ?? (float) ($product->selling_price ?? 0);
                                $showDrugOptions = $product && $product->isDrugCategory();
                                $fromRx          = is_array($cartItem) && ($cartItem['from_prescription'] ?? false);
                                $isFrame         = is_array($cartItem) && ($cartItem['is_frame'] ?? false);
                                $isLocked        = $fromRx && !$isFrame; // prescription + non-frame = locked
                                // The lens the desk picked for the doctor's prescription (Settings → Prescribing).
                                $isDeskLens      = is_array($cartItem) && ($cartItem['desk_lens'] ?? false);
                                $lensDiffers     = $isDeskLens && $deskLensRx && \App\Support\Clinical\PrescribingRules::lensFamilyDiffers($deskLensRx->lensType, $product?->name);
                                $rxNote          = $showDrugOptions && is_array($cartItem) ? (collect([
                                    \App\Support\Clinical\DrugCourse::form($cartItem)?->doseLabel($cartItem['dose'] ?? null),
                                    \App\Enums\MealTiming::tryFrom((string) ($cartItem['meal_timing'] ?? ''))?->label(),
                                    \App\Support\Clinical\DrugInstructions::line($cartItem['instructions'] ?? null, $cartItem['taper'] ?? false),
                                ])->filter()->implode(' · ') ?: null) : null;
                            @endphp
                            @if($product)
                                <div class="pos-cart-item {{ $isLocked ? 'pos-cart-item--locked' : '' }}" wire:key="cart-row-{{ $cartKey }}">
                                    <div class="pos-cart-item__row1">
                                        {{-- Rx badge --}}
                                        @if($isDeskLens)
                                            <span class="pos-rx-badge" title="The lens for the doctor's prescription, picked at the desk">Rx lens</span>
                                        @elseif($fromRx)
                                            <span class="pos-rx-badge {{ $isFrame ? 'pos-rx-badge--frame' : '' }}" title="{{ $isFrame ? 'Prescription frame — editable' : 'Prescription item — locked' }}">
                                                {{ $isFrame ? 'Rx Frame' : 'Rx' }}
                                            </span>
                                        @elseif($hasPrescriptionCart)
                                            <span class="pos-added-badge" title="Added at the desk, not by the doctor">Added</span>
                                        @endif
                                        <span class="pos-cart-item__name">{{ Str::limit($product->name, 30) }}</span>
                                        <span class="pos-cart-item__total">{{ currency() }} {{ number_format($quantity * $unitPrice, 2) }}</span>
                                        @if($isLocked)
                                            {{-- Locked: show padlock, no remove --}}
                                            <span class="pos-lock-icon" title="Prescription item — cannot be removed"><i class="fas fa-lock"></i></span>
                                        @else
                                            <button class="pos-icon-btn pos-icon-btn--ghost pos-remove-btn"
                                                    wire:click="removeFromCart('{{ $wireCartKey }}')">
                                                <i class="fas fa-times"></i>
                                            </button>
                                        @endif
                                    </div>
                                    @if(isset($repeatServices[$cartKey]))
                                        {{-- Already paid at registration: the desk answers before the bill is taken. --}}
                                        <div class="mt-1 rounded border border-amber-300 bg-amber-50 px-2 py-1 text-[11px] text-amber-900" role="alert" data-tour="pos-paid-service">
                                            <p class="font-semibold"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                                                Already paid at registration today ({{ $repeatServices[$cartKey] }}){{ $fromRx ? ', and the doctor added it again' : '' }}. Charge it again?</p>
                                            <div class="mt-1 flex flex-wrap gap-1">
                                                <button type="button" class="rounded border border-amber-400 bg-white px-2 py-0.5 font-semibold hover:bg-amber-100" wire:click="confirmChargeAgain('{{ $wireCartKey }}')">Charge again</button>
                                                <button type="button" class="rounded border border-amber-400 bg-white px-2 py-0.5 font-semibold hover:bg-amber-100" wire:click="leaveOffPaidService('{{ $wireCartKey }}')">{{ $fromRx ? 'Leave off (already paid)' : 'Remove' }}</button>
                                            </div>
                                        </div>
                                    @endif
                                    @if($isDeskLens && $deskLensRx)
                                        <div class="pos-cart-item__note" data-tour="pos-desk-lens-line">
                                            <i class="fas fa-glasses"></i> Doctor asked for <b>{{ $deskLensRx->lensType ?: 'glasses' }}</b>@if($deskLensRx->pd) · P.D. {{ $deskLensRx->pd }}@endif @if($deskLensRx->dispensingAuthorizedBy) · {{ $deskLensRx->dispensingAuthorizedBy->name }}@endif
                                        </div>
                                        @if($lensDiffers)
                                            <div class="mt-1 rounded bg-amber-100 px-2 py-1 text-[11px] font-semibold text-amber-800" role="status">
                                                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                                                This is a {{ \App\Support\Clinical\PrescribingRules::lensFamilyLabel(\App\Support\Clinical\PrescribingRules::lensFamily($product->name)) }} lens; the doctor asked for {{ $deskLensRx->lensType }}. Check with the patient.
                                            </div>
                                        @endif
                                    @endif
                                    @if($rxNote)
                                        {{-- The doctor's note: tell the patient when handing over (TAPER = reduce step by step). --}}
                                        <div class="pos-cart-item__note" title="Doctor's note">
                                            <i class="fas fa-sticky-note"></i> {{ $rxNote }}
                                        </div>
                                    @endif
                                    <div class="pos-cart-item__row2">
                                        <span class="pos-cart-item__price">{{ currency() }} {{ number_format($unitPrice, 2) }} ea.</span>
                                        @if($isDeskLens)
                                            <span class="pos-qty-locked">1 pair</span>
                                            <button type="button" class="ui-button ui-button-secondary ui-button-sm" wire:click="startChangeDeskLens('{{ $wireCartKey }}')">
                                                <i class="fas fa-sync-alt mr-1" aria-hidden="true"></i> Change lens
                                            </button>
                                        @elseif($isLocked)
                                            {{-- Locked: quantity read-only --}}
                                            <span class="pos-qty-locked">Qty: {{ $quantity }}</span>
                                            @if($this->canChangeDoctorLens($cartKey))
                                                {{-- Settings → Prescribing: the desk may change the doctor's lens, with a reason. --}}
                                                <button type="button" class="ui-button ui-button-secondary ui-button-sm" wire:click="startChangeDeskLens('{{ $wireCartKey }}')" data-tour="pos-change-doctor-lens">
                                                    <i class="fas fa-sync-alt mr-1" aria-hidden="true"></i> Change lens
                                                </button>
                                            @endif
                                        @else
                                            <div class="pos-qty">
                                                <button wire:click="updateQuantity('{{ $wireCartKey }}', {{ $quantity - 1 }})">−</button>
                                                <input type="number" value="{{ $quantity }}" min="1" aria-label="Quantity of {{ $product?->name ?? 'item' }}"
                                                       wire:change="updateQuantity('{{ $wireCartKey }}', $event.target.value)">
                                                <button wire:click="updateQuantity('{{ $wireCartKey }}', {{ $quantity + 1 }})">+</button>
                                            </div>
                                        @endif
                                        @if($showDrugOptions && $isLocked)
                                            @php
                                                $freqLabel = $frequency ? (\App\Enums\ProductFrequency::options()[$frequency] ?? $frequency) : null;
                                                $eyeLabel = ['OD' => 'Right eye', 'RIGHT' => 'Right eye', 'OS' => 'Left eye', 'LEFT' => 'Left eye', 'OU' => 'Both eyes', 'BOTH' => 'Both eyes'][strtoupper((string) $eye)] ?? null;
                                            @endphp
                                            @if($freqLabel || $eyeLabel)<span class="pos-cart-item__dose">{{ collect([$freqLabel, $eyeLabel])->filter()->implode(' · ') }}</span>@endif
                                        @elseif($showDrugOptions)
                                        <select class="pos-select" aria-label="How often to take {{ $product?->name ?? 'item' }}"
                                                wire:change="updateCartItemMetadata('{{ $wireCartKey }}', $event.target.value, '{{ addslashes($eye ?? '') }}')">
                                            <option value="">Freq —</option>
                                            @foreach(\App\Enums\ProductFrequency::options() as $value => $label)
                                                <option value="{{ $value }}" {{ $frequency === $value ? 'selected' : '' }}>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <select class="pos-select" aria-label="Which eye for {{ $product?->name ?? 'item' }}"
                                                wire:change="updateCartItemMetadata('{{ $wireCartKey }}', '{{ addslashes($frequency ?? '') }}', $event.target.value)">
                                            <option value="">Eye —</option>
                                            <option value="OD" {{ in_array(strtoupper($eye ?? ''), ['OD','RIGHT']) ? 'selected' : '' }}>OD (Right)</option>
                                            <option value="OS" {{ in_array(strtoupper($eye ?? ''), ['OS','LEFT'])  ? 'selected' : '' }}>OS (Left)</option>
                                            <option value="OU" {{ in_array(strtoupper($eye ?? ''), ['OU','BOTH'])  ? 'selected' : '' }}>OU (Both)</option>
                                        </select>
                                        @endif
                                    </div>
                                    @if(($linePrice['can_raise'] ?? false) || ($linePrice['increase'] ?? 0) > 0)
                                        {{-- Raise price (add-on): the owner allows it per category; a GHS amount per item. --}}
                                        <div class="pos-cart-item__raise" data-tour="{{ $loop->first ? 'pos-raise-price' : '' }}"
                                             x-data="{ open: false, amount: '{{ ($linePrice['entered'] ?? 0) > 0 ? number_format($linePrice['entered'], 2, '.', '') : '' }}', reason: @js($linePrice['reason'] ?? '') }">
                                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                                @if(($linePrice['increase'] ?? 0) > 0)
                                                    <span class="inline-flex items-center rounded border border-amber-200 bg-amber-50 px-1.5 py-0.5 font-semibold text-amber-800"
                                                          title="{{ $linePrice['reason'] ? 'Reason: '.$linePrice['reason'] : 'No reason given' }}">
                                                        List {{ number_format($linePrice['list'], 2) }} + {{ number_format($linePrice['increase'], 2) }}
                                                    </span>
                                                @elseif(($linePrice['entered'] ?? 0) > 0)
                                                    <span class="text-amber-700" title="The insurer's tariff sets this price, so the amount added does not change it.">Insurer tariff price applies</span>
                                                @endif
                                                @if($linePrice['can_raise'] ?? false)
                                                    <button type="button" class="font-semibold text-teal-700 hover:underline" x-on:click="open = !open">
                                                        <i class="fas fa-arrow-up mr-0.5"></i>{{ ($linePrice['entered'] ?? 0) > 0 ? 'Change increase' : 'Raise price' }}
                                                    </button>
                                                @endif
                                            </div>
                                            @if($linePrice['can_raise'] ?? false)
                                                <form x-show="open" x-cloak class="mt-1.5 flex flex-wrap items-center gap-1.5"
                                                      x-on:submit.prevent="$wire.raisePrice('{{ $wireCartKey }}', amount === '' ? 0 : amount, reason); open = false">
                                                    <label class="text-xs text-slate-600" for="raise-{{ $loop->index }}">Add {{ currency() }}</label>
                                                    <input id="raise-{{ $loop->index }}" type="number" min="0" step="0.01" x-model="amount" placeholder="0.00"
                                                           class="ui-input ui-input-sm !w-24" aria-label="Amount to add to each {{ $product->name }}">
                                                    <input type="text" maxlength="250" x-model="reason" placeholder="Reason (optional)"
                                                           class="ui-input ui-input-sm !w-40" aria-label="Reason for the increase">
                                                    <button type="submit" class="ui-button ui-button-sm ui-button-primary">Apply</button>
                                                    @if(($linePrice['entered'] ?? 0) > 0)
                                                        <button type="button" class="ui-button ui-button-sm ui-button-secondary"
                                                                x-on:click="$wire.raisePrice('{{ $wireCartKey }}', 0); open = false">Remove</button>
                                                    @endif
                                                    <span class="w-full text-[11px] text-slate-500">Per item. The patient's insurer, if any, shares the new price as usual.</span>
                                                </form>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            @endif
                        @endforeach
                    </div>
                @else
                    <div class="pos-cart-empty">
                        <i class="fas fa-shopping-cart"></i>
                        <p>Nothing on the bill yet. Pick a patient from the queue, or add an item.</p>
                    </div>
                @endif

                {{-- Lens for this prescription (Settings → Prescribing): the doctor named the lens type, the desk picks the lens and price with the patient. --}}
                @if($deskLensRequest)
                    <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3" data-tour="pos-desk-lens">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                            <span class="text-sm font-semibold text-amber-900"><i class="fas fa-glasses mr-1" aria-hidden="true"></i> {{ $changingDeskLens ? 'Change the lens' : 'Lens for this prescription' }}</span>
                            <span class="text-xs text-amber-800">
                                Doctor asked for: <b>{{ $deskLensRequest->lensType ?: 'glasses' }}</b>
                                @if($deskLensRequest->pd) · P.D. {{ $deskLensRequest->pd }}@endif
                                @if($deskLensRequest->dispensingAuthorizedBy) · {{ $deskLensRequest->dispensingAuthorizedBy->name }}@endif
                            </span>
                        </div>
                        <input type="search" class="ui-input ui-input-sm mt-2 !w-full" placeholder="Search lenses…" aria-label="Search lenses"
                               wire:model.live.debounce.300ms="deskLensSearch">
                        <div class="mt-2 max-h-56 space-y-1 overflow-y-auto">
                            @forelse($deskLensOptions as $lens)
                                <button type="button" wire:key="desk-lens-{{ $lens['id'] }}" wire:click="addDeskLens({{ $lens['id'] }})"
                                        class="flex w-full items-center justify-between gap-2 rounded border bg-white px-2 py-1.5 text-left text-sm hover:border-teal-500 hover:bg-teal-50 {{ $lens['matches'] ? 'border-amber-300' : 'border-slate-200' }}">
                                    <span class="min-w-0">
                                        <span class="block truncate font-medium text-slate-800">{{ $lens['name'] }}</span>
                                        <span class="text-[11px] text-slate-500">{{ $lens['stock'] }}@if($lens['matches']) · <span class="font-semibold text-amber-800">matches {{ $deskLensRequest->lensType }}</span>@endif</span>
                                    </span>
                                    <span class="shrink-0 whitespace-nowrap font-semibold text-teal-700">{{ currency() }} {{ number_format($lens['price'], 2) }}</span>
                                </button>
                            @empty
                                <p class="text-xs text-slate-600">{{ $deskLensSearch !== '' ? 'No lens matches "'.$deskLensSearch.'".' : 'No lenses in stock with a price. Add them on the Products page (Lenses).' }}</p>
                            @endforelse
                        </div>
                        @if($changingDeskLens && $this->changesDoctorsChoice($changingDeskLens))
                            <label class="mt-2 block text-xs font-semibold text-amber-900" for="pos-lens-change-reason">Why change the doctor's lens? <span class="text-red-700">*</span></label>
                            <input id="pos-lens-change-reason" type="text" maxlength="150" class="ui-input ui-input-sm mt-1 !w-full @error('lensChangeReason') is-invalid @enderror"
                                   wire:model="lensChangeReason" placeholder="e.g. patient wanted Photo Gray">
                            @error('lensChangeReason')<p class="ui-error !mb-0 text-xs" role="alert">{{ $message }}</p>@enderror
                            <small class="mt-1 block text-[11px] text-amber-800">The doctor's choice and your reason stay on the prescription and the spectacle order; the doctor sees them.</small>
                        @endif
                        @if($changingDeskLens)
                            <div class="mt-2 flex items-center justify-between gap-2">
                                <small class="text-[11px] text-amber-800">The lens you pick replaces the one on the bill, at its own price.</small>
                                <button type="button" class="ui-button ui-button-secondary ui-button-sm" wire:click="cancelChangeDeskLens">Keep current lens</button>
                            </div>
                        @else
                            <small class="mt-2 block text-[11px] text-amber-800">One lens per prescription. It goes on this visit's bill; use Change lens on the bill to swap it before payment.</small>
                        @endif
                    </div>
                @endif

                {{-- Add Frame panel — visible only when a prescription cart is loaded --}}
                @if($hasPrescriptionCart || $prescriptionConsultationId)
                <div class="pos-frame-adder" x-show="frame" x-cloak>
                    <div class="pos-frame-adder__header">
                        <i class="fas fa-glasses mr-1"></i>
                        Add / Change Frame
                        <span class="pos-frame-adder__hint">Prescription cart — only Frame products can be added</span>
                    </div>
                    <div class="pos-frame-adder__search" x-data="{ open: false }" @click.outside="open = false">
                        <input aria-label="Search frames by name or batch no"
                            type="text"
                            class="pos-frame-adder__input"
                            placeholder="Search frames by name or batch no…"
                            wire:model.live.debounce.350ms="frameSearchTerm"
                            @focus="open = true"
                            @input="open = true"
                        >
                        @if(!empty($frameSearchResults))
                        <div class="pos-frame-adder__dropdown" x-show="open">
                            @foreach($frameSearchResults as $fr)
                            <button type="button"
                                class="pos-frame-adder__option"
                                wire:click="addFrameProduct({{ $fr['id'] }})"
                                @click="open = false">
                                <span class="pos-frame-adder__option-name">
                                    {{ $fr['name'] }}
                                    @if($fr['batch'])
                                        <span class="pos-frame-adder__batch">{{ $fr['batch'] }}</span>
                                    @endif
                                </span>
                                <span class="pos-frame-adder__option-meta">
                                    {{ currency() }} {{ number_format($fr['price'], 2) }}
                                    &nbsp;·&nbsp;
                                    @if(is_numeric($fr['stock']))<span class="{{ $fr['stock'] <= 3 ? 'text-amber-600' : '' }}">{{ $fr['stock'] }} in stock</span>@else<span>{{ $fr['stock'] }}</span>@endif
                                </span>
                            </button>
                            @endforeach
                        </div>
                        @endif
                        @if(strlen($frameSearchTerm) >= 2 && empty($frameSearchResults))
                        <div class="pos-frame-adder__dropdown" x-show="open">
                            <div class="pos-frame-adder__empty">No frames found matching "{{ $frameSearchTerm }}"</div>
                        </div>
                        @endif
                    </div>
                </div>
                @endif

                <div class="pos-additem-row" data-tour="pos-add-item">
                    <button type="button" class="pos-additem-btn" @click="picker = !picker" :aria-expanded="picker.toString()">
                        <i class="fas" :class="picker ? 'fa-chevron-up' : 'fa-plus'"></i>
                        <span x-text="picker ? 'Hide items' : 'Add item'">Add item</span>
                    </button>
                    @if($hasPrescriptionCart || $prescriptionConsultationId)
                        <button type="button" class="pos-additem-btn pos-additem-btn--ghost" @click="frame = !frame; $nextTick(() => frame && document.querySelector('.pos-frame-adder__input')?.focus())">
                            <i class="fas fa-glasses"></i> <span x-text="frame ? 'Hide frame search' : 'Add frame'">Add frame</span>
                        </button>
                    @endif
                    @if(\App\Support\Clinical\PrescribingRules::deskAddsRxItems() && $patientId && $purchaseMode !== 'direct')<small>Any item can be added here, drugs and lenses included; the doctor's own lines stay as they are.</small>@elseif($hasPrescriptionCart)<small>Drugs and lenses come from the doctor; the desk adds services, frames and other items.</small>@endif
                </div>
            </div>

            {{-- Item picker: the product search and grid (PosProductGrid); a tap adds the item to this bill --}}
            <div class="pos-picker" x-show="picker" x-cloak>
                <livewire:pos-product-grid />
            </div>
        </div>
        {{-- / bill --}}

        {{-- ==================== RIGHT: PAYMENT ==================== --}}
        <div class="pos-checkout pos-paycol" data-tour="pos-payment">
            @if(count($cart) > 0)
            <div class="pos-pay-scroll">

                {{-- Order Summary --}}
                <div class="pos-co-section pos-summary-section">

                    {{-- Subtotal / discount rows --}}
                    <div class="pos-sum-row pos-sum-row--sub">
                        <span>Subtotal</span>
                        <span>{{ currency() }} {{ number_format($totalAmount, 2) }}</span>
                    </div>

                    {{-- Discount (Feature::DISCOUNTS); without approvals the cashier applies it --}}
                    @php
                        $approvalsOn = \App\Services\LicenseService::has(\App\Support\Feature::APPROVALS);
                        $ownLimit = $this->ownDiscountLimit();
                        $withinLimit = !$approvalsOn || $this->discountIsWithinOwnLimit();
                    @endphp
                    @if(\App\Services\LicenseService::has(\App\Support\Feature::DISCOUNTS))
                    <div class="pos-discount-wrap" @if($pendingDiscountApprovalId && !$discountApproved) wire:poll.15s="checkDiscountApprovalStatus" @endif>
                        <div class="pos-discount-row">
                            <div class="pos-dtype">
                                <button class="{{ $discountType === 'percentage' ? 'active' : '' }}"
                                        wire:click="$set('discountType', 'percentage')"
                                        {{ $discountApproved ? 'disabled' : '' }}>%</button>
                                <button class="{{ $discountType === 'fixed' ? 'active' : '' }}"
                                        wire:click="$set('discountType', 'fixed')"
                                        {{ $discountApproved ? 'disabled' : '' }}>{{ currency() }}</button>
                            </div>
                            <input class="pos-disc-input" aria-label="Discount {{ $discountType === 'percentage' ? 'percentage' : 'amount' }}"
                                   type="number"
                                   wire:model.live.debounce.500ms="discountValue"
                                   placeholder="{{ $discountType === 'percentage' ? '0%' : '0.00' }}"
                                   min="0"
                                   step="{{ $discountType === 'percentage' ? '1' : '0.01' }}"
                                   max="{{ $discountType === 'percentage' ? '100' : $totalAmount }}"
                                   {{ $discountApproved ? 'readonly' : '' }}>
                            @if($discountAmount > 0 && !$discountApproved)
                                <button class="pos-approve-btn"
                                        wire:click="requestDiscountApproval"
                                        {{ $pendingDiscountApprovalId && $pendingDiscountApprovalStatus === 'pending' ? 'disabled' : '' }}>
                                    @if($pendingDiscountApprovalId && $pendingDiscountApprovalStatus === 'pending')
                                        <i class="fas fa-clock mr-1"></i>Pending
                                    @elseif(!$withinLimit)
                                        <i class="fas fa-paper-plane mr-1"></i>Approve
                                    @else
                                        <i class="fas fa-check mr-1"></i>Apply
                                    @endif
                                </button>
                            @endif
                            @if($discountValue > 0)
                                <button class="pos-icon-btn pos-icon-btn--ghost" wire:click="removeDiscount" title="Remove discount">
                                    <i class="fas fa-times"></i>
                                </button>
                            @endif
                        </div>
                        @if($discountAmount > 0)
                            <div class="pos-disc-status {{ $discountApproved ? 'pos-disc-status--ok' : 'pos-disc-status--pending' }}">
                                @if($discountApproved)
                                    <i class="fas fa-check-circle"></i> {{ (int) $discountApprovedById === (int) auth()->id() ? 'Applied by' : 'Approved by' }} {{ $discountApprovedBy }}
                                    <span class="ms-auto">−{{ currency() }} {{ number_format($discountAmount, 2) }}</span>
                                @elseif($pendingDiscountApprovalId && $pendingDiscountApprovalStatus === 'pending')
                                    <i class="fas fa-clock"></i> Sent to Manager/Owner
                                    <button type="button" class="pos-disc-remove" wire:click="removeDiscount">
                                        Sell without discount
                                    </button>
                                    <span class="ms-auto">−{{ currency() }} {{ number_format($discountAmount, 2) }}</span>
                                @else
                                    <i class="fas {{ $withinLimit ? 'fa-check' : 'fa-lock' }}"></i> {{ $withinLimit ? ($approvalsOn ? "Within your {$ownLimit}% limit: press Apply" : 'Press Apply to use this discount') : "Over your {$ownLimit}% limit: a Manager or the Owner must approve" }}
                                    <button type="button" class="pos-disc-remove" wire:click="removeDiscount">
                                        Remove discount
                                    </button>
                                    <span class="ms-auto">−{{ currency() }} {{ number_format($discountAmount, 2) }}</span>
                                @endif
                            </div>
                        @endif
                    </div>
                    @endif

                    {{-- Part payment: allowed per category by the owner (Categories), with a minimum to pay now --}}
                    @if($partPaymentAllowed)
                        <div class="pos-part-toggle {{ $isPartPayment ? 'pos-part-toggle--active' : '' }} {{ !$patientId ? 'pos-part-toggle--disabled' : '' }}">
                            <div>
                                <i class="fas fa-clock"></i>
                                <span>Part Payment / Hold Order</span>
                                @if(!$patientId)
                                    <small>Registered patient required</small>
                                @elseif((float) $minimumDueNow > 0)
                                    <small>Pay at least {{ currency() }} {{ number_format((float) $minimumDueNow, 2) }} now</small>
                                @endif
                            </div>
                            <label class="pos-switch">
                                <input type="checkbox" wire:model.live="isPartPayment" {{ !$patientId ? 'disabled' : '' }}>
                                <span class="pos-switch__track"></span>
                            </label>
                        </div>
                    @endif

                    {{-- Total --}}
                    <div class="pos-sum-row pos-sum-row--total">
                        <span>Total</span>
                        <span>{{ currency() }} {{ number_format($finalAmount, 2) }}</span>
                    </div>

                    {{-- Insurance co-pay --}}
                    @if($insurerName)
                        <div class="pos-insurance border rounded p-2 mt-2" style="font-size:.85rem;">
                            <div class="flex items-center justify-between">
                                <span><i class="fas fa-shield-alt text-sky-700 mr-1"></i>Bill <strong>{{ $insurerName }}</strong></span>
                                <label class="pos-switch mb-0">
                                    <input type="checkbox" wire:model.live="billInsurer">
                                    <span class="pos-switch__track"></span>
                                </label>
                            </div>
                            @if($billInsurer)
                                <div class="mt-2 flex items-center justify-between gap-1.5">
                                    <span class="text-slate-500">Insurer pays</span>
                                    <input type="number" class="pos-co-input" style="max-width:120px;" min="0" step="0.01" aria-label="Insurer pays"
                                           wire:model.live.debounce.500ms="insurerOverride"
                                           placeholder="{{ number_format(min($computedInsurerAmount, $finalAmount), 2, '.', '') }}">
                                </div>
                            @endif
                            @if(!$billInsurer || abs($insurerAmount - min($computedInsurerAmount, $finalAmount)) > 0.005)
                                <input aria-label="Reason for changing what the insurer pays (required)" type="text" class="pos-co-input mt-2" maxlength="200"
                                       wire:model.blur="insuranceReason"
                                       placeholder="Reason for changing what the insurer pays (required)">
                            @endif
                        </div>
                        <div class="pos-sum-row text-sky-700">
                            <span>Insurer Pays</span>
                            <span>{{ currency() }} {{ number_format($insurerAmount, 2) }}</span>
                        </div>
                        <div class="pos-sum-row pos-sum-row--total">
                            <span>Patient Pays</span>
                            <span>{{ currency() }} {{ number_format($amountDue, 2) }}</span>
                        </div>
                    @endif

                </div>

                {{-- Payment --}}
                <div class="pos-co-section pos-payment-section">
                    <div class="pos-co-label"><i class="fas fa-credit-card"></i> Payment</div>

                    @php
                        $methods = \App\Support\PaymentMethods::active(\App\Support\PaymentMethods::CLINIC);
                    @endphp

                    {{-- Method selector + amount --}}
                    <div class="pos-pay-add">
                        <div class="pos-pay-methods">
                            @foreach($methods as $m => $ml)
                                <button class="pos-pay-method {{ $newPaymentMethod === $m ? 'pos-pay-method--active' : '' }}"
                                        wire:click="selectNewPaymentMethod('{{ $m }}')">
                                    {{ $ml }}
                                </button>
                            @endforeach
                        </div>
                        <div class="pos-pay-amount-row">
                            <input aria-label="Amount" class="pos-co-input pos-pay-input"
                                   type="number"
                                   wire:model.live.debounce.400ms="newPaymentAmount"
                                   placeholder="Amount"
                                   step="0.01"
                                   min="0.01">
                            <button class="pos-btn pos-btn--add"
                                    wire:click="addPayment"
                                    {{ (float)($newPaymentAmount ?? 0) <= 0 ? 'disabled' : '' }}>
                                <i class="fas fa-plus"></i> Add
                            </button>
                        </div>
                    </div>

                    {{-- Payments list --}}
                    @if(count($payments) > 0)
                        <div class="pos-pay-list">
                            @foreach($payments as $i => $payment)
                                <div class="pos-pay-entry">
                                    <span class="pos-pay-entry__method">{{ strtoupper(\App\Support\PaymentMethods::label($payment['method'], \App\Support\PaymentMethods::CLINIC)) }}</span>
                                    <span class="pos-pay-entry__amount">{{ currency() }} {{ number_format($payment['amount'], 2) }}</span>
                                    <button class="pos-icon-btn pos-icon-btn--ghost"
                                            wire:click="removePayment({{ $i }})">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                            @endforeach
                            <div class="pos-pay-subtotal">
                                <span>Total Paid</span>
                                <span class="{{ $totalPaid >= $amountDue ? 'pos-paid--ok' : 'pos-paid--short' }}">
                                    {{ currency() }} {{ number_format($totalPaid, 2) }}
                                </span>
                            </div>
                        </div>

                        @if($change > 0)
                            <div class="pos-change-pill pos-change-pill--change">
                                <i class="fas fa-coins"></i>
                                <span>Change</span>
                                <span class="ms-auto">{{ currency() }} {{ number_format($change, 2) }}</span>
                            </div>
                        @elseif($totalPaid > 0 && $totalPaid < $amountDue)
                            @php $remaining = round($amountDue - $totalPaid, 2); @endphp
                            <div class="pos-change-pill pos-change-pill--balance">
                                <i class="fas fa-exclamation-circle"></i>
                                <span>{{ $isPartPayment ? 'Balance (Held)' : 'Still Needed' }}</span>
                                <span class="ms-auto">{{ currency() }} {{ number_format($remaining, 2) }}</span>
                            </div>
                        @endif

                        @if($isPartPayment && count($payments) > 0 && $totalPaid < $amountDue)
                            <p class="pos-part-note">
                                <i class="fas fa-info-circle mr-1"></i>
                                Deposit {{ currency() }} {{ number_format($totalPaid, 2) }} recorded. Balance {{ currency() }} {{ number_format($amountDue - $totalPaid, 2) }} due on pickup.
                            </p>
                        @endif
                    @elseif($insurerName && $amountDue <= 0)
                        <p class="pos-pay-hint">Fully covered by {{ $insurerName }} — nothing to collect.</p>
                    @else
                        <p class="pos-pay-hint">Select a method above and enter an amount.</p>
                    @endif
                </div>

            </div>
            {{-- / pay-scroll --}}

                {{-- Pay bar: always in view --}}
                <div class="pos-co-action">
                    @php $stillNeeded = max(0, round($amountDue - $totalPaid, 2)); @endphp
                    <div class="pos-paystrip">
                        <div><span>Total</span><b>{{ number_format($amountDue, 2) }}</b></div>
                        <div><span>Paid</span><b>{{ number_format($totalPaid, 2) }}</b></div>
                        <div class="{{ $stillNeeded > 0 ? 'pos-paystrip--due' : 'pos-paystrip--ok' }}"><span>{{ $change > 0 ? 'Change' : ($isPartPayment && $stillNeeded > 0 ? 'Balance held' : 'Still needed') }}</span><b>{{ number_format($change > 0 ? $change : $stillNeeded, 2) }}</b></div>
                    </div>
                    <button class="pos-cta-btn {{ $discountBlocked ? 'pos-cta-btn--blocked' : ($isPartPayment ? 'pos-cta-btn--partial' : 'pos-cta-btn--ready') }}"
                            wire:click="initiateCheckout"
                            wire:loading.attr="disabled"
                            {{ $canCheckout ? '' : 'disabled' }}>
                        <span wire:loading.remove wire:target="initiateCheckout">
                            @if($discountBlocked)
                                <i class="fas fa-lock mr-2"></i>Awaiting Discount Approval
                            @elseif($isPartPayment)
                                <i class="fas fa-clock mr-2"></i>Hold Order — Part Payment
                            @else
                                <i class="fas fa-check-circle mr-2"></i>Complete Sale
                            @endif
                        </span>
                        <span wire:loading wire:target="initiateCheckout">
                            <i class="fas fa-spinner fa-spin mr-2"></i>Processing…
                        </span>
                    </button>
                    @if($discountBlocked)
                        <button type="button" class="pos-secondary-cta" wire:click="confirmSellWithoutPendingDiscount">
                            <i class="fas fa-tag mr-1"></i>Sell at full price
                        </button>
                    @endif
                </div>

            @else
                <div class="pos-pay-empty">
                    <i class="fas fa-cash-register"></i>
                    <p>Payment opens here once there is something on the bill.</p>
                </div>
            @endif

        </div>
        {{-- / payment --}}

    </div>
    {{-- / body --}}

</div>
{{-- / pos-shell --}}


{{-- ===================================================================
     PENDING CARTS MODAL
     =================================================================== --}}
<div x-data="{
        showPendingCartsModal: false,
        pendingCarts: [],
        expandedCart: null,
        totalCarts: 0,
        currentUserId: null
    }"
    x-on:show-pending-carts.window="
        showPendingCartsModal = true;
        pendingCarts = $event.detail.carts;
        totalCarts = $event.detail.totalCarts;
        currentUserId = $event.detail.currentUserId;
        expandedCart = null;
    "
    @close-pending-carts-modal.window="showPendingCartsModal = false"
    @keydown.escape.window="if (showPendingCartsModal) { showPendingCartsModal = false; $dispatch('close-pending-carts-modal') }">

    <div x-show="showPendingCartsModal" x-cloak
         class="fixed inset-0 z-[10500] flex items-center justify-center bg-slate-900/50 p-4"
         @click.self="showPendingCartsModal = false; $dispatch('close-pending-carts-modal')">
        <div class="flex max-h-[calc(100vh-2rem)] w-full max-w-6xl flex-col overflow-hidden rounded-xl bg-white text-slate-800 shadow-xl" role="dialog" aria-modal="true" aria-labelledby="pending-carts-title">
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-3">
                <h2 id="pending-carts-title" class="text-base font-semibold">
                    <i class="fas fa-shopping-cart mr-2 text-teal-700" aria-hidden="true"></i>Doctor prescription carts
                    <span class="ml-2 rounded-full bg-teal-100 px-2 text-xs text-teal-800" x-text="totalCarts"></span>
                </h2>
                <button type="button" class="rounded-md border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50" aria-label="Close dialog"
                        @click="showPendingCartsModal = false; $dispatch('close-pending-carts-modal')">Close</button>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto p-4">
                <template x-if="pendingCarts.length === 0">
                    <div class="py-12 text-center text-slate-500">
                        <i class="fas fa-inbox mb-3 text-5xl text-slate-300" aria-hidden="true"></i>
                        <p class="font-semibold">No doctor prescription carts</p>
                    </div>
                </template>
                <template x-if="pendingCarts.length > 0">
                    <div class="space-y-2">
                        <template x-for="(cart, index) in pendingCarts" :key="cart.patient_id">
                            <div class="overflow-hidden rounded-lg border" :class="cart.is_mine ? 'border-teal-300' : 'border-slate-200'">
                                <div class="grid items-center gap-3 px-4 py-3 md:grid-cols-[3fr_2fr_2fr_2fr_1.5fr_auto]"
                                     :class="expandedCart === index ? 'bg-teal-50' : 'bg-slate-50'">
                                    <div>
                                        <p class="font-semibold">
                                            <i class="fas fa-user-circle mr-1 text-slate-400" aria-hidden="true"></i><span x-text="cart.patient_name"></span>
                                            <template x-if="cart.is_mine"><span class="ml-1 rounded bg-green-100 px-1.5 text-xs text-green-800">Mine</span></template>
                                        </p>
                                        <p class="text-xs text-slate-500"><i class="fas fa-id-card mr-1" aria-hidden="true"></i><span x-text="cart.patient_number"></span></p>
                                        <p class="text-xs text-slate-500">Consultation #<span x-text="cart.consultation_id"></span></p>
                                    </div>
                                    <div class="text-sm text-slate-600">
                                        <i class="fas fa-shopping-basket mr-1" aria-hidden="true"></i><span x-text="cart.item_count"></span> items
                                        <span class="block text-xs">Qty: <span x-text="cart.total_quantity"></span></span>
                                    </div>
                                    <div class="text-sm text-slate-600"><i class="fas fa-user-tie mr-1" aria-hidden="true"></i><span x-text="cart.cashier_name"></span></div>
                                    <div class="text-xs text-slate-500"><i class="fas fa-clock mr-1" aria-hidden="true"></i><span x-text="cart.created_at_human"></span></div>
                                    <div class="text-lg font-semibold text-green-700" x-text="'{{ currency() }} ' + cart.total_amount.toFixed(2)"></div>
                                    <div class="flex justify-end gap-1">
                                        <button type="button" class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-semibold text-white hover:bg-teal-800"
                                                @click="$wire.loadCartFromList(cart.patient_id, cart.consultation_id)">
                                            <i class="fas fa-download mr-1" aria-hidden="true"></i>Load to cart
                                        </button>
                                        <button type="button" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm hover:bg-slate-50"
                                                :aria-expanded="(expandedCart === index).toString()" aria-label="Show items"
                                                @click="expandedCart = expandedCart === index ? null : index">
                                            <i class="fas" :class="expandedCart === index ? 'fa-chevron-up' : 'fa-chevron-down'" aria-hidden="true"></i>
                                        </button>
                                        <template x-if="cart.is_mine">
                                            <button type="button" class="rounded-md border border-red-200 bg-white px-2.5 py-1.5 text-sm text-red-700 hover:bg-red-50" aria-label="Delete cart"
                                                    @click="appConfirm('Delete this cart?').then(ok => ok && $wire.deletePendingCart(cart.patient_id, cart.cashier_id))">
                                                <i class="fas fa-trash-alt" aria-hidden="true"></i>
                                            </button>
                                        </template>
                                        <template x-if="!cart.is_mine">
                                            <button type="button" class="rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-sm text-slate-400" disabled aria-label="Another cashier's cart">
                                                <i class="fas fa-lock" aria-hidden="true"></i>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                                <div x-show="expandedCart === index" x-collapse>
                                    <div class="overflow-x-auto">
                                        <table class="w-full text-left text-sm">
                                            <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                                                <tr><th class="px-3 py-2">#</th><th class="px-3 py-2">Product</th><th class="px-3 py-2 text-center">Qty</th><th class="px-3 py-2">Frequency</th><th class="px-3 py-2">Eye</th><th class="px-3 py-2 text-right">Price</th><th class="px-3 py-2 text-right">Total</th></tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="(item, itemIndex) in cart.items" :key="itemIndex">
                                                    <tr class="border-t border-slate-100">
                                                        <td class="px-3 py-2 text-slate-500" x-text="itemIndex + 1"></td>
                                                        <td class="px-3 py-2 font-semibold"><span x-text="item.product_name"></span><template x-if="item.instructions"><span class="block text-xs font-normal text-amber-800" x-text="item.instructions"></span></template></td>
                                                        <td class="px-3 py-2 text-center" x-text="item.quantity"></td>
                                                        <td class="px-3 py-2" x-text="item.frequency || '—'"></td>
                                                        <td class="px-3 py-2">
                                                            <template x-if="item.eye"><span class="rounded bg-sky-50 px-1.5 text-xs font-semibold text-sky-800" x-text="item.eye"></span></template>
                                                            <template x-if="!item.eye"><span class="text-slate-400">—</span></template>
                                                        </td>
                                                        <td class="px-3 py-2 text-right" x-text="'{{ currency() }} ' + item.price.toFixed(2)"></td>
                                                        <td class="px-3 py-2 text-right font-semibold" x-text="'{{ currency() }} ' + item.total.toFixed(2)"></td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                            <tfoot class="bg-slate-50">
                                                <tr>
                                                    <th colspan="6" class="px-3 py-2 text-right">Cart total:</th>
                                                    <th class="px-3 py-2 text-right text-green-700" x-text="'{{ currency() }} ' + cart.total_amount.toFixed(2)"></th>
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
            <div class="flex items-center justify-between gap-2 border-t border-slate-200 bg-slate-50 px-5 py-3">
                <span class="text-xs text-slate-500"><i class="fas fa-info-circle mr-1" aria-hidden="true"></i>Your carts are highlighted</span>
                <button type="button" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-sm hover:bg-slate-50"
                        @click="showPendingCartsModal = false; $dispatch('close-pending-carts-modal')">Close</button>
            </div>
        </div>
    </div>
</div>


{{-- ===================================================================
     APPROVED DISCOUNTS MODAL
     =================================================================== --}}
<div x-data="{
        showApprovedDiscountsModal: false,
        approvedDiscounts: [],
        expandedDiscount: null,
        totalDiscounts: 0
    }"
    x-on:show-approved-discounts.window="
        showApprovedDiscountsModal = true;
        approvedDiscounts = $event.detail.discounts;
        totalDiscounts = $event.detail.totalDiscounts;
        expandedDiscount = null;
    "
    @close-approved-discounts-modal.window="showApprovedDiscountsModal = false"
    @keydown.escape.window="if (showApprovedDiscountsModal) { showApprovedDiscountsModal = false; $dispatch('close-approved-discounts-modal') }">

    <div x-show="showApprovedDiscountsModal" x-cloak
         class="fixed inset-0 z-[10500] flex items-center justify-center bg-slate-900/50 p-4"
         @click.self="showApprovedDiscountsModal = false; $dispatch('close-approved-discounts-modal')">
        <div class="flex max-h-[calc(100vh-2rem)] w-full max-w-6xl flex-col overflow-hidden rounded-xl bg-white text-slate-800 shadow-xl" role="dialog" aria-modal="true" aria-labelledby="approved-discounts-title">
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-3">
                <h2 id="approved-discounts-title" class="text-base font-semibold">
                    <i class="fas fa-tags mr-2 text-green-700" aria-hidden="true"></i>Approved discounts
                    <span class="ml-2 rounded-full bg-green-100 px-2 text-xs text-green-800" x-text="totalDiscounts"></span>
                </h2>
                <button type="button" class="rounded-md border border-slate-300 px-3 py-1.5 text-sm hover:bg-slate-50" aria-label="Close dialog"
                        @click="showApprovedDiscountsModal = false; $dispatch('close-approved-discounts-modal')">Close</button>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto p-4">
                <template x-if="approvedDiscounts.length === 0">
                    <div class="py-12 text-center text-slate-500">
                        <i class="fas fa-tags mb-3 text-5xl text-slate-300" aria-hidden="true"></i>
                        <p class="font-semibold">No approved discounts</p>
                    </div>
                </template>
                <template x-if="approvedDiscounts.length > 0">
                    <div class="space-y-2">
                        <template x-for="(discount, index) in approvedDiscounts" :key="discount.id">
                            <div class="overflow-hidden rounded-lg border border-green-200">
                                <div class="grid items-center gap-3 px-4 py-3 md:grid-cols-[3fr_2fr_2fr_2fr_1.5fr_auto]"
                                     :class="expandedDiscount === index ? 'bg-green-50' : 'bg-slate-50'">
                                    <div>
                                        <p class="font-semibold"><i class="fas fa-user-circle mr-1 text-slate-400" aria-hidden="true"></i><span x-text="discount.patient_name"></span></p>
                                        <p class="text-xs text-slate-500"><i class="fas fa-id-card mr-1" aria-hidden="true"></i><span x-text="discount.patient_number"></span></p>
                                    </div>
                                    <div><span class="block text-xs text-slate-500">Approved by</span><span class="text-sm" x-text="discount.approver_name"></span></div>
                                    <div><span class="block text-xs text-slate-500">Gross</span><span class="text-sm" x-text="'{{ currency() }} ' + discount.gross_amount.toFixed(2)"></span><span class="block text-xs text-amber-700" x-show="discount.price_increase > 0" x-text="'incl. {{ currency() }} ' + discount.price_increase.toFixed(2) + ' raised'"></span></div>
                                    <div><span class="block text-xs text-slate-500">Discount</span><span class="text-lg font-semibold text-green-700" x-text="'{{ currency() }} ' + discount.discount_amount.toFixed(2)"></span></div>
                                    <div class="text-xs text-slate-500" x-text="discount.approved_at_human"></div>
                                    <div class="flex justify-end gap-1">
                                        <button type="button" class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-semibold text-white hover:bg-teal-800"
                                                @click="$wire.applyApprovedDiscount(discount.id)">
                                            <i class="fas fa-check mr-1" aria-hidden="true"></i>Apply to cart
                                        </button>
                                        <button type="button" class="rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm hover:bg-slate-50"
                                                :aria-expanded="(expandedDiscount === index).toString()" aria-label="Show items"
                                                @click="expandedDiscount = expandedDiscount === index ? null : index">
                                            <i class="fas" :class="expandedDiscount === index ? 'fa-chevron-up' : 'fa-chevron-down'" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                </div>
                                <div x-show="expandedDiscount === index" x-collapse>
                                    <div class="overflow-x-auto">
                                        <table class="w-full text-left text-sm">
                                            <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                                                <tr><th class="px-3 py-2">Item</th><th class="px-3 py-2 text-center">Qty</th><th class="px-3 py-2 text-right">Total</th></tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="(item, itemIndex) in discount.items" :key="itemIndex">
                                                    <tr class="border-t border-slate-100">
                                                        <td class="px-3 py-2 font-semibold" x-text="item.name"></td>
                                                        <td class="px-3 py-2 text-center" x-text="item.quantity"></td>
                                                        <td class="px-3 py-2 text-right font-semibold" x-text="'{{ currency() }} ' + item.total.toFixed(2)"></td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
            <div class="flex items-center justify-between gap-2 border-t border-slate-200 bg-slate-50 px-5 py-3">
                <span class="text-xs text-slate-500"><i class="fas fa-check-circle mr-1" aria-hidden="true"></i>Apply an approval before checkout</span>
                <button type="button" class="rounded-md border border-slate-300 bg-white px-4 py-2 text-sm hover:bg-slate-50"
                        @click="showApprovedDiscountsModal = false; $dispatch('close-approved-discounts-modal')">Close</button>
            </div>
        </div>
    </div>
</div>


{{-- ===================================================================
     DISCOUNT APPROVAL MODAL
     =================================================================== --}}
@if($showApprovalModal)
<div class="pos-overlay" style="z-index:11000;">
    <div class="pos-approval-dialog">
        <div class="pos-approval-header">
            <span><i class="fas fa-user-shield mr-2"></i>Manager Approval Required</span>
            <button wire:click="cancelApproval"><i class="fas fa-times"></i></button>
        </div>
        <div class="pos-approval-body">
            <div class="pos-approval-disc-info">
                <i class="fas fa-tag mr-1"></i>
                <strong>Discount:</strong>
                {{ $discountType === 'percentage' ? number_format($discountValue, 0).'% off' : currency().' '.number_format($discountValue, 2).' off' }}
                &nbsp;&rarr;&nbsp;
                <strong>−{{ currency() }} {{ number_format($discountAmount, 2) }}</strong>
            </div>
            <p class="pos-approval-hint">A <strong>Manager</strong> or the <strong>Owner</strong> must sign in to authorise this discount.</p>

            @if($approvalError)
                <div class="pos-approval-error">
                    <i class="fas fa-exclamation-circle mr-1"></i>{{ $approvalError }}
                </div>
            @endif

            <div class="pos-field">
                <label for="pos-approvalemail">Manager / Owner email</label>
                <div class="pos-input-group">
                    <i class="fas fa-envelope"></i>
                    <input id="pos-approvalemail" type="email" wire:model="approvalEmail" placeholder="manager@example.com" autocomplete="off">
                </div>
            </div>
            <div class="pos-field">
                <label for="pos-approvalpassword">Password</label>
                <div class="pos-input-group">
                    <i class="fas fa-lock"></i>
                    <input id="pos-approvalpassword" type="password" wire:model="approvalPassword" placeholder="••••••••" autocomplete="new-password">
                </div>
            </div>

            <button class="pos-btn pos-btn--approve" wire:click="approveDiscount" wire:loading.attr="disabled" wire:target="approveDiscount">
                <span wire:loading.remove wire:target="approveDiscount"><i class="fas fa-check-circle mr-2"></i>Approve Discount</span>
                <span wire:loading wire:target="approveDiscount"><i class="fas fa-spinner fa-spin mr-2"></i>Verifying…</span>
            </button>
            <button class="pos-btn pos-btn--ghost pos-btn--full" wire:click="cancelApproval" style="margin-top:.5rem;">
                <i class="fas fa-times mr-1"></i>Cancel
            </button>
        </div>
    </div>
</div>
@endif

</div>{{-- /x-data wrapper --}}

{{-- ===================================================================
     STYLES
     =================================================================== --}}
<style>
[x-cloak] { display: none !important; }

/* ---- Spacing shims for AdminLTE (Bootstrap 4 base) ---- */
.pos-shell .me-1 { margin-right:.25rem !important; }
.pos-shell .me-2 { margin-right:.5rem  !important; }
.pos-shell .ms-1 { margin-left:.25rem  !important; }
.pos-shell .ms-2 { margin-left:.5rem   !important; }
.pos-shell .ms-auto { margin-left:auto !important; }

/* ---- Shell / Layout ---- */
.pos-shell {
    background: #f0f2f6;
    display: flex;
    flex-direction: column;
    height: calc(100vh - 60px);
    overflow: hidden;
}

.pos-body {
    display: flex;
    flex: 1;
    gap: 0;
    min-height: 0;
    overflow: hidden;
}

/* ---- Top Bar ---- */
.pos-topbar {
    align-items: center;
    background: #111827;
    border-bottom: 1px solid #1f2937;
    display: flex;
    flex-shrink: 0;
    gap: 1rem;
    justify-content: space-between;
    padding: .6rem 1.1rem;
}

.pos-topbar__brand {
    display: flex;
    flex-direction: column;
}

.pos-topbar__title {
    color: #f9fafb;
    font-size: .95rem;
    font-weight: 800;
    line-height: 1;
}

.pos-topbar__sub {
    color: #6b7280;
    font-size: .7rem;
    font-weight: 600;
    letter-spacing: .06em;
    text-transform: uppercase;
}

.pos-topbar__actions {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: .45rem;
}

.pos-chip {
    align-items: center;
    background: rgba(255,255,255,.07);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 6px;
    color: #d1d5db;
    display: inline-flex;
    font-size: .75rem;
    font-weight: 600;
    gap: .4rem;
    padding: .3rem .6rem;
    white-space: nowrap;
}

.pos-topbtn {
    align-items: center;
    background: rgba(255,255,255,.09);
    border: 1px solid rgba(255,255,255,.12);
    border-radius: 6px;
    color: #e5e7eb;
    cursor: pointer;
    display: inline-flex;
    font-size: .78rem;
    font-weight: 700;
    gap: .35rem;
    padding: .3rem .7rem;
    transition: background .15s;
    white-space: nowrap;
}
.pos-topbtn:hover:not(:disabled) { background: rgba(255,255,255,.16); }
.pos-topbtn:disabled { opacity: .4; cursor: not-allowed; }
.pos-topbtn--danger { border-color: rgba(239,68,68,.35); color: #fca5a5; }
.pos-topbtn--danger:hover:not(:disabled) { background: rgba(239,68,68,.18); }
.pos-topbtn__badge {
    align-items: center;
    background: #f59e0b;
    border-radius: 999px;
    color: #111827;
    display: inline-flex;
    font-size: .65rem;
    font-weight: 900;
    height: 18px;
    justify-content: center;
    min-width: 18px;
    padding: 0 .35rem;
}
.pos-topbtn__badge--success {
    background: #22c55e;
    color: #052e16;
}

/* ---- Products panel ---- */
.pos-products {
    background: #f8fafc;
    border-right: 1px solid #e2e8f0;
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 0;
    min-width: 0;
    overflow: hidden;
    padding: .85rem;
}

.pos-search-bar {
    align-items: center;
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    display: flex;
    flex-shrink: 0;
    gap: .5rem;
    margin-bottom: .65rem;
    padding: .4rem .75rem;
}

.pos-search-icon { color: #94a3b8; font-size: .85rem; }

.pos-search-input {
    background: transparent;
    border: none;
    color: #0f172a;
    flex: 1;
    font-size: .875rem;
    outline: none;
}

.pos-search-count {
    background: #f1f5f9;
    border-radius: 999px;
    color: #64748b;
    font-size: .7rem;
    font-weight: 700;
    padding: .15rem .5rem;
    white-space: nowrap;
}

/* ---- Category pills ---- */
.pos-cats {
    display: flex;
    flex-shrink: 0;
    gap: .4rem;
    margin-bottom: .65rem;
    overflow-x: auto;
    padding-bottom: 2px;
}

.pos-cat {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 999px;
    color: #475569;
    cursor: pointer;
    font-size: .78rem;
    font-weight: 700;
    padding: .3rem .8rem;
    transition: background .12s, color .12s, border-color .12s;
    white-space: nowrap;
}
.pos-cat:hover { background: #f1f5f9; }
.pos-cat--active { background: #0f766e; border-color: #0f766e; color: #fff; }

/* ---- Product grid ---- */
.pos-grid {
    display: grid;
    flex: 1;
    gap: .6rem;
    grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
    overflow-y: auto;
    padding: .1rem .15rem;
}

.pos-empty-state {
    align-items: center;
    color: #94a3b8;
    display: flex;
    flex-direction: column;
    grid-column: 1 / -1;
    justify-content: center;
    padding: 3rem 0;
}
.pos-empty-state i { font-size: 2.5rem; margin-bottom: .75rem; }
.pos-empty-state p { font-size: .875rem; margin: 0; }

.pos-product {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    cursor: pointer;
    display: flex;
    flex-direction: column;
    gap: .25rem;
    padding: .75rem;
    transition: border-color .13s, box-shadow .13s, transform .13s;
}
.pos-product:hover:not(.pos-product--oos) {
    border-color: #14b8a6;
    box-shadow: 0 4px 16px rgba(20,184,166,.15);
    transform: translateY(-2px);
}
.pos-product--oos { cursor: not-allowed; opacity: .5; }

.pos-product__icon {
    align-items: center;
    background: #f0fdfa;
    border-radius: 8px;
    color: #0d9488;
    display: flex;
    font-size: .95rem;
    height: 34px;
    justify-content: center;
    margin-bottom: .15rem;
    width: 34px;
}

.pos-product__name {
    color: #0f172a;
    font-size: .78rem;
    font-weight: 700;
    line-height: 1.3;
    min-height: 2rem;
}

.pos-product__price {
    color: #0f766e;
    font-size: .85rem;
    font-weight: 800;
}

.pos-stock {
    border-radius: 999px;
    font-size: .65rem;
    font-weight: 800;
    padding: .1rem .45rem;
}
.pos-stock--ok  { background: #dcfce7; color: #15803d; }
.pos-stock--low { background: #fef9c3; color: #92400e; }
.pos-stock--out { background: #fee2e2; color: #b91c1c; }

.pos-pagination {
    flex-shrink: 0;
    margin-top: .65rem;
}

/* ---- Checkout panel ---- */
.pos-checkout {
    background: #1e293b;
    display: flex;
    flex-direction: column;
    flex-shrink: 0;
    overflow-y: auto;
    width: clamp(440px, 34vw, 560px);
}

.pos-co-section {
    border-bottom: 1px solid rgba(255,255,255,.06);
    padding: .75rem .9rem;
}

.pos-co-label {
    align-items: center;
    color: #94a3b8;
    display: flex;
    font-size: .7rem;
    font-weight: 800;
    gap: .4rem;
    justify-content: space-between;
    letter-spacing: .07em;
    margin-bottom: .55rem;
    text-transform: uppercase;
}

.pos-badge {
    background: #334155;
    border-radius: 999px;
    color: #94a3b8;
    font-size: .7rem;
    font-weight: 700;
    padding: .1rem .45rem;
}

/* ---- Patient section ---- */
.pos-patient-section { flex-shrink: 0; }

.pos-mode-switch {
    background: rgba(255,255,255,.05);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 8px;
    display: grid;
    gap: 4px;
    grid-template-columns: 1fr 1fr;
    margin-bottom: .6rem;
    padding: 4px;
}
.pos-mode-btn {
    background: transparent;
    border: 1px solid transparent;
    border-radius: 6px;
    color: #94a3b8;
    cursor: pointer;
    font-size: .72rem;
    font-weight: 700;
    min-height: 34px;
    padding: .35rem .45rem;
}
.pos-mode-btn:hover { background: rgba(255,255,255,.06); color: #e2e8f0; }
.pos-mode-btn--active {
    background: rgba(20,184,166,.18);
    border-color: rgba(20,184,166,.45);
    color: #5eead4;
}
.pos-mode-btn--direct {
    background: rgba(34,197,94,.14);
    border-color: rgba(34,197,94,.4);
    color: #86efac;
}
.pos-direct-panel {
    background: rgba(34,197,94,.07);
    border: 1px solid rgba(34,197,94,.22);
    border-radius: 8px;
    padding: .65rem;
}
.pos-direct-panel__status {
    align-items: center;
    color: #86efac;
    display: flex;
    font-size: .75rem;
    font-weight: 800;
    gap: .35rem;
    margin-bottom: .5rem;
}
.pos-direct-panel__hint { color: #64748b; font-size: .68rem; margin-top: .35rem; }
.pos-direct-panel__error { color: #fca5a5; font-size: .7rem; margin-top: .3rem; }

.pos-co-input {
    background: rgba(255,255,255,.07);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 7px;
    color: #f1f5f9;
    font-size: .85rem;
    outline: none;
    padding: .45rem .7rem;
    transition: border-color .15s;
    width: 100%;
}
.pos-co-input::placeholder { color: #64748b; }
.pos-co-input:focus { border-color: #14b8a6; }

.pos-patient-drop {
    background: #1e293b;
    border: 1px solid rgba(255,255,255,.12);
    border-radius: 8px;
    box-shadow: 0 10px 28px rgba(0,0,0,.35);
    left: 0;
    max-height: 220px;
    overflow-y: auto;
    position: absolute;
    right: 0;
    top: calc(100% + 4px);
    z-index: 500;
}

.pos-patient-row {
    border-bottom: 1px solid rgba(255,255,255,.06);
    cursor: pointer;
    padding: .6rem .8rem;
    transition: background .12s;
}
.pos-patient-row:hover { background: rgba(255,255,255,.07); }
.pos-patient-row:last-child { border-bottom: none; }

.pos-patient-row__name { color: #f1f5f9; font-size: .85rem; font-weight: 700; }
.pos-patient-row__meta { color: #64748b; font-size: .75rem; margin-top: .1rem; }

.pos-patient-selected {
    align-items: center;
    background: rgba(34,197,94,.1);
    border: 1px solid rgba(34,197,94,.25);
    border-radius: 8px;
    display: flex;
    justify-content: space-between;
    padding: .55rem .75rem;
}
.pos-patient-selected__info { align-items: center; display: flex; gap: .6rem; }
.pos-patient-selected__icon { color: #22c55e; font-size: 1.1rem; }
.pos-patient-selected__name { color: #f1f5f9; font-size: .88rem; font-weight: 700; }
.pos-patient-selected__sub { color: #4ade80; font-size: .7rem; }

/* ---- Cart section ---- */
.pos-cart-section {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    min-height: 280px;
    padding-bottom: 0;
}

.pos-cart-list {
    max-height: min(46vh, 460px);
    overflow-y: auto;
    padding: .15rem 0 .45rem;
}

.pos-cart-empty {
    align-items: center;
    color: #475569;
    display: flex;
    flex-direction: column;
    gap: .5rem;
    justify-content: center;
    padding: 2rem .5rem;
    text-align: center;
}
.pos-cart-empty i { font-size: 2rem; opacity: .4; }
.pos-cart-empty p { font-size: .8rem; margin: 0; }

/* ── Prescription lock styles ── */
.pos-cart-item--locked {
    opacity: .88;
    border-left: 3px solid #64748b;
}
.pos-rx-badge {
    background: rgba(100,116,139,.22);
    border-radius: .25rem;
    color: #94a3b8;
    font-size: .6rem;
    font-weight: 700;
    letter-spacing: .04em;
    margin-right: .35rem;
    padding: .1rem .35rem;
    text-transform: uppercase;
    white-space: nowrap;
}
.pos-rx-badge--frame {
    background: rgba(16,185,129,.18);
    color: #6ee7b7;
}
.pos-lock-icon {
    color: #64748b;
    font-size: .75rem;
    margin-left: .25rem;
    opacity: .7;
}
.pos-qty-locked {
    color: #64748b;
    font-size: .72rem;
    padding: .2rem .5rem;
}

/* ── Frame adder panel ── */
.pos-frame-adder {
    border-top: 1px solid rgba(16,185,129,.25);
    margin-top: .5rem;
    padding: .6rem .75rem .75rem;
}
.pos-frame-adder__header {
    align-items: center;
    color: #6ee7b7;
    display: flex;
    font-size: .72rem;
    font-weight: 700;
    gap: .35rem;
    letter-spacing: .03em;
    margin-bottom: .45rem;
    text-transform: uppercase;
}
.pos-frame-adder__hint {
    color: #475569;
    font-size: .65rem;
    font-weight: 400;
    letter-spacing: 0;
    text-transform: none;
}
.pos-frame-adder__search { position: relative; }
.pos-frame-adder__input {
    background: rgba(255,255,255,.06);
    border: 1.5px solid rgba(16,185,129,.3);
    border-radius: .5rem;
    color: #e2e8f0;
    font-size: .82rem;
    outline: none;
    padding: .45rem .7rem;
    transition: border-color .2s;
    width: 100%;
}
.pos-frame-adder__input:focus { border-color: #10b981; }
.pos-frame-adder__input::placeholder { color: #475569; }
.pos-frame-adder__dropdown {
    background: #1e293b;
    border: 1px solid rgba(255,255,255,.08);
    border-radius: .5rem;
    box-shadow: 0 6px 18px rgba(0,0,0,.4);
    left: 0;
    max-height: 210px;
    overflow-y: auto;
    position: absolute;
    right: 0;
    top: calc(100% + 4px);
    z-index: 50;
}
.pos-frame-adder__option {
    background: transparent;
    border: none;
    border-bottom: 1px solid rgba(255,255,255,.05);
    cursor: pointer;
    display: flex;
    justify-content: space-between;
    padding: .5rem .75rem;
    text-align: left;
    transition: background .12s;
    width: 100%;
}
.pos-frame-adder__option:hover { background: rgba(16,185,129,.1); }
.pos-frame-adder__option:last-child { border-bottom: none; }
.pos-frame-adder__option-name { color: #e2e8f0; font-size: .8rem; }
.pos-frame-adder__batch { background: rgba(255,255,255,.1); border-radius: .2rem; color: #94a3b8; font-size: .65rem; margin-left: .35rem; padding: .05rem .3rem; }
.pos-frame-adder__option-meta { color: #64748b; font-size: .72rem; white-space: nowrap; }
.pos-frame-adder__empty { color: #64748b; font-size: .78rem; padding: .75rem; text-align: center; }

/* Light-mode overrides for new elements */
.pos-shell--light .pos-cart-item--locked { border-left-color: #94a3b8; }
.pos-shell--light .pos-rx-badge { background: #e2e8f0; color: #64748b; }
.pos-shell--light .pos-rx-badge--frame { background: #d1fae5; color: #059669; }
.pos-shell--light .pos-lock-icon { color: #94a3b8; }
.pos-shell--light .pos-qty-locked { color: #94a3b8; }
.pos-shell--light .pos-frame-adder { border-top-color: rgba(16,185,129,.3); }
.pos-shell--light .pos-frame-adder__header { color: #059669; }
.pos-shell--light .pos-frame-adder__hint { color: #94a3b8; }
.pos-shell--light .pos-frame-adder__input {
    background: #fff;
    border-color: rgba(16,185,129,.4);
    color: #0f172a;
}
.pos-shell--light .pos-frame-adder__input::placeholder { color: #94a3b8; }
.pos-shell--light .pos-frame-adder__dropdown { background: #fff; border-color: #e2e8f0; box-shadow: 0 4px 12px rgba(0,0,0,.1); }
.pos-shell--light .pos-frame-adder__option { border-bottom-color: #f1f5f9; }
.pos-shell--light .pos-frame-adder__option:hover { background: #f0fdf4; }
.pos-shell--light .pos-frame-adder__option-name { color: #0f172a; }
.pos-shell--light .pos-frame-adder__batch { background: #e2e8f0; color: #64748b; }
.pos-shell--light .pos-frame-adder__option-meta { color: #64748b; }
.pos-shell--light .pos-frame-adder__empty { color: #94a3b8; }

.pos-cart-item {
    background: rgba(255,255,255,.04);
    border-bottom: 1px solid rgba(255,255,255,.05);
    padding: .75rem 1rem;
    transition: background .12s;
}
.pos-cart-item:hover { background: rgba(255,255,255,.07); }

.pos-cart-item__row1 {
    align-items: center;
    display: flex;
    gap: .4rem;
    margin-bottom: .4rem;
}

.pos-cart-item__name {
    color: #f1f5f9;
    flex: 1;
    font-size: .84rem;
    font-weight: 700;
    line-height: 1.2;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pos-cart-item__total {
    color: #34d399;
    font-size: .88rem;
    font-weight: 800;
    white-space: nowrap;
}

.pos-remove-btn { margin-left: .15rem; }

.pos-cart-item__note {
    margin: 2px 0 4px;
    padding: 3px 6px;
    border-radius: 4px;
    background: #fffbeb;
    color: #92400e;
    font-size: 11px;
    line-height: 1.3;
}
.pos-cart-item__row2 {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: .5rem;
}

.pos-cart-item__price { color: #64748b; font-size: .72rem; }
.pos-cart-item__raise { margin-top: 4px; }

/* Qty control */
.pos-qty {
    align-items: center;
    background: rgba(255,255,255,.06);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 6px;
    display: inline-flex;
    overflow: hidden;
}
.pos-qty button {
    background: transparent;
    border: none;
    color: #94a3b8;
    cursor: pointer;
    font-size: .85rem;
    font-weight: 700;
    height: 28px;
    line-height: 1;
    padding: 0 .45rem;
    transition: background .12s, color .12s;
}
.pos-qty button:hover { background: rgba(255,255,255,.1); color: #f1f5f9; }
.pos-qty input {
    background: transparent;
    border: none;
    color: #f1f5f9;
    font-size: .78rem;
    font-weight: 700;
    height: 28px;
    outline: none;
    padding: 0;
    text-align: center;
    width: 34px;
}
.pos-qty input::-webkit-outer-spin-button,
.pos-qty input::-webkit-inner-spin-button { -webkit-appearance: none; }

/* Select */
.pos-select {
    background: rgba(255,255,255,.06);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 6px;
    color: #cbd5e1;
    font-size: .72rem;
    height: 28px;
    min-width: 102px;
    outline: none;
    padding: 0 .35rem;
    transition: border-color .12s;
}
.pos-select:focus { border-color: #14b8a6; }
.pos-select option { background: #1e293b; }

/* ---- Icon buttons ---- */
.pos-icon-btn {
    align-items: center;
    background: transparent;
    border: 1px solid transparent;
    border-radius: 5px;
    cursor: pointer;
    display: inline-flex;
    font-size: .8rem;
    height: 26px;
    justify-content: center;
    padding: 0;
    transition: background .12s, border-color .12s, color .12s;
    width: 26px;
}
.pos-icon-btn--ghost { color: #475569; }
.pos-icon-btn--ghost:hover { background: rgba(255,255,255,.08); color: #94a3b8; }
.pos-icon-btn--danger { color: #f87171; }
.pos-icon-btn--danger:hover { background: rgba(239,68,68,.12); border-color: rgba(239,68,68,.25); }

/* ---- Summary section ---- */
.pos-summary-section { flex-shrink: 0; }

.pos-sum-row {
    align-items: center;
    display: flex;
    justify-content: space-between;
    margin-bottom: .5rem;
}
.pos-sum-row--sub { color: #64748b; font-size: .83rem; }
.pos-sum-row--total {
    border-top: 1px solid rgba(255,255,255,.1);
    color: #f1f5f9;
    font-size: 1.05rem;
    font-weight: 800;
    margin-bottom: 0;
    margin-top: .4rem;
    padding-top: .5rem;
}
.pos-sum-row--total span:last-child { color: #34d399; }

/* Discount */
.pos-discount-wrap { margin-bottom: .5rem; }

.pos-discount-row {
    align-items: center;
    display: flex;
    gap: .4rem;
    margin-bottom: .35rem;
}

.pos-dtype {
    background: rgba(255,255,255,.06);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 6px;
    display: inline-flex;
    flex-shrink: 0;
    overflow: hidden;
}
.pos-dtype button {
    background: transparent;
    border: none;
    color: #94a3b8;
    cursor: pointer;
    font-size: .8rem;
    font-weight: 800;
    height: 32px;
    padding: 0 .6rem;
    transition: background .12s, color .12s;
}
.pos-dtype button.active { background: #f59e0b; color: #fff; }
.pos-dtype button:disabled { opacity: .5; cursor: not-allowed; }

.pos-disc-input {
    background: rgba(255,255,255,.07);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 6px;
    color: #f1f5f9;
    flex: 1;
    font-size: .85rem;
    height: 32px;
    min-width: 0;
    outline: none;
    padding: 0 .6rem;
}
.pos-disc-input:focus { border-color: #f59e0b; }
.pos-disc-input[readonly] { opacity: .6; }

.pos-approve-btn {
    background: #f59e0b;
    border: none;
    border-radius: 6px;
    color: #fff;
    cursor: pointer;
    font-size: .78rem;
    font-weight: 800;
    height: 32px;
    padding: 0 .7rem;
    white-space: nowrap;
}
.pos-approve-btn:hover { background: #d97706; }

.pos-disc-status {
    align-items: center;
    border-radius: 6px;
    display: flex;
    font-size: .75rem;
    font-weight: 700;
    gap: .35rem;
    padding: .35rem .6rem;
}
.pos-disc-status--ok      { background: rgba(34,197,94,.12); color: #4ade80; }
.pos-disc-status--pending { background: rgba(245,158,11,.1);  color: #fbbf24; }
.pos-disc-remove {
    background: rgba(255,255,255,.1);
    border: 1px solid rgba(245,158,11,.35);
    border-radius: 5px;
    color: inherit;
    cursor: pointer;
    font-size: .7rem;
    font-weight: 800;
    margin-left: .35rem;
    padding: .15rem .45rem;
}
.pos-disc-remove:hover { background: rgba(245,158,11,.18); }

/* Part payment toggle */
.pos-part-toggle {
    align-items: center;
    border: 1px solid rgba(255,255,255,.08);
    border-radius: 7px;
    color: #64748b;
    display: flex;
    font-size: .78rem;
    font-weight: 600;
    gap: .45rem;
    justify-content: space-between;
    margin-top: .5rem;
    padding: .45rem .6rem;
    transition: border-color .15s, background .15s;
}
.pos-part-toggle--active { background: rgba(251,191,36,.08); border-color: rgba(251,191,36,.25); color: #fbbf24; }
.pos-part-toggle--disabled { opacity: .58; }
.pos-part-toggle small {
    display: block;
    font-size: .62rem;
    font-weight: 500;
    margin-left: 1.15rem;
    margin-top: .1rem;
}

.pos-switch { display: inline-flex; position: relative; }
.pos-switch input { height: 0; opacity: 0; position: absolute; width: 0; }
.pos-switch__track {
    background: #334155;
    border-radius: 999px;
    cursor: pointer;
    display: block;
    height: 20px;
    position: relative;
    transition: background .15s;
    width: 36px;
}
.pos-switch__track::after {
    background: #fff;
    border-radius: 50%;
    content: '';
    height: 14px;
    left: 3px;
    position: absolute;
    top: 3px;
    transition: transform .15s;
    width: 14px;
}
.pos-switch input:checked ~ .pos-switch__track { background: #f59e0b; }
.pos-switch input:checked ~ .pos-switch__track::after { transform: translateX(16px); }

/* ---- Payment section ---- */
.pos-payment-section { flex-shrink: 0; }

.pos-pay-add { display: flex; flex-direction: column; gap: .45rem; margin-bottom: .55rem; }

.pos-pay-methods { display: flex; gap: .35rem; }

.pos-pay-method {
    background: rgba(255,255,255,.06);
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 7px;
    color: #94a3b8;
    cursor: pointer;
    flex: 1;
    font-size: .78rem;
    font-weight: 800;
    padding: .45rem .2rem;
    text-align: center;
    transition: background .12s, border-color .12s, color .12s;
}
.pos-pay-method:hover { background: rgba(255,255,255,.1); color: #f1f5f9; }
.pos-pay-method--active { background: #0f766e; border-color: #0d9488; color: #fff; }

.pos-pay-amount-row { display: flex; gap: .4rem; }
.pos-pay-input { flex: 1; }

.pos-btn--add {
    background: #16a34a;
    border: none;
    border-radius: 7px;
    color: #fff;
    cursor: pointer;
    font-size: .82rem;
    font-weight: 700;
    padding: 0 .8rem;
    white-space: nowrap;
}
.pos-btn--add:hover:not(:disabled) { background: #15803d; }
.pos-btn--add:disabled { opacity: .45; cursor: not-allowed; }

.pos-pay-list {
    background: rgba(255,255,255,.04);
    border: 1px solid rgba(255,255,255,.07);
    border-radius: 8px;
    margin-bottom: .5rem;
    overflow: hidden;
}

.pos-pay-entry {
    align-items: center;
    border-bottom: 1px solid rgba(255,255,255,.05);
    display: flex;
    gap: .5rem;
    padding: .45rem .65rem;
}
.pos-pay-entry:last-child { border-bottom: none; }

.pos-pay-entry__method {
    background: rgba(20,184,166,.15);
    border-radius: 5px;
    color: #5eead4;
    font-size: .72rem;
    font-weight: 800;
    letter-spacing: .04em;
    padding: .1rem .4rem;
}

.pos-pay-entry__amount { color: #34d399; flex: 1; font-size: .85rem; font-weight: 700; text-align: right; }

.pos-pay-subtotal {
    align-items: center;
    background: rgba(255,255,255,.05);
    border-top: 1px solid rgba(255,255,255,.08);
    color: #f1f5f9;
    display: flex;
    font-size: .82rem;
    font-weight: 700;
    justify-content: space-between;
    padding: .45rem .65rem;
}
.pos-paid--ok    { color: #34d399; }
.pos-paid--short { color: #f87171; }

.pos-change-pill {
    align-items: center;
    border-radius: 7px;
    display: flex;
    font-size: .8rem;
    font-weight: 700;
    gap: .4rem;
    margin-bottom: .4rem;
    padding: .4rem .65rem;
}
.pos-change-pill--change  { background: rgba(34,197,94,.1); color: #4ade80; }
.pos-change-pill--balance { background: rgba(239,68,68,.1);  color: #f87171; }

.pos-part-note, .pos-pay-hint {
    color: #475569;
    font-size: .72rem;
    line-height: 1.4;
    margin: 0;
    padding: .2rem 0;
}

/* ---- Checkout CTA ---- */
.pos-co-action {
    flex-shrink: 0;
    padding: .75rem .9rem;
}

.pos-cta-btn {
    border: none;
    border-radius: 9px;
    cursor: pointer;
    font-size: .95rem;
    font-weight: 800;
    min-height: 50px;
    padding: .6rem 1rem;
    transition: opacity .15s, transform .1s;
    width: 100%;
}
.pos-cta-btn:disabled { cursor: not-allowed; opacity: .45; transform: none; }
.pos-cta-btn:not(:disabled):hover { opacity: .9; transform: translateY(-1px); }
.pos-cta-btn--ready   { background: #16a34a; color: #fff; }
.pos-cta-btn--partial { background: #d97706; color: #fff; }
.pos-cta-btn--blocked { background: #374151; color: #9ca3af; }
.pos-secondary-cta {
    background: transparent;
    border: 1px solid rgba(245,158,11,.45);
    border-radius: 8px;
    color: #fbbf24;
    cursor: pointer;
    font-size: .82rem;
    font-weight: 800;
    margin-top: .45rem;
    min-height: 38px;
    width: 100%;
}
.pos-secondary-cta:hover { background: rgba(245,158,11,.12); }

/* ---- Receipt dialog ---- */
.pos-overlay {
    align-items: center;
    background: rgba(0,0,0,.65);
    bottom: 0;
    display: flex;
    justify-content: center;
    left: 0;
    position: fixed;
    right: 0;
    top: 0;
}

.pos-receipt-dialog {
    background: #fff;
    border-radius: 12px;
    box-shadow: 0 20px 60px rgba(0,0,0,.35);
    display: flex;
    flex-direction: column;
    max-height: 90vh;
    max-width: 380px;
    overflow: hidden;
    width: 100%;
}

.pos-receipt-header {
    align-items: center;
    background: #16a34a;
    color: #fff;
    display: flex;
    font-size: .88rem;
    font-weight: 700;
    justify-content: space-between;
    padding: .7rem 1rem;
}
.pos-receipt-header button {
    background: transparent;
    border: none;
    color: #fff;
    cursor: pointer;
    font-size: .9rem;
    opacity: .8;
}
.pos-receipt-header button:hover { opacity: 1; }

.pos-receipt-body {
    background: #e9ecef;
    flex: 1;
    overflow-y: auto;
    padding: .75rem;
}

.pos-receipt-paper {
    background: #fff;
    border: 1px solid #ccc;
    box-shadow: 0 2px 8px rgba(0,0,0,.1);
    font-family: 'Courier New', monospace;
    font-size: 11px;
    line-height: 1.6;
    margin: 0 auto;
    max-width: 300px;
    padding: 12px 14px;
}

.pos-receipt-footer {
    border-top: 1px solid #e5e7eb;
    display: flex;
    gap: .5rem;
    padding: .65rem .9rem;
}

/* ---- General buttons ---- */
.pos-btn {
    border-radius: 7px;
    cursor: pointer;
    font-size: .85rem;
    font-weight: 700;
    padding: .5rem .9rem;
    transition: opacity .12s;
}
.pos-btn:disabled { opacity: .5; cursor: not-allowed; }
.pos-btn--success { background: #16a34a; border: none; color: #fff; flex: 1; }
.pos-btn--success:hover:not(:disabled) { background: #15803d; }
.pos-btn--pdf { background: #dc2626; border: none; color: #fff; flex: 1; text-align: center; }
.pos-btn--pdf:hover { background: #b91c1c; color: #fff; text-decoration: none; }
.pos-btn--wa { background: #25D366; border: none; color: #fff; white-space: nowrap; text-align: center; }
.pos-btn--wa:hover { background: #1ebe5a; color: #fff; text-decoration: none; }
.pos-receipt-wa { display: flex; align-items: center; gap: 8px; padding: 10px 14px 0; background: #fff; }
.pos-receipt-wa label { font-size: 12px; font-weight: 600; color: #15803d; white-space: nowrap; margin: 0; }
.pos-receipt-wa input { flex: 1; min-width: 0; height: 36px; border: 1px solid #d1d5db; border-radius: 6px; padding: 0 10px; font-size: 14px; }
.pos-btn--ghost { background: #fff; border: 1px solid #d1d5db; color: #374151; }
.pos-btn--ghost:hover:not(:disabled) { background: #f9fafb; }
.pos-btn--lg { min-height: 42px; }
.pos-btn--full { display: block; text-align: center; width: 100%; }
.pos-btn--approve {
    background: #f59e0b;
    border: none;
    border-radius: 7px;
    color: #fff;
    cursor: pointer;
    display: block;
    font-size: .88rem;
    font-weight: 800;
    min-height: 44px;
    width: 100%;
}
.pos-btn--approve:hover:not(:disabled) { background: #d97706; }

/* ---- Approval dialog ---- */
.pos-approval-dialog {
    background: #fff;
    border-radius: 12px;
    border-top: 4px solid #f59e0b;
    box-shadow: 0 20px 60px rgba(0,0,0,.35);
    max-width: 420px;
    width: 100%;
}

.pos-approval-header {
    align-items: center;
    background: #fef9c3;
    display: flex;
    font-size: .9rem;
    font-weight: 800;
    justify-content: space-between;
    padding: .75rem 1rem;
}
.pos-approval-header button {
    background: transparent;
    border: none;
    color: #374151;
    cursor: pointer;
    font-size: .9rem;
}

.pos-approval-body { padding: 1rem; }

.pos-approval-disc-info {
    background: #fef3c7;
    border: 1px solid #fde68a;
    border-radius: 7px;
    color: #78350f;
    font-size: .85rem;
    margin-bottom: .75rem;
    padding: .5rem .75rem;
}

.pos-approval-hint {
    color: #6b7280;
    font-size: .83rem;
    margin-bottom: 1rem;
}

.pos-approval-error {
    background: #fee2e2;
    border: 1px solid #fca5a5;
    border-radius: 7px;
    color: #b91c1c;
    font-size: .83rem;
    margin-bottom: .75rem;
    padding: .5rem .75rem;
}

.pos-field { margin-bottom: .85rem; }
.pos-field label {
    color: #374151;
    display: block;
    font-size: .82rem;
    font-weight: 700;
    margin-bottom: .35rem;
}

.pos-input-group {
    align-items: center;
    background: #f9fafb;
    border: 1px solid #d1d5db;
    border-radius: 7px;
    display: flex;
    gap: .5rem;
    padding: .45rem .7rem;
}
.pos-input-group i { color: #9ca3af; font-size: .85rem; }
.pos-input-group input {
    background: transparent;
    border: none;
    color: #111827;
    flex: 1;
    font-size: .88rem;
    outline: none;
}

/* ---- Theme modes ---- */
.pos-shell--light .pos-checkout {
    background: #ffffff;
    border-left: 1px solid #e2e8f0;
    color: #0f172a;
}

.pos-shell--light .pos-co-section {
    border-bottom-color: #e5e7eb;
}

.pos-shell--light .pos-co-label {
    color: #475569;
}

.pos-shell--light .pos-badge,
.pos-shell--light .pos-dtype,
.pos-shell--light .pos-qty,
.pos-shell--light .pos-pay-list {
    background: #f1f5f9;
    border-color: #e2e8f0;
}

.pos-shell--light .pos-co-input,
.pos-shell--light .pos-disc-input,
.pos-shell--light .pos-select,
.pos-shell--light .pos-input-group {
    background: #f8fafc;
    border-color: #cbd5e1;
    color: #0f172a;
}

.pos-shell--light .pos-co-input::placeholder,
.pos-shell--light .pos-disc-input::placeholder {
    color: #94a3b8;
}

.pos-shell--light .pos-select option {
    background: #ffffff;
    color: #0f172a;
}

.pos-shell--light .pos-patient-drop {
    background: #ffffff;
    border-color: #cbd5e1;
}

.pos-shell--light .pos-mode-switch {
    background: #f8fafc;
    border-color: #cbd5e1;
}

.pos-shell--light .pos-mode-btn { color: #64748b; }
.pos-shell--light .pos-mode-btn:hover { background: #e2e8f0; color: #0f172a; }
.pos-shell--light .pos-mode-btn--active { background: #ccfbf1; color: #0f766e; }
.pos-shell--light .pos-mode-btn--direct { background: #dcfce7; color: #15803d; }
.pos-shell--light .pos-direct-panel { background: #f0fdf4; border-color: #bbf7d0; }
.pos-shell--light .pos-direct-panel__status { color: #15803d; }

.pos-shell--light .pos-patient-row {
    border-bottom-color: #e5e7eb;
}

.pos-shell--light .pos-patient-row:hover {
    background: #f8fafc;
}

.pos-shell--light .pos-patient-row__name,
.pos-shell--light .pos-patient-selected__name,
.pos-shell--light .pos-cart-item__name,
.pos-shell--light .pos-sum-row--total,
.pos-shell--light .pos-pay-subtotal {
    color: #0f172a;
}

.pos-shell--light .pos-patient-row__meta,
.pos-shell--light .pos-cart-item__price,
.pos-shell--light .pos-sum-row--sub,
.pos-shell--light .pos-pay-hint,
.pos-shell--light .pos-part-note {
    color: #64748b;
}

.pos-shell--light .pos-cart-empty {
    color: #94a3b8;
}

.pos-shell--light .pos-cart-item {
    background: #ffffff;
    border-bottom-color: #e5e7eb;
}

.pos-shell--light .pos-cart-item:hover {
    background: #f8fafc;
}

.pos-shell--light .pos-qty button,
.pos-shell--light .pos-dtype button,
.pos-shell--light .pos-pay-method {
    color: #475569;
}

.pos-shell--light .pos-qty button:hover,
.pos-shell--light .pos-pay-method:hover {
    background: #e2e8f0;
    color: #0f172a;
}

/* The chosen method stays white-on-blue in the light theme too. */
.pos-shell--light .pos-pay-method--active,
.pos-shell--light .pos-pay-method--active:hover {
    background: #0f766e;
    border-color: #0d9488;
    color: #fff;
}

.pos-shell--light .pos-qty input {
    color: #0f172a;
}

.pos-shell--light .pos-sum-row--total {
    border-top-color: #e5e7eb;
}

.pos-shell--light .pos-pay-entry {
    border-bottom-color: #e5e7eb;
}

.pos-shell--light .pos-pay-subtotal {
    background: #f8fafc;
    border-top-color: #e5e7eb;
}

.pos-shell--light .pos-icon-btn--ghost {
    color: #94a3b8;
}

.pos-shell--light .pos-icon-btn--ghost:hover {
    background: #f1f5f9;
    color: #475569;
}

.pos-shell--dark {
    background: #0f172a;
}

.pos-shell--dark .pos-products {
    background: #111827;
    border-right-color: #1f2937;
}

.pos-shell--dark .pos-search-bar,
.pos-shell--dark .pos-product,
.pos-shell--dark .pos-cat {
    background: #1e293b;
    border-color: #334155;
}

.pos-shell--dark .pos-search-input,
.pos-shell--dark .pos-product__name {
    color: #f8fafc;
}

.pos-shell--dark .pos-search-count {
    background: #334155;
    color: #cbd5e1;
}

.pos-shell--dark .pos-cat {
    color: #cbd5e1;
}

.pos-shell--dark .pos-cat:hover {
    background: #334155;
}

.pos-shell--dark .pos-product:hover:not(.pos-product--oos) {
    border-color: #2dd4bf;
    box-shadow: 0 4px 18px rgba(20,184,166,.25);
}

.pos-shell--dark .pos-product__icon {
    background: rgba(13,148,136,.18);
    color: #5eead4;
}

/* ---- Pattern 2 (2026-11-24): queue | bill | payment ---- */
.pos-queue { background:#fff; border-right:1px solid #e2e8f0; display:flex; flex-direction:column; flex-shrink:0; min-height:0; width:240px; }
.pos-queue__head { align-items:center; border-bottom:1px solid #e2e8f0; color:#475569; display:flex; font-size:.7rem; font-weight:800; justify-content:space-between; letter-spacing:.07em; padding:.6rem .8rem; text-transform:uppercase; }
.pos-queue__list { flex:1; overflow-y:auto; padding:.5rem; }
.pos-queue__item { background:#fff; border:1px solid #e2e8f0; border-radius:8px; cursor:pointer; display:block; margin-bottom:.4rem; padding:.5rem .6rem; text-align:left; width:100%; }
.pos-queue__item:hover { border-color:#14b8a6; }
.pos-queue__item--active { background:#f0fdfa; border-color:#14b8a6; box-shadow:inset 3px 0 0 #0d9488; }
.pos-queue__name { color:#0f172a; display:block; font-size:.82rem; font-weight:700; }
.pos-queue__meta { color:#64748b; display:flex; font-size:.7rem; gap:.4rem; justify-content:space-between; margin-top:.1rem; }
.pos-queue__meta strong { color:#0f766e; }
.pos-queue__empty { color:#94a3b8; font-size:.78rem; padding:1.5rem .5rem; text-align:center; }
.pos-queue__empty i { font-size:1.6rem; margin-bottom:.4rem; }
.pos-queue__row { position:relative; }
.pos-queue__row .pos-queue__item { padding-right:1.6rem; }
.pos-queue__item--earlier { background:#f8fafc; }
.pos-queue__close { background:none; border:0; border-radius:4px; color:#94a3b8; cursor:pointer; font-size:.75rem; padding:.15rem .3rem; position:absolute; right:.3rem; top:.3rem; }
.pos-queue__close:hover, .pos-queue__close:focus-visible { background:#fef2f2; color:#b91c1c; }
.pos-queue__day { background:#fef3c7; border-radius:6px; color:#92400e; font-size:.65rem; font-weight:700; padding:0 .35rem; }
.pos-queue__tag { background:#fee2e2; border-radius:6px; color:#991b1b; display:inline-block; font-size:.65rem; font-weight:700; margin-top:.25rem; padding:0 .35rem; }
.pos-queue__search { padding:.5rem .5rem 0; position:relative; }
.pos-queue__search i { color:#94a3b8; font-size:.7rem; left:1.05rem; position:absolute; top:1.05rem; }
.pos-queue__search input { border:1px solid #cbd5e1; border-radius:8px; font-size:.75rem; padding:.4rem .5rem .4rem 1.7rem; width:100%; }
.pos-queue__search input:focus { border-color:#14b8a6; outline:2px solid #99f6e4; }
.pos-queue__label { color:#64748b; font-size:.65rem; font-weight:800; letter-spacing:.07em; margin:.4rem .2rem .3rem; text-transform:uppercase; }
.pos-queue__none { color:#94a3b8; font-size:.72rem; margin:0 .2rem .5rem; }
.pos-queue__dialog { background:#fff; border:1px solid #fca5a5; border-radius:8px; margin:.5rem .5rem 0; padding:.6rem; font-size:.75rem; }
.pos-queue__dialog-title { color:#0f172a; font-weight:800; margin:0 0 .2rem; }
.pos-queue__dialog-text { color:#64748b; margin:0 0 .4rem; }
.pos-queue__dialog fieldset { border:0; margin:0; padding:0; }
.pos-queue__dialog legend { color:#475569; font-weight:700; margin-bottom:.2rem; }
.pos-queue__dialog label { align-items:center; display:flex; gap:.35rem; margin:.15rem 0; }
.pos-queue__dialog input[type=text] { border:1px solid #cbd5e1; border-radius:6px; margin-top:.2rem; padding:.3rem .4rem; width:100%; }
.pos-queue__dialog-actions { display:flex; gap:.4rem; justify-content:flex-end; margin-top:.5rem; }
.pos-queue__dialog-btn { background:#fff; border:1px solid #cbd5e1; border-radius:6px; cursor:pointer; font-weight:700; padding:.3rem .55rem; }
.pos-queue__dialog-btn--danger { background:#b91c1c; border-color:#b91c1c; color:#fff; }
.pos-queue__undo { align-items:center; background:#f1f5f9; border-radius:8px; display:flex; font-size:.72rem; gap:.4rem; justify-content:space-between; margin:.5rem .5rem 0; padding:.35rem .5rem; }
.pos-queue__undo button { background:none; border:0; color:#0f766e; cursor:pointer; font-weight:800; }
.pos-queue__foot { border-top:1px solid #e2e8f0; display:grid; gap:.4rem; padding:.6rem; }
.pos-queue__btn { background:transparent; border:1px dashed #94a3b8; border-radius:8px; color:#0f766e; cursor:pointer; font-size:.78rem; font-weight:700; padding:.45rem; }
.pos-queue__btn:hover { background:#f0fdfa; border-color:#14b8a6; }
.pos-checkout.pos-bill { flex:1 1 auto; min-width:0; overflow-y:auto; width:auto; }
.pos-additem-row { align-items:center; display:flex; flex-wrap:wrap; gap:.5rem; margin-top:.6rem; }
.pos-additem-row small { color:#64748b; font-size:.7rem; }
.pos-additem-btn { background:#f0fdfa; border:1px solid #5eead4; border-radius:8px; color:#0f766e; cursor:pointer; font-size:.8rem; font-weight:800; padding:.4rem .8rem; }
.pos-bill .pos-cart-list { max-height:none; overflow:visible; }
.pos-cart-item__dose { color:#64748b; font-size:.72rem; }
.pos-additem-btn--ghost { background:transparent; border-style:dashed; }
.pos-added-badge { background:#fef3c7; border-radius:4px; color:#92400e; font-size:.62rem; font-weight:800; margin-right:.35rem; padding:.05rem .35rem; text-transform:uppercase; }
.pos-picker { border-top:1px solid #e2e8f0; display:flex; flex-shrink:0; height:min(560px, 62vh); }
.pos-picker .pos-products { border-right:0; }
.pos-checkout.pos-paycol { overflow:hidden; width:clamp(340px, 28vw, 440px); }
.pos-pay-scroll { flex:1; min-height:0; overflow-y:auto; }
.pos-paystrip { display:grid; gap:.4rem; grid-template-columns:repeat(3, minmax(0,1fr)); margin-bottom:.6rem; text-align:center; }
.pos-paystrip div { border:1px solid #e2e8f0; border-radius:8px; padding:.3rem .2rem; }
.pos-paystrip span { color:#64748b; display:block; font-size:.62rem; font-weight:800; letter-spacing:.05em; text-transform:uppercase; }
.pos-paystrip b { font-size:.95rem; }
.pos-paystrip--due b { color:#b91c1c; }
.pos-paystrip--ok b { color:#15803d; }
.pos-pay-empty { align-items:center; color:#94a3b8; display:flex; flex:1; flex-direction:column; justify-content:center; padding:2rem; text-align:center; }
.pos-pay-empty i { font-size:2rem; margin-bottom:.6rem; }
.pos-product { align-content:start; column-gap:.55rem; display:grid; grid-template-columns:30px minmax(0,1fr); }
.pos-product__icon { grid-row:span 3; height:30px; margin:0; width:30px; }
.pos-product__name { min-height:0; }
.pos-product__icon--frame { background:#eef2ff; color:#4f46e5; }
.pos-product__icon--lens { background:#eff6ff; color:#2563eb; }
.pos-product__icon--service { background:#fffbeb; color:#b45309; }
.pos-product__icon--other { background:#f1f5f9; color:#475569; }
.pos-shell--dark .pos-queue, .pos-shell--dark .pos-queue__item, .pos-shell--dark .pos-queue__dialog { background:#1e293b; border-color:#334155; }
.pos-shell--dark .pos-queue__search input, .pos-shell--dark .pos-queue__dialog input[type=text] { background:#0f172a; border-color:#334155; color:#e2e8f0; }
.pos-shell--dark .pos-queue__dialog-title { color:#e2e8f0; }
.pos-shell--dark .pos-queue__name { color:#e2e8f0; }
.pos-shell--dark .pos-queue__item--active { background:#134e4a; }
.pos-shell--dark .pos-paystrip div { border-color:#334155; }

/* ---- Responsive ---- */
@media (max-width: 900px) {
    .pos-queue { max-height:40vh; width:100%; }
    .pos-checkout.pos-paycol { overflow:visible; width:100%; }
    .pos-body { flex-direction: column; overflow-y: auto; }
    .pos-products { height: 55vh; overflow: hidden; }
    .pos-checkout { height: auto; overflow-y: visible; width: 100%; }
    .pos-cart-section { min-height: 220px; }
    .pos-cart-list { max-height: 360px; }
    .pos-shell { height: auto; overflow: auto; }
}

@media (min-width: 901px) and (max-width: 1199.98px) {
    .pos-checkout.pos-paycol { width: 320px; }
    .pos-queue { width: 200px; }
    .pos-grid { grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); }
}
</style>

{{-- ===================================================================
     SCRIPTS
     =================================================================== --}}
<script>
window._receiptData = null;

window.addEventListener('receipt-data-ready', function(event) {
    window._receiptData = event.detail;
    var autoPrintData = Object.assign({}, event.detail, { clinic_logo: null });
    window.buildAndPrint(autoPrintData);
});


function updateTime() {
    var el = document.getElementById('currentTime');
    if (el) el.textContent = new Date().toLocaleTimeString('en-US', {
        hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true
    });
}
updateTime();
setInterval(updateTime, 1000);

// Checkout confirmations live in layouts/partials/till-scripts.
</script>
</section>
