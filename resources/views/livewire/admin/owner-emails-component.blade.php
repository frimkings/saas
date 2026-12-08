<div class="p-6">
    <div class="flex flex-wrap items-start justify-between mb-6" style="gap:.75rem">
        <div>
            <h1 class="flex flex-wrap items-center gap-2">Owner Emails</h1>
            <p class="ui-muted">Billing notices, approval requests, staff changes, stock alerts and sales summaries are emailed to the clinic owner only.</p>
        </div>
        <button type="button" wire:click="sendTest" wire:loading.attr="disabled" wire:target="sendTest" class="ui-button ui-button-secondary font-semibold">
            <span wire:loading.remove wire:target="sendTest"><i class="fas fa-paper-plane mr-1"></i> Send a test summary</span>
            <span wire:loading wire:target="sendTest"><i class="fas fa-spinner fa-spin mr-1"></i> Sending…</span>
        </button>
    </div>

    <div class="flex flex-wrap -mx-2">
        <div class="w-full lg:w-5/12 px-2 mb-4">
            <div class="border border-slate-200 rounded-md p-4 h-full">
                <div class="text-sm text-slate-500 uppercase font-semibold mb-1">Owner email</div>
                @if($ownerEmail)
                    <div class="text-sm font-semibold mb-1">{{ $ownerEmail }}</div>
                @else
                    <div class="text-red-700 font-semibold mb-1">Not set: no emails can be sent</div>
                @endif
                <a href="{{ route('admin.subscription') }}" class="text-sm">Change it under Subscription → Billing profile</a>
            </div>
        </div>
        <div class="w-full lg:w-7/12 px-2 mb-4">
            <div class="border border-slate-200 rounded-md p-4 h-full">
                <div class="text-sm text-slate-500 uppercase font-semibold mb-2">Scheduled emails on your plan</div>
                <form wire:submit="saveSchedule">
                    @foreach(['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $period => $name)
                        <div class="mb-2" wire:key="schedule-{{ $period }}">
                            @if($included[$period])
                                <div class="flex flex-wrap items-center gap-2">
                                    <label class="inline-flex items-center gap-2 font-semibold whitespace-nowrap" style="min-width:6.5rem">
                                        <input type="checkbox" wire:model.live="schedule.{{ $period }}.on" class="rounded border-slate-300 text-teal-700"> {{ $name }}
                                    </label>
                                    @if($schedule[$period]['on'] ?? true)
                                        <select wire:model.live="schedule.{{ $period }}.hour" class="ui-input !w-28 text-sm" aria-label="{{ $name }} summary time">
                                            @foreach($hours as $hour => $label)<option value="{{ $hour }}">{{ $label }}</option>@endforeach
                                        </select>
                                        <select wire:model.live="schedule.{{ $period }}.timing" class="ui-input !w-56 text-sm" aria-label="{{ $name }} summary covers">
                                            <option value="next">{{ ['daily' => 'Next day', 'weekly' => 'Next day (Monday)', 'monthly' => 'Next day (the 1st)'][$period] }}</option>
                                            <option value="same">{{ ['daily' => 'Same day', 'weekly' => 'Same day (Sunday)', 'monthly' => 'Same day (last day)'][$period] }}</option>
                                            @if($period === 'daily' && ($cashBook || ($schedule['daily']['timing'] ?? '') === 'closed'))<option value="closed">When the day is closed</option>@endif
                                        </select>
                                    @else
                                        <span class="text-slate-500 text-sm">Off: not emailed</span>
                                    @endif
                                </div>
                                @if($schedule[$period]['on'] ?? true)
                                    <div class="text-slate-500 text-sm" style="margin-left:1.6rem">{{ \App\Support\OwnerReportSchedule::describe($period, \App\Support\OwnerReportSchedule::normalise($schedule)[$period]) }}</div>
                                @endif
                            @else
                                <i class="far fa-circle text-slate-500 mr-2"></i><span class="text-slate-500 mr-2 whitespace-nowrap">{{ $name }}</span>
                                <span class="text-slate-500 text-sm">Not on your plan</span>
                            @endif
                        </div>
                    @endforeach
                    <div class="flex items-center mb-1">
                        @if($included['alerts'])
                            <i class="fas fa-check-circle text-green-700 mr-2"></i><span class="font-semibold mr-2 whitespace-nowrap">Morning alerts</span>
                            <span class="text-slate-500 text-sm">At 10:00 when something new needs attention: low or expiring stock, bills due, late or uncollected jobs</span>
                        @else
                            <i class="far fa-circle text-slate-500 mr-2"></i><span class="text-slate-500 mr-2 whitespace-nowrap">Morning alerts</span>
                            <span class="text-slate-500 text-sm">Not on your plan</span>
                        @endif
                    </div>
                    @if($included['daily'] || $included['weekly'] || $included['monthly'])
                        <button type="submit" class="ui-button ui-button-primary mt-2" wire:loading.attr="disabled" wire:target="saveSchedule">Save email times</button>
                    @endif
                </form>
                <div class="text-slate-500 text-sm mt-2">Times are clinic time ({{ $timezone }}), between 8 AM and 7 PM. Same day sends the figures up to that time. Every branch is included.</div>
                @if($quietNote)<div class="text-slate-500 text-sm">{{ $quietNote }}</div>@endif
            </div>
        </div>
    </div>

    <h6 class="font-semibold mt-2 mb-2">Recent emails</h6>
    @if($emails->isEmpty())
        <p class="text-slate-500">Nothing sent yet.</p>
    @else
        <div class="ui-table-wrap">
            <table class="ui-table ui-table-sm mb-0">
                <thead class="">
                    <tr><th>When</th><th>Email</th><th>Status</th></tr>
                </thead>
                <tbody>
                    @foreach($emails as $email)
                        <tr>
                            <td class="whitespace-nowrap text-sm">{{ $email->created_at->timezone($timezone)->format('d M Y, g:i A') }}</td>
                            <td class="text-sm">{{ $email->subject }}</td>
                            <td class="text-sm">
                                @if($email->status === 'sent')
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-green-100 text-green-800">Sent</span>
                                @elseif($email->status === 'failed')
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-red-100 text-red-800">Failed</span>
                                    <div class="text-slate-500" style="max-width:260px">{{ \Illuminate\Support\Str::limit($email->error, 120) }}</div>
                                @else
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-slate-100 text-slate-700">Not sent</span>
                                    <div class="text-slate-500">{{ $email->error }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
