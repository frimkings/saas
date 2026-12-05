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

    private function handOver(int $saleId, Request $request, ReceiptShareLinks $links)
    {
        $receipts = app(ReceiptController::class);
        $sale = $receipts->receiptSale($saleId);

        $url = $links->store($receipts->pdf($sale, $request->query('change', 0))->output());
        $phone = trim((string) ($request->query('phone') ?: self::phoneFor($sale)));
        $message = self::message($sale, $url);

        SmsLog::create([
            'patient_id' => $sale->patient_id,
            'template_key' => 'receipt_link',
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
        $clinic = trim((string) (Setting::getSettings()->clinic_name ?? '')) ?: 'The clinic';
        $paid = (float) $sale->paymentTransactions->sum('amount') ?: (float) $sale->amount_paid;
        $balance = max(0, (float) $sale->total_amount - (float) ($sale->insurer_amount ?? 0) - $paid);

        $lines = [
            'Hello'.($sale->patient?->name ? ' '.strtok(trim($sale->patient->name), ' ') : '').',',
            'Thank you for visiting '.$clinic.'. Here is your receipt '.$sale->transaction_id.' of '.$sale->created_at->format('d M Y').'.',
            'Total: '.currency().' '.number_format((float) $sale->total_amount, 2)
                .($paid > 0 ? ' · Paid: '.currency().' '.number_format($paid, 2) : '')
                .($balance > 0.009 ? ' · Balance: '.currency().' '.number_format($balance, 2) : ''),
            '',
            'View or download (open for '.ReceiptShareLinks::DAYS.' days): '.$url,
        ];

        return implode("\n", $lines);
    }
}
