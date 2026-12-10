<div class="clinic-ui ui-page space-y-5">
    <div class="ui-heading flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-bold text-slate-900">Optical Centres</h1>
            <p class="ui-muted text-sm">Optical centres on Nexus that make spectacles for your patients. Once linked, staff send orders from the Spectacles page and follow them in Sent to Optical.</p>
        </div>
    </div>
    @include('livewire.secretary.partials.optical-tabs', ['current' => 'secretary.optical-centres'])

    <x-ui.flash />

    <section class="ui-panel bg-white p-4 space-y-3" data-tour="optical-link-code">
        <h2 class="text-base font-semibold text-slate-900 !mb-0">Link with an invite code</h2>
        <p class="text-sm text-slate-600 !mb-0">The optical centre creates the code under Partner Clinics and sends it to you.</p>
        <form wire:submit="check" class="flex flex-wrap items-end gap-2">
            <div>
                <label for="link-code" class="mb-1 block text-sm font-medium text-slate-700">Invite code</label>
                <input id="link-code" type="text" wire:model="code" maxlength="12" autocomplete="off" class="ui-input !w-48 font-mono uppercase tracking-widest" placeholder="e.g. 7KQ4MZ2P">
            </div>
            <x-ui.button type="submit">Check code</x-ui.button>
        </form>
        @error('code')<p class="ui-error" role="alert">{{ $message }}</p>@enderror

        @if($invite)
            <div class="rounded-lg border border-teal-200 bg-teal-50 p-4 text-sm space-y-2">
                <p class="!mb-0"><b>{{ $invite->opticalClinic?->name }}</b> invites your clinic to send it spectacle orders online.</p>
                <ul class="!mb-0 list-disc pl-5 text-slate-700">
                    <li>What they receive with each order: the patient's name, phone number and the prescription. Nothing else from the patient's record.</li>
                    <li>Billing: {{ ($invitePartner?->billing_terms ?? '') === 'on_account' ? 'on account. They bill your clinic, and you settle their statement.' : 'pay on order. You pay them for each job.' }} You charge your patients at your own prices.</li>
                    <li>Either side can pause or unlink at any time. Orders already sent stay on both sides.</li>
                </ul>
                <div class="flex gap-2 pt-1">
                    <x-ui.button variant="primary" wire:click="accept" wire:loading.attr="disabled">Accept and link</x-ui.button>
                    <x-ui.button wire:click="$set('previewInviteId', null)">Not now</x-ui.button>
                </div>
            </div>
        @endif
    </section>

    <section class="ui-panel bg-white">
        <div class="border-b border-slate-200 p-4"><h2 class="text-base font-semibold text-slate-900 !mb-0">Linked optical centres</h2>@error('link')<p class="ui-error !mb-0 mt-1" role="alert">{{ $message }}</p>@enderror</div>
        <div class="ui-table-wrap">
            <table class="ui-table w-full text-sm">
                <thead><tr><th>Optical centre</th><th>Status</th><th>Agreed terms</th><th data-tour="optical-auto-approve">Approve quotes automatically up to</th><th data-tour="optical-patient-lookup">Patient lookup</th><th class="text-right">Actions</th></tr></thead>
                <tbody>
                    @forelse($links as $link)
                        <tr wire:key="link-{{ $link->id }}">
                            <td><b>{{ $link->clinic?->name }}</b>@if($link->link_status === 'active' && $link->clinic && ! $service->opticalCanReceive($link->clinic))<div class="text-xs text-amber-700">Not taking orders right now (their subscription).</div>@endif</td>
                            <td><span class="inline-flex rounded px-2 py-0.5 text-xs font-semibold {{ $link->link_status === 'active' ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700' }}">{{ \App\Models\OpticalPartnerClinic::LINK_STATUSES[$link->link_status] ?? $link->link_status }}</span></td>
                            @php
                                $owed = \App\Services\OpticalLinks\OpticalLinkTermsService::owed($link);
                                $atLimit = \App\Services\OpticalLinks\OpticalLinkTermsService::overLimit($link, $owed);
                            @endphp
                            <td class="text-xs">
                                <div>Trade discount: <b>{{ $link->tradeSummary() }}</b></div>
                                <div>You owe {{ currency() }} {{ number_format($owed, 2) }}@if($link->credit_limit !== null) of a {{ currency() }} {{ number_format($link->credit_limit, 2) }} credit limit @endif</div>
                                @if($atLimit)<div class="font-semibold text-red-700">Credit limit reached: pay them under Owed to Optical to send new jobs.</div>@endif
                                @if($link->linked_at)<div class="text-slate-500">Linked since {{ $link->linked_at->format('d M Y') }}</div>@endif
                            </td>
                            <td>
                                <form wire:submit="saveAutoApprove({{ $link->id }})" class="flex items-center gap-1">
                                    <input type="number" min="0" step="0.01" wire:model="autoApprove.{{ $link->id }}" class="ui-input !w-28 text-sm" placeholder="Off" aria-label="Approve quotes automatically up to">
                                    <x-ui.button type="submit">Save</x-ui.button>
                                </form>
                                @error('autoApprove.'.$link->id)<p class="ui-error !mb-0 text-xs" role="alert">{{ $message }}</p>@enderror
                                <p class="!mb-0 text-xs text-slate-500">{{ $link->auto_approve_limit !== null ? 'Quotes up to this start at once.' : 'You approve each quote.' }}</p>
                                {{-- 10 Dec 2026: the optical centre agreed its prices with you: quotes start at once unless you opt out. --}}
                                @if($link->price_agreed)
                                    <div class="mt-1 rounded-md bg-sky-50 px-2 py-1 text-xs text-sky-900" data-tour="centre-price-agreed">
                                        @if($link->price_agreed_opt_out)
                                            Prices agreed by {{ $link->clinic?->name }}, but you approve each quote. <button type="button" class="font-semibold underline" wire:click="setPriceAgreedOptOut({{ $link->id }}, false)">Approve at once instead</button>
                                        @else
                                            <b>Prices agreed:</b> {{ $link->clinic?->name }}'s quotes are approved at once and the job starts (within your credit limit). <button type="button" class="font-semibold underline" wire:click="setPriceAgreedOptOut({{ $link->id }}, true)" wire:confirm="Approve each quote from {{ $link->clinic?->name }} yourself again?">Opt out</button>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td class="text-xs">
                                @if($link->patient_lookup_at)
                                    <div class="font-semibold text-green-800">On since {{ $link->patient_lookup_at->format('d M Y') }}</div>
                                    <p class="!mb-1 text-slate-500">They can find a patient by full phone or patient number and order from the latest prescription you authorised. Each lookup is in your audit trail.</p>
                                    @if($isOwner)<x-ui.button wire:click="setPatientLookup({{ $link->id }}, false)">Turn off</x-ui.button>@endif
                                @else
                                    <div class="text-slate-600">Off</div>
                                    @if($isOwner)
                                        <x-ui.button wire:click="setPatientLookup({{ $link->id }}, true)" wire:confirm="Let {{ $link->clinic?->name }} look up your patients? They can find a patient only by full phone or patient number, see the name and the latest prescription you authorised for glasses, and start an order from it on your account. Every lookup is recorded in your audit trail.">Turn on</x-ui.button>
                                    @else
                                        <p class="!mb-0 text-slate-500">Only the clinic owner can turn this on.</p>
                                    @endif
                                @endif
                            </td>
                            <td class="text-right whitespace-nowrap">
                                @if($link->link_paused_by_platform)
                                    <span class="mr-2 text-xs text-red-700">Paused by Nexus support{{ $link->link_status_reason ? ': '.$link->link_status_reason : '' }}</span>
                                @elseif($link->link_status === 'active')
                                    <x-ui.button wire:click="setLink({{ $link->id }}, 'paused')">Pause</x-ui.button>
                                @elseif(! $link->link_paused_by_clinic_id || (int) $link->link_paused_by_clinic_id === (int) $link->linked_clinic_id)
                                    <x-ui.button wire:click="setLink({{ $link->id }}, 'active')">Resume</x-ui.button>
                                @else
                                    <span class="mr-2 text-xs text-slate-500">Paused by the optical centre</span>
                                @endif
                                <x-ui.button variant="danger" wire:click="setLink({{ $link->id }}, 'ended')" wire:confirm="Unlink {{ $link->clinic?->name }}? Staff can't send new orders to them. Orders they have not started are closed and their quotes declined; jobs already started carry on.">Unlink</x-ui.button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="ui-empty"><p class="ui-muted text-sm">No optical centres linked yet.</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
