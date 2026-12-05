<?php

namespace App\Http\Controllers;

use App\Models\RefundLog;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;

class RefundReceiptController extends Controller
{
    public function show(RefundLog $refund)
    {
        $this->authorizeReceipt($refund);

        return view('cashier.refund-receipt', $this->receiptData($refund));
    }

    public function downloadPdf(RefundLog $refund)
    {
        $this->authorizeReceipt($refund);

        return $this->pdf($refund)->download(($refund->refund_number ?: 'Refund') . '.pdf');
    }

    /** The refund receipt as a PDF (download, and the copy sent by WhatsApp link). */
    public function pdf(RefundLog $refund): \Barryvdh\DomPDF\PDF
    {
        return Pdf::loadView('cashier.refund-receipt', $this->receiptData($refund) + ['forPdf' => true])
            ->setPaper([0, 0, 226.77, 841.89]);
    }

    /** 404 unless processed; only refund approvers, whoever asked for it, or the seller may see it. */
    public function authorizeReceipt(RefundLog $refund): void
    {
        $refund->loadMissing('sale');
        $user = auth()->user();

        abort_unless($refund->status === RefundLog::STATUS_PROCESSED, 404);
        abort_unless(
            \App\Support\Access\Access::allows($user, 'approve.refunds')
                || $refund->initiated_by === $user?->id
                || $refund->sale?->user_id === $user?->id,
            403
        );
    }

    private function receiptData(RefundLog $refund): array
    {
        $refund->loadMissing([
            'sale.patient',
            'sale.user',
            'sale.items.product',
            'initiator',
            'approvedBy',
            'processedBy',
        ]);

        return [
            'refund' => $refund,
            'clinicSettings' => Setting::getSettings(),
        ];
    }
}
