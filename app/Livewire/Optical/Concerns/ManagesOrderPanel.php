<?php

namespace App\Livewire\Optical\Concerns;

use App\Models\AuditTrail;
use App\Models\LensOrder;
use App\Models\Supplier;
use App\Services\ClinicAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Support\PaymentMethods;
use App\Services\OpticalCollectionNotifier;
use App\Services\OpticalOrderWorkflowService;
use App\Support\OpticalAccess;

/**
 * The optical order side panel and everything it can do: move the order along, take
 * payment, notify the customer, receive special-order lenses, refund and cancel.
 * Shared by Orders, Lab Workbench and Awaiting Collection; the markup is the
 * livewire.optical.partials.order-panel view.
 */
trait ManagesOrderPanel
{
    public ?int $viewOrderId = null;
    public bool $showDeleteOrderModal = false;
    public ?int $orderToDeleteId = null;
    public string $orderToDeleteNumber = '';
    public bool $showPaymentModal = false;
    public ?int $paymentOrderId = null;
    public string $paymentAmount = '';
    public string $paymentMethod = 'cash';
    public bool $showRefundModal = false;
    public ?int $refundOrderId = null;
    public string $refundOrderNumber = '';
    public float $refundPaid = 0;
    public string $refundAmount = '';
    public string $refundReasonCode = '';
    public string $refundReason = '';
    public bool $showChangePartnerModal = false;
    public ?int $changePartnerOrderId = null;
    public string $changePartnerOrderNumber = '';
    public string $changePartnerFrom = '';
    public string $changePartnerTo = '';
    public string $changePartnerReason = '';
    public ?int $rejectingPartnerChangeId = null;
    public string $partnerRejectReason = '';
    public bool $showSendToLabModal = false;
    public ?int $sendToLabOrderId = null;
    public string $labSupplierId = '';
    public string $expectedBack = '';
    /** The lab list is edited in the Send to lab box. Labs are suppliers, shared with Purchasing. */
    public bool $managingLabs = false;
    public ?int $labEditingId = null;
    public string $labName = '';
    public string $labLeadDays = '';
    public string $labPhone = '';
    public bool $showConvertModal = false;
    public ?int $convertOrderId = null;
    public string $convertDeposit = '';
    public string $convertMethod = 'cash';

    /** Start the payment pickers on the clinic's first optical method. */
    public function mountManagesOrderPanel(): void
    {
        $this->paymentMethod = $this->convertMethod = PaymentMethods::first(PaymentMethods::OPTICAL);
    }
    public string $convertPricing = '';

    /** Fitting heights typed in the panel when the patient brings the frame (10 Dec 2026). */
    public array $fittingHeights = ['od' => '', 'os' => ''];

    public function saveFittingHeights(int $id): void
    {
        abort_unless(OpticalAccess::bench(auth()->user()) || OpticalAccess::desk(auth()->user()), 403);
        app(OpticalOrderWorkflowService::class)->recordFittingHeights($id, $this->fittingHeights['od'] ?? null, $this->fittingHeights['os'] ?? null);
        $this->fittingHeights = ['od' => '', 'os' => ''];
        $this->resetErrorBag();
        $this->dispatch('notify', type: 'success', message: 'Fitting heights saved. The job can start.');
    }

    public function openOrder(int $id): void
    {
        $this->viewOrderId = LensOrder::findOrFail($id)->id;
        $this->resetErrorBag();
    }

    public function closeOrder(): void
    {
        $this->viewOrderId = null;
        $this->resetErrorBag();
    }

    /** The panel is closed in the browser (dismissLocal); tidy up when the server hears of it. */
    public function updatedViewOrderId($value): void
    {
        if ($value === null) $this->resetErrorBag();
    }

    /** The order shown in the panel, with what the panel displays. */
    public function panelOrder(): ?LensOrder
    {
        return $this->viewOrderId ? LensOrder::with(['patient', 'refraction.consultation.patient', 'user', 'frameProduct', 'lensProduct', 'frameOpticalProduct',
            'serviceLines', 'lensLines', 'remakeOf', 'refundLog', 'partnerClinic', 'purchaseOrderLines.purchaseOrder', 'labSupplier', 'events.user'])->find($this->viewOrderId) : null;
    }

