@props(['field', 'placeholder' => 'Select a reason', 'inputClass' => 'ui-input ui-input-sm', 'id' => null])
{{--
    Appointment reason picker (10 Dec 2026), like the diagnosis search in the consultation:
    search the clinic's reasons, add a missing one ("Add … as a new reason"), or fix a name with the pencil.
    The chosen reason is the Livewire field $field; the list is the component's $appointmentReasons.
    "Other" and "Walk-in Visit" are fixed choices and cannot be renamed.
--}}
<div class="reason-picker relative" data-reason-picker
    x-data="{
        value: $wire.entangle('{{ $field }}', true),
        reasons: $wire.entangle('appointmentReasons'),
        fixed: ['Other', 'Walk-in Visit'],
        open: false, term: '', edit: null, busy: false, active: -1,
        get matches() { const t = this.term.trim().toLowerCase(); return (this.reasons || []).filter(r => !t || r.toLowerCase().includes(t)); },
        get canAdd() { const t = this.term.trim(); return t.length >= 3 && !(this.reasons || []).some(r => r.toLowerCase() === t.toLowerCase()); },
        show() { this.open = true; this.term = ''; this.edit = null; this.active = -1; this.$nextTick(() => this.$refs.search?.focus()); },
        hide() { this.open = false; this.edit = null; },
        pick(r) { this.value = r; this.hide(); this.$refs.trigger?.focus(); },
        enter() { if (this.active >= 0 && this.matches[this.active]) return this.pick(this.matches[this.active]); if (this.matches.length === 1 && !this.canAdd) return this.pick(this.matches[0]); if (this.canAdd) this.add(); },
        move(step) { const n = this.matches.length; if (!n) return; this.active = (this.active + step + n) % n; },
        add() { if (this.busy || !this.canAdd) return; this.busy = true; $wire.addAppointmentReason(this.term.trim(), '{{ $field }}').then(ok => { this.busy = false; if (ok) this.hide(); }); },
        startEdit(r) { this.edit = { old: r, name: r }; this.$nextTick(() => this.$refs.rename?.focus()); },
        saveEdit() { const e = this.edit; if (!e || this.busy) return; if (e.name.trim() === e.old) { this.edit = null; return; } this.busy = true; $wire.renameAppointmentReason(e.old, e.name.trim(), '{{ $field }}').then(ok => { this.busy = false; if (ok) this.edit = null; }); }
    }"
    @click.outside="hide()" @keydown.escape.stop="hide()">
    <button type="button" x-ref="trigger" @click="open ? hide() : show()" {{ $id ? 'id='.$id : '' }}
        class="{{ $inputClass }} flex w-full items-center justify-between gap-2 text-left @error($field) is-invalid @enderror"
        aria-haspopup="listbox" :aria-expanded="open">
        <span class="truncate" :class="value ? '' : 'text-slate-400'" x-text="value || @js($placeholder)">{{ $placeholder }}</span>
        <i class="fas fa-chevron-down text-xs text-slate-400" aria-hidden="true"></i>
    </button>

    <div x-show="open" x-cloak class="reason-picker__panel absolute left-0 z-50 mt-1 w-72 max-w-[90vw] rounded-lg border border-slate-200 bg-white shadow-lg">
        <div class="p-2 border-b border-slate-100">
            <input type="text" x-ref="search" x-model="term" @input="active = -1" @keydown.enter.prevent="enter()"
                @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
                class="ui-input ui-input-sm" placeholder="Search or type a new reason" aria-label="Search reasons">
        </div>
        <ul class="max-h-60 overflow-y-auto py-1" role="listbox">
            <template x-for="(r, i) in matches" :key="r">
                <li class="flex items-stretch" :class="i === active ? 'bg-teal-50' : ''">
                    <template x-if="!edit || edit.old !== r">
                        <div class="flex w-full items-stretch">
                            <button type="button" role="option" :aria-selected="value === r" @click="pick(r)"
                                class="flex-1 px-3 py-1.5 text-left text-sm hover:bg-slate-50" :class="value === r ? 'font-semibold text-teal-800' : 'text-slate-700'" x-text="r"></button>
                            <button type="button" x-show="!fixed.includes(r)" @click.stop="startEdit(r)" class="px-2 text-slate-400 hover:text-slate-700"
                                title="Fix this name" :aria-label="'Rename ' + r"><i class="fas fa-pen text-xs" aria-hidden="true"></i></button>
                        </div>
                    </template>
                    <template x-if="edit && edit.old === r">
                        <div class="flex w-full items-center gap-1 px-2 py-1">
                            <input type="text" x-ref="rename" x-model="edit.name" maxlength="100" class="ui-input ui-input-sm flex-1" aria-label="Reason name"
                                @keydown.enter.prevent="saveEdit()" @keydown.escape.stop="edit = null">
                            <button type="button" class="ui-button ui-button-sm ui-button-primary" @click="saveEdit()">Save</button>
                            <button type="button" class="ui-button ui-button-sm ui-button-secondary" @click="edit = null">Cancel</button>
                        </div>
                    </template>
                </li>
            </template>
            <li x-show="!matches.length && !canAdd" class="px-3 py-1.5 text-sm text-slate-500">No reason matches.</li>
        </ul>
        <button type="button" x-show="canAdd" @click="add()" :disabled="busy"
            class="flex w-full items-center justify-between gap-2 border-t border-slate-100 bg-sky-50 px-3 py-2 text-left text-sm text-sky-800 hover:bg-sky-100">
            <span><i class="fas fa-plus mr-1" aria-hidden="true"></i> Add "<span x-text="term.trim()"></span>" as a new reason</span>
            <small class="text-sky-700">Enter</small>
        </button>
        <p x-show="edit" class="px-3 pb-2 text-xs text-amber-700"><i class="fas fa-info-circle mr-1" aria-hidden="true"></i>Renames it on the list. Appointments already booked keep their reason.</p>
    </div>
</div>
