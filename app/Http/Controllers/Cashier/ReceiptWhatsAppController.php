<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\Sales;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Services\Receipts\ReceiptShareLinks;
use App\Support\Messaging\PhoneNumber;
use App\Support\Messaging\WhatsAppLink;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receipt by WhatsApp (owner switch, off by default): the button saves the receipt PDF, then opens
 * WhatsApp on the patient's number with a short message and the link already typed. Staff press Send.
 */
class ReceiptWhatsAppController extends Controller
{
    /** Staff side: signed in, the clinic's own till sale. Opens WhatsApp (new tab). */
    public function send(int $saleId, Request $request, ReceiptShareLinks $links)
    {
        abort_unless(self::enabled(), 404);
        // Clinic till sales only (any branch of the clinic, as for printing).
        Sales::withoutGlobalScope('branch')->clinicSales()->findOrFail($saleId);

        return $this->handOver($saleId, $request, $links);
    }

    /** The same for an optical sale (walk-in counter, spectacle orders). */
    public function sendOptical(int $saleId, Request $request, ReceiptShareLinks $links)
    {
        abort_unless(self::enabled(), 404);
        Sales::query()->whereKey($saleId)->where('business_line', 'optical')->firstOrFail();

        return $this->handOver($saleId, $request, $links);
    }

    /** A billed scan order's receipt, from the Scan Desk (anyone who may open the desk, as for the order itself). */
    public function sendScan(int $order, Request $request, ReceiptShareLinks $links)
    {
        abort_unless(self::enabled(), 404);
        $saleId = \App\Models\ScanOrder::query()->whereKey($order)->whereNotNull('sale_id')->value('sale_id');
        abort_unless($saleId, 404);

        return $this->handOver((int) $saleId, $request, $links, true, 'scan_receipt_link');
    }

    private function handOver(int $saleId, Request $request, ReceiptShareLinks $links, bool $anyStaff = false, string $templateKey = 'receipt_link')
    {
        $receipts = app(ReceiptController::class);
        $sale = $receipts->receiptSale($saleId, $anyStaff);

        $url = $links->store($receipts->pdf($sale, $request->query('change', 0))->output());

        return $this->openWhatsApp($request->query('phone') ?: self::phoneFor($sale), self::message($sale, $url), $sale->patient_id, $templateKey);
    }

    /** The whole visit's receipt (interim or final), from the till or the clearance list. */
    public function sendVisit(\App\Models\PatientVisit $visit, Request $request, ReceiptShareLinks $links, \App\Services\Visits\PatientVisits $visits)
    {
        abort_unless(self::enabled(), 404);
        $visit->loadMissing('patient');
        $summary = $visits->summary($visit);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('cashier.visit-receipt', $summary + ['clinicSettings' => Setting::getSettings()])
            ->setPaper([0, 0, 226.77, 841.89])->output();
        $url = $links->store($pdf);

        $money = 'Total: '.currency().' '.number_format($summary['total'], 2)
            .($summary['paid'] > 0 ? ' · Paid: '.currency().' '.number_format($summary['paid'], 2) : '')
            .($summary['balance'] > 0.005 ? ' · Balance: '.currency().' '.number_format($summary['balance'], 2) : '');
        $message = self::compose($visit->patient?->name,
            'Here is the receipt for your visit '.$visit->visit_number.' of '.$visit->opened_on->format('d M Y').'.', $money, $url);

        return $this->openWhatsApp($request->query('phone') ?: (string) ($visit->patient?->contact ?? ''), $message, $visit->patient_id, 'visit_receipt_link');
    }

    /** The visit receipt for a sale (the clearance list knows the sale, not the visit). */
    public function sendVisitForSale(int $saleId, Request $request, ReceiptShareLinks $links, \App\Services\Visits\PatientVisits $visits)
    {
        abort_unless(self::enabled(), 404);
        $visit = $visits->attach(Sales::clinicSales()->findOrFail($saleId));
        abort_unless($visit, 404);

        return $this->sendVisit($visit, $request, $links, $visits);
    }

