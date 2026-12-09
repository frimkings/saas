<div class="patient-alerts patient-alerts--{{ $mode }}">
@if($enabled)
    @if($mode === 'header')
        {{-- Red strip in the patient header, on every tab. --}}
        <div class="pa-strip" data-tour="px-alerts">
            @forelse($alerts as $alert)
                <button type="button" wire:click="openManage" class="pa-chip {{ $alert->isCritical() ? 'pa-chip--critical' : 'pa-chip--info' }}"
                    title="{{ $alert->typeLabel() }}{{ $alert->details ? ' — '.$alert->details : '' }}">
                    <i class="fas {{ $alert->icon() }}" aria-hidden="true"></i> {{ $alert->shortLabel() }}
                </button>
            @empty
                <span class="pa-none"><i class="fas fa-shield-alt" aria-hidden="true"></i> No alerts recorded</span>
            @endforelse
            @if($canAdd)
                <button type="button" wire:click="openManage" class="pa-chip pa-chip--add" title="Add or manage alerts">
                    <i class="fas fa-plus" aria-hidden="true"></i> {{ $alerts->isEmpty() ? 'Add alert' : 'Manage' }}
                </button>
            @endif
        </div>
    @endif

    @if($mode === 'banner')
        @if($alerts->isNotEmpty())
            <div class="pa-banner" role="alert">
                <div class="pa-banner__title"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> Patient alerts</div>
                @foreach($alerts as $alert)
                    <div class="pa-item {{ $alert->isCritical() ? 'pa-item--critical' : 'pa-item--info' }}">
                        <i class="fas {{ $alert->icon() }}" aria-hidden="true"></i>
                        <div><strong>{{ $alert->typeLabel() }}: {{ $alert->title }}</strong>@if($alert->details)<small>{{ $alert->details }}</small>@endif</div>
                    </div>
                @endforeach
            </div>
        @endif
    @endif

    {{-- Pop-up on opening the record: once per visit per person, again if alerts change. --}}
    @if($mode === 'header' && $showPopup && $alerts->isNotEmpty())
        <div class="pa-overlay" role="dialog" aria-modal="true" aria-labelledby="pa-popup-title" data-tour="px-alerts-popup">
            <div class="pa-dialog">
                <h2 id="pa-popup-title" class="pa-dialog__title"><i class="fas fa-exclamation-circle" aria-hidden="true"></i> Read before you start</h2>
                <p class="pa-dialog__sub">This patient has {{ $alerts->count() }} active {{ Str::plural('alert', $alerts->count()) }}</p>
                @foreach($alerts as $alert)
                    <div class="pa-item {{ $alert->isCritical() ? 'pa-item--critical' : 'pa-item--info' }}">
                        <i class="fas {{ $alert->icon() }}" aria-hidden="true"></i>
                        <div>
                            <strong>{{ $alert->typeLabel() }}: {{ $alert->title }}</strong>
                            @if($alert->details)<small>{{ $alert->details }}</small>@endif
                            <small class="pa-meta">{{ $alert->author->name ?? 'Former staff member' }}, {{ $alert->created_at->format('d M Y') }}</small>
                        </div>
                    </div>
                @endforeach
                @if($requireAck)
                    <label class="pa-ack"><input type="checkbox" wire:model.live="readTick"> I've read these alerts</label>
                    @error('readTick') <div class="ui-error">{{ $message }}</div> @enderror
                @endif
                <div class="pa-dialog__actions">
                    <button type="button" wire:click="acknowledge" class="ui-button ui-button-primary" @disabled($requireAck && ! $readTick)>
                        Continue to record
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Add / resolve: a dialog from the header, inline at the front desk. --}}
    @if(($mode === 'header' && $showManage) || $mode === 'desk')
        @if($mode === 'header')<div class="pa-overlay" role="dialog" aria-modal="true" aria-labelledby="pa-manage-title" wire:click.self="closeManage"><div class="pa-dialog pa-dialog--wide">@endif
        <div class="pa-manage">
            <div class="flex items-center justify-between mb-2">
                <h2 id="pa-manage-title" class="pa-dialog__title pa-dialog__title--plain"><i class="fas fa-notes-medical" aria-hidden="true"></i> Patient alerts</h2>
                @if($mode === 'header')<button type="button" wire:click="closeManage" class="ui-button ui-button-secondary ui-button-sm">Close</button>@endif
            </div>

            @forelse($alerts as $alert)
                <div class="pa-item {{ $alert->isCritical() ? 'pa-item--critical' : 'pa-item--info' }}" wire:key="pa-active-{{ $alert->id }}">
                    <i class="fas {{ $alert->icon() }}" aria-hidden="true"></i>
                    <div class="flex-1">
                        <strong>{{ $alert->typeLabel() }}: {{ $alert->title }}</strong>
                        @if($alert->details)<small>{{ $alert->details }}</small>@endif
                        <small class="pa-meta">{{ $alert->author->name ?? 'Former staff member' }}, {{ $alert->created_at->format('d M Y h:i A') }}</small>
                        @if($resolvingId === $alert->id)
                            <div class="mt-2 flex flex-wrap items-start gap-2">
                                <input type="text" wire:model="resolveReason" maxlength="255" class="ui-input !w-72" aria-label="Why it is resolved" placeholder="Why, e.g. allergy test negative 2026">
                                <button type="button" wire:click="resolveAlert" class="ui-button ui-button-sm ui-button-primary">Mark resolved</button>
                                <button type="button" wire:click="cancelResolve" class="ui-button ui-button-sm ui-button-secondary">Cancel</button>
                            </div>
                            @error('resolveReason') <div class="ui-error">{{ $message }}</div> @enderror
                        @endif
                    </div>
                    @if($canResolve && $resolvingId !== $alert->id)
                        <button type="button" wire:click="startResolve({{ $alert->id }})" class="ui-button ui-button-sm ui-button-secondary shrink-0">Resolve</button>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-500 mb-2">No active alerts for this patient.</p>
            @endforelse

            @if($canAdd)
                <form wire:submit.prevent="addAlert" class="pa-form">
                    <div class="pa-form__row">
                        <select wire:model.live="type" class="ui-input" aria-label="Alert type">
                            @foreach($types as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                        <select wire:model="level" class="ui-input" aria-label="Level">
                            <option value="critical">Critical (red)</option>
                            <option value="info">Info (amber)</option>
                        </select>
                    </div>
                    <input type="text" wire:model="title" maxlength="150" class="ui-input @error('title') is-invalid @enderror" aria-label="Alert"
                        placeholder="{{ match($type) { 'allergy' => 'Penicillin', 'resistance' => 'Chloramphenicol', 'chronic' => 'Diabetes type 2', default => 'Hard of hearing, bring a relative' } }}">
                    @error('title') <div class="ui-error">{{ $message }}</div> @enderror
                    <input type="text" wire:model="details" maxlength="1000" class="ui-input" aria-label="Details (optional)" placeholder="Details (optional), e.g. rash and swelling in 2024">
                    <div class="flex justify-end">
                        <button type="submit" class="ui-button ui-button-sm ui-button-primary" wire:loading.attr="disabled" wire:target="addAlert">
                            <i class="fas fa-plus-circle" aria-hidden="true"></i> Add alert
                        </button>
                    </div>
                </form>
            @endif

            @if($resolved->isNotEmpty())
                <details class="pa-history">
                    <summary>Resolved ({{ $resolved->count() }})</summary>
                    @foreach($resolved as $alert)
                        <div class="pa-item pa-item--resolved" wire:key="pa-resolved-{{ $alert->id }}">
                            <i class="fas {{ $alert->icon() }}" aria-hidden="true"></i>
                            <div>
                                <strong>{{ $alert->typeLabel() }}: {{ $alert->title }}</strong>
                                <small class="pa-meta">Resolved by {{ $alert->resolver->name ?? 'former staff' }}, {{ $alert->resolved_at->format('d M Y') }}: {{ $alert->resolve_reason }}</small>
                            </div>
                        </div>
                    @endforeach
                </details>
            @endif
        </div>
        @if($mode === 'header')</div></div>@endif
    @endif
@endif
</div>
