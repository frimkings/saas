<div class="clinic-ui ui-page space-y-4" data-livewire-root>
    <a href="{{ route('admin.users') }}" class="inline-block text-sm">← Back to Users</a>
    <x-ui.page-header title="Access · {{ $user->name }}" description="Their role decides what they can open and do. Switch single things on or off for this person only, in this clinic.">
        @unless($locked)
            <x-ui.button variant="secondary" wire:click="resetToRole"><i class="fas fa-undo" aria-hidden="true"></i>Back to role</x-ui.button>
            <x-ui.button variant="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save"><i class="fas fa-save" aria-hidden="true"></i>Save access</x-ui.button>
        @endunless
    </x-ui.page-header>

    <div class="ui-panel p-4 flex flex-wrap gap-x-8 gap-y-2 text-sm" data-tour="access-summary">
        <div><span class="text-slate-500">Role:</span> <b>{{ $roles }}</b></div>
        <div><span class="text-slate-500">Switched for this person:</span> <b>{{ $switched }}</b></div>
        <div class="text-slate-500">Changing their role keeps these switches.</div>
    </div>

    @if($locked)
        <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700"><i class="fas fa-lock mr-1"></i> {{ $locked }}</div>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="lg:col-span-2 space-y-3" data-tour="access-switches"
             x-data="{
                show: 'have',
                q: '',
                row(label, has, sw) {
                    const q = this.q.trim().toLowerCase();
                    if (q && ! label.includes(q)) return false;
                    if (this.show === 'all') return true;
                    if (this.show === 'sw') return sw;
                    return has || sw;
                },
                any(rows) { return rows.some(r => this.row(...r)); },
             }">
            {{-- Filter + search: most visits are "give one thing" or "take one away", so start with what they have. --}}
            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex overflow-hidden rounded-lg border border-slate-300 bg-white text-sm" role="group" aria-label="Show">
                    @foreach(['have' => 'What they have', 'sw' => 'Switched only', 'all' => 'Everything'] as $value => $text)
                        <button type="button" class="px-3 py-1.5 {{ $loop->first ? '' : 'border-l border-slate-300' }}"
                                x-on:click="show = '{{ $value }}'"
                                x-bind:class="show === '{{ $value }}' ? 'bg-slate-100 font-semibold text-slate-900' : 'text-slate-600 hover:bg-slate-50'"
                                x-bind:aria-pressed="show === '{{ $value }}'">{{ $text }}</button>
                    @endforeach
                </div>
                <div class="relative min-w-[12rem] flex-1">
                    <i class="fas fa-search pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-400" aria-hidden="true"></i>
                    <input type="search" class="ui-input !w-full !pl-8" placeholder="Search access…" aria-label="Search access" x-model="q">
                </div>
            </div>

            @php $allRows = []; @endphp
            @foreach($groups as $group => $permissions)
                @php
                    $rows = [];
                    $has = 0;
                    $sw = 0;
                    foreach ($permissions as $key => $p) {
                        $choice = $choices[\App\Livewire\Admin\PersonAccessComponent::field($key)] ?? 'role';
                        $effective = $choice === 'role' ? $p['fromRole'] : $choice === 'on';
                        $has += $effective ? 1 : 0;
                        $sw += $choice !== 'role' ? 1 : 0;
                        $rows[] = [mb_strtolower($p['label']), $effective, $choice !== 'role'];
                    }
                    $allRows = array_merge($allRows, $rows);
                @endphp
                <section class="ui-panel overflow-hidden" wire:key="group-{{ $loop->index }}"
                         x-data="{ open: @js($has > 0 || $sw > 0) }"
                         x-show="(! q.trim() && show !== 'sw') || any(@js($rows))">
                    <button type="button" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm hover:bg-slate-50"
                            x-on:click="open = ! open" x-bind:aria-expanded="open || q.trim() !== ''">
                        <i class="fas fa-chevron-right w-3 text-xs text-slate-400 transition-transform" x-bind:class="(open || q.trim()) && 'rotate-90'" aria-hidden="true"></i>
                        <span class="font-semibold text-slate-800">{{ $group }}</span>
                        <span class="ml-auto text-slate-500">has {{ $has }} of {{ count($permissions) }}</span>
                        @if($sw)
                            <span class="inline-flex rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800">{{ $sw }} switched</span>
                        @endif
                    </button>

                    <div x-show="open || q.trim() !== ''" x-cloak>
                        <p class="border-t border-slate-200 px-4 py-2 text-sm text-slate-500"
                           x-show="show === 'have' && ! q.trim() && ! any(@js($rows))">
                            Nothing here for this person. Choose <b>Everything</b> to see all {{ count($permissions) }}.
                        </p>
                        @foreach($permissions as $key => $p)
                            @php
                                $field = \App\Livewire\Admin\PersonAccessComponent::field($key);
                                $choice = $choices[$field] ?? 'role';
                                $disabled = $locked || ! $p['editable'] || ! $p['plan'];
                                $options = [
                                    'role' => ['text' => 'Role', 'on' => 'bg-sky-100 text-sky-800', 'title' => $p['fromRole'] ? 'Follow the role (the role gives this)' : 'Follow the role (the role doesn\'t give this)'],
                                    'on' => ['text' => 'On', 'on' => 'bg-teal-100 text-teal-800', 'title' => 'On for this person'],
                                    'off' => ['text' => 'Off', 'on' => 'bg-red-100 text-red-800', 'title' => 'Off for this person'],
                                ];
                            @endphp
                            <div wire:key="perm-{{ $key }}"
                                 class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-t border-slate-200 px-4 py-2 text-sm {{ $p['plan'] ? '' : 'opacity-60' }}"
                                 x-show="row(@js($rows[$loop->index][0]), @js($rows[$loop->index][1]), @js($rows[$loop->index][2]))">
                                <span class="min-w-0 flex-1 text-slate-800">
                                    {{ $p['label'] }}
                                    @unless($p['plan'])<span class="ml-1 inline-flex rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">Not in your plan</span>@endunless
                                </span>
                                @if(! $locked && $p['plan'] && ! $p['editable'])
                                    <i class="fas fa-lock text-slate-400" title="Only the Owner can change this"></i>
                                @endif
                                <div class="inline-flex shrink-0 overflow-hidden rounded-lg border border-slate-300 text-xs" role="radiogroup" aria-label="{{ $p['label'] }}: this person">
                                    @foreach($options as $value => $o)
                                        <label title="{{ $o['title'] }}"
                                               class="flex items-center gap-1 px-2.5 py-1 {{ $loop->first ? '' : 'border-l border-slate-300' }} {{ $choice === $value ? $o['on'].' font-semibold' : 'text-slate-600' }} {{ $disabled ? 'cursor-not-allowed' : 'cursor-pointer hover:bg-slate-50' }} focus-within:ring-2 focus-within:ring-inset focus-within:ring-teal-500">
                                            <input type="radio" class="sr-only" name="choice-{{ $field }}" value="{{ $value }}"
                                                   wire:model.live="choices.{{ $field }}" @disabled($disabled)>
                                            {{ $o['text'] }}
                                            @if($value === 'role')
                                                @if($p['fromRole'])<i class="fas fa-check" aria-hidden="true"></i><span class="sr-only">(yes)</span>@else<span aria-hidden="true">–</span><span class="sr-only">(no)</span>@endif
                                            @endif
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach

            <p class="text-sm text-slate-500" x-show="(q.trim() || show === 'sw') && ! any(@js($allRows))" x-cloak>
                <span x-show="q.trim()">Nothing matches that search.</span>
                <span x-show="! q.trim()">Nothing is switched for this person. Everything follows their role.</span>
            </p>
        </div>

        <aside class="space-y-4">
            <section class="ui-panel p-4 text-sm" data-tour="access-preview">
                <h3 class="mb-2 font-semibold text-slate-800"><i class="fas fa-eye mr-1"></i> What they can see</h3>
                <p class="mb-3 text-xs text-slate-500">Their menu with the access saved now (save to update it).</p>
                @forelse($preview as $group => $links)
                    <div class="mb-2">
                        <div class="text-xs font-semibold uppercase text-slate-500">{{ $group }}</div>
                        <div class="text-slate-700">{{ implode(' · ', $links) }}</div>
                    </div>
                @empty
                    <p class="text-slate-500">{{ $locked ? 'Everything.' : 'Only their own profile and attendance.' }}</p>
                @endforelse
            </section>
            <section class="ui-panel p-4 text-xs text-slate-600 space-y-2">
                <p><b>Role</b> follows their role (✓ means the role gives it). <b>On</b> gives this person something their role doesn't. <b>Off</b> takes something away.</p>
                <p>Sections fold up; the ones open at the start are where this person has something. <b>What they have</b> hides the rest; <b>Everything</b> shows every switch.</p>
                <p>Managers can only switch things they have themselves. Only the Owner can switch approvals. The Owner is emailed whenever someone's access goes up, and every change is in the audit trail.</p>
                <p>Your plan still applies: a switch can't open something your plan doesn't include.</p>
            </section>
        </aside>
    </div>
</div>