    /** A processed refund's receipt, from the refund receipt page. */
    public function sendRefund(\App\Models\RefundLog $refund, Request $request, ReceiptShareLinks $links)
    {
        abort_unless(self::enabled(), 404);
        $refunds = app(\App\Http\Controllers\RefundReceiptController::class);
        $refunds->authorizeReceipt($refund);

        $url = $links->store($refunds->pdf($refund)->output());
        $sale = $refund->sale;
        $message = self::compose($sale?->patient?->name ?? $sale?->customer_name,
            'Here is your refund receipt '.($refund->refund_number ?: '').($sale ? ' for receipt '.$sale->transaction_id : '').'.',
            'Refunded: '.currency().' '.number_format((float) $refund->refunded_amount, 2), $url);

        return $this->openWhatsApp($request->query('phone') ?: ($sale ? self::phoneFor($sale) : ''), $message, $sale?->patient_id, 'refund_receipt_link');
    }

    /** Logs the hand-over and opens WhatsApp with the message ready; staff press Send. */
    private function openWhatsApp(?string $phone, string $message, ?int $patientId, string $templateKey)
    {
        $phone = trim((string) $phone);

        SmsLog::create([
            'patient_id' => $patientId,
            'template_key' => $templateKey,
            'channel' => 'whatsapp',
            'recipient' => $phone !== '' ? PhoneNumber::normalize($phone) : '',
            'message' => $message,
            'status' => 'handed_over',
            'success' => true,
            'segments' => 0,
            'charged_credits' => 0,
            'sent_at' => now(),
        ]);

        // No usable number: WhatsApp opens with the message ready and staff pick the chat.
        return redirect()->away(WhatsAppLink::to($phone, $message) ?? 'https://wa.me/?text='.rawurlencode($message));
    }

    /**
     * Patient side: no sign-in, no session, no database (routes/receipt-links.php). The link's
     * own signature and expiry decide; the file comes straight from storage.
     */
    public function open(string $code, ReceiptShareLinks $links): Response
    {
        $pdf = $links->read($code);

        if ($pdf === null) {
            return response(
                '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Receipt link</title></head>'
                .'<body style="font-family:sans-serif;max-width:420px;margin:15vh auto;padding:0 20px;text-align:center;color:#334155">'
                .'<h2 style="color:#0f172a">This receipt link has expired</h2>'
                .'<p>Receipt links stay open for '.ReceiptShareLinks::DAYS.' days. Please ask the clinic to send it again.</p></body></html>',
                404,
                ['Content-Type' => 'text/html; charset=UTF-8', 'X-Robots-Tag' => 'noindex, nofollow']
            );
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Receipt.pdf"',
            'Cache-Control' => 'private, max-age=86400',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public static function enabled(): bool
    {
        return (bool) (Setting::getSettings()->whatsapp_receipt_links ?? false);
    }

    public static function phoneFor(Sales $sale): string
    {
        return (string) ($sale->patient?->contact ?: $sale->customer_phone ?: '');
    }

    public static function message(Sales $sale, string $url): string
    {
        $paid = (float) $sale->paymentTransactions->sum('amount') ?: (float) $sale->amount_paid;
        $balance = max(0, (float) $sale->total_amount - (float) ($sale->insurer_amount ?? 0) - $paid);

        return self::compose($sale->patient?->name,
            'Here is your receipt '.$sale->transaction_id.' of '.$sale->created_at->format('d M Y').'.',
            'Total: '.currency().' '.number_format((float) $sale->total_amount, 2)
                .($paid > 0 ? ' · Paid: '.currency().' '.number_format($paid, 2) : '')
                .($balance > 0.009 ? ' · Balance: '.currency().' '.number_format($balance, 2) : ''),
            $url);
    }

    /** Greeting, what it is, the money line, then the link. */
    private static function compose(?string $name, string $what, string $money, string $url): string
    {
        $clinic = trim((string) (Setting::getSettings()->clinic_name ?? '')) ?: 'The clinic';
        $first = $name ? strtok(trim($name), ' ') : '';

        return implode("\n", [
            'Hello'.($first ? ' '.$first : '').',',
            'Thank you for visiting '.$clinic.'. '.$what,
            $money,
            '',
            'View or download (open for '.ReceiptShareLinks::DAYS.' days): '.$url,
        ]);
    }
}
