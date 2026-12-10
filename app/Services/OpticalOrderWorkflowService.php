<?php

namespace App\Services;

use App\Models\AuditTrail;
use App\Models\LensOrder;
use App\Models\OpticalPartnerChange;
use App\Models\OpticalSetting;
use App\Models\RefundLog;
use App\Models\PaymentTransaction;
use App\Models\Sales;
use App\Models\SaleItem;
use App\Services\Inventory\BranchInventoryService;
use App\Services\OpticalProductInventoryService;
use App\Models\Product;
use App\Models\OpticalProduct;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OpticalOrderWorkflowService
{
    private const NEXT = [
        'Pending' => ['Sent to Lab', 'In Production'],
        'Sent to Lab' => ['In Production', 'Ready for Collection'],
        'In Production' => ['Ready for Collection'],
        'Ready for Collection' => ['Collected'],
        'Ready' => ['Collected'],
        // Clinic spectacle orders (Spectacle Orders page) wait "In Lab", for example at the clinic's lab branch.
        'In Lab' => ['Ready'],
    ];

    /** Outcome of the automatic "glasses ready" SMS from the last transition (null = not attempted). */
    public ?array $lastReadySms = null;

    /**
     * Move an order to its next status. Sending it to an outside lab can record which lab
     * (a supplier) and when it is due back — by default the lab's lead time.
     */
    public function transition(int $id, string $status, ?int $labSupplierId = null, ?string $expectedBack = null): LensOrder
    {
        $this->lastReadySms = null;
        app(ClinicAccessService::class)->assertWritable('optical');
        $order = DB::transaction(function () use ($id, $status, $labSupplierId, $expectedBack) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            if (! in_array($status, self::NEXT[$order->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'Invalid order status transition.']);
            }
            if ($order->isAtBranchLab()) {
                throw ValidationException::withMessages(['status' => 'Still at the '.($order->labBranch?->name ?? 'lab branch').' lab. Mark it ready once they send it back.']);
            }
            if ($status === 'Ready' && $order->lab_branch_id) {
                $order->branch_lab_status = 'returned';
                $order->branch_lab_returned_at ??= now();
            }
            // Fitting heights are measured with the patient's own frame before the lenses are cut (10 Dec 2026).
            if (in_array($status, ['Sent to Lab', 'In Production'], true) && $order->needsFittingHeights()) {
                throw ValidationException::withMessages(['status' => 'Enter the fitting heights first: measure them with the frame the patient brought.']);
            }
            $lenses = app(OpticalLensAvailabilityService::class);
            // A whole pair that was special-ordered and sent to an outside lab comes back glazed: the lab had the lenses.
            if ($status === 'Ready for Collection' && $order->status === 'Sent to Lab' && $order->lens_supply_source === 'outside') {
                foreach ($lenses->awaitedEyes($order) as $eye) $lenses->receiveSpecialOrderLens($order, $eye);
            }
            // Glazing, or finishing a job that went to an outside lab, needs every lens to have arrived.
            if (in_array($status, ['In Production', 'Ready for Collection'], true) && ($awaited = $lenses->awaitedEyes($order))) {
                throw ValidationException::withMessages(['status' => 'Mark the special-order '.implode(' and ', array_map('strtoupper', $awaited)).' lens as received '
                    .($status === 'In Production' ? 'before glazing.' : 'before the glasses can be ready.')]);
            }
            // Held stock lenses leave the branch ledger when glazing starts.
            if ($order->status === 'Pending') $lenses->consumeForGlazing($order);
            // Linked clinics settle through their account with the optical centre, like on-account partners.
            $onAccount = $order->order_source === 'partner'
                && ($order->partner_billing_terms === 'on_account' || \App\Services\OpticalLinks\OpticalLinkService::isLinkedOrder($order));
            if ($status === 'Collected' && ! $onAccount) {
                // Clinic spectacle orders are paid on the clinic consultation bill, not here.
                $clinicBilled = \App\Support\Optical\ClinicSpectacleBilling::appliesTo($order);
                $owed = $clinicBilled
                    ? (float) (\App\Support\Optical\ClinicSpectacleBilling::summary($order->refraction)['balance'] ?? 0)
                    : $order->total - (float) $order->paid_amount;
                if ($owed > 0.004) {
                    throw ValidationException::withMessages(['status' => $clinicBilled
                        ? 'The clinic bill still has '.currency().' '.number_format($owed, 2).' to pay for these glasses. Take it at the clinic reception or cashier first.'
                        : 'Record the remaining payment before collection.']);
                }
            }
            $order->status = $status;
            $order->status_changed_at = now();
            if ($status === 'Sent to Lab') {
                $lab = $labSupplierId ? \App\Models\Supplier::where('is_active', true)->find($labSupplierId) : null;
                if ($labSupplierId && ! $lab) throw ValidationException::withMessages(['labSupplierId' => 'Choose an active lab.']);
                if ($expectedBack !== null && $expectedBack !== '' && (! strtotime($expectedBack) || \Illuminate\Support\Carbon::parse($expectedBack)->lt(today()))) {
                    throw ValidationException::withMessages(['expectedBack' => 'The expected return date cannot be in the past.']);
                }
                $order->lab_supplier_id = $lab?->id;
                $order->sent_to_lab_at = now();
                $order->expected_back_at = $expectedBack ?: ($lab?->lead_time_days ? today()->addDays((int) $lab->lead_time_days)->toDateString() : null);
            }
            if (in_array($status, ['Ready for Collection', 'Ready'], true)) $order->ready_at = now();
            if ($status === 'Collected') {
                $order->collected_at = now();
                // Warranty runs from collection. Renewal (recall) is a year on,
                // matching clinic spectacle orders, so optical-only shops get reminders too.
                $months = (int) (OpticalSetting::first()?->warranty_months ?? 0);
                $order->warranty_expires_at = $months > 0 ? now()->addMonthsNoOverflow($months)->toDateString() : null;
                $order->renewal_date ??= now()->addYear()->toDateString();
            }
            $order->save();
            return $order;
        });
        // Text the customer once the status change is committed; a failed SMS never undoes it.
        if ($status === 'Ready for Collection') {
            $this->lastReadySms = app(OpticalCollectionNotifier::class)->notifyReady($order);
        }
        return $order;
    }

    /** Fitting heights measured when the patient brings the frame: on the prescription and the lab docket. */
    public function recordFittingHeights(int $id, mixed $right, mixed $left): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        validator(['right' => $right, 'left' => $left], ['right' => 'required|numeric|between:5,60', 'left' => 'required|numeric|between:5,60'], [
            'right.*' => 'Enter the right-eye fitting height in mm (5 to 60).', 'left.*' => 'Enter the left-eye fitting height in mm (5 to 60).',
        ])->validate();

        return DB::transaction(function () use ($id, $right, $left) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            abort_if(in_array($order->status, ['Cancelled', 'Collected'], true), 422);
            $rx = $order->rx();
            $rx['od']['hgt'] = (string) round((float) $right, 1);
            $rx['os']['hgt'] = (string) round((float) $left, 1);
            $docket = $order->docketDetails();
            $docket['fitting'] = array_merge((array) ($docket['fitting'] ?? []), ['hgt_right' => $rx['od']['hgt'], 'hgt_left' => $rx['os']['hgt']]);
            $order->forceFill(['prescription_snapshot' => $rx, 'notes' => json_encode($docket)])->save();
            \App\Models\AuditTrail::record('optical.fitting_heights', 'Fitting heights R '.$rx['od']['hgt'].' L '.$rx['os']['hgt'].' mm for order '.$order->order_id, $order);

            return $order;
        });
    }

    public function receiveSpecialOrderLens(int $id, string $eye): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        abort_unless(in_array($eye, ['od', 'os'], true), 422);
        return DB::transaction(function () use ($id, $eye) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            if (in_array($order->status, ['Quotation', 'Cancelled', 'Collected'], true)) {
                throw ValidationException::withMessages(['lens' => 'This order is not awaiting lenses.']);
            }
            app(OpticalLensAvailabilityService::class)->receiveSpecialOrderLens($order, $eye);
            return $order;
        });
    }

    /** The deposit a new order must carry (none for partners billed on account). */
    public function minimumDeposit(LensOrder $order): float
    {
        // Linked clinics pay through their account with the optical centre, never a deposit.
        if ($order->order_source === 'partner' && \App\Services\OpticalLinks\OpticalLinkService::isLinkedOrder($order)) return 0.0;
        $onAccount = $order->order_source === 'partner' && $order->partner_billing_terms === 'on_account';
        $percent = $onAccount ? 0 : (int) (OpticalSetting::first()?->min_deposit_percentage ?? 0);

        return round($order->total * $percent / 100, 2);
    }

    /**
     * Turn a quotation into an order, taking the deposit the shop requires. An expired
     * quotation needs a decision: keep the quoted prices ($reprice = false) or charge
     * today's prices ($reprice = true).
     */
    public function activateQuotation(int $id, float $deposit = 0, string $method = 'cash', ?bool $reprice = null): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        return DB::transaction(function () use ($id, $deposit, $method, $reprice) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            if ($order->status !== 'Quotation' || ! $order->display_customer_name) {
                throw ValidationException::withMessages(['order' => 'This quotation cannot be converted.']);
            }
            // A quote sent to a linked clinic waits for the clinic's approval.
            \App\Services\OpticalLinks\OpticalLinkService::assertQuoteApproved($order);
            if ($order->isQuoteExpired() && $reprice === null) {
                throw ValidationException::withMessages(['quote' => 'This quotation expired on '.$order->quote_valid_until->format('d M Y').'. Keep the quoted prices or re-price it at current prices.']);
            }
            $quoted = ['order_id' => $order->order_id, 'total' => $order->total];
            if ($reprice) $this->reprice($order);
            if (round($deposit, 2) < $this->minimumDeposit($order)) {
                throw ValidationException::withMessages(['paid_amount' => 'A deposit of '.currency().' '.number_format($this->minimumDeposit($order), 2).' is required to place this order.']);
            }
            if ($order->frame_product_id || $order->lens_product_id) {
                throw ValidationException::withMessages(['order' => 'Replace clinic stock with Optical Product SKUs before converting this quotation.']);
            }
            $inventory = app(BranchInventoryService::class);
            foreach (array_filter([$order->frameProduct, $order->lensProduct]) as $product) {
                $inventory->decrease($product, 1);
            }
            foreach (array_filter([$order->frameOpticalProduct, $order->lensOpticalProduct]) as $product) {
                app(OpticalProductInventoryService::class)->decrease($product, 1, 'Optical quotation activation #'.$order->id);
            }
            $sale = Sales::create([
                'business_line' => 'optical',
                'user_id' => auth()->id(), 'patient_id' => $order->patient_id,
                'customer_name' => $order->bill_to === 'partner' ? $order->partner_clinic_name : $order->display_customer_name,
                'transaction_id' => 'OPT-' . Str::upper(Str::random(14)),
                'total_amount' => $order->total, 'amount_paid' => 0,
                'payment_status' => 'unpaid', 'discount_amount' => $order->discount_amount,
            ]);
            foreach ([[$order->frameProduct, $order->frame_price], [$order->lensProduct, $order->lens_price], [$order->frameOpticalProduct, $order->frame_price], [$order->lensOpticalProduct, $order->lens_price]] as [$product, $price]) {
                if ($product) SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product instanceof Product ? $product->id : null,
                    'optical_product_id' => $product instanceof OpticalProduct ? $product->id : null,
                    'prescribed_quantity' => 0, 'dispensed_quantity' => 1,
                    'selling_price' => $price, 'subtotal' => $price,
                ]);
            }
            $order->sale_id = $sale->id;
            $order->paid_amount = 0;
            $order->order_id = 'OPT-' . Str::upper(Str::random(12));
            $order->status = 'Pending';
            $order->status_changed_at = now();
            $order->stock_reserved_at = ($order->frameProduct || $order->lensProduct || $order->frameOpticalProduct || $order->lensOpticalProduct) ? now() : null;
            $order->save();
            app(OpticalLensAvailabilityService::class)->reserveForOrder($order);
            app(OpticalLensAvailabilityService::class)->reportTypedPrices($order);
            app(OpticalLensAvailabilityService::class)->reportSpecialOrder($order);
            AuditTrail::record('optical.quotation_converted', "Quotation {$quoted['order_id']} converted to order {$order->order_id}".($reprice ? ' at current prices' : ''),
                $order, $quoted + ['status' => 'Quotation'], ['order_id' => $order->order_id, 'status' => 'Pending', 'total' => $order->total, 'repriced' => (bool) $reprice], $order->patient_id);
            return $deposit > 0 ? $this->recordPayment($order->id, $deposit, $method, 'Optical order deposit') : $order;
        });
    }

    /** Charge today's prices for catalogue items and services on a quotation. Hand-entered prices stay. */
    private function reprice(LensOrder $order): void
    {
        if ($order->frameOpticalProduct) $order->frame_price = (float) $order->frameOpticalProduct->selling_price;
        if ($order->lensOpticalProduct) $order->lens_price = (float) $order->lensOpticalProduct->selling_price;
        $details = json_decode((string) $order->notes, true) ?: [];
        $stockKey = (string) data_get($details, 'lens_details.stock_key', '');
        if ($order->lens_supply_source === 'stock' && $stockKey !== '') {
            $order->lens_price = app(OpticalLensAvailabilityService::class)->resolveStockOption(
                $order->rx(), $stockKey, (array) data_get($details, 'lens_details.stock_split', []), $order->id,
                // A special-order lens keeps the price staff typed; only stock and catalogue prices move.
                (array) data_get($details, 'lens_details.special_prices', []),
            )['price'];
        }
        foreach ($order->serviceLines as $line) {
            $service = $line->optical_service_id ? \App\Models\OpticalService::find($line->optical_service_id) : null;
            if ($service) $line->update(['unit_price' => round((float) $service->price, 2), 'line_total' => round($line->quantity * (float) $service->price, 2)]);
        }
        $order->service_total = round((float) $order->serviceLines()->sum('line_total'), 2);
        if ($order->frame_price + $order->lens_price + $order->glazing_fee + $order->service_total < (float) $order->discount_amount) {
            throw ValidationException::withMessages(['quote' => 'At current prices the discount is more than the order. Edit the quotation instead.']);
        }
        $order->save();
    }

    public function recordPayment(int $id, float $amount, string $method, ?string $note = null): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        if ($amount <= 0 || ! \App\Support\PaymentMethods::isActive(\App\Support\PaymentMethods::OPTICAL, $method)) {
            throw ValidationException::withMessages(['paymentAmount' => 'Enter a valid payment amount and method.']);
        }
        return DB::transaction(function () use ($id, $amount, $method, $note) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            if (! $order->sale_id || in_array($order->status, ['Quotation', 'Cancelled'], true)
                || $amount > round($order->total - (float) $order->paid_amount, 2)) {
                throw ValidationException::withMessages(['paymentAmount' => 'Payment exceeds the outstanding balance or this order is closed.']);
            }
            $sale = Sales::lockForUpdate()->findOrFail($order->sale_id);
            PaymentTransaction::create([
                'sale_id' => $sale->id, 'amount' => $amount,
                'payment_method' => $method, 'collected_by' => auth()->id(),
                'notes' => $note ?: 'Optical order '.$order->order_id,
            ]);
            $order->paid_amount = round((float) $order->paid_amount + $amount, 2);
            $order->save();
            $sale->amount_paid = $order->paid_amount;
            $sale->payment_status = $sale->amount_paid >= $sale->total_amount ? 'paid' : 'partial';
            $sale->save();
            AuditTrail::record('optical.payment_recorded', 'Payment of '.currency().' '.number_format($amount, 2)." ({$method}) on order {$order->order_id}",
                $order, ['paid_amount' => round($order->paid_amount - $amount, 2)], ['paid_amount' => $order->paid_amount, 'amount' => $amount, 'payment_method' => $method], $order->patient_id);
            // Special-order lenses are reported to the owner once the job is paid for.
            app(OpticalLensAvailabilityService::class)->reportSpecialOrder($order);
            return $order;
        });
    }

    public function cancel(int $id): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        return DB::transaction(function () use ($id) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            if (in_array($order->status, ['Cancelled', 'Collected'], true)) {
                throw ValidationException::withMessages(['order' => 'This order cannot be cancelled.']);
            }
            if ((float) $order->paid_amount > 0) {
                throw ValidationException::withMessages(['order' => 'Refund the payment before cancelling this order.']);
            }
            $was = $order->status;
            $this->returnStock($order);
            $order->status = 'Cancelled';
            $order->status_changed_at = now();
            $order->cancelled_at = now();
            $order->save();
            if ($order->sale_id) {
                $sale = Sales::findOrFail($order->sale_id);
                $sale->items()->delete();
                $sale->delete();
            }
            AuditTrail::record('optical.order_cancelled', "Optical order {$order->order_id} cancelled (".currency().' '.number_format($order->total, 2).', nothing paid)',
                $order, ['status' => $was], ['status' => 'Cancelled', 'total' => $order->total], $order->patient_id, true);
            return $order;
        });
    }

    /**
     * Ask to move a partner job that was entered under the wrong partner clinic to the right one.
     * The front desk asks and a manager approves; a manager's own request is approved at once.
     * The job, its stock, payments and lab progress stay as they are; only the clinic it belongs
     * to and is billed to changes. Not for jobs a linked clinic sent (the sender is fixed) or jobs
     * the partner has already paid against: refund and cancel those instead.
     */
    public function requestPartnerChange(int $id, int $partnerId, string $reason): OpticalPartnerChange
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        $user = auth()->user();
        abort_unless(\App\Support\OpticalAccess::desk($user), 403, 'Only the front desk or a manager can ask to change the partner clinic.');
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['changePartnerReason' => 'Say why the partner clinic is being changed, in at least 10 characters.']);
        }
        $manager = \App\Support\Access\Access::allows($user, 'optical.manage');
        return DB::transaction(function () use ($id, $partnerId, $reason, $manager) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            $partner = $this->movablePartner($order, $partnerId);
            if (OpticalPartnerChange::where('lens_order_id', $order->id)->where('status', OpticalPartnerChange::PENDING)->exists()) {
                throw ValidationException::withMessages(['changePartnerTo' => 'A change of partner clinic is already waiting for a manager on this job.']);
            }
            $change = OpticalPartnerChange::create([
                'lens_order_id' => $order->id, 'from_partner_clinic_id' => $order->partner_clinic_id,
                'from_partner_name' => $order->partnerClinic?->name ?? $order->partner_clinic_name,
                'to_partner_clinic_id' => $partner->id, 'reason' => $reason,
                'status' => OpticalPartnerChange::PENDING, 'requested_by' => auth()->id(),
            ]);
            if ($manager) {
                $this->applyPartnerChange($change, $order, $partner);
            } else {
                AuditTrail::record('optical.order_partner_change_requested', "Asked to move optical order {$order->order_id} from ".($change->from_partner_name ?: 'an unknown clinic')." to {$partner->name}: {$reason}",
                    $order, ['partner_clinic_id' => $order->partner_clinic_id], ['to_partner_clinic_id' => $partner->id, 'reason' => $reason], $order->patient_id, true);
            }
            return $change;
        });
    }

    /** A manager approves a pending change: the job moves, checked again as it is now. */
    public function approvePartnerChange(int $changeId): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        abort_unless(\App\Support\Access\Access::can('optical.manage'), 403, 'Only a manager can approve a change of partner clinic.');
        return DB::transaction(function () use ($changeId) {
            $change = OpticalPartnerChange::lockForUpdate()->findOrFail($changeId);
            if ($change->status !== OpticalPartnerChange::PENDING) {
                throw ValidationException::withMessages(['partnerChange' => 'This change has already been decided.']);
            }
            $order = LensOrder::lockForUpdate()->findOrFail($change->lens_order_id);
            try {
                $partner = $this->movablePartner($order, (int) $change->to_partner_clinic_id);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['partnerChange' => $e->errors()['changePartnerTo'][0] ?? 'This job can no longer be moved.']);
            }
            return $this->applyPartnerChange($change, $order, $partner);
        });
    }

    /** A manager rejects a pending change; the job stays with its clinic. */
    public function rejectPartnerChange(int $changeId, string $reason): OpticalPartnerChange
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        abort_unless(\App\Support\Access\Access::can('optical.manage'), 403, 'Only a manager can reject a change of partner clinic.');
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['partnerRejectReason' => 'Say why the change is rejected, in at least 5 characters.']);
        }
        return DB::transaction(function () use ($changeId, $reason) {
            $change = OpticalPartnerChange::with('order', 'toPartner')->lockForUpdate()->findOrFail($changeId);
            if ($change->status !== OpticalPartnerChange::PENDING) {
                throw ValidationException::withMessages(['partnerChange' => 'This change has already been decided.']);
            }
            $change->update(['status' => OpticalPartnerChange::REJECTED, 'decided_by' => auth()->id(), 'decided_at' => now(), 'rejection_reason' => $reason]);
            $order = $change->order;
            AuditTrail::record('optical.order_partner_change_rejected', "Rejected moving optical order {$order?->order_id} to ".($change->toPartner?->name ?? 'another clinic').": {$reason}",
                $order, [], ['to_partner_clinic_id' => $change->to_partner_clinic_id, 'rejection_reason' => $reason], $order?->patient_id, true);
            return $change;
        });
    }

    /** The partner clinic a job may be moved to, or a validation error saying why not. */
    private function movablePartner(LensOrder $order, int $partnerId): \App\Models\OpticalPartnerClinic
    {
        if ($order->order_source !== 'partner') {
            throw ValidationException::withMessages(['changePartnerTo' => 'Only partner clinic jobs have a partner clinic to change.']);
        }
        if ($order->status === 'Quotation') {
            throw ValidationException::withMessages(['changePartnerTo' => 'Edit the quotation to choose a different partner clinic.']);
        }
        if ($order->status === 'Cancelled') {
            throw ValidationException::withMessages(['changePartnerTo' => 'This job is cancelled.']);
        }
        $partner = \App\Models\OpticalPartnerClinic::where('is_active', true)->find($partnerId);
        if (! $partner) throw ValidationException::withMessages(['changePartnerTo' => 'Choose an active partner clinic.']);
        if ((int) $order->partner_clinic_id === $partner->id) {
            throw ValidationException::withMessages(['changePartnerTo' => 'The job is already with '.$partner->name.'.']);
        }
        if (\App\Models\OpticalOrderRequest::withoutGlobalScopes()->where('lens_order_id', $order->id)->exists()) {
            throw ValidationException::withMessages(['changePartnerTo' => "This job was sent from a linked clinic's account, so its clinic can't be changed here. Ask that clinic to cancel it and send it again."]);
        }
        if (\App\Models\OpticalPartnerPaymentAllocation::withoutGlobalScopes()->where('lens_order_id', $order->id)->exists()) {
            throw ValidationException::withMessages(['changePartnerTo' => 'A payment from '.($order->partner_clinic_name ?: 'the partner clinic').' is already applied to this job. Refund and cancel it, then enter the job again under the right clinic.']);
        }
        return $partner;
    }

    private function applyPartnerChange(OpticalPartnerChange $change, LensOrder $order, \App\Models\OpticalPartnerClinic $partner): LensOrder
    {
        $before = ['partner_clinic_id' => $order->partner_clinic_id, 'partner_clinic_name' => $order->partner_clinic_name, 'partner_billing_terms' => $order->partner_billing_terms];
        $order->partner_clinic_id = $partner->id;
        $order->partner_clinic_name = $partner->name;
        $order->partner_billing_terms = $partner->billing_terms;
        $order->save();
        // The job's sale is in the partner's name when the partner is billed.
        if ($order->sale_id && $order->bill_to === 'partner') {
            Sales::whereKey($order->sale_id)->update(['customer_name' => $partner->name]);
        }
        $change->update(['status' => OpticalPartnerChange::APPROVED, 'decided_by' => auth()->id(), 'decided_at' => now()]);
        $asked = (int) $change->requested_by !== (int) auth()->id() ? ' (asked by '.($change->requester?->name ?? 'staff').', approved by '.auth()->user()?->name.')' : '';
        AuditTrail::record('optical.order_partner_changed', "Optical order {$order->order_id} moved from ".($before['partner_clinic_name'] ?: 'an unknown clinic')." to {$partner->name}{$asked}: {$change->reason}",
            $order, $before, ['partner_clinic_id' => $partner->id, 'partner_clinic_name' => $partner->name, 'partner_billing_terms' => $partner->billing_terms,
                'reason' => $change->reason, 'requested_by' => $change->requested_by, 'approved_by' => auth()->id()], $order->patient_id, true);
        return $order;
    }

    /**
     * Refund a paid order and cancel it in one step. A manager may keep part of
     * the payment as a cancellation fee (e.g. once glazing has started). The
     * sale is kept, marked refunded, so the refund log and receipt stay valid.
     */
    public function refundAndCancel(int $id, float $amount, string $reasonCode, string $reason): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        abort_unless(\App\Support\Access\Access::can('optical.manage'), 403, 'Only a manager can refund an optical order.');
        if (! array_key_exists($reasonCode, RefundLog::REASON_CODES) || mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['refundReason' => 'Choose a refund reason and describe it in at least 10 characters.']);
        }
        return DB::transaction(function () use ($id, $amount, $reasonCode, $reason) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            if (in_array($order->status, ['Quotation', 'Cancelled', 'Collected'], true)) {
                throw ValidationException::withMessages(['refundAmount' => 'Only open, uncollected orders can be refunded and cancelled. Use a remake for collected glasses.']);
            }
            $paid = round((float) $order->paid_amount, 2);
            $amount = round($amount, 2);
            if ($paid <= 0) throw ValidationException::withMessages(['refundAmount' => 'Nothing has been paid on this order. Cancel it instead.']);
            if ($amount <= 0 || $amount > $paid) {
                throw ValidationException::withMessages(['refundAmount' => 'Refund between '.currency().' 0.01 and the '.currency().' '.number_format($paid, 2).' paid.']);
            }
            $sale = Sales::with(['items', 'paymentTransactions'])->lockForUpdate()->findOrFail($order->sale_id);
            $fee = round($paid - $amount, 2);
            $log = RefundLog::create([
                'sale_id' => $sale->id,
                'sale_item_ids' => $sale->items->pluck('id')->all(),
                'refund_number' => 'RF-'.now()->format('YmdHis').'-'.Str::upper(Str::random(6)),
                'request_type' => RefundLog::TYPE_REFUND,
                'reason_code' => $reasonCode,
                'reason' => trim($reason),
                'status' => RefundLog::STATUS_PROCESSED,
                'initiated_by' => auth()->id(), 'approved_by' => auth()->id(), 'processed_by' => auth()->id(),
                'initiated_at' => now(), 'approved_at' => now(), 'processed_at' => now(),
                'refunded_amount' => $amount,
                'original_payment_references' => $sale->paymentTransactions->map(fn ($payment) => [
                    'payment_transaction_id' => $payment->id, 'amount' => (float) $payment->amount,
                    'payment_method' => $payment->payment_method, 'collected_by' => $payment->collected_by,
                    'collected_at' => $payment->created_at?->toISOString(),
                ])->values()->all(),
                'stock_restoration' => [],
            ]);

            $this->returnStock($order);
            $sale->items()->update(['refunded_quantity' => DB::raw('dispensed_quantity')]);
            $sale->update([
                'total_amount' => $fee, 'amount_paid' => $fee,
                'payment_status' => $fee > 0 ? 'paid' : 'unpaid',
                'is_refunded' => $fee == 0,
                'refund_reason' => trim($reason), 'refunded_at' => now(), 'refunded_by' => auth()->id(),
            ]);
            $order->update([
                'status' => 'Cancelled', 'cancelled_at' => now(), 'status_changed_at' => now(),
                'paid_amount' => $fee, 'cancellation_fee' => $fee, 'refund_log_id' => $log->id,
            ]);
            AuditTrail::record(
                'optical.order_refunded',
                "Optical order {$order->order_id} refunded (".currency()." ".number_format($amount, 2).') and cancelled',
                $order, ['status' => 'open', 'paid_amount' => $paid],
                ['status' => 'Cancelled', 'refunded_amount' => $amount, 'cancellation_fee' => $fee, 'refund_number' => $log->refund_number],
                $order->patient_id, true,
            );
            return $order;
        });
    }

    /**
     * Close a job the customer has abandoned: cancel it, put its stock back (lenses already
     * cut are written off) and keep any deposit as a cancellation fee. The sale stays on
     * record at the amount kept, so takings and receipts still reconcile.
     */
    public function closeAbandoned(int $id, string $reason): LensOrder
    {
        app(ClinicAccessService::class)->assertWritable('optical');
        abort_unless(\App\Support\Access\Access::can('optical.manage'), 403, 'Only a manager can close an abandoned job.');
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['abandonReason' => 'Say why the job is being closed, in at least 10 characters.']);
        }
        return DB::transaction(function () use ($id, $reason) {
            $order = LensOrder::lockForUpdate()->findOrFail($id);
            if (in_array($order->status, ['Quotation', 'Cancelled', 'Collected'], true)) {
                throw ValidationException::withMessages(['abandonReason' => 'Only open, uncollected jobs can be closed as abandoned.']);
            }
            $kept = round((float) $order->paid_amount, 2);
            $this->returnStock($order);
            if ($order->sale_id && ($sale = Sales::lockForUpdate()->find($order->sale_id))) {
                $sale->items()->update(['refunded_quantity' => DB::raw('dispensed_quantity')]);
                $sale->update(['total_amount' => $kept, 'amount_paid' => $kept, 'payment_status' => $kept > 0 ? 'paid' : 'unpaid']);
            }
            $order->update([
                'status' => 'Cancelled', 'cancelled_at' => now(), 'status_changed_at' => now(),
                'cancellation_fee' => $kept, 'cancellation_reason' => 'Abandoned: '.$reason,
            ]);
            AuditTrail::record(
                'optical.order_abandoned',
                "Optical order {$order->order_id} closed as abandoned".($kept > 0 ? ', deposit of '.currency().' '.number_format($kept, 2).' kept' : ''),
                $order, ['status' => 'open'], ['status' => 'Cancelled', 'deposit_kept' => $kept, 'reason' => $reason],
                $order->patient_id, true,
            );
            return $order;
        });
    }

    /**
     * Put reserved stock back on the shelf and release held lenses. Once glazing has started
     * the lenses were cut for this customer: the frame goes back, the lenses are written off.
     * Special-order lenses not yet bought are taken off any draft supplier order.
     */
    private function returnStock(LensOrder $order): void
    {
        $glazed = ! in_array($order->status, ['Quotation', 'Pending'], true);
        if ($order->stock_reserved_at) {
            $inventory = app(BranchInventoryService::class);
            foreach (array_filter([$order->frameProduct, $glazed ? null : $order->lensProduct]) as $product) {
                $inventory->increase($product, 1);
            }
            foreach (array_filter([$order->frameOpticalProduct, $glazed ? null : $order->lensOpticalProduct]) as $product) {
                app(OpticalProductInventoryService::class)->increase($product, 1, 'Optical order cancellation #'.$order->id);
            }
        }
        if ($glazed && ($order->lens_optical_product_id || $order->lens_product_id
            || $order->lensLines()->where('source', 'stock')->where('status', 'consumed')->exists())) {
            $order->lenses_scrapped_at = now();
        }
        \App\Models\OpticalPurchaseOrderLine::where('lens_order_id', $order->id)
            ->whereHas('purchaseOrder', fn ($query) => $query->where('status', 'draft'))->delete();
        app(OpticalLensAvailabilityService::class)->releaseForOrder($order);
    }
}
