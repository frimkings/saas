{{-- One sidebar link in the clinic layout; $item is an App\Support\ClinicNavigation entry.
     With the menu shrunk to icons (side-* classes, resources/css/sidebar.css) the words hide and the
     name shows as a tooltip. --}}
@php $active = \App\Support\ClinicNavigation::isActive($item); $tip = $item['label'] . (($item['badge'] ?? 0) ? ' (' . $item['badge'] . ')' : ''); @endphp
<a href="{{ route($item['route']) }}" @if($active) aria-current="page" @endif :title="compact ? @js($tip) : null"
   class="side-link flex items-center gap-3 rounded-lg px-3 py-2 no-underline {{ $active ? 'bg-teal-600 font-semibold text-white hover:text-white' : 'text-slate-400 hover:bg-slate-800 hover:text-slate-200' }}">
    @isset($item['icon'])<i class="fas {{ $item['icon'] }} w-4 text-center" aria-hidden="true"></i>@else<span class="side-initial h-5 w-5 items-center justify-center rounded bg-slate-700 text-[11px] font-bold text-slate-200" aria-hidden="true">{{ mb_substr($item['label'], 0, 1) }}</span>@endisset
    <span class="side-text flex-1">{{ $item['label'] }}</span>
    @if($item['badge'] ?? 0)
        <span class="side-badge min-w-[1.25rem] rounded-full bg-red-500 px-1.5 text-center text-[11px] font-bold leading-5 text-white">{{ $item['badge'] }}</span>
    @endif
</a>
