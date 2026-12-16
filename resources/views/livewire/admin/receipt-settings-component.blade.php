<div class="p-6">
    <div class="flex flex-wrap -mx-2">
        {{-- Receipts --}}
        <div class="w-full lg:w-6/12 px-2 mb-6 lg:mb-0">
            <div class="ui-panel h-full">
                <div class="p-5">
                    <h5 class="font-semibold mb-1"><i class="fas fa-file-invoice mr-1 text-teal-700"></i> Receipts</h5>
                    <p class="text-sm text-slate-500 mb-4">How clinical payments are receipted and texted to patients.</p>

                    <form wire:submit.prevent="save">
                        <div class="mb-4">
                            <div class="flex items-center gap-2">
                                <input type="checkbox" wire:model.live="visit_receipts_enabled" id="visitReceipts" class="rounded border-slate-300 text-teal-700">
                                <label for="visitReceipts" class="font-semibold">One receipt per visit</label>
                            </div>
                            <small class="mt-1 block text-xs text-slate-500">
                                Clinical payments in one visit (clearance, the doctor's prescription and items added at reception) go on one receipt,
                                printed when the patient leaves, instead of a receipt at every payment. Patients get one SMS per visit at closing time
                                (switch on "Visit Receipt" and "Visit Part Payment" in Communications &rarr; Messages). Optical has its own receipts.
                            </small>
                        </div>

                        <div class="mb-4">
                            <div class="flex items-center gap-2">
                                <input type="checkbox" wire:model="whatsapp_receipt_links" id="whatsappReceiptLinks" class="rounded border-slate-300 text-teal-700">
                                <label for="whatsappReceiptLinks" class="font-semibold"><i class="fab fa-whatsapp text-green-600"></i> Send receipts by WhatsApp</label>
                            </div>
                            <small class="mt-1 block text-xs text-slate-500">
                                Adds a WhatsApp button to receipts: the till, Sales Records, visit, refund, Scan Desk and optical receipts. It opens WhatsApp on the
                                patient's number with a short message and a link to the receipt PDF; staff press Send. Free: it uses the clinic's own WhatsApp, not SMS
                                credits or the Business API. The link opens without signing in and stops working after {{ \App\Services\Receipts\ReceiptShareLinks::DAYS }} days.
                            </small>
                        </div>

                        <div class="mb-4">
                            <div class="flex items-center gap-2">
                                <input type="checkbox" wire:model="insured_receipt_sms" id="insuredReceiptSms" class="rounded border-slate-300 text-teal-700">
                                <label for="insuredReceiptSms" class="font-semibold"><i class="fas fa-shield-alt text-sky-600"></i> Send receipt SMS to insurance patients</label>
                            </div>
                            <small class="mt-1 block text-xs text-slate-500">
                                When off, no receipt SMS goes out for a bill an insurer pays part or all of, even when the patient paid a co-pay. This covers the till's
                                receipt SMS and the closing-time visit SMS. Printed receipts and the WhatsApp button are not affected. Bills the patient pays in full still get their SMS.
                            </small>
                        </div>

                        <div class="mb-4">
                            <div class="flex items-center gap-2">
                                <input type="checkbox" wire:model="refund_earned_services" id="refundEarnedServices" class="rounded border-slate-300 text-teal-700">
                                <label for="refundEarnedServices" class="font-semibold"><i class="fas fa-undo text-amber-700"></i> Allow refunds of services (consultation fees) after the doctor has seen the patient</label>
                            </div>
                            <small class="mt-1 block text-xs text-slate-500">
                                On: every service's fee can still be ticked and refunded on Sales Records after the doctor saves a consultation. Off: those fees are
                                locked, except services set "Can be refunded" under Clinical Inventory &rarr; Categories or Products. A product or category set
                                "Can't be refunded" stays locked either way. The refund still needs a manager's approval (on plans with approvals), the insurer's share comes off its claim as usual,
                                and each one is recorded in the audit trail.
                            </small>
                        </div>

                        <div class="mb-4 rounded-lg border border-slate-200 p-3">
                            <div class="font-semibold"><i class="fas fa-heart text-rose-600"></i> "Thank you for visiting" SMS</div>
                            <small class="mt-1 block text-xs text-slate-500">
                                Sent straight after a sale at the till, once per patient a day. Switch it on and change the wording under
                                <a href="{{ route('admin.messages') }}" class="text-teal-700 underline">Communications → Messages</a> (Payments). Unpaid bills never get it.
                            </small>
                            <div class="mt-2 flex items-center gap-2">
                                <input type="checkbox" wire:model="thank_you_sms_part_paid" id="thankYouPartPaid" class="rounded border-slate-300 text-teal-700">
                                <label for="thankYouPartPaid">Also when the bill is only part paid</label>
                            </div>
                            <div class="mt-1 flex items-center gap-2">
                                <input type="checkbox" wire:model="thank_you_sms_insured" id="thankYouInsured" class="rounded border-slate-300 text-teal-700">
                                <label for="thankYouInsured">Also to insurance patients (an insurer pays part or all of the bill)</label>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label class="text-sm font-semibold text-slate-500" for="closingTime">CLOSING TIME</label>
                            <input type="time" id="closingTime" wire:model="closing_time"
                                   class="ui-input bg-slate-50 border-0 @error('closing_time') is-invalid @enderror" style="max-width:160px;">
                            @error('closing_time') <span class="text-red-700 text-sm">{{ $message }}</span> @enderror
                            <small class="mt-1 block text-xs text-slate-500">When the day's visit SMS go out (clinic time).</small>
                        </div>

                        <div class="mb-4">
                            <label class="text-sm font-semibold text-slate-500" for="prescriptionPaper">PRESCRIPTION SLIPS</label>
                            <select id="prescriptionPaper" wire:model="prescription_paper" class="ui-input bg-slate-50 border-0 @error('prescription_paper') is-invalid @enderror" style="max-width:360px;">
                                @foreach(\App\Support\Clinical\Slip::PAPERS as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('prescription_paper') <span class="text-red-700 text-sm">{{ $message }}</span> @enderror
                            <small class="mt-1 block text-xs text-slate-500">
                                How the doctor's spectacle prescription (Print Refraction) and drug prescription print. Choose A4 if the printer has no A5 paper:
                                each sheet then holds a patient copy and a clinic copy, to cut along the dashed line. Choose 80mm thermal to print them on the receipt printer.
                                The Spectacle Rx and Drug Rx slips printed at Clearance and the Registry Hub always print on the 80mm thermal printer.
                            </small>
                        </div>

                        <button type="submit" class="ui-button ui-button-primary ui-button-sm">
                            <i class="fas fa-save mr-1"></i> Save receipt settings
                        </button>
                    </form>
                </div>
            </div>
        </div>

        {{-- Payment methods --}}
        <div class="w-full lg:w-6/12 px-2">
            @livewire('admin.payment-methods-component', [], key('payment-methods-clinic'))
        </div>
    </div>
</div>
