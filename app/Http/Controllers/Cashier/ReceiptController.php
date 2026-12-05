<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\Sales;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ReceiptController extends Controller
{
    /**
     * Display the thermal receipt for printing
     *
     * @param int $saleId
     * @param Request $request
     * @return \Illuminate\View\View
     */
    public function show($saleId, Request $request)
    {
        $sale = $this->receiptSale($saleId);
        
        // Get change amount from query string (default to 0)
        $change = $request->query('change', 0);
        
        // Get clinic settings
        $clinicSettings = Setting::getSettings();
        
       
        return view('cashier.thermal-receipt', compact('sale', 'change', 'clinicSettings'));
    }

    public function downloadPdf($saleId, Request $request)
    {
        $sale = $this->receiptSale($saleId);

        return $this->pdf($sale, $request->query('change', 0))->download(self::pdfFilename($sale));
    }

    /** The thermal receipt as a PDF (Save PDF, and the copy sent by WhatsApp link). */
    public function pdf(Sales $sale, $change = 0): \Barryvdh\DomPDF\PDF
    {
        $clinicSettings = Setting::getSettings();

        return Pdf::loadView('cashier.thermal-receipt', compact('sale', 'change', 'clinicSettings'))
            ->setPaper([0, 0, 226.77, 841.89]);
    }

    public static function pdfFilename(Sales $sale): string
    {
        $patientName = $sale->customer_display_name;
        $nameSlug = $patientName
            ? Str::slug($patientName)
            : Str::slug($sale->transaction_id);

        return "Receipt_{$nameSlug}_{$sale->created_at->format('Y-m-d')}.pdf";
    }

    /**
     * The sale, if the signed-in user may see its receipt (404 otherwise). $anyStaff: the caller has
     * already checked access some other way (the Scan Desk sends the receipt of any order it can open).
     */
    public function receiptSale($saleId, bool $anyStaff = false): Sales
    {
        $user  = auth()->user();
        // Any branch of the clinic (a bill paid at another branch prints there); who may see it is checked below.
        $query = Sales::withoutGlobalScope('branch')->select(
                'id',
                'transaction_id',
                'total_amount',
                'amount_paid',
                'insurer_id',
                'insurer_amount',
                'payment_status',
                'bill_status',
                'bill_version',
                'expires_at',
                'finalized_at',
                'finalized_by',
                'discount_type',
                'discount_value',
                'discount_amount',
                'discount_approved_by',
                'is_refunded',
                'patient_id',
                'customer_name',
                'customer_phone',
                'user_id',
                'created_at'
            )
            ->with([
                'items:id,sale_id,product_id,optical_product_id,dispensed_quantity,selling_price,subtotal',
                'items.product:id,name',
                'items.opticalProduct:id,name',
                'patient:id,name,contact,pxnumber',
                'user:id,name',
                'insurer:id,name',
                'approvedBy:id,name',
                'paymentTransactions:id,sale_id,amount,payment_method,notes,collected_by,created_at',
                'paymentTransactions.collectedBy:id,name',
                'adjustments:id,sale_id,type,amount,method,input_value,approved_by,created_by,reason,created_at',
            ]);

        // Cashiers can only view receipts for their own sales, or ones they took a payment on (a visit
        // bill opened at clearance by the front desk and paid at the till).
        if (! $anyStaff && ! \App\Support\Access\Access::allows($user, 'receipts.view_all')) {
            $query->where(fn ($q) => $q->where('user_id', $user->id)
                ->orWhereHas('paymentTransactions', fn ($p) => $p->withoutGlobalScope('branch')->where('collected_by', $user->id)));
        }

        return $query->findOrFail($saleId);
    }
}
