{{-- The order's prescription on 80mm paper: SPH/CYL/Axis/Add per eye, then PD and fitting height on one line. Needs $rx. --}}
@php
    $pd = fn ($eye) => data_get($rx, "$eye.pd", data_get($rx, 'pd'));
    $extras = array_filter([
        (filled($pd('od')) || filled($pd('os'))) ? 'PD R '.($pd('od') ?: '—').' · L '.($pd('os') ?: '—') : null,
        (filled(data_get($rx, 'od.hgt')) || filled(data_get($rx, 'os.hgt'))) ? 'HGT R '.(data_get($rx, 'od.hgt') ?: '—').' · L '.(data_get($rx, 'os.hgt') ?: '—') : null,
    ]);
@endphp
<table class="rx-table">
    <thead><tr><th style="width:12%">EYE</th><th style="width:22%">SPH</th><th style="width:22%">CYL</th><th style="width:20%">AXIS</th><th style="width:24%">ADD</th></tr></thead>
    <tbody>
        @foreach(['od' => 'R', 'os' => 'L'] as $eye => $label)
            <tr><td>{{ $label }}</td><td>{{ data_get($rx, "$eye.sph") ?: '—' }}</td><td>{{ data_get($rx, "$eye.cyl") ?: '—' }}</td><td>{{ data_get($rx, "$eye.axis") ?: '—' }}</td><td>{{ data_get($rx, "$eye.add") ?: '—' }}</td></tr>
        @endforeach
    </tbody>
</table>
@if($extras)<div class="small" style="margin-top:3px">{{ implode('   ', $extras) }}</div>@endif