    /** Bench steps need the lab; payments, notices and handing over need the front desk. */
    private function assertDesk(): void
    {
        abort_unless(OpticalAccess::desk(auth()->user()), 403, 'The front desk does this.');
    }

    private function assertBench(): void
    {
        abort_unless(OpticalAccess::bench(auth()->user()), 403, 'Lab staff do this.');
    }

    public function updateStatus($orderId, $newStatus): void
    {
        // Glasses back from the clinic's lab branch are checked in at the front desk too.
        $deskReceives = (string) $newStatus === 'Ready' && OpticalAccess::desk(auth()->user());
        abort_unless($deskReceives || OpticalAccess::canMoveTo(auth()->user(), (string) $newStatus), 403,
            in_array((string) $newStatus, OpticalAccess::LAB_STEPS, true) ? 'Lab staff move jobs through the lab.' : 'The front desk hands glasses over.');
        $workflow = app(OpticalOrderWorkflowService::class);
        $order = $workflow->transition((int) $orderId, (string) $newStatus);
        session()->flash('success', "Order {$order->order_id} marked as {$newStatus}.".\App\Livewire\Optical\OpticalCollectionsComponent::readySmsNote($workflow->lastReadySms));
    }

    public function sendCollectionSms($orderId, $kind): void
    {
        $this->assertDesk();
        $order = LensOrder::whereIn('status', ['Ready for Collection', 'Ready'])->findOrFail((int) $orderId);
        $result = app(OpticalCollectionNotifier::class)->sendSms($order, (string) $kind);
        $result['success']
            ? session()->flash('success', "SMS sent for {$order->order_id}.")
            : $this->addError('order', 'SMS not sent: '.$result['error']);
    }

    public function recordPanelWhatsApp($orderId, $kind): void
    {
        $this->assertDesk();
        $order = LensOrder::whereIn('status', ['Ready for Collection', 'Ready'])->findOrFail((int) $orderId);
        app(OpticalCollectionNotifier::class)->recordWhatsApp($order, (string) $kind);
    }

    public function receiveLens($orderId, $eye): void
    {
        $this->assertBench();
        $order = app(OpticalOrderWorkflowService::class)->receiveSpecialOrderLens((int) $orderId, (string) $eye);
        session()->flash('success', 'Special-order '.strtoupper((string) $eye)." lens received for {$order->order_id}.");
    }

    /** Converting asks for the deposit, and for an expired quotation whether to keep its prices. */
    public function convertQuotationToOrder($orderId): void
    {
        $this->assertDesk();
        $quotation = LensOrder::where('status', 'Quotation')->findOrFail((int) $orderId);
        $this->convertOrderId = $quotation->id;
        $minimum = app(OpticalOrderWorkflowService::class)->minimumDeposit($quotation);
        $this->convertDeposit = $minimum > 0 ? number_format($minimum, 2, '.', '') : '';
        $this->convertMethod = PaymentMethods::first(PaymentMethods::OPTICAL);
        // A valid quote keeps its prices unless repriced; an expired one must choose.
        $this->convertPricing = $quotation->isQuoteExpired() ? '' : 'keep';
        $this->resetValidation();
        $this->showConvertModal = true;
    }

    public function confirmConvertQuotation(): void
    {
        $this->assertDesk();
        $quotation = LensOrder::where('status', 'Quotation')->findOrFail((int) $this->convertOrderId);
        $this->validate([
            'convertDeposit' => 'nullable|numeric|min:0',
            'convertMethod' => ['required', \Illuminate\Validation\Rule::in(PaymentMethods::keys(PaymentMethods::OPTICAL))],
            'convertPricing' => $quotation->isQuoteExpired() ? 'required|in:keep,reprice' : 'nullable|in:keep,reprice',
        ], ['convertPricing.required' => 'This quotation has expired. Choose which prices to charge.']);
        $order = app(OpticalOrderWorkflowService::class)->activateQuotation(
            $quotation->id, (float) ($this->convertDeposit ?: 0), $this->convertMethod,
            $this->convertPricing === '' ? null : $this->convertPricing === 'reprice',
        );
        $this->showConvertModal = false;
        $this->convertOrderId = null;
        session()->flash('success', "Quotation converted to order {$order->order_id}.");
    }

