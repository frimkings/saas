<x-platform.page active="newui" title="New UI" subtitle="Turn the redesigned screens on for every clinic, now or from a date.">
    <x-ui.flash :map="['new_ui_message' => 'success']" />

    <form wire:submit="save" class="ui-card grid gap-3" style="max-width: 760px" data-tour="newui-form">
        <div class="ui-card-head" style="margin:0">
            <div>
                <h2>Redesigned patient folder</h2>
                <p>Header with blinking alerts, Previous Visits, Consultation, Refraction worksheet, Management prescription pad and Clinical Documents.</p>
            </div>
            <span class="ui-button ui-button-sm" style="cursor:default;{{ $liveNow ? 'background:#14532d;color:#bbf7d0' : 'background:#26354b;color:#cbd5e1' }}">{{ $liveNow ? 'Live now' : 'Not live' }}</span>
        </div>

        <label class="flex items-start gap-2"><input type="radio" wire:model.live="mode" value="off" class="mt-1">
            <span><b>Off</b><br><small class="ui-hint">Every clinic uses the classic layout. Clinics don't see the new screens or any switch for them.</small></span></label>
        <label class="flex items-start gap-2"><input type="radio" wire:model.live="mode" value="date" class="mt-1">
            <span><b>On from a date</b><br><small class="ui-hint">Turns on by itself at the start of that day.</small></span></label>
        @if($mode === 'date')
            <label class="ui-field" style="max-width: 220px; margin-left: 24px"><span>Turns on</span>
                <input class="ui-input" type="date" wire:model="startsOn">
                @error('startsOn')<small class="ui-error">{{ $message }}</small>@enderror
            </label>
        @endif
        <label class="flex items-start gap-2"><input type="radio" wire:model.live="mode" value="on" class="mt-1">
            <span><b>On now</b><br><small class="ui-hint">Every clinic gets the new layout at once.</small></span></label>

        <small class="ui-hint">Once it is on, each clinic can still make the classic layout its default (Settings → Prescribing), and each person can switch for themselves with "Classic layout" in the patient folder's ••• menu. Nothing recorded changes either way.</small>

        <div class="flex flex-wrap items-center justify-end gap-2">
            <span class="ui-hint" wire:dirty>Unsaved changes</span>
            <button type="submit" class="ui-button ui-button-primary" wire:loading.attr="disabled" wire:target="save">Save</button>
        </div>
    </form>

    <section class="ui-card grid gap-3 mt-4" style="max-width: 760px" data-tour="newui-early">
        <div class="ui-card-head" style="margin:0">
            <div>
                <h2>Early access</h2>
                <p>Clinics that get the new patient folder now, before it is on for everyone. Use it for a pilot clinic.</p>
            </div>
        </div>
        @if($liveNow)<small class="ui-hint">It is on for every clinic, so this list makes no difference now.</small>@endif
        <div class="flex flex-wrap gap-2">
            @forelse($early as $clinic)
                <span class="ui-button ui-button-sm" style="cursor:default;background:#16304a;color:#bae6fd">{{ $clinic->name }}
                    <button type="button" wire:click="removeEarly({{ $clinic->id }})" title="Remove early access" style="margin-left:6px;color:#fb7185">×</button></span>
            @empty
                <small class="ui-hint">No clinic has early access.</small>
            @endforelse
        </div>
        <label class="ui-field"><span>Add a clinic</span>
            <input class="ui-input" type="search" wire:model.live.debounce.300ms="clinicSearch" placeholder="Type at least 2 letters of the clinic name">
        </label>
        @if($matches->isNotEmpty())
            <div class="grid gap-1">
                @foreach($matches as $clinic)
                    <button type="button" wire:click="addEarly({{ $clinic->id }})" class="ui-button ui-button-sm" style="justify-content:flex-start">+ {{ $clinic->name }}</button>
                @endforeach
            </div>
        @elseif(mb_strlen(trim($clinicSearch)) >= 2)
            <small class="ui-hint">No clinic found.</small>
        @endif
        <small class="ui-hint">Their staff get the new layout at once; each person can still switch to the classic one from the ••• menu.</small>
    </section>
</x-platform.page>
