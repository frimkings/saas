<?php

namespace App\Services\Clinical;

use App\Models\Cart;
use App\Models\Refractions;
use App\Models\SaleItem;
use App\Services\OpticalLinks\OpticalLinkService;
use App\Support\Clinical\PrescribingRules;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/**
 * Glasses whose lens the front desk still has to choose (Settings → Prescribing → "Front desk chooses
 * the lens and its price", 9 Dec 2026). The doctor marked the refraction for dispensing and named the
 * lens type (e.g. "Bifocal"); no lens is on the visit's bill yet, no order is going and it was not sent
 * to an optical centre. They show at the till as "Lens to price".
 */
class DeskLensRequests
{
    /** How long a prescription waits at the till for its lens; after that the patient is looked up by name. */
    public const DAYS = 14;

    /** @return Collection<int, Refractions> newest first, with the consultation and patient loaded */
    public function pending(?int $patientId = null, ?int $consultationId = null): Collection
    {
        if (! PrescribingRules::deskPricesLenses()) {
            return collect();
        }

        // Only prescriptions saved since the switch was turned on: older glasses without a lens stay as they were.
        $from = now()->subDays(self::DAYS);
        $since = PrescribingRules::deskPricesLensesSince();
        if ($since && $since->greaterThan($from)) {
            $from = $since;
        }

        $refractions = Refractions::with(['consultation.patient:id,name,pxnumber', 'dispensingAuthorizedBy:id,name'])
            ->awaitingSpectacleOrder()
            ->whereNotNull('dispensing_authorized_at')
            ->where('dispensing_authorized_at', '>=', $from)
            ->when($consultationId, fn ($query) => $query->where('consultation_id', $consultationId))
            ->when($patientId, fn ($query) => $query->whereHas('consultation', fn ($c) => $c->where('patient_id', $patientId)))
            ->latest('dispensing_authorized_at')
            ->limit(100)
            ->get();
        // The till asks on every refresh: one query for all lens lines, not one per prescription.
        $withLens = $this->consultationsWithLens($refractions->pluck('consultation_id')->filter()->unique()->all());

        return $refractions
            ->filter(fn (Refractions $refraction) => $refraction->consultation?->patient
                && ! in_array((int) $refraction->consultation_id, $withLens, true)
                && ! $this->sentToOptical($refraction->id))
            ->values();
    }

    /** The one prescription to price for this patient (the visit on the till first, else the newest). */
    public function forPatient(int $patientId, ?int $consultationId = null): ?Refractions
    {
        $pending = $this->pending($patientId);

        return ($consultationId ? $pending->firstWhere('consultation_id', $consultationId) : null) ?? $pending->first();
    }

    /** A lens is already on this visit's bill, paid or not. */
    public function hasLens(int $consultationId): bool
    {
        return $this->consultationsWithLens([$consultationId]) !== [];
    }

    /** The visit's glasses prescription (to show what the doctor asked for, or to change the lens picked), or null. */
    public function prescriptionFor(?int $consultationId): ?Refractions
    {
        if (! $consultationId || ! PrescribingRules::deskPricesLenses()) {
            return null;
        }

        return Refractions::with('dispensingAuthorizedBy:id,name')
            ->where('consultation_id', $consultationId)->where('dispensing_required', true)->latest('id')->first();
    }

    /**
     * Of these visits, the ones whose lens is on the bill (unpaid): for the till's queue "Lens chosen" tag.
     *
     * @param  list<int>  $consultationIds
     * @return list<int>
     */
    public function withLensOnBill(array $consultationIds): array
    {
        if ($consultationIds === [] || ! PrescribingRules::deskPricesLenses()) {
            return [];
        }

        return Cart::withoutGlobalScope('branch')->whereIn('consultation_id', $consultationIds)->where('purchased', false)
            ->whereHas('product.category', fn ($c) => $c->where(fn ($q) => $q->where('type', 'lens')->orWhere('name', 'like', '%lens%')))
            ->pluck('consultation_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Of these visits, the ones with a lens on the bill (a cart line, paid or not, or a sold item).
     *
     * @param  list<int>  $consultationIds
     * @return list<int>
     */
    private function consultationsWithLens(array $consultationIds): array
    {
        if ($consultationIds === []) {
            return [];
        }
        $lens = fn ($product) => $product->whereHas('category', fn ($category) => $category
            ->where(fn ($c) => $c->where('type', 'lens')->orWhere('name', 'like', '%lens%')));

        $fromCart = Cart::withoutGlobalScope('branch')->whereIn('consultation_id', $consultationIds)
            ->whereHas('product', $lens)->pluck('consultation_id');
        $fromSales = SaleItem::withoutGlobalScope('branch')
            ->with(['sale' => fn ($sale) => $sale->withoutGlobalScope('branch')->select('id', 'consultation_id')])
            ->whereHas('sale', fn ($sale) => $sale->withoutGlobalScope('branch')->whereIn('consultation_id', $consultationIds))
            ->whereHas('product', $lens)->get(['id', 'sale_id'])->pluck('sale.consultation_id');

        return $fromCart->merge($fromSales)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function sentToOptical(int $refractionId): bool
    {
        // Linking optical centres needs a clinic (hosted); without one nothing can have been sent.
        if (! app(TenantContext::class)->clinicId()) {
            return false;
        }

        return (bool) app(OpticalLinkService::class)->openRequestFor($refractionId);
    }
}
