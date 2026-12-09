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
                {{-- Red button; blinks (CSS animation in the browser, no server calls) while the patient has a critical alert. --}}
                <button type="button" wire:click="openManage" title="Add or manage alerts"
                    class="pa-alert-btn {{ $alerts->contains(fn ($a) => $a->isCritical()) ? 'pa-alert-btn--blink' : '' }}">
                    <i class="fas {{ $alerts->isEmpty() ? 'fa-plus' : 'fa-exclamation-triangle' }}" aria-hidden="true"></i>
                    {{ $alerts->isEmpty() ? 'Add alert' : $alerts->count().' '.Str::plural('alert', $alerts->count()) }}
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
        @teleport('body')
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
        @endteleport
    @endif

    {{-- Add / resolve: a dialog from the header (teleported to <body> so no sticky bar covers it), inline at the front desk. --}}
    @if($mode === 'header' && $showManage)
        @teleport('body')
            <div class="pa-overlay" role="dialog" aria-modal="true" aria-labelledby="pa-manage-title" wire:click.self="closeManage">
                <div class="pa-dialog pa-dialog--wide">
                    @include('livewire.patient.partials.manage')
                </div>
            </div>
        @endteleport
    @endif
    @if($mode === 'desk')
        @include('livewire.patient.partials.manage')
    @endif
@endif
</div>
