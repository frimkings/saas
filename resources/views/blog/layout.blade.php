<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ $brand }}</title>
    <meta name="description" content="@yield('description')">
    <link rel="canonical" href="{{ url()->current() }}">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:title" content="@yield('title')">
    <meta property="og:description" content="@yield('description')">
    <meta property="og:url" content="{{ url()->current() }}">
    @hasSection('og_image')<meta property="og:image" content="@yield('og_image')">@endif
    <meta name="twitter:card" content="summary_large_image">
    <link rel="stylesheet" href="{{ asset('backend/plugins/vendor-css/nunito-local.css') }}">
    <style>
        :root{--navy:#0f3460;--ink:#16213e;--teal:#0d7377;--mint:#14d9c4;--text:#1e293b;--muted:#64748b;--line:#e2e8f0;--soft:#f8fafc}
        *{box-sizing:border-box}
        body{margin:0;font-family:'Nunito',system-ui,sans-serif;color:var(--text);background:var(--soft);line-height:1.7}
        a{color:var(--teal)}
        .wrap{max-width:760px;margin:0 auto;padding:0 20px}
        .top{background:linear-gradient(145deg,#0f3460 0%,#16213e 45%,#0d7377 100%);color:#fff}
        .nav{display:flex;align-items:center;gap:12px;padding:12px 0;max-width:1080px;margin:0 auto;padding-left:20px;padding-right:20px}
        .brand{display:flex;align-items:center;gap:10px;color:#fff;text-decoration:none;font-weight:800;font-size:18px;margin-right:auto}
        .brand svg{width:34px;height:34px;padding:6px;border-radius:50%;background:rgba(255,255,255,.12);stroke:#fff;fill:none;stroke-width:1.8}
        .nav a.link{color:rgba(255,255,255,.8);text-decoration:none;font-weight:700;font-size:14px;padding:8px 10px;border-radius:8px}
        .nav a.link:hover{color:#fff;background:rgba(255,255,255,.08)}
        .nav a.signin{background:#fff;color:var(--navy);text-decoration:none;font-weight:800;font-size:14px;padding:9px 16px;border-radius:9px}
        .hero{padding:28px 0 36px}
        .hero h1{font-size:clamp(26px,4vw,38px);line-height:1.2;margin:0 0 10px}
        .hero p{margin:0;color:rgba(255,255,255,.78);font-size:15px}
        main{padding:32px 0 56px}
        footer{border-top:1px solid var(--line);padding:24px 0;color:var(--muted);font-size:14px;text-align:center}
        @media (max-width:560px){.nav a.link{display:none}}
    </style>
    @stack('styles')
</head>
<body>
<header class="top">
    <nav class="nav" aria-label="Main">
        <a class="brand" href="{{ route('blog.index') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.522 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.478 0-8.268-2.943-9.542-7z"/><circle cx="12" cy="12" r="3"/></svg>{{ $brand }}</a>
        <a class="link" href="{{ route('blog.index') }}">Blog</a>
        <a class="link" href="{{ route('pricing') }}">Pricing</a>
        <a class="signin" href="{{ route('login') }}">Sign in</a>
    </nav>
    <div class="wrap hero">
        @yield('hero')
    </div>
</header>

<main class="wrap">
    @yield('content')
</main>

<footer>
    <div class="wrap">© {{ date('Y') }} {{ $brand }} · <a href="{{ route('pricing') }}">See plans and pricing</a></div>
</footer>
</body>
</html>
