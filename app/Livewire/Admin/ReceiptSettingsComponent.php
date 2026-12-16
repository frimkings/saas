<?php

namespace App\Livewire\Admin;

use App\Models\Setting;
use App\Services\Visits\VisitReceiptSms;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * Settings → Receipts & Payments: one receipt per visit, receipts by WhatsApp, the clinic's closing
 * time (when the visit SMS go out) and, beside it, the clinic's payment methods.
 */
class ReceiptSettingsComponent extends Component
{
    public bool $visit_receipts_enabled = false;
    /** Owner switch, off by default: WhatsApp button on receipts (ReceiptWhatsAppController). */
    public bool $whatsapp_receipt_links = false;
    /** Owner switch, on by default: receipt SMS for bills an insurer pays part of (co-pay too). */
    public bool $insured_receipt_sms = true;
    /** Owner switch, off by default: a consultation fee the doctor has already seen the patient for may be refunded. */
    public bool $refund_earned_services = false;
    /** Thank-you SMS after a till sale (ThankYouSms): also for part-paid bills, also for insurance patients. */
    public bool $thank_you_sms_part_paid = true;
    public bool $thank_you_sms_insured = true;
    public string $closing_time = VisitReceiptSms::DEFAULT_CLOSING_TIME;
    /** Spectacle and drug prescription slips: A5, or two copies on one A4 sheet. */
    public string $prescription_paper = \App\Support\Clinical\Slip::A5;

    public function mount(): void
    {
        abort_unless(\App\Support\Access\Access::can('settings.manage'), 403);
        $this->loadFrom(Setting::getSettings());
    }

    public function save(): void
    {
        abort_unless(\App\Support\Access\Access::can('settings.manage'), 403);
        $this->validate([
            'visit_receipts_enabled' => 'boolean',
            'whatsapp_receipt_links' => 'boolean',
            'insured_receipt_sms'    => 'boolean',
            'refund_earned_services' => 'boolean',
            'thank_you_sms_part_paid' => 'boolean',
            'thank_you_sms_insured'  => 'boolean',
            'closing_time'           => 'required|date_format:H:i',
            'prescription_paper'     => 'required|in:'.implode(',', array_keys(\App\Support\Clinical\Slip::PAPERS)),
        ], [], ['closing_time' => 'closing time', 'prescription_paper' => 'prescription paper']);

        $setting = Setting::getSettings();
        $insuredSmsBefore = (bool) ($setting->insured_receipt_sms ?? true);
        $earnedRefundsBefore = (bool) ($setting->refund_earned_services ?? false);
        $setting->update([
            'visit_receipts_enabled' => $this->visit_receipts_enabled,
            'whatsapp_receipt_links' => $this->whatsapp_receipt_links,
            'insured_receipt_sms'    => $this->insured_receipt_sms,
            'refund_earned_services' => $this->refund_earned_services,
            'thank_you_sms_part_paid' => $this->thank_you_sms_part_paid,
            'thank_you_sms_insured'  => $this->thank_you_sms_insured,
            'closing_time'           => VisitReceiptSms::normalizeClosingTime($this->closing_time),
            'prescription_paper'     => $this->prescription_paper,
        ]);
        if ($insuredSmsBefore !== $this->insured_receipt_sms) {
            \App\Models\AuditTrail::record(
                'settings.insured_receipt_sms',
                'Receipt SMS for insurance patients turned '.($this->insured_receipt_sms ? 'on' : 'off'),
                $setting,
                ['insured_receipt_sms' => $insuredSmsBefore],
                ['insured_receipt_sms' => $this->insured_receipt_sms]
            );
        }
        if ($earnedRefundsBefore !== $this->refund_earned_services) {
            \App\Models\AuditTrail::record(
                'settings.refund_earned_services',
                'Refunds of consultation fees after the doctor has seen the patient turned '.($this->refund_earned_services ? 'on' : 'off'),
                $setting,
                ['refund_earned_services' => $earnedRefundsBefore],
                ['refund_earned_services' => $this->refund_earned_services]
            );
        }
        $this->loadFrom($setting->fresh());

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Receipt settings saved.']);
    }

    private function loadFrom(Setting $setting): void
    {
        $this->visit_receipts_enabled = (bool) $setting->visit_receipts_enabled;
        $this->whatsapp_receipt_links = (bool) $setting->whatsapp_receipt_links;
        $this->insured_receipt_sms = (bool) ($setting->insured_receipt_sms ?? true);
        $this->refund_earned_services = (bool) ($setting->refund_earned_services ?? false);
        $this->thank_you_sms_part_paid = (bool) ($setting->thank_you_sms_part_paid ?? true);
        $this->thank_you_sms_insured = (bool) ($setting->thank_you_sms_insured ?? true);
        $this->closing_time = VisitReceiptSms::normalizeClosingTime($setting->closing_time);
        $this->prescription_paper = \App\Support\Clinical\Slip::paper($setting);
    }

    public function render()
    {
        return view('livewire.admin.receipt-settings-component');
    }
}
