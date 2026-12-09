{{-- Small trend line drawn on the server, no chart library: $series = [[values, colour], …], $min/$max for the scale,
     $ref an optional dashed line (IOP 21; dots above it are red), $reverse to draw lower values higher (LogMAR VA). --}}
@php
    $w = 170; $h = 40; $pad = 4;
    $count = max(1, collect($series)->map(fn ($s) => count($s[0]))->max());
    $x = fn ($i) => $count === 1 ? $w / 2 : $pad + $i * ($w - 2 * $pad) / ($count - 1);
    $y = function ($v) use ($min, $max, $h, $pad, $reverse) {
        $v = max($min, min($max, (float) $v));
        $t = ($v - $min) / max(0.0001, $max - $min);
        return round(($reverse ?? false) ? $pad + $t * ($h - 2 * $pad) : $h - $pad - $t * ($h - 2 * $pad), 1);
    };
@endphp
<svg class="hx2-spark" viewBox="0 0 {{ $w }} {{ $h }}" preserveAspectRatio="none" aria-hidden="true">
    @if(isset($ref))
        <line x1="{{ $pad }}" x2="{{ $w - $pad }}" y1="{{ $y($ref) }}" y2="{{ $y($ref) }}" stroke="#f59e0b" stroke-dasharray="4 3" stroke-width="1.2" />
    @endif
    @foreach($series as [$values, $colour])
        @php
            $path = ''; $pen = false;
            foreach (array_values($values) as $i => $v) {
                if ($v === null) { $pen = false; continue; }
                $path .= ($pen ? 'L' : 'M') . round($x($i), 1) . ' ' . $y($v) . ' ';
                $pen = true;
            }
            $vals = array_values($values);
            $last = collect($vals)->keys()->last(fn ($k) => $vals[$k] !== null);
        @endphp
        @if($path !== '')
            <path d="{{ trim($path) }}" fill="none" stroke="{{ $colour }}" stroke-width="1.6" />
            @foreach(array_values($values) as $i => $v)
                @if($v !== null && ((isset($ref) && $v > $ref) || $i === $last))
                    <circle cx="{{ round($x($i), 1) }}" cy="{{ $y($v) }}" r="2.6" fill="{{ isset($ref) && $v > $ref ? '#dc2626' : $colour }}" />
                @endif
            @endforeach
        @endif
    @endforeach
</svg>
