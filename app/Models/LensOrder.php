<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\RecordsUnitCost;

class LensOrder extends Model
{
    use HasFactory, SoftDeletes, BelongsToBranch, RecordsUnitCost;

    protected function unitCostSources(): array
    {
        return [
            'frame_unit_cost' => ['frame_optical_product_id' => OpticalProduct::class],
            'lens_unit_cost' => ['lens_optical_product_id' => OpticalProduct::class],
        ];
    }

    protected $fillable = [
        'frame_model_number',
        'frame_product_id',
        'own_frame',
        'lens_product_id',
        'frame_optical_product_id',
        'lens_optical_product_id',
        'frame_unit_cost',
        'lens_unit_cost',
        'lens_supply_source',
        'stock_lens_index',
        'stock_lens_coating',
        'lens_blank_allocations',
        'frame_price',
        'lens_price',
        'lab_cost',
        'stock_reserved_at',
        'frame_stock_from_sale',
        'lens_stock_from_sale',
        'notes',
        'pickUpDate',
        'refraction_id',
        'patient_id',
        'optical_prescription_id',
        'sale_id',
        'prescription_snapshot',
        'glazing_fee',
        'discount_amount',
        'service_total',
        'work_type',
        'partner_clinic_name',
        'partner_clinic_id',
        'partner_billing_terms',
        'order_source',
        'customer_name',
        'customer_phone',
        'bill_to',
        'user_id',
        'order_id',
        'status',
        'paid_amount',
        'collected_at',
        'aftercare_sent_at',
        'cancelled_at',
        'renewal_date',
        'renewal_reminder_sent_at',
        'renewal_approval_status',
        'renewal_approved_by',
        'renewal_actioned_at',
        'remake_of_id',
        'remake_reason',
        'remake_charge',
        'warranty_expires_at',
        'cancellation_fee',
        'cancellation_reason',
        'refund_log_id',
        'ready_at',
        'ready_notified_at',
        'collection_reminders_sent',
        'last_collection_reminder_at',
        'lab_supplier_id',
        'lab_branch_id',
        'branch_lab_status',
        'branch_lab_sent_at',
        'branch_lab_returned_at',
        'sent_to_lab_at',
        'expected_back_at',
        'status_changed_at',
        'quote_valid_until',
    ];

    public const REMAKE_REASONS = [
        'lab_error' => 'Lab or glazing error',
        'defect' => 'Lens defect',
        'breakage' => 'Breakage or damage',
        'rx_change' => 'Prescription change',
        'non_tolerance' => 'Customer cannot adapt',
        'other' => 'Other',
    ];

    /** Ready to collect: the Optical Suite marks "Ready for Collection", the clinic Spectacles page "Ready". */
    public const READY = ['Ready for Collection', 'Ready'];

    /** What a printed docket reads. */
    public const DOCKET_RELATIONS = ['patient', 'opticalPrescription', 'frameProduct', 'lensProduct', 'frameOpticalProduct', 'lensOpticalProduct', 'user', 'serviceLines', 'lensLines', 'remakeOf'];

    /** At an outside or in-house lab, under either page's status names. */
    public const AT_LAB = ['Sent to Lab', 'In Lab', 'In Production'];

    /** The job's total as SQL; empty prices count as 0. */
    public const TOTAL_SQL = '(COALESCE(frame_price,0)+COALESCE(lens_price,0)+COALESCE(glazing_fee,0)+COALESCE(service_total,0)-COALESCE(discount_amount,0))';

    /**
     * Jobs with money still to pay on the order itself. Clinic spectacle orders are paid on
     * the consultation bill (App\Support\Optical\ClinicSpectacleBilling), so they are left out.
     */
    public function scopeBalanceDue($query)
    {
        return $query->whereNotIn('status', ['Quotation', 'Cancelled'])
            ->where(fn ($q) => $q->whereNotNull('sale_id')->orWhereNull('refraction_id'))
            ->whereRaw(self::TOTAL_SQL.' > COALESCE(paid_amount,0) + 0.004');
    }

