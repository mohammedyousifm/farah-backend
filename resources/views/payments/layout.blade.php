<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <title>@yield('title') | فرة</title>
    <link rel="icon" href="{{ asset('images/favicon.png') }}">
    <style>
        @font-face { font-family: "Cairo"; font-weight: 400; font-display: swap; src: url("{{ asset('fonts/cairo/cairo-400.woff2') }}") format("woff2"); }
        @font-face { font-family: "Cairo"; font-weight: 700; font-display: swap; src: url("{{ asset('fonts/cairo/cairo-700.woff2') }}") format("woff2"); }
        @font-face { font-family: "Cairo"; font-weight: 400; font-display: swap; src: url("{{ asset('fonts/cairo/cairo-latin-400.woff2') }}") format("woff2"); unicode-range: U+0000-00FF, U+2000-206F; }
        @font-face { font-family: "Cairo"; font-weight: 700; font-display: swap; src: url("{{ asset('fonts/cairo/cairo-latin-700.woff2') }}") format("woff2"); unicode-range: U+0000-00FF, U+2000-206F; }
        :root { --brand: #9a17b5; --brand-dark: #7f1494; --ok: #047857; --ok-soft: #ecfdf5; --bad: #be123c; --bad-soft: #fff1f2; --ink: #18181b; --muted: #5f5f6b; --line: #e7e7ec; --bg: #f7f7f9; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: "Cairo", "Segoe UI", Tahoma, system-ui, sans-serif; font-size: 16px; line-height: 1.7; background: var(--bg); color: var(--ink); min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 24px; padding: 32px 16px; }
        .brand { display: flex; align-items: center; gap: 10px; font-size: 24px; font-weight: 700; line-height: 1; }
        .brand img { height: 40px; width: auto; }
        .card { width: 100%; max-width: 440px; background: #fff; border: 1px solid var(--line); border-radius: 20px; padding: 32px 28px 28px; }
        .center { text-align: center; }
        .sandbox { display: inline-block; background: #fef3c7; color: #854d0e; border-radius: 999px; padding: 2px 14px; font-size: 13px; font-weight: 700; margin-bottom: 20px; }
        h1 { font-size: 22px; line-height: 1.4; margin: 0 0 6px; }
        .muted { color: var(--muted); font-size: 15px; margin: 0; }
        .amount { font-size: 36px; font-weight: 700; line-height: 1.3; margin: 18px 0 0; }
        .amount small { font-size: 17px; color: var(--muted); font-weight: 400; }
        .icon { width: 72px; height: 72px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 18px; }
        .icon svg { width: 34px; height: 34px; }
        .icon.ok { background: var(--ok-soft); color: var(--ok); } .icon.bad { background: var(--bad-soft); color: var(--bad); }
        .lines { list-style: none; padding: 0; margin: 20px 0 0; border-top: 1px solid var(--line); text-align: start; }
        .lines li { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; padding: 12px 0; border-bottom: 1px solid var(--line); font-size: 15px; }
        .lines li > span:first-child { color: var(--muted); }
        .btn { display: block; width: 100%; border: 1px solid transparent; border-radius: 12px; padding: 12px 16px; font: inherit; font-weight: 700; cursor: pointer; text-align: center; text-decoration: none; margin-top: 24px; }
        .btn + .btn, .btn + .muted { margin-top: 12px; }
        .btn:focus-visible { outline: 3px solid #e29cf0; outline-offset: 2px; }
        .btn-pay, .btn-app { background: var(--brand); color: #fff; }
        .btn-pay:hover, .btn-app:hover { background: var(--brand-dark); }
        .btn-fail { background: #fff; color: var(--bad); border-color: #fecdd3; }
        .ref { margin: 20px 0 0; font-size: 12px; color: var(--muted); }
        .ref bdi { word-break: break-all; }
        @media (max-width: 420px) { .card { padding: 28px 20px 22px; } }
    </style>
</head>
<body>
    <div class="brand"><img src="{{ asset('images/logo-mark-sm.png') }}" alt="" width="30" height="40">فرة</div>
    <main class="card">
        @yield('content')
    </main>
</body>
</html>