    public function openSendToLab($orderId): void
    {
        $this->assertBench();
        $order = LensOrder::where('status', 'Pending')->findOrFail((int) $orderId);
        $this->sendToLabOrderId = $order->id;
        $this->labSupplierId = (string) ($order->lab_supplier_id ?? '');
        $this->expectedBack = '';
        $this->reset(['managingLabs', 'labEditingId', 'labName', 'labLeadDays', 'labPhone']);
        $this->resetValidation();
        $this->showSendToLabModal = true;
    }

    /** Fill the lab form for one lab, or clear it for a new one. */
    public function editLab(?int $id = null): void
    {
        $this->assertBench();
        $lab = $id ? Supplier::where('is_active', true)->findOrFail($id) : null;
        $this->labEditingId = $lab?->id;
        $this->labName = $lab->name ?? '';
        $this->labLeadDays = (string) ($lab->lead_time_days ?? '');
        $this->labPhone = $lab->phone ?? '';
        $this->managingLabs = true;
        $this->resetValidation(['labName', 'labLeadDays', 'labPhone', 'labs']);
    }

    public function saveLab(): void
    {
        $this->assertBench();
        app(ClinicAccessService::class)->assertWritable('optical');
        $this->labName = trim(preg_replace('/\s+/', ' ', $this->labName));
        $this->validate([
            'labName' => ['required', 'string', 'max:255', Rule::unique('suppliers', 'name')->where('clinic_id', Supplier::clinicIdForWrite())->ignore($this->labEditingId)],
            'labLeadDays' => 'nullable|integer|min:0|max:365',
            'labPhone' => 'nullable|string|max:50',
        ], ['labName.unique' => 'There is already a lab or supplier with this name. If it was removed, a manager can bring it back under Purchasing → Suppliers.'],
            ['labName' => 'lab name', 'labLeadDays' => 'lead time', 'labPhone' => 'phone']);
        $lab = $this->labEditingId ? Supplier::where('is_active', true)->findOrFail($this->labEditingId) : new Supplier(['is_active' => true]);
        $lab->fill(['name' => $this->labName, 'lead_time_days' => $this->labLeadDays === '' ? null : (int) $this->labLeadDays, 'phone' => trim($this->labPhone) ?: null]);
        AuditTrail::recordSave($lab, 'optical.lab', 'lab '.$lab->name);
        // The lab just saved is the one being sent to, with its lead time as the return date.
        $this->labSupplierId = (string) $lab->id;
        $this->expectedBack = $lab->lead_time_days ? today()->addDays($lab->lead_time_days)->toDateString() : '';
        $this->reset(['labEditingId', 'labName', 'labLeadDays', 'labPhone']);
    }

    /**
     * A lab nothing has used is deleted. One with jobs, purchase orders or returns behind it
     * is taken off the list instead, so that history still names it.
     */
    public function removeLab(int $id): void
    {
        $this->assertBench();
        app(ClinicAccessService::class)->assertWritable('optical');
        $lab = Supplier::where('is_active', true)->findOrFail($id);
        $used = LensOrder::withoutGlobalScopes()->where('lab_supplier_id', $lab->id)->exists()
            || \App\Models\OpticalPurchaseOrder::withoutGlobalScopes()->where('supplier_id', $lab->id)->exists()
            || DB::table('optical_supplier_returns')->where('supplier_id', $lab->id)->exists()
            || DB::table('purchase_orders')->where('supplier_id', $lab->id)->exists();
        if ($used) {
            $lab->is_active = false;
            AuditTrail::recordSave($lab, 'optical.lab', 'lab '.$lab->name.' (removed from the list)');
        } else {
            $lab->delete();
            AuditTrail::record('optical.lab_deleted', 'Deleted lab '.$lab->name, $lab, $lab->only(['name', 'lead_time_days', 'phone']), []);
        }
        if ($this->labSupplierId === (string) $id) { $this->labSupplierId = ''; $this->expectedBack = ''; }
        if ($this->labEditingId === $id) $this->reset(['labEditingId', 'labName', 'labLeadDays', 'labPhone']);
    }

