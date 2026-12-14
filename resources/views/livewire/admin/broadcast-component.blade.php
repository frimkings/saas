<div class="clinic-ui ui-page" style="max-width:1120px;margin:0 auto">
    <style>
        .bc-grid { display:grid; gap:1rem; grid-template-columns:minmax(0,1fr); align-items:start; }
        @media (min-width: 900px) { .bc-grid { grid-template-columns:minmax(0,1fr) 340px; } .bc-side { position:sticky; top:1rem; } }
        .bc-chip { display:inline-flex; align-items:center; border-radius:.4rem; padding:.15rem .45rem; font-size:.72rem; font-weight:600;
                   font-family:ui-monospace,monospace; background:#f8fafc; color:#475569; border:1px solid #e2e8f0; cursor:pointer; }
        .bc-chip:hover { background:#ccfbf1; border-color:#5eead4; color:#115e59; }
        .bc-phone { background:#f1f5f9; border-radius:1.1rem; padding:1rem .85rem; }
        .bc-bubble { background:#fff; border-radius:1rem 1rem 1rem .3rem; padding:.65rem .8rem; font-size:.875rem; line-height:1.4;
                     white-space:pre-wrap; word-break:break-word; box-shadow:0 1px 2px rgba(15,23,42,.08); }
        .bc-row { display:flex; justify-content:space-between; gap:.75rem; font-size:.875rem; padding:.3rem 0; }
        .bc-row + .bc-row { border-top:1px dashed #e2e8f0; }
        .bc-group { display:flex; align-items:center; gap:.6rem; padding:.55rem .75rem; border:1px solid #e2e8f0; border-radius:.6rem; cursor:pointer; }
        .bc-group.is-on { border-color:#14b8a6; background:#f0fdfa; }
        .bc-count { margin-left:auto; font-size:.75rem; font-weight:600; color:#475569; background:#f1f5f9; border-radius:999px; padding:.1rem .5rem; }
    </style>

    <div class="mb-4">
        <p class="text-slate-500 text-sm uppercase font-semibold mb-0">Communications</p>
        <h1 class="flex flex-wrap items-center gap-2">Broadcast</h1>
        <p class="ui-muted">Send one message to a group of patients — a holiday greeting, a new service, a screening day. Patients who opted out of marketing messages are skipped.</p>
    </div>

    <div class="bc-grid">
        {{-- Left: write the message and choose who gets it --}}
        <div>
            <div class="ui-panel mb-4" x-data="{
                    insert(ph) {
                        const box = this.$refs.box, start = box.selectionStart ?? box.value.length, end = box.selectionEnd ?? start;
                        box.value = box.value.slice(0, start) + ph + box.value.slice(end);
                        box.focus(); box.selectionStart = box.selectionEnd = start + ph.length;
                        box.dispatchEvent(new Event('input'));
                    } }">
                <div class="p-5">
                    <label class="text-sm font-semibold text-slate-500 mb-1" for="broadcast-message">1. Message</label>
                    <textarea id="broadcast-message" x-ref="box" wire:model.live.debounce.500ms="message" rows="5" maxlength="1000"
                              class="ui-input bg-slate-50 border-0 @error('message') is-invalid @enderror"></textarea>
                    @error('message') <span class="text-red-700 text-sm block mt-1">{{ $message }}</span> @enderror

                    <div class="mt-2 text-sm flex flex-wrap items-center gap-1">
                        <span class="font-semibold text-slate-500 mr-1">Insert:</span>
                        @foreach($patientPlaceholders as $ph)
                            <button type="button" class="bc-chip" x-on:click="insert(@js($ph))" title="Insert {{ $ph }} where the cursor is">{{ $ph }}</button>
                        @endforeach
                    </div>
                    <details class="mt-1 text-sm">
                        <summary class="cursor-pointer text-slate-500 font-semibold">Links ({{ count($linkPlaceholders) }})</summary>
                        <div class="flex flex-wrap gap-1 mt-1">
                            @foreach($linkPlaceholders as $ph)
                                <button type="button" class="bc-chip" x-on:click="insert(@js($ph))" title="Insert {{ $ph }} where the cursor is">{{ $ph }}</button>
                            @endforeach
                        </div>
                        <p class="text-xs text-slate-500 mt-1 mb-0">Links are set per branch in Settings → Clinic Links. Each one counts at its full length.</p>
                    </details>

                    @if(str_contains($this->message, '[OCCASION]'))
                        <div class="mt-3">
                            <label class="text-sm font-semibold text-slate-500 mb-1" for="broadcast-occasion">Occasion <span class="font-normal">(replaces [OCCASION])</span></label>
                            <input id="broadcast-occasion" type="text" wire:model.live.debounce.500ms="occasion" maxlength="60" placeholder="e.g. Christmas"
                                   class="ui-input !w-72 bg-slate-50 border-0 @error('occasion') is-invalid @enderror" style="max-width:280px">
                            @error('occasion') <span class="text-red-700 text-sm block mt-1">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    <div class="text-right mt-3">
                        <button type="button" wire:click="saveMessage" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-save mr-1"></i> Save message</button>
                    </div>
                </div>
            </div>

            <div class="ui-panel">
                <div class="p-5">
                    <label class="text-sm font-semibold text-slate-500 block mb-2">2. Send to</label>
                    <div class="grid gap-2">
                        @foreach(['all' => ['All patients', 'with a contact number'], 'this_year' => ['Active this year', 'visited in the current calendar year'],
                                  'last_24_months' => ['Active in the last 24 months', 'visited since ' . now()->subMonths(24)->format('M Y')], 'custom' => ['Active in the last…', 'months you choose']] as $value => [$title, $hint])
                            <label class="bc-group {{ $broadcastFilter === $value ? 'is-on' : '' }}" for="brf_{{ $value }}">
                                <input type="radio" id="brf_{{ $value }}" name="broadcastFilter" value="{{ $value }}" class="rounded border-slate-300 text-teal-700" wire:model.live="broadcastFilter">
                                <span class="text-sm"><strong>{{ $title }}</strong> <span class="text-slate-500">— {{ $hint }}</span></span>
                                <span class="bc-count">{{ isset($groupCounts[$value]) ? number_format($groupCounts[$value]) : ($broadcastFilter === 'custom' && $broadcastCustomMonths ? number_format($cost['recipients']) : '—') }}</span>
                            </label>
                        @endforeach
                    </div>
                    @if($broadcastFilter === 'custom')
                        <div class="mt-2 ml-6 flex items-center">
                            <input type="number" wire:model.live.debounce.500ms="broadcastCustomMonths" aria-label="Number of months" min="1" max="120" placeholder="e.g. 18"
                                   class="ui-input ui-input-sm !w-24 bg-slate-50 border-0 @error('broadcastCustomMonths') is-invalid @enderror">
                            <span class="ml-2 text-sm text-slate-500">months back</span>
                        </div>
                        @error('broadcastCustomMonths') <span class="text-red-700 text-sm block ml-6">{{ $message }}</span> @enderror
                    @endif
                </div>
            </div>
        </div>

        {{-- Right: what patients will see and what it costs --}}
        <div class="bc-side">
            <div class="ui-panel mb-4">
                <div class="p-4">
                    <div class="text-sm font-semibold text-slate-500 mb-2">Preview <span class="font-normal">— as {{ $sampleName }} sees it</span></div>
                    <div class="bc-phone">
                        <div class="text-xs text-slate-500 text-center mb-2">SMS</div>
                        <div class="bc-bubble">{{ $cost['preview'] !== '' ? $cost['preview'] : 'Your message appears here.' }}</div>
                    </div>
                    <div class="text-xs text-slate-500 mt-2">
                        {{ number_format($cost['sample']['length']) }} characters ·
                        <strong>{{ $cost['sample']['parts'] }} {{ $cost['sample']['parts'] === 1 ? 'credit' : 'credits' }}</strong> for this patient ·
                        {{ $cost['sample']['unicode'] ? 'special characters: ' . $cost['sample']['single'] . ' per SMS' : $cost['sample']['single'] . ' per SMS' }}
                    </div>
                </div>
            </div>

            <div class="ui-panel" wire:loading.class="opacity-60" wire:target="message,occasion,broadcastFilter,broadcastCustomMonths,useCheaperCharacters">
                <div class="p-4">
                    <div class="text-sm font-semibold text-slate-500 mb-1">Cost</div>
                    <div class="bc-row"><span class="text-slate-500">Patients</span><strong>{{ number_format($cost['recipients']) }}</strong></div>
                    <div class="bc-row"><span class="text-slate-500">Per patient</span>
                        <strong>{{ $cost['min'] === $cost['max'] ? $cost['max'] : $cost['min'] . '–' . $cost['max'] }} {{ $cost['max'] === 1 ? 'credit' : 'credits' }}</strong></div>
                    <div class="bc-row"><span class="text-slate-500">Total</span><strong class="text-base">{{ number_format($cost['total']) }} credits</strong></div>
                    @if($cost['credits'] !== null)
                        <div class="bc-row"><span class="text-slate-500">Your balance</span>
                            <strong class="{{ $cost['credits'] < $cost['total'] ? 'text-red-700' : 'text-teal-700' }}">{{ number_format($cost['credits']) }}</strong></div>
                    @endif
                    @if($cost['min'] !== $cost['max'] && $cost['recipients'])
                        <p class="text-xs text-slate-500 mt-1 mb-0">Longer names or branch details push some messages into another SMS part. The total counts each patient's real message.</p>
                    @endif

                    @if($cost['credits'] !== null && $cost['credits'] < $cost['total'])
                        <div class="rounded-lg text-sm border border-red-200 bg-red-50 text-red-800 py-2 px-3 mt-3">
                            <i class="fas fa-exclamation-circle mr-1"></i> {{ number_format($cost['total'] - $cost['credits']) }} credits short — some patients will not get it.
                            <a href="{{ route('admin.sms-settings') }}" class="font-semibold underline">Buy credits</a>
                        </div>
                    @elseif(! $cost['available'] && $cost['reason'])
                        <div class="rounded-lg text-sm border border-red-200 bg-red-50 text-red-800 py-2 px-3 mt-3"><i class="fas fa-exclamation-circle mr-1"></i> {{ $cost['reason'] }}</div>
                    @endif

                    @if($cost['sample']['unicode'])
                        <div class="rounded-lg text-sm border border-amber-200 bg-amber-50 text-amber-900 py-2 px-3 mt-3">
                            <i class="fas fa-lightbulb mr-1"></i>
                            <strong>{{ implode(' ', $cost['sample']['special']) }}</strong> {{ count($cost['sample']['special']) === 1 ? 'is a special character' : 'are special characters' }},
                            so each SMS holds only 70 characters instead of 160.
                            @if($cost['swappable'])
                                <button type="button" wire:click="useCheaperCharacters" class="ui-button ui-button-sm ui-button-secondary mt-2">
                                    Use plain characters ({{ collect($cost['swappable'])->map(fn ($c) => $c . ' → ' . \App\Support\Messaging\SmsSegments::SWAPS[$c])->implode(', ') }})@if($cost['swapSaves'] > 0) — saves about {{ number_format($cost['swapSaves']) }} credits @endif
                                </button>
                            @else
                                Remove {{ count($cost['sample']['special']) === 1 ? 'it' : 'them' }} (emoji included) to lower the cost.
                            @endif
                        </div>
                    @elseif($cost['cutHint'])
                        <div class="rounded-lg text-sm border border-amber-200 bg-amber-50 text-amber-900 py-2 px-3 mt-3">
                            <i class="fas fa-lightbulb mr-1"></i> Cut <strong>{{ $cost['cutHint']['chars'] }}</strong> {{ $cost['cutHint']['chars'] === 1 ? 'character' : 'characters' }}
                            to fit {{ $cost['cutHint']['parts'] }} {{ $cost['cutHint']['parts'] === 1 ? 'SMS' : 'SMS parts' }} and save about <strong>{{ number_format($cost['cutHint']['saves']) }}</strong> credits.
                        </div>
                    @endif

                    <div class="mt-4">
                        @if($broadcastConfirmStep)
                            <div class="rounded-lg text-sm border border-amber-200 bg-amber-50 text-amber-900 py-2 px-3 mb-2">
                                <i class="fas fa-exclamation-triangle mr-1"></i> Send to <strong>{{ number_format($broadcastRecipientCount) }} patient(s)</strong>
                                using <strong>{{ number_format($broadcastCreditsNeeded) }}</strong> credits?
                            </div>
                            <button type="button" wire:click="sendCustomBroadcast" wire:loading.attr="disabled" wire:target="sendCustomBroadcast" class="ui-button ui-button-sm ui-button-danger font-semibold mr-2">
                                <span wire:loading.remove wire:target="sendCustomBroadcast"><i class="fas fa-paper-plane mr-1"></i> Yes, send now</span>
                                <span wire:loading wire:target="sendCustomBroadcast">Sending…</span>
                            </button>
                            <button type="button" wire:click="cancelBroadcast" class="ui-button ui-button-sm ui-button-secondary">Cancel</button>
                        @else
                            <button type="button" wire:click="prepareBroadcast" wire:loading.attr="disabled" wire:target="prepareBroadcast"
                                    class="ui-button ui-button-primary font-semibold w-full justify-center" @disabled($cost['recipients'] === 0)>
                                <span wire:loading.remove wire:target="prepareBroadcast"><i class="fas fa-bullhorn mr-1"></i> Review &amp; send</span>
                                <span wire:loading wire:target="prepareBroadcast">Checking…</span>
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
