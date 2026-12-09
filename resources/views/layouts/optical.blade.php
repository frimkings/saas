<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('layouts.partials.tenant-guard')
    <title>Optical Suite · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="stylesheet" href="{{ asset('backend/plugins/fontawesome-free/css/all.min.css') }}">
    @livewireStyles
    <style>
        .optical-notices:empty { display: none; }
        .optical-notices .alert { margin: 16px 16px 0; padding: 10px 14px; border-radius: 8px; border: 1px solid #bfdbfe; background: #eff6ff; color: #1e3a8a; font-size: 13px; }
        .optical-notices .alert-warning { border-color: #fde68a; background: #fffbeb; color: #92400e; }
        .optical-notices .alert-danger { border-color: #fecaca; background: #fef2f2; color: #991b1b; }
        .optical-notices .alert-link { font-weight: 600; text-decoration: underline; margin-left: 4px; }
        .optical-notices + .clinic-ui.ui-page { padding-top: 16px; }
        /* Pages that start with a <style> block: space-y-* would otherwise push the heading down. */
        .clinic-ui.ui-page > style:first-child + * { margin-top: 0; }
        @media (min-width: 768px) { .optical-notices .alert { margin: 16px 24px 0; } }
    </style>
</head>
<body class="clinic-ui min-h-screen bg-slate-100 text-slate-800">
@include('layouts.partials.support-banner')
@include('layouts.partials.toasts')
@php
    $tenant = app(\App\Support\Tenancy\TenantContext::class);
    // Menu badges: everything needing attention, and late or uncollected jobs on Orders.
    $attentionCounts = auth()->check() && ! auth()->user()->is_platform_admin ? app(\App\Services\Reminders\AttentionItems::class)->counts('optical') : [];
    $navBadges = ['optical.attention' => $attentionCounts['total'] ?? 0, 'optical.orders' => $attentionCounts['orders'] ?? 0,
        'optical.requests' => auth()->check() ? \App\Services\OpticalLinks\OpticalLinkService::newIncomingCount() : 0,
        'optical.partners' => auth()->check() ? \App\Services\OpticalLinks\OpticalLinkPaymentService::waitingCount() : 0];
    $sideMini = (bool) auth()->user()?->sidebar_collapsed;
    $sideHint = (bool) auth()->user()?->sidebarHintDue();
@endphp
{{-- The side menu shrinks to icons as the person left it (resources/js/sidebar.js); in the strip every
     page shows as its icon, group by group, so nothing needs a pop-out. --}}
<div x-data="appSidebar(@js($sideMini), @js($sideHint))" :class="{ 'nav-mini': compact }" class="min-h-screen flex flex-col {{ $sideMini ? 'nav-mini' : '' }}">
    {{-- One row: brand on the left, workspace / branch / sign out on the right, all the same height.
         The brand is not a heading: each page's own title is the page's single h1. --}}
    <header class="bg-slate-900 text-white px-4 md:px-6 py-2.5 flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-slate-700 shadow-md">
        <div class="flex min-w-0 items-center gap-2">
        @include('layouts.partials.sidebar-toggle', ['button' => '-ml-2 text-slate-300 hover:bg-slate-800 hover:text-white'])
        <a href="{{ route('optical.dashboard') }}" wire:navigate class="flex items-center gap-3 min-w-0 text-white no-underline hover:text-white">
            <span class="w-9 h-9 shrink-0 rounded-lg bg-teal-600 flex items-center justify-center text-sm font-bold" aria-hidden="true">OP</span>
            <span class="min-w-0 leading-tight">
                <span class="block text-[15px] font-semibold truncate">{{ $tenant->clinic()?->name ?? config('app.name') }}</span>
                <span class="block text-xs text-slate-400">Optical Suite</span>
            </span>
        </a>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-xs">
            @include('components.navigation-workspace', ['inline' => true])
            <div class="h-8 flex items-center gap-1.5 rounded-md border border-slate-700 bg-slate-800 pl-2.5 pr-1">
                <span class="text-slate-400">Branch</span>
                <span class="rounded bg-slate-700 px-2 py-0.5 font-semibold text-teal-300">{{ $tenant->branch()?->name ?? 'Main Branch' }}</span>
            </div>
            @if($tenant->availableClinics()->count() > 1)
                <a href="{{ route('tenant.clinic.select') }}" class="h-8 flex items-center gap-1.5 rounded-md border border-slate-700 bg-slate-800 px-2.5 text-slate-200 no-underline hover:bg-slate-700" title="Work in another of your businesses">
                    <i class="fas fa-exchange-alt text-slate-400" aria-hidden="true"></i>Switch business
                </a>
            @endif
            @auth
                {{-- The same messages, notifications and account menu as the Clinic top bar. --}}
                <div class="flex h-9 items-center gap-0.5 rounded-md bg-white px-0.5">
                    <livewire:staff-messages-dropdown-component />
                    <livewire:notification-bell-component />
                </div>
                <div x-data="{ open: false }" class="relative" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                    <button type="button" x-on:click="open = ! open" :aria-expanded="open.toString()" aria-haspopup="menu"
                            class="flex h-9 items-center gap-2 rounded-md px-2 text-slate-200 hover:bg-slate-800">
                        <span class="flex h-7 w-7 items-center justify-center rounded-full bg-teal-100 text-xs font-semibold text-teal-800" aria-hidden="true">{{ \Illuminate\Support\Str::of(auth()->user()->name)->explode(' ')->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('') }}</span>
                        <span class="hidden max-w-[10rem] truncate text-sm sm:inline">{{ auth()->user()->name }}</span>
                        <i class="fas fa-chevron-down text-[10px] text-slate-400" aria-hidden="true"></i>
                    </button>
                    <div x-show="open" x-cloak x-transition.opacity.duration.100ms role="menu"
                         class="absolute right-0 z-40 mt-1 w-48 overflow-hidden rounded-lg border border-slate-200 bg-white py-1 text-sm shadow-lg">
                        <a href="{{ route('user.profile') }}" role="menuitem" class="block px-4 py-2 text-slate-700 no-underline hover:bg-slate-50">My profile</a>
                        @if(\App\Services\LicenseService::has(\App\Support\Feature::STAFF_MESSAGES))<a href="{{ route('staff.messages') }}" role="menuitem" class="block px-4 py-2 text-slate-700 no-underline hover:bg-slate-50">Messages</a>@endif
                        <form method="POST" action="{{ route('logout') }}" class="border-t border-slate-100">@csrf
                            <button type="submit" role="menuitem" class="block w-full px-4 py-2 text-left text-slate-700 hover:bg-slate-50">Sign out</button>
                        </form>
                    </div>
                </div>
            @else
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="h-8 rounded-md px-3 text-slate-300 hover:bg-slate-800 hover:text-white">Sign out</button></form>
            @endauth
        </div>
    </header>
    <div class="flex flex-1 min-h-0">
        <aside class="app-side w-64 bg-slate-900 text-slate-300 flex-shrink-0 border-r border-slate-800 flex flex-col justify-between overflow-y-auto hidden md:flex">
            <div>
                {{-- Grouped by area of work; each person sees only what their role opens. Groups fold,
                     the folded state is remembered per device, and the group of the current page is open. --}}
                <nav class="side-nav p-3 space-y-3" aria-label="Optical Suite">
                    @foreach(\App\Support\OpticalNavigation::groups() as $group)
                        @php
                            $groupLinks = array_values(array_filter($group['links'], fn ($link) => \App\Support\OpticalNavigation::allowed($link[0])));
                            $groupBadge = array_sum(array_map(fn ($link) => (int) ($navBadges[$link[0]] ?? 0), $groupLinks));
                            $holdsCurrent = collect($groupLinks)->contains(fn ($link) => \App\Support\OpticalNavigation::active($link[0]));
                        @endphp
                        @continue(! $groupLinks)
                        <div class="space-y-0.5" data-tour="nav-{{ $group['key'] ?? 'main' }}"
                             @if($group['key']) x-data="{ open: (() => { if (@js($holdsCurrent)) return true; try { const s = localStorage.getItem('optical-nav-{{ $group['key'] }}'); if (s !== null) return s === '1'; } catch (e) {} return @js(\App\Support\OpticalNavigation::opensFor($group)); })() }"
                                x-init="$watch('open', v => { try { localStorage.setItem('optical-nav-{{ $group['key'] }}', v ? '1' : '0'); } catch (e) {} })" @endif>
                            @if($group['label'])
                                <div class="side-divider mx-2 border-t border-slate-700" aria-hidden="true"></div>
                                <button type="button" x-on:click="open = ! open" x-show="! compact" :aria-expanded="open.toString()" aria-controls="optical-nav-{{ $group['key'] }}"
                                        class="flex w-full items-center gap-2 rounded-md px-3 py-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500 hover:text-slate-300">
                                    <i class="fas fa-chevron-right text-[9px] transition-transform" :class="open ? 'rotate-90' : ''" aria-hidden="true"></i>
                                    <span class="flex-1 text-left">{{ $group['label'] }}</span>
                                    @if($groupBadge)<span x-show="! open" class="rounded-full bg-red-500 px-1.5 text-[10px] font-bold text-white" aria-label="{{ $groupBadge }} need attention">{{ $groupBadge }}</span>@endif
                                </button>
                            @endif
                            <div id="optical-nav-{{ $group['key'] ?? 'main' }}" class="space-y-0.5" @if($group['key']) x-show="compact || open" @unless($holdsCurrent || \App\Support\OpticalNavigation::opensFor($group)) x-cloak @endunless @endif>
                                @foreach($groupLinks as [$route, $label, $icon])
                                    <a href="{{ \App\Support\OpticalNavigation::url($route) }}" @if(\App\Support\OpticalNavigation::navigable($route) && $route !== 'admin.users') wire:navigate @endif
                                       @if(\App\Support\OpticalNavigation::active($route)) aria-current="page" @endif
                                       :title="compact ? @js($label . (($navBadges[$route] ?? 0) ? ' (' . $navBadges[$route] . ')' : '')) : null"
                                       class="side-link flex items-center gap-2.5 rounded-lg px-3 py-1.5 text-sm {{ \App\Support\OpticalNavigation::active($route) ? 'bg-teal-600 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800 hover:text-slate-200' }}">
                                        <i class="fas {{ $icon }} w-4 text-center text-xs opacity-70" aria-hidden="true"></i>
                                        <span class="side-text flex-1">{{ $label }}</span>
                                        @if($navBadges[$route] ?? 0)<span class="side-badge rounded-full bg-red-500 px-1.5 text-[11px] font-bold text-white">{{ $navBadges[$route] }}</span>@endif
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </nav>
            </div>
            <div class="side-text p-3 border-t border-slate-800 text-xs text-slate-500">Optical Suite</div>
        </aside>
        <main class="flex-1 bg-slate-50 min-w-0 overflow-y-auto">
            <nav class="md:hidden flex gap-2 overflow-x-auto p-2 bg-slate-900 text-white text-xs" aria-label="Optical navigation">
                @foreach(\App\Support\OpticalNavigation::groups() as $group)@foreach($group['links'] as [$route, $label])@if(! \App\Support\OpticalNavigation::allowed($route)) @continue @endif<a href="{{ \App\Support\OpticalNavigation::url($route) }}" @if(\App\Support\OpticalNavigation::navigable($route) && $route !== 'admin.users') wire:navigate @endif class="whitespace-nowrap px-2 py-1 rounded {{ \App\Support\OpticalNavigation::active($route) ? 'bg-teal-600' : '' }}">{{ $label }}</a>@endforeach @endforeach
            </nav>
            {{-- Notices line up with the page content below and sit close to it. --}}
            @php $opticalNotices = trim(view('components.license-notice')->render()); @endphp
            @if($opticalNotices !== '')<div class="optical-notices">{!! $opticalNotices !!}</div>@endif
            {{ $slot }}
        </main>
    </div>
</div>
<x-ui.flash />
@include('layouts.partials.confirm-dialog')
@livewireScripts
</body>
</html>
