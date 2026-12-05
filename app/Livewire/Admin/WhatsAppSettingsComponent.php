<?php

namespace App\Livewire\Admin;

use App\Models\Setting;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Livewire\Component;

/** Communications → WhatsApp. */
class WhatsAppSettingsComponent extends Component
{
    use \App\Livewire\Concerns\RequiresSuperAdmin;

    public bool   $whatsappEnabled       = false;
    public string $phoneNumberId         = '';
    public string $accessToken           = '';   // blank = keep existing
    public string $apptTemplate          = 'appointment_reminder';
    public string $apptTemplateLang      = 'en';
    public string $birthdayTemplate      = '';
    public string $recallTemplate        = '';
    public string $renewalTemplate       = '';
    public string $bulkChannel           = 'sms';
    public string $testPhone             = '';
    /** Owner switch, separate from the Business API: receipts sent as a link through the staff member's own WhatsApp. */
    public bool   $receiptLinks          = false;

    public function mount(): void
    {
        if (!\App\Support\Access\Access::can('messages.patients')) return;

        $s = Setting::getSettings();
        $this->whatsappEnabled  = (bool) ($s->whatsapp_enabled ?? false);
        $this->receiptLinks     = (bool) ($s->whatsapp_receipt_links ?? false);
        $this->phoneNumberId    = $s->whatsapp_phone_number_id ?? '';
        $this->apptTemplate     = $s->whatsapp_appt_template ?? 'appointment_reminder';
        $this->apptTemplateLang = $s->whatsapp_appt_template_lang ?? 'en';
        $this->birthdayTemplate = $s->whatsapp_birthday_template ?? '';
        $this->recallTemplate   = $s->whatsapp_recall_template ?? '';
        $this->renewalTemplate  = $s->whatsapp_renewal_template ?? '';
        $this->bulkChannel      = $s->whatsapp_bulk_channel ?? 'sms';
        // Access token intentionally blank — user must re-enter to change
    }

    public function save(): void
    {
        $this->validate([
            'phoneNumberId'    => 'required_if:whatsappEnabled,true|nullable|string|max:100',
            'apptTemplate'     => 'nullable|string|max:100',
            'apptTemplateLang' => 'nullable|string|max:20',
            'birthdayTemplate' => 'nullable|string|max:100',
            'recallTemplate'   => 'nullable|string|max:100',
            'renewalTemplate'  => 'nullable|string|max:100',
            'bulkChannel'      => 'required|in:sms,whatsapp,both',
        ], [
            'phoneNumberId.required_if' => 'Enter the Phone Number ID while WhatsApp is switched on.',
        ], [
            'phoneNumberId' => 'Phone Number ID',
            'testPhone'     => 'phone number',
        ]);
        if ($this->whatsappEnabled && trim($this->accessToken) === '' && empty(Setting::getSettings()->whatsapp_access_token)) {
            $this->addError('accessToken', 'Enter the access token while WhatsApp is switched on.');
            return;
        }

        $data = [
            'whatsapp_phone_number_id'   => trim($this->phoneNumberId) ?: null,
            'whatsapp_appt_template'     => trim($this->apptTemplate) ?: null,
            'whatsapp_appt_template_lang'=> trim($this->apptTemplateLang) ?: 'en',
            'whatsapp_birthday_template' => trim($this->birthdayTemplate) ?: null,
            'whatsapp_recall_template'   => trim($this->recallTemplate) ?: null,
            'whatsapp_renewal_template'  => trim($this->renewalTemplate) ?: null,
            'whatsapp_bulk_channel'      => $this->bulkChannel,
        ];

        if (!empty(trim($this->accessToken))) {
            $data['whatsapp_access_token'] = Crypt::encryptString(trim($this->accessToken));
        }

        Setting::getSettings()->update($data);
        $this->accessToken = '';

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'WhatsApp settings saved.']);
    }

    public function toggleWhatsApp(): void
    {
        // Switching on needs saved credentials; otherwise every WhatsApp message would fail.
        $s = Setting::getSettings();
        if (! $this->whatsappEnabled && (empty($s->whatsapp_phone_number_id) || empty($s->whatsapp_access_token))) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Save the Phone Number ID and access token first, then switch WhatsApp on.']);
            return;
        }

        $this->whatsappEnabled = !$this->whatsappEnabled;
        Setting::getSettings()->update(['whatsapp_enabled' => $this->whatsappEnabled]);

        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => $this->whatsappEnabled ? 'WhatsApp notifications enabled.' : 'WhatsApp notifications disabled.',
        ]);
    }

    public function toggleReceiptLinks(): void
    {
        $this->receiptLinks = ! $this->receiptLinks;
        Setting::getSettings()->update(['whatsapp_receipt_links' => $this->receiptLinks]);

        $this->dispatch('notify', ...[
            'type'    => 'success',
            'message' => $this->receiptLinks
                ? 'Receipts by WhatsApp switched on. Staff now see a WhatsApp button on receipts.'
                : 'Receipts by WhatsApp switched off.',
        ]);
    }

    public function sendTest(): void
    {
        $this->validate(['testPhone' => 'required|string|max:20'], ['testPhone.required' => 'Enter the phone number to send the test to.']);

        $s = Setting::getSettings();
        $msg = 'Test WhatsApp message from ' . ($s->clinic_name ?? 'the clinic') . '. Your WhatsApp integration is working correctly.';

        $result = (new WhatsAppService)->sendText($this->testPhone, $msg);

        if ($result['success']) {
            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Test message sent. Check your WhatsApp.']);
        } else {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Test failed: ' . ($result['error'] ?? 'Unknown error')]);
        }
    }

    public function render()
    {
        return view('livewire.admin.whatsapp-settings-component')
            ->layout('layouts.admin.admin-layout');
    }
}
