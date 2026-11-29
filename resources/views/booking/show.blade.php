@php
    $val = fn (string $key, $default = '') => $old[$key] ?? $default;
    $err = fn (string $key) => $errors->first($key);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Book an appointment · {{ $clinicName }}</title>
    <link rel="stylesheet" href="{{ asset('backend/plugins/vendor-css/nunito-local.css') }}">
    <style>
        :root{--ink:#0f172a;--text:#1e293b;--muted:#64748b;--line:#e2e8f0;--soft:#f1f5f9;--accent:#0d7377;--accent-ink:#ffffff;--bad:#b91c1c;--ok:#047857}
        *{box-sizing:border-box}
        body{margin:0;font-family:'Nunito',system-ui,sans-serif;color:var(--text);background:var(--soft);line-height:1.5}
        .wrap{max-width:640px;margin:0 auto;padding:24px 16px 48px}
        header{display:flex;align-items:center;gap:14px;margin-bottom:20px}
        header img{height:56px;width:auto;max-width:140px;object-fit:contain}
        header h1{margin:0;font-size:1.35rem;color:var(--ink);line-height:1.2}
        header p{margin:2px 0 0;color:var(--muted);font-size:.95rem}
        .card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:22px}
        .grid{display:grid;gap:14px}
        @media(min-width:560px){.two{grid-template-columns:1fr 1fr}}
        label{display:block;font-weight:700;font-size:.9rem;color:var(--ink);margin-bottom:5px}
        label small{font-weight:600;color:var(--muted)}
        input,select,textarea{width:100%;font:inherit;font-size:1rem;padding:10px 12px;border:1px solid #cbd5e1;border-radius:9px;background:#fff;color:var(--text)}
        input:focus,select:focus,textarea:focus{outline:2px solid var(--accent);outline-offset:1px;border-color:var(--accent)}
        textarea{min-height:80px;resize:vertical}
        .choices{display:flex;flex-wrap:wrap;gap:8px}
        .choices label{display:flex;align-items:center;gap:7px;margin:0;border:1px solid #cbd5e1;border-radius:9px;padding:9px 13px;font-weight:600;cursor:pointer;background:#fff}
        .choices input{width:auto;margin:0}
        .choices label:has(input:checked){border-color:var(--accent);background:#ecfdf5}
        .error{color:var(--bad);font-size:.85rem;margin-top:4px;font-weight:600}
        .alert{border-radius:10px;padding:12px 14px;margin-bottom:16px;font-weight:600}
        .alert.bad{background:#fef2f2;color:var(--bad);border:1px solid #fecaca}
        button{width:100%;border:0;border-radius:10px;background:var(--accent);color:var(--accent-ink);font:inherit;font-weight:800;font-size:1.05rem;padding:13px;cursor:pointer;margin-top:6px}
        button:hover{filter:brightness(1.08)}
        .note{color:var(--muted);font-size:.85rem;margin:12px 0 0}
        .done{text-align:center}
        .done .tick{width:64px;height:64px;border-radius:50%;background:#d1fae5;color:var(--ok);display:inline-flex;align-items:center;justify-content:center;font-size:34px;font-weight:800;margin-bottom:8px}
        .done h2{margin:0 0 6px;color:var(--ink)}
        .summary{text-align:left;background:var(--soft);border-radius:10px;padding:12px 14px;margin:16px 0;font-size:.95rem}
        .summary div{display:flex;justify-content:space-between;gap:12px;padding:3px 0}
        .summary span:first-child{color:var(--muted)}
        .branch-info{font-size:.85rem;color:var(--muted);margin-top:4px}
        .hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
        footer{text-align:center;color:#94a3b8;font-size:.8rem;margin-top:22px}
    </style>
</head>
<body>
<div class="wrap">
    <header>
        @if($logo)<img src="{{ $logo }}" alt="" onerror="this.remove()">@endif
        <div>
            <h1>{{ $clinicName }}</h1>
            <p>Book an appointment</p>
        </div>
    </header>

    @if($sent)
        <div class="card done" role="status">
            <div class="tick" aria-hidden="true">&#10003;</div>
            <h2>Request sent</h2>
            <p>Thank you, {{ $sent->name }}. We'll call or text you on <strong>{{ $sent->phone }}</strong> to confirm your time.</p>
            <div class="summary">
                <div><span>Branch</span><span>{{ $sent->branch?->name }}</span></div>
                <div><span>Service</span><span>{{ $sent->service }}</span></div>
                <div><span>Day</span><span>{{ $sent->preferred_date->format('l, j F Y') }}</span></div>
                @if($sent->preferred_time)<div><span>Time</span><span>{{ $times[$sent->preferred_time] ?? $sent->preferred_time }}</span></div>@endif
            </div>
            <p class="note">This is a request, not a confirmed time yet.@if($sent->branch?->contact) To change it, call {{ $sent->branch->contact }}.@endif</p>
        </div>
    @elseif($branches->isEmpty())
        <div class="card">
            <p><strong>Online booking isn't open at the moment.</strong></p>
            <p class="note">Please call the clinic to book your appointment.</p>
        </div>
    @else
        <form class="card" method="POST" action="{{ $action }}" novalidate>
            @if($err('form'))<div class="alert bad" role="alert">{{ $err('form') }}</div>@endif
            <input type="hidden" name="started" value="{{ $started }}">
            <div class="hp" aria-hidden="true"><label for="website">Leave this empty</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>

            <div class="grid">
                @if($branches->count() > 1)
                    <div>
                        <label for="branch">Branch</label>
                        <select id="branch" name="branch" required>
                            <option value="">Choose a branch…</option>
                            @foreach($branches as $b)
                                <option value="{{ $b->id }}" @selected((string) $val('branch', $branch?->id) === (string) $b->id)>{{ $b->name }}@if($b->address) — {{ $b->address }}@endif</option>
                            @endforeach
                        </select>
                        @if($err('branch'))<div class="error">{{ $err('branch') }}</div>@endif
                    </div>
                @else
                    <input type="hidden" name="branch" value="{{ $branches->first()->id }}">
                    @if($branches->first()->address || $branches->first()->contact)
                        <p class="branch-info">{{ $branches->first()->name }}@if($branches->first()->address) · {{ $branches->first()->address }}@endif @if($branches->first()->contact) · {{ $branches->first()->contact }}@endif</p>
                    @endif
                @endif

                <div>
                    <label for="name">Full name</label>
                    <input id="name" name="name" value="{{ $val('name') }}" autocomplete="name" required maxlength="120">
                    @if($err('name'))<div class="error">{{ $err('name') }}</div>@endif
                </div>

                <div class="grid two">
                    <div>
                        <label for="phone">Phone number</label>
                        <input id="phone" name="phone" type="tel" value="{{ $val('phone') }}" autocomplete="tel" inputmode="tel" required maxlength="30" placeholder="e.g. 024 123 4567">
                        @if($err('phone'))<div class="error">{{ $err('phone') }}</div>@endif
                    </div>
                    <div>
                        <label for="email">Email <small>(optional)</small></label>
                        <input id="email" name="email" type="email" value="{{ $val('email') }}" autocomplete="email" maxlength="150">
                        @if($err('email'))<div class="error">{{ $err('email') }}</div>@endif
                    </div>
                </div>

                <div class="grid two">
                    <div>
                        <span id="gender-label" style="display:block;font-weight:700;font-size:.9rem;color:var(--ink);margin-bottom:5px">Gender</span>
                        <div class="choices" role="radiogroup" aria-labelledby="gender-label">
                            @foreach(['Male', 'Female'] as $g)
                                <label><input type="radio" name="gender" value="{{ $g }}" @checked($val('gender') === $g) required>{{ $g }}</label>
                            @endforeach
                        </div>
                        @if($err('gender'))<div class="error">{{ $err('gender') }}</div>@endif
                    </div>
                    <div>
                        <label for="dob">Date of birth <small>(optional)</small></label>
                        <input id="dob" name="dob" type="date" value="{{ $val('dob') }}" max="{{ now()->subDay()->toDateString() }}" autocomplete="bday">
                        @if($err('dob'))<div class="error">{{ $err('dob') }}</div>@endif
                    </div>
                </div>

                <div>
                    <label for="service">What do you need?</label>
                    <select id="service" name="service" required>
                        @foreach($services as $service)
                            <option value="{{ $service }}" @selected($val('service', $services[0]) === $service)>{{ $service }}</option>
                        @endforeach
                    </select>
                    @if($err('service'))<div class="error">{{ $err('service') }}</div>@endif
                </div>

                <div class="grid two">
                    <div>
                        <label for="preferred_date">Day you'd like to come</label>
                        <input id="preferred_date" name="preferred_date" type="date" value="{{ $val('preferred_date') }}" min="{{ today()->toDateString() }}" max="{{ today()->addDays(90)->toDateString() }}" required>
                        @if($err('preferred_date'))<div class="error">{{ $err('preferred_date') }}</div>@endif
                    </div>
                    <div>
                        <label for="preferred_time">Time of day</label>
                        <select id="preferred_time" name="preferred_time" required>
                            @foreach($times as $key => $label)
                                <option value="{{ $key }}" @selected($val('preferred_time', 'any') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @if($err('preferred_time'))<div class="error">{{ $err('preferred_time') }}</div>@endif
                    </div>
                </div>

                <div>
                    <label for="notes">Anything we should know? <small>(optional)</small></label>
                    <textarea id="notes" name="notes" maxlength="500">{{ $val('notes') }}</textarea>
                    @if($err('notes'))<div class="error">{{ $err('notes') }}</div>@endif
                </div>
            </div>

            <button type="submit">Request appointment</button>
            <p class="note">The clinic will call or text you to confirm the exact time.</p>
        </form>
    @endif

    <footer>Online booking by Nexus App</footer>
</div>
</body>
</html>
