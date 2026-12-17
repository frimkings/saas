<?php

namespace App\Services\Optical;

use App\Models\AuditTrail;
use App\Models\LensOrder;
use App\Models\Refractions;
use App\Models\Sales;
use App\Services\OpticalLinks\OpticalLinkService;
use App\Support\Optical\ClinicSpectacleBilling;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * In-house glasses without repeated steps (10 Dec 2026).
 *
 * When the till takes payment for a visit whose refraction is marked for glasses, and the sale has the
 * frame and the lens, the spectacle order is made at once (ready in 7 days): Reception no longer
 * re-confirms at "To order" what the till already knows. Where it is made decides how it starts:
 *  - a branch that sends to the clinic's lab branch: sent there (In Lab);
 *  - a branch with its own optical shop (optical plan): In Lab;
 *  - a clinic-only branch: Pending, for Reception to send to its outside lab;
 *  - a clinic-only branch linked to optical centres: left in "To order", since it may send it to one.
 * A lens sold without a frame also stays in "To order": the patient may bring a frame or buy one later.
 */
class InHouseSpectacleOrderService
{
    public const READY_IN_DAYS = 7;

    /** After a committed till sale. Never fails the sale: problems are logged and the patient stays in "To order". */
    public function afterSale(Sales $sale): ?LensOrder
    {
        if (! $sale->consultation_id) return null;
        try {
            $refraction = Refractions::where('consultation_id', $sale->consultation_id)->where('dispensing_required', true)->latest('id')->first();

            return $refraction ? $this->createFor($refraction) : null;
        } catch (\Throwable $e) {
            Log::warning('Spectacle order not created after the till sale.', ['sale_id' => $sale->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Why this refraction is not made into an order automatically, or null when it is. */
    public function blocker(Refractions $refraction): ?string
    {
        if (! $refraction->dispensing_required) return 'not marked for glasses';
        if ($label = $refraction->activeOrderLabel()) return $label;
        if (app(TenantContext::class)->clinicId() && app(OpticalLinkService::class)->openRequestFor($refraction->id)) return 'sent to an optical centre';
        $summary = ClinicSpectacleBilling::summary($refraction);
        if (! ClinicSpectacleBilling::paidEnough($summary)) return 'no payment at the till yet';
        $sold = ClinicSpectacleBilling::dispensedProducts($summary);
        if (! $sold['frame'] || ! $sold['lens']) return 'frame or lens not on the till sale';
        if ($this->where() === 'choose') return 'may go to a linked optical centre';

        return null;
    }

    /**
     * Where this branch's glasses are made: 'lab:{id}' (the clinic's lab branch), 'here' (own optical
     * shop), 'outside' (Pending, Reception sends it to its lab) or 'choose' (linked to optical centres).
     */
    public function where(): string
    {
        if ($lab = app(BranchLabService::class)->hereSendsToLab()) return 'lab:'.$lab->id;
        if (app(TenantContext::class)->clinicId() && app(\App\Services\ClinicAccessService::class)->access('optical')['allowed']) return 'here';
        if (app(OpticalLinkService::class)->linksForSender()->isNotEmpty()) return 'choose';

        return 'outside';
    }

    /** The status a new in-house order starts at: In Lab when the clinic makes the glasses itself. */
    public function startsInLab(): bool
    {
        return $this->where() !== 'outside' && $this->where() !== 'choose';
    }

    public function createFor(Refractions $refraction): ?LensOrder
    {
        if ($this->blocker($refraction)) return null;
        $where = $this->where();
        $by = auth()->user();

        $order = DB::transaction(function () use ($refraction, $where, $by) {
            $refraction = Refractions::lockForUpdate()->findOrFail($refraction->id);
            if ($refraction->hasActiveLensOrder()) return null;
            $sold = ClinicSpectacleBilling::dispensedProducts(ClinicSpectacleBilling::summary($refraction));
            $inLab = $where === 'here';

            // The till sold (and took stock for) both, so nothing is taken from stock here.
            $order = LensOrder::create([
                'user_id' => $by?->id, 'refraction_id' => $refraction->id, 'order_id' => 'ORD-'.strtoupper(Str::random(8)),
                'frame_model_number' => $sold['frame']->name, 'frame_product_id' => $sold['frame']->id, 'own_frame' => false,
                'lens_product_id' => $sold['lens']->id,
                'frame_price' => $sold['frame_price'] ?? $sold['frame']->selling_price,
                'lens_price' => $sold['lens_price'] ?? $sold['lens']->selling_price, 'lab_cost' => 0,
                'stock_reserved_at' => null, 'frame_stock_from_sale' => true, 'lens_stock_from_sale' => true,
                'status' => $inLab ? 'In Lab' : 'Pending',
                'pickUpDate' => now()->addDays(self::READY_IN_DAYS)->toDateString(),
                'notes' => trim('[Made when the till took payment'.($inLab ? '; in the lab from '.now()->format('d M Y H:i') : '').']'
                    .($refraction->lens_change_note ? "\n[".$refraction->lens_change_note.']' : '')),
            ]);
            if ($inLab) $order->forceFill(['sent_to_lab_at' => now(), 'status_changed_at' => now()])->save();

            return $order;
        });
        if (! $order) return null;

        $patientId = $refraction->consultation?->patient_id;
        AuditTrail::record('spectacles.created', 'spectacles.created - '.$order->order_id.' (automatically, after the till sale)', $order, [], [
            'order_id' => $order->order_id, 'pickUpDate' => $order->pickUpDate, 'status' => $order->status,
        ], $patientId);

        if (str_starts_with($where, 'lab:') && $by) {
            // 14 Dec 2026: the lens on the bill (the doctor's, or the till's change) is held at the lab for these powers.
            try {
                $lens = app(InHouseLensService::class)->atLab((string) $order->lensProduct?->name, \App\Services\OpticalLinks\OpticalLinkService::rxFromRefraction($refraction));
            } catch (\Throwable $e) {
                $lens = null;
            }
            $hold = $lens && $lens['key'] && (int) $lens['lab_id'] === (int) substr($where, 4) ? $lens : null;
            try {
                $order = app(BranchLabService::class)->send($order, (int) substr($where, 4), $by, '', $hold['key'] ?? null, $hold['split'] ?? []);
            } catch (\Illuminate\Validation\ValidationException $e) {
                // Stays Pending: Reception sends it from the order.
            }
        }

        return $order;
    }
}
