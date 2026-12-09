{{-- Glasses prescription over time (redesigned Previous Visits): one row per refraction, tags for what changed since the one before. --}}
@php
    $rxList = $historyRefractions->values();
    $power = fn ($rx, $eye, $part) => $rx->{"subjective_{$eye}_{$part}"};
    $changes = function ($rx, $older) use ($power) {
        $tags = [];
        if (! $older) return $tags;
        foreach (['od' => 'OD', 'os' => 'OS'] as $eye => $label) {
            foreach (['sphere' => 'sph', 'cylinder' => 'cyl'] as $part => $short) {
                $now = $power($rx, $eye, $part); $before = $power($older, $eye, $part);
                if ($now === null || $before === null) continue;
                $diff = round((float) $now - (float) $before, 2);
                if (abs($diff) >= 0.25) $tags[$eye][] = $short.' '.\App\Models\Refractions::formatPower($diff);
            }
            $axNow = $power($rx, $eye, 'axis'); $axBefore = $power($older, $eye, 'axis');
            if ($axNow !== null && $axBefore !== null) {
                $d = abs((int) $axNow - (int) $axBefore); $d = min($d, 180 - $d);
                if ($d >= 10) $tags[$eye][] = 'axis '.$axBefore.'°→'.$axNow.'°';
            }
        }
        return $tags;
    };
@endphp
<section class="hx2-card">
    <div class="hx2-card__head">
        <h3><i class="fas fa-glasses text-teal-700"></i> Glasses prescription over time</h3>
        <span>Last 3 years · tags show the change from the previous prescription</span>
    </div>
    <div class="modern-table-wrap"><table class="modern-table hx2-rx">
        <thead><tr><th>Date</th><th><span class="history-eye-od">OD</span> right</th><th><span class="history-eye-os">OS</span> left</th><th>Add</th><th>Best VA</th><th>Lens / order</th><th>By</th></tr></thead>
        <tbody>
        @forelse($rxList as $i => $rx)
            @php $tags = $changes($rx, $rxList[$i + 1] ?? null); @endphp
            <tr>
                <td><strong>{{ $rx->created_at->format('d M Y') }}</strong></td>
                @foreach(['od', 'os'] as $eye)
                    <td>{{ $rx->subjectiveRx($eye) ?: '—' }}@foreach($tags[$eye] ?? [] as $tag)<span class="hx2-tag hx2-tag--amber">{{ $tag }}</span>@endforeach</td>
                @endforeach
                <td>{{ \App\Models\Refractions::formatPower($rx->subjective_od_add ?? null) ?: (\App\Models\Refractions::formatPower($rx->subjective_os_add ?? null) ?: '—') }}</td>
                <td>{{ ($rx->subjective_od_bcva ?: ($rx->refractionOD_distance_va ?: '—')) }} · {{ ($rx->subjective_os_bcva ?: ($rx->refractionOS_distance_va ?: '—')) }}</td>
                <td>@if($rx->lensType)<span class="diag-chip">{{ $rx->lensType }}</span>@endif @if($rx->lensOrder)<small class="block text-slate-500">Order {{ $rx->lensOrder->order_id }}</small>@endif @if(! $rx->lensType && ! $rx->lensOrder)<span class="text-slate-400">—</span>@endif</td>
                <td>{{ $rx->user?->name ?: '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="7" class="table-empty">No glasses prescriptions in the last three years.</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>