    /**
     * Default the return date from the chosen lab lead time. The page fills it in the browser as
     * the lab is chosen (each option carries its lead time), so a date already there is kept.
     */
    public function updatedLabSupplierId($value): void
    {
        if ($this->expectedBack !== '') return;
        $lead = ctype_digit((string) $value) ? \App\Models\Supplier::whereKey((int) $value)->value('lead_time_days') : null;
        $this->expectedBack = $lead ? today()->addDays((int) $lead)->toDateString() : '';
    }

    public function sendToLab(): void
    {
        $this->assertBench();
        $this->validate(['labSupplierId' => 'nullable|integer', 'expectedBack' => 'nullable|date|after_or_equal:today']);
        $order = app(OpticalOrderWorkflowService::class)->transition((int) $this->sendToLabOrderId, 'Sent to Lab',
            $this->labSupplierId === '' ? null : (int) $this->labSupplierId, $this->expectedBack ?: null);
        $this->showSendToLabModal = false;
        $this->sendToLabOrderId = null;
        session()->flash('success', "Order {$order->order_id} sent to ".($order->labSupplier?->name ?? 'the lab').($order->expected_back_at ? ', due back '.$order->expected_back_at->format('d M') : '').'.');
    }

    public function remake($id)
    {
        $this->assertDesk();
        $order = LensOrder::whereIn('status', ['Ready for Collection', 'Ready', 'Collected'])->findOrFail((int) $id);
        return redirect()->route('optical.orders.create', ['remake_of' => $order->id]);
    }

    public function openRefundModal($id): void
    {
        abort_unless(\App\Support\Access\Access::can('optical.manage'), 403);
        $order = LensOrder::whereNotIn('status', ['Quotation', 'Cancelled', 'Collected'])->findOrFail((int) $id);
        abort_unless((float) $order->paid_amount > 0, 404);
        $this->refundOrderId = $order->id;
        $this->refundOrderNumber = $order->order_id;
        $this->refundPaid = (float) $order->paid_amount;
        $this->refundAmount = number_format((float) $order->paid_amount, 2, '.', '');
        $this->refundReasonCode = '';
        $this->refundReason = '';
        $this->resetValidation();
        $this->showRefundModal = true;
    }

    public function refundOrder(): void
    {
        $this->validate([
            'refundOrderId' => 'required|integer',
            'refundAmount' => 'required|numeric|gt:0',
            'refundReasonCode' => 'required|in:'.implode(',', array_keys(\App\Models\RefundLog::REASON_CODES)),
            'refundReason' => 'required|string|min:10|max:500',
        ]);
        $order = app(OpticalOrderWorkflowService::class)->refundAndCancel(
            (int) $this->refundOrderId, (float) $this->refundAmount, $this->refundReasonCode, $this->refundReason
        );
        $this->showRefundModal = false;
        $this->refundOrderId = null;
        session()->flash('success', "Order {$order->order_id} refunded and cancelled.".((float) $order->cancellation_fee > 0 ? ' Cancellation fee kept: '.currency().' '.number_format((float) $order->cancellation_fee, 2).'.' : ''));
    }

    /** A job entered under the wrong partner clinic: the desk asks to move it, a manager approves. */
    public function openChangePartner($id): void
    {
        $this->assertDesk();
        $order = LensOrder::where('order_source', 'partner')->whereNotIn('status', ['Quotation', 'Cancelled'])->findOrFail((int) $id);
        $this->changePartnerOrderId = $order->id;
        $this->changePartnerOrderNumber = $order->order_id;
        $this->changePartnerFrom = $order->partnerClinic?->name ?? (string) $order->partner_clinic_name;
        $this->changePartnerTo = '';
        $this->changePartnerReason = '';
        $this->resetValidation();
        $this->showChangePartnerModal = true;
    }