    protected $casts = [
        'lab_cost'                 => 'decimal:2',
        'glazing_fee'              => 'decimal:2',
        'discount_amount'          => 'decimal:2',
        'service_total'             => 'decimal:2',
        'prescription_snapshot'    => 'array',
        'lens_blank_allocations'   => 'array',
        'stock_reserved_at'        => 'datetime',
        'own_frame'                => 'boolean',
        'frame_stock_from_sale'    => 'boolean',
        'lens_stock_from_sale'     => 'boolean',
        'collected_at'             => 'datetime',
        'aftercare_sent_at'        => 'datetime',
        'cancelled_at'             => 'datetime',
        'renewal_date'             => 'date',
        'renewal_reminder_sent_at' => 'datetime',
        'sent_to_lab_at' => 'datetime',
        'branch_lab_sent_at' => 'datetime',
        'branch_lab_returned_at' => 'datetime',
        'expected_back_at' => 'date',
        'status_changed_at' => 'datetime',
        'quote_valid_until' => 'date',
        'renewal_actioned_at'      => 'datetime',
        'warranty_expires_at'      => 'date',
        'cancellation_fee'         => 'decimal:2',
        'ready_at'                 => 'datetime',
        'ready_notified_at'        => 'datetime',
        'collection_reminders_sent' => 'integer',
        'last_collection_reminder_at' => 'datetime',
    ];

    /** Days the glasses have been waiting for collection. */
    public function daysAwaitingCollection(): int
    {
        $since = $this->ready_at ?? $this->updated_at;
        return $since ? (int) $since->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;
    }

    /** Supplier order lines buying lenses for this job. */
    public function purchaseOrderLines()
    {
        return $this->hasMany(OpticalPurchaseOrderLine::class, 'lens_order_id');
    }

    /** The clinic's own branch lab glazing this order for the branch that took it. */
    public function labBranch()
    {
        return $this->belongsTo(Branch::class, 'lab_branch_id');
    }

    /** Sent to another branch's lab and not back yet. */
    public function isAtBranchLab(): bool
    {
        return $this->lab_branch_id !== null && in_array($this->branch_lab_status, ['sent', 'bench'], true);
    }

    public function remakeOf()
    {
        return $this->belongsTo(self::class, 'remake_of_id');
    }

    public function remakes()
    {
        return $this->hasMany(self::class, 'remake_of_id');
    }

    public function refundLog()
    {
        return $this->belongsTo(RefundLog::class, 'refund_log_id');
    }

    /** Work sent in by a partner clinic: its messages go to the partner, not the wearer. */
    public function isPartnerJob(): bool
    {
        return $this->order_source === 'partner' && $this->partner_clinic_id !== null;
    }

    /** The partner's own job reference, from the order docket. */
    public function partnerReference(): string
    {
        return (string) data_get(json_decode((string) $this->notes, true), 'reference', '');
    }

    public function isUnderWarranty(): bool
    {
        return $this->warranty_expires_at !== null && $this->warranty_expires_at->endOfDay()->isFuture();
    }

    /**
     * Who to remind about renewal: a registered patient, a clinic refraction's
     * patient, or the walk-in/partner customer recorded on the order.
     *
     * @return array{name: string, phone: ?string, patient_id: ?int}|null
     */
    public function renewalRecipient(): ?array
    {
        // A partner clinic's patients are theirs to recall, not ours.
        if ($this->isPartnerJob()) return null;
        $patient = $this->customer;
        if ($patient) return ['name' => $patient->name, 'phone' => $patient->contact ?: $this->customer_phone, 'patient_id' => $patient->id];
        if (! $this->customer_name && ! $this->customer_phone) return null;
        return ['name' => $this->customer_name ?: 'Customer', 'phone' => $this->customer_phone, 'patient_id' => null];
    }

    public function renewalApprovedBy()
    {
        return $this->belongsTo(\App\Models\User::class, 'renewal_approved_by');
    }

