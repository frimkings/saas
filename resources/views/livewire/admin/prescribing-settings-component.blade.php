<div class="p-6">
    <div class="ui-panel max-w-3xl" data-tour="settings-prescribing">
        <div class="p-5">
            <h5 class="font-semibold mb-1"><i class="fas fa-prescription mr-1 text-teal-700"></i> Prescribing</h5>
            <p class="text-sm text-slate-500 mb-4">What doctors see when they prescribe drugs and glasses, who chooses the lens, and what the front desk may add.</p>

            <form wire:submit.prevent="save">
                <div class="mb-5">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="doctors_see_prices" id="doctorsSeePrices" class="rounded border-slate-300 text-teal-700">
                        <label for="doctorsSeePrices" class="font-semibold">Doctors see prices</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">
                        Prices show on the doctor's Management tab (product search, the Price and Total columns) and in the lens list on the Refraction tab.
                        Untick to hide them: doctors still choose the drugs and lenses, and the front desk sees the prices at the till as usual.
                        Owners and Managers always see prices.
                    </small>
                </div>

                <div class="mb-5">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="desk_prices_lenses" id="deskPricesLenses" class="rounded border-slate-300 text-teal-700">
                        <label for="deskPricesLenses" class="font-semibold">Front desk chooses the lens and its price</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">
                        The doctor ticks "Spectacle dispensing required", enters the P.D. and names the lens type, for example just <b>Bifocal</b>,
                        without choosing a priced lens. The patient then shows at the till under "Waiting to pay" with "Lens to price", and the cashier
                        picks the lens and its price with the patient. One lens per prescription. Only prescriptions saved after you turn this on go to the till this way;
                        earlier ones are left as they were. Left unticked, the doctor chooses the lens product as before.
                    </small>
                </div>

                <div class="mb-5" data-tour="settings-desk-changes-lens">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="desk_changes_doctor_lens" id="deskChangesDoctorLens" class="rounded border-slate-300 text-teal-700">
                        <label for="deskChangesDoctorLens" class="font-semibold">Front desk may change the lens the doctor chose</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">
                        The doctor still chooses the lens and it goes on the bill by itself. With this ticked, staff at the till can press
                        <b>Change lens</b> on it with the patient, pick another lens and give a short reason (for example "patient wanted Photo Gray").
                        The doctor's choice and the reason stay on the prescription, the spectacle order and the audit trail, and the doctor sees the change on Previous Visits.
                        Left unticked, the doctor's lens is fixed at the till: to change it, the doctor edits the prescription. Not used while the front desk chooses the lens.
                    </small>
                </div>

                <div class="mb-5" data-tour="settings-lens-stock">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="doctors_see_lens_stock" id="doctorsSeeLensStock" class="rounded border-slate-300 text-teal-700">
                        <label for="doctorsSeeLensStock" class="font-semibold">Doctors see lens availability</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">
                        On the Refraction tab, a <b>Lens availability</b> box lists which lenses for the patient's powers are In stock, One eye in stock or Order in,
                        at your optical shop or lab, and at a linked optical centre that shares its stock with you. It never shows how many are left and holds nothing.
                        Its prices follow "Doctors see Optical Suite lens prices" below; a linked centre's trade prices never show.
                        Left unticked, doctors don't see it; the front desk still checks lenses when the glasses are sent.
                    </small>
                </div>

                <div class="mb-5" data-tour="settings-lens-prices">
                    <p class="font-semibold mb-1">Lens prices doctors see on the Refraction tab</p>
                    <small class="block text-xs text-slate-500 mb-2">Each is separate, so staff need not learn what lenses cost. Owners and managers always see prices; with "Doctors see prices" unticked, doctors see none of these.</small>
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="doctors_see_inhouse_lens_prices" id="doctorsSeeInhouseLensPrices" class="rounded border-slate-300 text-teal-700">
                        <label for="doctorsSeeInhouseLensPrices" class="font-semibold">Doctors see in-house lens prices</label>
                    </div>
                    <small class="mt-1 mb-2 block text-xs text-slate-500">The clinic's own lenses sold at the till (Inventory → Products), in the doctor's lens list.</small>
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="doctors_see_optical_lens_prices" id="doctorsSeeOpticalLensPrices" class="rounded border-slate-300 text-teal-700">
                        <label for="doctorsSeeOpticalLensPrices" class="font-semibold">Doctors see Optical Suite lens prices</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">Your optical shop's or lab's lens prices, in the Lens availability box.</small>
                </div>

                <div class="mb-5">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="desk_adds_rx_items" id="deskAddsRxItems" class="rounded border-slate-300 text-teal-700">
                        <label for="deskAddsRxItems" class="font-semibold">Front desk may add drugs and lenses at the till</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">
                        Staff at the till can put any item on a patient's bill with Add item, drugs and lenses included, not only what the doctor prescribed.
                        An item the doctor already put on the bill is not added a second time. Lines added at the desk are marked Added,
                        and each drug or lens added this way goes in the audit trail with who added it.
                        Left unticked, drugs and lenses for a patient come only from the doctor, as before.
                    </small>
                </div>

                <div class="mb-5 rounded-lg border border-rose-200 bg-rose-50/40 p-4" data-tour="settings-patient-alerts">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model.live="patient_alerts_enabled" id="patientAlertsEnabled" class="rounded border-slate-300 text-teal-700">
                        <label for="patientAlertsEnabled" class="font-semibold"><i class="fas fa-exclamation-triangle text-rose-600 mr-1"></i> Patient alerts pop-up</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">
                        Staff record allergies, drug resistance, chronic conditions and important notes on a patient. When a doctor opens the
                        patient's record, the alerts pop up once per visit, and stay as a red strip in the patient header on every tab.
                        Prescribing a drug that matches an allergy or resistance asks the doctor for a reason first; the reason goes in the audit trail.
                        Doctors, nurses and the front desk add alerts; only clinical staff mark one resolved. Nothing is ever deleted.
                    </small>
                    <div class="mt-3 ml-6 space-y-2 {{ $patient_alerts_enabled ? '' : 'opacity-50' }}">
                        <div class="flex items-center gap-2">
                            <input type="checkbox" wire:model="patient_alerts_require_ack" id="patientAlertsAck" class="rounded border-slate-300 text-teal-700" @disabled(! $patient_alerts_enabled)>
                            <label for="patientAlertsAck" class="text-sm">Require an "I've read these alerts" tick before the record opens</label>
                        </div>
                        <div class="flex items-center gap-2">
                            <input type="checkbox" wire:model="patient_alerts_front_desk" id="patientAlertsDesk" class="rounded border-slate-300 text-teal-700" @disabled(! $patient_alerts_enabled)>
                            <label for="patientAlertsDesk" class="text-sm">Show the alerts to the front desk too, when they send the patient to the doctor</label>
                        </div>
                    </div>
                </div>

                {{-- Shown once the platform switches the new patient folder on (Platform Admin → New UI). --}}
                @if(\App\Models\PlatformSetting::newPatientFolder())
                <div class="mb-5" data-tour="settings-history-layout">
                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="classic_patient_folder" id="historyClassicLayout" class="rounded border-slate-300 text-teal-700">
                        <label for="historyClassicLayout" class="font-semibold">Open the patient folder in the classic layout</label>
                    </div>
                    <small class="mt-1 block text-xs text-slate-500">
                        The patient folder was redesigned in December 2026: a clearer header with blinking alerts, Previous Visits opening on the last visit,
                        Consultation with V/A beside the complaint, a Refraction worksheet, a prescription pad on Management and a Clinical Documents
                        page with everything to print. Tick this to open it in the earlier layout for everyone who has not chosen for themselves.
                        Each person can switch with "Classic layout" in the folder's ••• menu. Nothing recorded changes either way.
                    </small>
                </div>
                @endif

                <button type="submit" class="ui-button ui-button-primary ui-button-sm">
                    <i class="fas fa-save mr-1"></i> Save prescribing settings
                </button>
            </form>
        </div>
    </div>
</div>
