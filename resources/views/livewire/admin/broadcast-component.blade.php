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
        .bc-spill { background:#fee2e2; color:#991b1b; border-radius:.2rem; }
        .bc-hint { border-radius:.5rem; font-size:.875rem; border:1px solid #fde68a; background:#fffbeb; color:#78350f; padding:.5rem .75rem; margin-top:.75rem; }
        .bc-diff { background:#f0fdfa; border:1px solid #99f6e4; border-radius:.6rem; padding:.75rem; }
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

    @if($broadcast)
        @php
            $running = $broadcast->status === 'running';
            $tone = match ($broadcast->status) { 'running' => 'border-color:#99f6e4;background:#f0fdfa', 'finished' => 'border-color:#e2e8f0;background:#fff', default => 'border-color:#fde68a;background:#fffbeb' };
        @endphp
        <div class="ui-panel mb-4 border" style="{{ $tone }}" @if($running) wire:poll.3s="tick" @endif data-broadcast-status="{{ $broadcast->status }}">
            <div class="p-4">
                <div class="flex flex-wrap items-center gap-2 mb-2">
                    <strong class="text-sm">
                        @if($running) <i class="fas fa-spinner fa-spin mr-1 text-teal-600"></i> Broadcast sending
                        @elseif($broadcast->status === 'finished') <i class="fas fa-check-circle mr-1 text-teal-600"></i> Last broadcast finished
                        @else <i class="fas fa-pause-circle mr-1 text-amber-600"></i> Broadcast stopped part-way
                        @endif
                    </strong>
                    <span class="ui-muted text-xs">started {{ $broadcast->created_at->diffForHumans() }}{{ $broadcast->user ? ' by ' . $broadcast->user->name : '' }}</span>
                    <span class="ml-auto text-sm font-semibold">{{ number_format($broadcast->done()) }} of {{ number_format($broadcast->total) }} ({{ $broadcast->percent() }}%)</span>
                </div>
                <div class="rounded-full overflow-hidden mb-2" style="height:.5rem;background:#e2e8f0">
                    <div style="height:.5rem;background:#14b8a6;width:{{ max($broadcast->percent(), $broadcast->done() > 0 ? 1 : 0) }}%"></div>
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                    <span><strong>{{ number_format($broadcast->sent) }}</strong> sent</span>
                    <span title="Their number already got this same message in the last {{ \App\Services\Messaging\SmsBroadcastRunner::ALREADY_HAD_DAYS }} days, so no credit was used.">
                        <strong>{{ number_format($broadcast->already_had) }}</strong> already had it</span>
                    <span><strong>{{ number_format($broadcast->failed) }}</strong> failed <a href="{{ route('admin.sms-logs') }}" class="text-xs">(SMS Logs)</a></span>
                    @if(! $running && $broadcast->status !== 'finished')
                        <span class="text-amber-900">{{ number_format(max(0, $broadcast->total - $broadcast->done())) }} still to send</span>
                    @endif
                </div>
                <p class="ui-muted text-xs mt-2 mb-0">“{{ \Illuminate\Support\Str::limit($broadcast->message, 90) }}”</p>
                @if($broadcast->stop_reason && ! $running)
                    <p class="text-sm text-amber-900 mt-2 mb-0">{{ $broadcast->stop_reason }}</p>
                @endif
                <div class="mt-3 flex gap-2">
                    @if($running)
                        <button type="button" wire:click="stopBroadcast({{ $broadcast->id }})" wire:confirm="Stop this broadcast? Patients not reached yet get nothing until you resume it."
                                class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-stop mr-1"></i> Stop</button>
                        <span class="ui-muted text-xs self-center">It keeps going if you leave this page.</span>
                    @elseif($broadcast->status === 'stopped')
                        <button type="button" wire:click="resumeBroadcast({{ $broadcast->id }})" class="ui-button ui-button-sm ui-button-primary">
                            <i class="fas fa-play mr-1"></i> Resume — send to the rest</button>
                    @endif
                </div>
            </div>
        </div>
    @endif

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

                    @if($cost['sample']['parts'] > 1 && ! $cost['proposal'])
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <button type="button" wire:click="proposeShorter" class="ui-button ui-button-sm ui-button-secondary"><i class="fas fa-compress-alt mr-1"></i> Shorten safely</button>
                            <span class="text-xs text-slate-500">Swaps special characters, tidies spacing, dates, month names and "and" — you see it before anything changes.</span>
                        </div>
                    @endif
                    @if($cost['proposal'])
                        @php $p = $cost['proposal']; @endphp
                        <div class="bc-diff mt-3">
                            <div class="text-sm font-semibold mb-1">Suggested message</div>
                            <div class="text-xs text-slate-600 mb-2">{{ $p['reason'] }}</div>
                            <div class="bc-bubble mb-2">{{ $p['preview'] }}</div>
                            <div class="text-sm">
                                {{ $p['charsSaved'] >= 0 ? number_format($p['charsSaved']) . ' characters shorter' : number_format(-$p['charsSaved']) . ' characters longer' }} ·
                                <strong>{{ $p['sample']['parts'] }} {{ $p['sample']['parts'] === 1 ? 'credit' : 'credits' }}</strong> per patient
                                @if($p['saves'] > 0) · <strong class="text-teal-700">saves about {{ number_format($p['saves']) }} credits</strong>
                                @elseif($p['sample']['parts'] > 1 && $p['sample']['over'] > 0) · still {{ $p['sample']['parts'] }} SMS parts: cut {{ $p['sample']['over'] }} more by hand
                                @endif
                            </div>
                            <div class="mt-2 flex gap-2">
                                <button type="button" wire:click="applyProposal" class="ui-button ui-button-sm ui-button-primary"><i class="fas fa-check mr-1"></i> Use this</button>
                                <button type="button" wire:click="cancelProposal" class="ui-button ui-button-sm ui-button-secondary">Keep mine</button>
                            </div>
                        </div>
                    @endif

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
                        <div class="bc-bubble">@if($cost['preview'] === '')Your message appears here.@else{{ $cost['spill'][0] }}@if($cost['spill'][1] !== '')<span class="bc-spill" title="This part goes into another SMS">{{ $cost['spill'][1] }}</span>@endif @endif</div>
                    </div>
                    @if($cost['spill'][1] !== '')
                        <div class="text-xs mt-2" style="color:#b91c1c"><span class="bc-spill">Red text</span> spills into SMS part {{ $cost['sample']['parts'] }} — {{ number_format(mb_strlen($cost['spill'][1])) }} {{ mb_strlen($cost['spill'][1]) === 1 ? 'character' : 'characters' }}.</div>
                    @endif
                    <div class="text-xs text-slate-500 mt-1">
                        {{ number_format($cost['sample']['length']) }} characters ·
                        <strong>{{ $cost['sample']['parts'] }} {{ $cost['sample']['parts'] === 1 ? 'credit' : 'credits' }}</strong> for this patient ·
                        {{ $cost['sample']['unicode'] ? 'special characters: ' . $cost['sample']['single'] . ' per SMS' : $cost['sample']['single'] . ' per SMS' }}
                    </div>
                </div>
            </div>

            <div class="ui-panel" wire:loading.class="opacity-60" wire:target="message,occasion,broadcastFilter,broadcastCustomMonths,useCheaperCharacters,applyProposal">
                <div class="p-4">
                    <div class="text-sm font-semibold text-slate-500 mb-1">Cost</div>
                    <div class="bc-row"><span class="text-slate-500">Patients</span><strong>{{ number_format($cost['recipients']) }}</strong></div>
                    <div class="bc-row"><span class="text-slate-500">Per patient</span>
                        <strong>{{ $cost['min'] === $cost['max'] ? $cost['max'] : $cost['min'] . '–' . $cost['max'] }} {{ $cost['max'] === 1 ? 'credit' : 'credits' }}</strong></div>
                    @if($cost['alreadyHad'] > 0)
                        <div class="bc-row" title="Their number already got this same message in the last {{ \App\Services\Messaging\SmsBroadcastRunner::ALREADY_HAD_DAYS }} days, so they are skipped.">
                            <span class="text-slate-500">Already got it (skipped)</span><strong>−{{ number_format($cost['alreadyHad']) }}</strong></div>
                    @endif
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
                        <div class="bc-hint">
                            <i class="fas fa-lightbulb mr-1"></i> Cut <strong>{{ $cost['cutHint']['chars'] }}</strong> {{ $cost['cutHint']['chars'] === 1 ? 'character' : 'characters' }}
                            to fit {{ $cost['cutHint']['parts'] }} {{ $cost['cutHint']['parts'] === 1 ? 'SMS' : 'SMS parts' }} and save about <strong>{{ number_format($cost['cutHint']['saves']) }}</strong> credits.
                        </div>
                                        @endif

                    @foreach($cost['placeholderCosts'] as $pc)
                        <div class="bc-hint">
                            <i class="fas fa-ruler-horizontal mr-1"></i> <code>{{ $pc['placeholder'] }}</code> adds <strong>{{ $pc['chars'] }}</strong> characters{{ $pc['fits'] ? ' — removing it alone saves an SMS part per patient' : '' }}.
                            @if(in_array($pc['placeholder'], ['[CLINIC]', '[BRANCH]'], true)) Your sender ID already shows who it is from. @endif
                            <button type="button" wire:click="proposeWithout(@js($pc['placeholder']))" class="ui-button ui-button-sm ui-button-secondary mt-2">See it without {{ $pc['placeholder'] }}</button>
                        </div>
                    @endforeach
                    @if($cost['phoneHint'])
                        <div class="bc-hint" style="background:#f8fafc;border-color:#e2e8f0;color:#334155">
                            <i class="fas fa-phone mr-1"></i> A phone number is typed in. <code>[BRANCH_PHONE]</code> gives each branch's patients their own branch number.
                            <button type="button" wire:click="proposeBranchPhone" class="ui-button ui-button-sm ui-button-secondary mt-2">Use [BRANCH_PHONE]</button>
                        </div>
                    @endif

                    <div class="mt-4">
                        @if($broadcastConfirmStep)
                            <div class="rounded-lg text-sm border border-amber-200 bg-amber-50 text-amber-900 py-2 px-3 mb-2">
                                <i class="fas fa-exclamation-triangle mr-1"></i> Send to <strong>{{ number_format($broadcastRecipientCount) }} patient(s)</strong>
                                using <strong>{{ number_format($broadcastCreditsNeeded) }}</strong> credits?
                                @if($broadcastAlreadyHad)
                                    <br><strong>{{ number_format($broadcastAlreadyHad) }}</strong> of them already got this same message and are skipped.
                                @else
                                    <br>Anyone who already got this same message in the last {{ \App\Services\Messaging\SmsBroadcastRunner::ALREADY_HAD_DAYS }} days is skipped.
                                @endif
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