    public function refraction()
    {
        return $this->belongsTo(Refractions::class, 'refraction_id')->withoutGlobalScope('branch');
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function opticalPrescription()
    {
        return $this->belongsTo(OpticalPrescription::class);
    }

    public function sale()
    {
        return $this->belongsTo(Sales::class, 'sale_id');
    }

    public function serviceLines()
    {
        return $this->hasMany(OpticalOrderServiceLine::class, 'lens_order_id');
    }

    public function lensLines()
    {
        return $this->hasMany(OpticalOrderLensLine::class, 'lens_order_id')->orderBy('eye');
    }

    public function partnerClinic()
    {
        return $this->belongsTo(OpticalPartnerClinic::class, 'partner_clinic_id');
    }

    public function getDisplayCustomerNameAttribute(): string
    {
        return $this->customer?->name ?: ($this->customer_name ?: ($this->partner_clinic_name ?: 'Walk-in'));
    }

    public function getDisplayCustomerPhoneAttribute(): ?string
    {
        return $this->customer?->contact ?: $this->customer_phone;
    }

    /** Job details (frame source, lens details, lab instructions) kept as JSON in notes; plain notes on older orders. */
    /**
     * The prescription the lab works to: the copy taken when the order was made, or, for orders made
     * at the front desk from a refraction (which keep no copy), the refraction's subjective result.
     */
    public function rx(): array
    {
        if (filled($this->prescription_snapshot)) return (array) $this->prescription_snapshot;
        $refraction = $this->refraction_id ? $this->refraction : null;

        return $refraction ? \App\Services\OpticalLinks\OpticalLinkService::rxFromRefraction($refraction) : [];
    }

    /**
     * Progressive and bifocal lenses fitted to a frame the patient brings need fitting heights measured with that
     * frame (10 Dec 2026). Until both are entered (or a segment height), the bench can't start the job.
     */
    public static function heightsMissing(?string $design, ?string $frameSource, array $rx, mixed $segmentHeight = null): bool
    {
        if (! preg_match('/prog|bif/i', (string) $design) || $frameSource !== 'customer' || filled($segmentHeight)) return false;

        return blank(data_get($rx, 'od.hgt')) || blank(data_get($rx, 'os.hgt'));
    }

    public function needsFittingHeights(): bool
    {
        if ($this->work_type === 'service' || ! in_array($this->status, ['Pending', 'Sent to Lab', 'Quotation'], true)) return false;
        $docket = $this->docketDetails();

        return self::heightsMissing(data_get($docket, 'lens_details.type'), data_get($docket, 'frame_source'), $this->rx(), data_get($docket, 'fitting.segment_height'));
    }

    public function docketDetails(): array
    {
        $details = json_decode($this->notes ?? '', true);
        return is_array($details) ? $details : ['notes' => $this->notes];
    }

    public function getCustomerAttribute(): ?Patient
    {
        return $this->patient ?: $this->refraction?->consultation?->patient;
    }

    public function getTotalAttribute(): float
    {
        return max(0, (float) $this->frame_price + (float) $this->lens_price
            + (float) $this->glazing_fee + (float) $this->service_total - (float) $this->discount_amount);
    }

    /** The outside lab (a supplier) the job was sent to, if any. */
    public function labSupplier()
    {
        return $this->belongsTo(Supplier::class, 'lab_supplier_id');
    }

    public function isQuoteExpired(): bool
    {
        return $this->status === 'Quotation' && $this->quote_valid_until && $this->quote_valid_until->lt(today());
    }

    public function frameProduct()
    {
        return $this->belongsTo(Product::class, 'frame_product_id');
    }

    public function lensProduct()
    {
        return $this->belongsTo(Product::class, 'lens_product_id');
    }

    public function frameOpticalProduct()
    {
        return $this->belongsTo(OpticalProduct::class, 'frame_optical_product_id')->withTrashed();
    }

    public function lensOpticalProduct()
    {
        return $this->belongsTo(OpticalProduct::class, 'lens_optical_product_id')->withTrashed();
    }

    /** The staff member who created the order. */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Status changes, oldest first, with who made each one. */
    public function events()
    {
        return $this->hasMany(LensOrderEvent::class)->orderBy('id');
    }

    /** From the lab on (sent, in production, ready, collected) the glasses are being made: the refraction is fixed. */
    public const RX_FIXED = ['Sent to Lab', 'In Lab', 'In Production', 'Ready for Collection', 'Ready', 'Collected'];

    /** Orders made from a refraction, directly or through the optical prescription copied from it. */
    public function scopeFromRefraction($query, int $refractionId)
    {
        return $query->where(fn ($q) => $q->where('refraction_id', $refractionId)
            ->orWhereIn('optical_prescription_id', OpticalPrescription::withoutGlobalScopes()->where('refraction_id', $refractionId)->select('id')));
    }

    /** A refraction can be edited until an order made from it is sent to the lab (a cancelled order does not count). */
    public static function lockingRefraction(int $refractionId): ?self
    {
        return static::withoutGlobalScopes()->fromRefraction($refractionId)->where('status', '!=', 'Cancelled')
            ->where(fn ($q) => $q->whereNotNull('sent_to_lab_at')->orWhereIn('status', self::RX_FIXED))
            ->first();
    }

    /**
     * A refraction was edited while orders made from it wait to go to the lab: their copy of the prescription
     * (sphere, cylinder, axis, ADD per eye) takes the new values, fitting measurements stay, and each changed
     * order says so in its history, since a lens set aside for the old power may no longer fit.
     *
     * @return int orders changed
     */
    public static function refreshPrescriptionFrom(Refractions $refraction): int
    {
        $new = [
            'od' => ['sph' => $refraction->subjective_od_sphere, 'cyl' => $refraction->subjective_od_cylinder, 'axis' => $refraction->subjective_od_axis, 'add' => $refraction->subjective_od_add],
            'os' => ['sph' => $refraction->subjective_os_sphere, 'cyl' => $refraction->subjective_os_cylinder, 'axis' => $refraction->subjective_os_axis, 'add' => $refraction->subjective_os_add],
        ];
        $same = fn ($a, $b) => is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) < 0.001 : (string) $a === (string) $b;
        $changed = 0;

        $orders = static::withoutGlobalScopes()->fromRefraction($refraction->id)->whereNotIn('status', ['Cancelled', ...self::RX_FIXED])
            ->whereNull('sent_to_lab_at')->get();
        foreach ($orders as $order) {
            $snapshot = $order->prescription_snapshot ?? [];
            $differs = false;
            foreach ($new as $eye => $values) {
                foreach ($values as $field => $value) {
                    if (! $same(data_get($snapshot, "$eye.$field"), $value)) $differs = true;
                    data_set($snapshot, "$eye.$field", $value);
                }
            }
            if (! $differs) continue;
            $order->forceFill(['prescription_snapshot' => $snapshot])->saveQuietly();
            $order->events()->create([
                'clinic_id' => $order->clinic_id, 'branch_id' => $order->branch_id, 'user_id' => auth()->id(),
                'from_status' => $order->status, 'to_status' => (string) $order->status,
                'note' => 'Prescription changed on the refraction by '.(auth()->user()?->name ?? 'the doctor').'. Check the lens chosen still fits the new power.',
            ]);
            $changed++;
        }
        foreach (OpticalPrescription::withoutGlobalScopes()->where('refraction_id', $refraction->id)->get() as $rx) {
            $measurements = $rx->measurements ?? [];
            foreach ($new as $eye => $values) foreach ($values as $field => $value) data_set($measurements, "$eye.$field", $value);
            $rx->forceFill(['measurements' => $measurements])->saveQuietly();
        }

        return $changed;
    }

    protected static function booted(): void
    {
        // Every screen and service changes status through the model, so record each change here.
        static::updated(function (LensOrder $order): void {
            // A job sent in by a linked clinic: let the clinic see where it is and what it owes.
            if ($order->order_source === 'partner' && $order->wasChanged(['status', 'paid_amount', 'total', 'order_id'])) {
                \App\Services\OpticalLinks\OpticalLinkService::syncFromOrder($order);
            }
            if (! $order->wasChanged('status')) return;
            $order->events()->create([
                'clinic_id' => $order->clinic_id, 'branch_id' => $order->branch_id, 'user_id' => auth()->id(),
                'from_status' => $order->getOriginal('status'), 'to_status' => (string) $order->status,
                'note' => $order->status === 'Cancelled' && $order->cancellation_reason ? mb_substr($order->cancellation_reason, 0, 500) : null,
            ]);
        });
    }
}