    public function changePartner(): void
    {
        $this->validate([
            'changePartnerOrderId' => 'required|integer',
            'changePartnerTo' => 'required|integer',
            'changePartnerReason' => 'required|string|min:10|max:500',
        ], [
            'changePartnerTo.required' => 'Choose the right partner clinic.',
            'changePartnerReason.required' => 'Say why the partner clinic is being changed.',
            'changePartnerReason.min' => 'Say why the partner clinic is being changed, in at least 10 characters.',
        ]);
        $change = app(OpticalOrderWorkflowService::class)->requestPartnerChange((int) $this->changePartnerOrderId, (int) $this->changePartnerTo, $this->changePartnerReason);
        $this->showChangePartnerModal = false;
        $this->changePartnerOrderId = null;
        $to = $change->toPartner?->name ?? 'the new clinic';
        session()->flash('success', $change->status === \App\Models\OpticalPartnerChange::APPROVED
            ? "Order {$this->changePartnerOrderNumber} moved to {$to}."
            : "Sent to a manager: move order {$this->changePartnerOrderNumber} to {$to}. The job stays as it is until it is approved.");
    }

    public function approvePartnerChange($changeId): void
    {
        $order = app(OpticalOrderWorkflowService::class)->approvePartnerChange((int) $changeId);
        $this->rejectingPartnerChangeId = null;
        session()->flash('success', "Approved: order {$order->order_id} moved to {$order->partner_clinic_name}.");
    }

    public function startRejectPartnerChange($changeId): void
    {
        abort_unless(\App\Support\Access\Access::can('optical.manage'), 403);
        $this->rejectingPartnerChangeId = (int) $changeId;
        $this->partnerRejectReason = '';
        $this->resetValidation('partnerRejectReason');
    }

    public function rejectPartnerChange(): void
    {
        $this->validate(['rejectingPartnerChangeId' => 'required|integer', 'partnerRejectReason' => 'required|string|min:5|max:500'],
            ['partnerRejectReason.required' => 'Say why the change is rejected.', 'partnerRejectReason.min' => 'Say why the change is rejected, in at least 5 characters.']);
        app(OpticalOrderWorkflowService::class)->rejectPartnerChange((int) $this->rejectingPartnerChangeId, $this->partnerRejectReason);
        $this->rejectingPartnerChangeId = null;
        $this->partnerRejectReason = '';
        session()->flash('success', 'Change of partner clinic rejected. The job stays with its clinic.');
    }

    public function confirmDeleteOrder($id): void
    {
        $this->assertDesk();
        $order = LensOrder::findOrFail((int) $id);
        if ((float) $order->paid_amount > 0) {
            if (\App\Support\Access\Access::can('optical.manage')) {
                $this->openRefundModal($order->id);
            } else {
                $this->addError('order', "Order {$order->order_id} has payments. Ask a manager to refund and cancel it.");
            }
            return;
        }
        $this->orderToDeleteId = $order->id;
        $this->orderToDeleteNumber = $order->order_id;
        $this->showDeleteOrderModal = true;
    }

    public function deleteOrder(): void
    {
        $this->assertDesk();
        if (! $this->orderToDeleteId) return;
        $order = app(OpticalOrderWorkflowService::class)->cancel($this->orderToDeleteId);
        $this->showDeleteOrderModal = false;
        $this->orderToDeleteId = null;
        $this->orderToDeleteNumber = '';
        session()->flash('success', "Order {$order->order_id} cancelled.");
    }

    public function openPaymentModal($id): void
    {
        $this->assertDesk();
        $order = LensOrder::findOrFail((int) $id);
        if (! $order->sale_id) {
            $this->addError('order', "Order {$order->order_id} is a clinic order: take its payment on the patient's clinic bill at reception or the cashier.");
            return;
        }
        if ($order->total <= (float) $order->paid_amount) {
            $this->addError('order', "Order {$order->order_id} is already fully paid.");
            return;
        }
        $this->paymentOrderId = $order->id;
        $this->paymentAmount = number_format($order->total - (float) $order->paid_amount, 2, '.', '');
        $this->showPaymentModal = true;
    }

    public function recordPayment(): void
    {
        $this->assertDesk();
        $this->validate([
            'paymentOrderId' => 'required|integer',
            'paymentAmount' => 'required|numeric|gt:0',
            'paymentMethod' => ['required', \Illuminate\Validation\Rule::in(PaymentMethods::keys(PaymentMethods::OPTICAL))],
        ]);
        app(OpticalOrderWorkflowService::class)->recordPayment(
            (int) $this->paymentOrderId, (float) $this->paymentAmount, $this->paymentMethod
        );
        $this->showPaymentModal = false;
        $this->paymentOrderId = null;
        session()->flash('success', 'Payment recorded.');
    }
}
