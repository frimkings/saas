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
                        Prices show on the doctor's Prescription tab (product search, the Price and Total columns) and in the lens list on the Refraction tab.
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

                <button type="submit" class="ui-button ui-button-primary ui-button-sm">
                    <i class="fas fa-save mr-1"></i> Save prescribing settings
                </button>
            </form>
        </div>
    </div>
</div>
