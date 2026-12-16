@extends('site.layout')

@php
    $icon = function (?string $name, string $class = 'ico') {
        try {
            return svg('heroicon-o-'.($name ?: 'sparkles'), $class)->toHtml();
        } catch (\Throwable $e) {
            return svg('heroicon-o-sparkles', $class)->toHtml();
        }
    };
    $loginUrl = url('/provider/login');
    $registerUrl = url('/provider/register');
    $faqItems = __('landing.faq.items');
    $faqJson = [
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => array_map(fn ($item) => [
            '@type' => 'Question',
            'name' => $item['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
        ], $faqItems),
    ];
    $statIcons = ['providers' => 'building-storefront', 'venues' => 'calendar-days', 'sectors' => 'squares-2x2', 'cities' => 'map-pin'];

    // Activity types use their own icon keys (Sector.icon), drawn inline; anything else falls back to a heroicon.
    $activityIcons = [
        'billiards' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3.5"/><path d="M11 9.2h2M11 10.8h2"/>',
        'bowling' => '<circle cx="12" cy="12" r="9"/><circle cx="9.5" cy="8.5" r=".9" fill="currentColor"/><circle cx="13" cy="7.5" r=".9" fill="currentColor"/><circle cx="12.5" cy="11" r=".9" fill="currentColor"/>',
        'gaming' => '<path d="M7 8h10a4 4 0 0 1 4 4v1.5a3.5 3.5 0 0 1-6.3 2.1L14 15h-4l-.7.6A3.5 3.5 0 0 1 3 13.5V12a4 4 0 0 1 4-4Z"/><path d="M7.5 10.5v3M6 12h3"/><circle cx="16" cy="11" r=".9" fill="currentColor"/><circle cx="18" cy="13" r=".9" fill="currentColor"/>',
        'go-kart' => '<path d="M5 21V4"/><path d="M5 4h13l-2.5 4L18 12H5"/><path d="M9.5 4v8M14 4v8M5 8h10.5"/>',
        'shooting' => '<circle cx="12" cy="12" r="7"/><circle cx="12" cy="12" r="2.5"/><path d="M12 2.5V6M12 18v3.5M2.5 12H6M18 12h3.5"/>',
        'table-tennis' => '<circle cx="10" cy="9.5" r="6"/><path d="m14.2 13.8 5.3 5.3"/><path d="M5.6 13.6c2.6.6 6.3-.4 8.6-3.9"/><circle cx="19" cy="5.5" r="1.5"/>',
        'darts' => '<circle cx="11" cy="13" r="8"/><circle cx="11" cy="13" r="4"/><path d="m11 13 8.5-8.5M16.5 4.5h3v3"/>',
        'courts' => '<rect x="3" y="5" width="18" height="14" rx="1.5"/><path d="M12 5v14M3 9.5h3v5H3M21 9.5h-3v5h3"/><circle cx="12" cy="12" r="2.2"/>',
        'experiences' => '<circle cx="8" cy="12" r="4"/><path d="M12 12h9M17.5 12v3M20.5 12v2"/>',
        // two playing cards, one behind the other (baloot, jakaroo and the other sitting-room games)
        'majlis-games' => '<rect x="4" y="6.5" width="10" height="13" rx="1.6" transform="rotate(-10 9 13)"/><rect x="10" y="4.5" width="10" height="13" rx="1.6" transform="rotate(8 15 11)"/><path d="M15 9.2l1.4 1.8-1.4 1.8-1.4-1.8z"/>',
    ];
    $sectorIcon = fn (?string $key) => isset($activityIcons[$key])
        ? '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$activityIcons[$key].'</svg>'
        : $icon($key);

    // The app tour: real dark-mode screens, from the welcome pages to the booking code.
    $tour = ['welcome-1', 'welcome-2', 'welcome-3', 'sign-in', 'verify', 'home', 'explore', 'venue', 'activities', 'choose-time', 'payment', 'paid', 'booking-qr'];
@endphp

@push('head')
    <script type="application/ld+json">{!! json_encode($faqJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endpush

@section('styles')
/* Hero */
.hero { position: relative; overflow: hidden; padding: 3.5rem 0; }
.hero::before { content: ""; position: absolute; inset: 0; pointer-events: none; background: radial-gradient(44rem 30rem at 22% 50%, rgba(123,47,247,.22), transparent 65%); }
.hero-grid { position: relative; display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, .85fr); gap: 2.5rem; align-items: center; }
.hero-grid > .phone { justify-self: center; }
/* A soft violet disc behind the phone. */
.hero-grid::after { content: ""; position: absolute; z-index: 0; inset-inline-end: 4%; top: 50%; width: 30rem; height: 30rem; max-width: 45%; transform: translateY(-40%); border-radius: 50%; pointer-events: none; background: radial-gradient(circle at 50% 35%, rgba(168,85,247,.38), rgba(123,47,247,.12) 55%, transparent 70%); }
.hero-grid > * { position: relative; z-index: 1; }
.hero-badge { padding: .5rem 1.1rem; font-size: .95rem; color: var(--text); border-color: rgba(168,85,247,.55); background: rgba(168,85,247,.12); }
.hero-badge .ico { width: 1.2rem; height: 1.2rem; color: var(--accent); }
.hero-accent { position: relative; display: inline-block; color: var(--accent); }
.hero-accent::after { content: ""; position: absolute; inset-inline: -.15em; bottom: -.12em; height: .16em; border-radius: 999px; background: linear-gradient(90deg, var(--magenta), var(--purple)); transform: rotate(-2deg); }
.cta-row .btn { padding: .95rem 1.7rem; font-size: 1.05rem; }
.cta-row .btn .ico { width: 1.25rem; height: 1.25rem; }
.hero h1 { text-wrap: balance; font-size: clamp(2rem, 5vw, 3.5rem); line-height: 1.2; margin: 1.1rem 0 1rem; font-weight: 700; letter-spacing: -.01em; }
.hero p.lead { font-size: 1.12rem; color: var(--muted); max-width: 36rem; margin: 0 0 2rem; }
.cta-row { display: flex; flex-wrap: wrap; gap: .75rem; }
.stores-label { margin: 2rem 0 0; font-size: .9rem; color: var(--muted); }
.stores { display: flex; flex-wrap: wrap; gap: 1rem .75rem; margin-top: 1rem; }
.store { display: inline-flex; align-items: center; gap: .7rem; padding: .6rem 1.1rem; border-radius: .9rem; background: rgba(255,255,255,.05); border: 1px solid var(--line); min-width: 11rem; position: relative; cursor: default; }
.store > svg { width: 1.7rem; height: 1.7rem; flex-shrink: 0; opacity: .85; }
.store.is-live { cursor: pointer; color: inherit; text-decoration: none; }
.store.is-live > svg { opacity: 1; }
.store.is-live:hover, .store.is-live:focus-visible { border-color: var(--accent); }
.store small { display: block; font-size: .75rem; color: var(--muted); line-height: 1.1; }
.store b { display: block; font-size: 1.05rem; line-height: 1.2; }
.store .soon { position: absolute; top: -.7rem; inset-inline-end: -.4rem; font-size: .75rem; font-weight: 700; padding: .1rem .55rem; border-radius: 999px; background: #6d28d9; color: #fff; }
.phone { position: relative; height: min(calc(100svh - 9rem), 40rem); aspect-ratio: 9 / 20; border-radius: 2.6rem; border: 7px solid #2a2833; background: #000; box-shadow: 0 30px 60px -20px rgba(0,0,0,.7); overflow: hidden; }
.phone img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0; transition: opacity .5s ease; }
.phone img.is-on { opacity: 1; }

/* Stats strip */
.stats { padding: 0 0 4.5rem; }
.stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(8.5rem, 1fr)); gap: 1px; margin: 0; border-radius: var(--radius); overflow: hidden; border: 1px solid var(--line); background: var(--line); }
.stat { display: flex; flex-direction: column-reverse; align-items: center; justify-content: center; gap: .15rem; padding: 1.5rem 1rem; background: var(--bg-2); text-align: center; }
.stat dd { margin: 0; font-size: clamp(1.8rem, 4vw, 2.4rem); font-weight: 700; line-height: 1.1; }
.stat dt { color: var(--muted); font-size: .92rem; display: inline-flex; align-items: center; gap: .4rem; }
.stat dt .ico { width: 1.1rem; height: 1.1rem; color: var(--accent); }

/* Sections */
section.block { padding: 5rem 0; }
section.block:nth-of-type(odd) { background: var(--bg-2); }
.sec-head { text-align: center; max-width: 42rem; margin: 0 auto 3rem; }
.sec-head h2 { font-size: clamp(1.6rem, 3.4vw, 2.5rem); line-height: 1.3; margin: 0 0 .6rem; }
.sec-head p { color: var(--muted); margin: 0; font-size: 1.05rem; }
.eyebrow { display: inline-block; margin-bottom: .6rem; font-size: .8rem; font-weight: 700; letter-spacing: .08em; }

.steps { display: grid; grid-template-columns: repeat(4, 1fr); gap: 1.5rem; margin: 0; padding: 0; list-style: none; counter-reset: step; }
.step { position: relative; text-align: center; }
/* The line that joins one step to the next (on one row only). */
.step:not(:last-child)::after { content: ""; position: absolute; top: 1.75rem; inset-inline-start: calc(50% + 2.4rem); width: calc(100% - 3.3rem); height: 2px; background: var(--line); }
.step-mark { position: relative; width: 3.5rem; height: 3.5rem; margin: 0 auto 1rem; border-radius: 50%; display: grid; place-items: center; color: var(--accent); background: rgba(168,85,247,.12); border: 1px solid rgba(168,85,247,.35); }
.step-num { position: absolute; top: -.35rem; inset-inline-start: -.35rem; width: 1.5rem; height: 1.5rem; border-radius: 50%; display: grid; place-items: center; font-size: .8rem; font-weight: 700; color: #fff; background: #6d28d9; }
.step-icon { display: grid; }
.step h3 { margin: 0 0 .3rem; font-size: 1.08rem; }
.step p { margin: 0 auto; max-width: 15rem; color: var(--muted); font-size: .94rem; }

.features { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1.1rem; }
/* A surface that reads as a card on the dark page: a lighter fill, a visible edge, and a lift on hover. */
.feature { padding: 1.6rem; border-radius: var(--radius); background: rgba(255,255,255,.055); border: 1px solid rgba(255,255,255,.13); transition: border-color .2s, transform .2s, background .2s; }
.feature:hover { border-color: rgba(168,85,247,.55); background: rgba(255,255,255,.075); transform: translateY(-2px); }
.feature-icon { width: 2.9rem; height: 2.9rem; margin-bottom: 1rem; border-radius: .9rem; display: grid; place-items: center; color: var(--accent); background: rgba(168,85,247,.14); }
.feature h3 { margin: 0 0 .35rem; font-size: 1.1rem; }
.feature p { margin: 0; color: var(--muted); font-size: .95rem; line-height: 1.7; }

.sectors { display: grid; grid-template-columns: repeat(5, 1fr); gap: 1rem; }
/* One shape for every activity: 4:3, the name at the bottom. With a photo the name sits on a dark fade over it. */
.sector { position: relative; aspect-ratio: 4 / 3; overflow: hidden; border-radius: var(--radius); border: 1px solid rgba(255,255,255,.13); background: rgba(255,255,255,.055); display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .7rem; text-align: center; padding: 1rem; transition: border-color .2s, transform .2s; }
.sector:hover { border-color: rgba(168,85,247,.55); transform: translateY(-2px); }
.sector-icon { flex-shrink: 0; width: 3.4rem; height: 3.4rem; border-radius: 50%; display: grid; place-items: center; color: var(--accent); background: rgba(168,85,247,.14); }
.sector-icon .ico { width: 1.8rem; height: 1.8rem; }
.sector h3 { margin: 0; font-size: 1.08rem; }
.sector .count { color: var(--muted); font-size: .82rem; margin-top: .1rem; }
.sector.has-photo { padding: 0; justify-content: flex-end; align-items: stretch; }
.sector.has-photo img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
.sector.has-photo .sector-label { position: relative; padding: 2.2rem 1rem .85rem; text-align: start; background: linear-gradient(to top, rgba(8,6,14,.92), rgba(8,6,14,.55) 55%, transparent); }
.sector.has-photo h3 { color: #fff; }
.sector.has-photo .count { color: rgba(255,255,255,.82); }

.plans { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr)); gap: 1.1rem; align-items: stretch; max-width: 62rem; margin-inline: auto; }
/* Same rows in every card (name, price, one line of what it is, the features, the button), so plans compare across. */
.plan { display: flex; flex-direction: column; padding: 1.7rem; border-radius: var(--radius); background: rgba(255,255,255,.055); border: 1px solid rgba(255,255,255,.13); transition: border-color .2s, transform .2s; }
.plan:hover { border-color: rgba(168,85,247,.55); transform: translateY(-2px); }
.plan h3 { margin: 0 0 .7rem; font-size: 1.2rem; }
.plan-price { display: flex; align-items: baseline; gap: .45rem; min-height: 3.2rem; margin-bottom: .5rem; }
.plan-price b { font-size: 2.5rem; font-weight: 800; line-height: 1; }
.plan-unit { font-size: 1rem; font-weight: 600; }
.plan-price small { font-size: .9rem; font-weight: 400; color: var(--muted); }
.plan-desc { margin: 0 0 1.1rem; padding-bottom: 1.1rem; border-bottom: 1px solid var(--line); color: var(--muted); font-size: .93rem; min-height: 4.4rem; }
.plan ul { list-style: none; padding: 0; margin: 0 0 1.5rem; display: grid; gap: .6rem; font-size: .94rem; }
.plan li { display: flex; gap: .5rem; align-items: flex-start; }
.plan li .ico { width: 1.15rem; height: 1.15rem; flex-shrink: 0; margin-top: .2rem; color: var(--accent); }
.plan li.is-off { color: #8f8f99; }
.plan li.is-off .ico { color: #6f6f7a; }
.plan li small { color: var(--muted); }
.plan .btn { margin-top: auto; justify-content: center; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; }
.plans-note { text-align: center; color: var(--muted); font-size: .9rem; margin: 1.5rem 0 0; }

.faq { max-width: 50rem; margin: 0 auto; display: grid; gap: .9rem; }
.faq details { border: 1px solid var(--line); border-radius: 1rem; background: var(--card); transition: border-color .2s; }
.faq summary { cursor: pointer; list-style: none; padding: 1.1rem 1.25rem; font-weight: 600; display: flex; justify-content: space-between; align-items: center; gap: 1rem; border-radius: 1rem; }
.faq summary::-webkit-details-marker { display: none; }
.faq summary:hover { color: var(--accent); }
.faq summary:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; border-radius: 1rem; }
.faq details[open] { border-color: var(--accent); }
.faq summary::after { content: "+"; flex-shrink: 0; font-size: 1.4rem; line-height: 1; color: var(--accent); transition: transform .2s; }
.faq details[open] summary::after { transform: rotate(45deg); }
.faq details p { margin: 0; padding: 0 1.25rem 1.3rem; color: var(--muted); line-height: 1.85; }
.faq-more { text-align: center; margin: 1.75rem 0 0; color: var(--muted); }
.faq-more a { color: var(--text); border-bottom: 1px solid var(--accent); }
.faq-more a:hover { color: var(--accent); }

.final { text-align: center; padding: 4rem 1.5rem; border-radius: 2rem; background: var(--brand-soft); border: 1px solid var(--line); }
.final h2 { font-size: clamp(1.6rem, 3.4vw, 2.5rem); margin: 0 0 .5rem; line-height: 1.3; }
.final p { color: var(--text); opacity: .85; margin: 0 0 1.8rem; }
.final .cta-row { justify-content: center; }

@media (max-width: 1024px) {
    .steps { grid-template-columns: repeat(2, 1fr); row-gap: 2.2rem; }
    .sectors { grid-template-columns: repeat(3, 1fr); }
    .step:not(:last-child)::after { display: none; }
    .features { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 820px) {
    .hero-grid { grid-template-columns: minmax(0, 1fr); gap: 2.5rem; }
    .hero-grid::after { display: none; }
    .phone { height: auto; width: min(17rem, 100%); justify-self: center; }
    section.block { padding: 4rem 0; }
}
@media (max-width: 600px) {
    .steps, .features { grid-template-columns: 1fr; }
    .sectors { grid-template-columns: repeat(2, 1fr); gap: .75rem; }
    .sector h3 { font-size: 1rem; }
    .sector { gap: .45rem; padding: .7rem; }
    .sector-icon { width: 2.7rem; height: 2.7rem; }
    .sector-icon .ico { width: 1.45rem; height: 1.45rem; }
    .cta-row .btn { width: 100%; }
    .store { min-width: 0; flex: 1 1 10rem; }
    .final { padding: 3rem 1.1rem; }
}
@endsection

@section('content')
    <section class="hero" id="app" aria-labelledby="hero-title">
        <div class="wrap hero-grid">
            <div>
                <span class="badge hero-badge">{!! $icon('calendar-days') !!}{{ __('landing.hero.badge') }}</span>
                {{-- The last word of the headline carries the brand colour and a drawn underline. --}}
                <h1 id="hero-title">{!! str_replace(e(__('landing.app.title_accent')), '<span class="hero-accent">'.e(__('landing.app.title_accent')).'</span>', e(__('landing.app.title'))) !!}</h1>
                <p class="lead">{{ __('landing.app.subtitle') }}</p>
                <div class="cta-row">
                    <a class="btn btn-primary" href="{{ $registerUrl }}">{!! $icon('plus') !!}{{ __('landing.hero.cta_join') }}</a>
                    <a class="btn btn-ghost" href="#features">{!! $icon('play') !!}{{ __('landing.hero.cta_how') }}</a>
                </div>
                    {{-- Google Play is live. The App Store is not a link until Apple publishes the app. --}}
                    <p class="stores-label">{{ __('landing.app.stores_label') }}</p>
                    <div class="stores">
                        <div class="store">
                            <span class="soon">{{ __('landing.app.soon') }}</span>
                            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16.37 12.5c-.02-2.3 1.88-3.4 1.96-3.46-1.07-1.56-2.73-1.78-3.32-1.8-1.41-.14-2.76.83-3.47.83-.72 0-1.82-.81-3-.79-1.54.02-2.96.9-3.76 2.28-1.6 2.78-.41 6.9 1.15 9.16.76 1.1 1.67 2.34 2.86 2.3 1.15-.05 1.58-.74 2.97-.74 1.38 0 1.77.74 2.98.72 1.23-.02 2.01-1.12 2.76-2.23.87-1.28 1.23-2.51 1.25-2.58-.03-.01-2.4-.92-2.42-3.66ZM14.1 5.73c.63-.77 1.06-1.83.94-2.9-.91.04-2.01.61-2.66 1.37-.58.67-1.1 1.76-.96 2.8 1.02.08 2.05-.52 2.68-1.27Z"/></svg>
                            <span><small>{{ __('landing.app.download_on') }}</small><b class="ltr">{{ __('landing.app.app_store') }}</b></span>
                        </div>
                        <a class="store is-live" href="https://play.google.com/store/apps/details?id={{ config('farah.stores.android_id') }}" target="_blank" rel="noopener">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="#34A853" d="M3.6 2.2 13.4 12l-9.8 9.8c-.35-.2-.6-.6-.6-1.1V3.3c0-.5.25-.9.6-1.1Z"/><path fill="#FBBC04" d="m16.8 8.6-3.4 3.4 3.4 3.4 3.9-2.2c.8-.45.8-1.6 0-2.05l-3.9-2.55Z"/><path fill="#EA4335" d="M13.4 12 3.6 21.8c.35.2.8.2 1.2 0l12-6.4-3.4-3.4Z"/><path fill="#4285F4" d="M4.8 2.2c-.4-.2-.85-.2-1.2 0L13.4 12l3.4-3.4-12-6.4Z"/></svg>
                            <span><small>{{ __('landing.app.get_it_on') }}</small><b class="ltr">{{ __('landing.app.google_play') }}</b></span>
                        </a>
                    </div>
            </div>
            <div class="phone" id="app-tour" role="img" aria-label="{{ __('landing.app.screenshot_alt') }}">
                {{-- Only the first screen loads with the page; the others are fetched after it (see the script below). --}}
                @foreach ($tour as $frame)
                    @if ($loop->first)
                        <img src="{{ asset('images/app-dark/'.$frame.'.webp') }}" alt="" width="540" height="1200" fetchpriority="high" class="is-on">
                    @else
                        <img data-src="{{ asset('images/app-dark/'.$frame.'.webp') }}" alt="" width="540" height="1200" decoding="async">
                    @endif
                @endforeach
            </div>
        </div>
    </section>

    @if (! empty($stats))
        <section class="stats" aria-label="{{ __('landing.stats.label') }}">
            <div class="wrap">
                <dl class="stats-grid">
                    @foreach ($stats as $key => $value)
                        <div class="stat">
                            <dt>{!! $icon($statIcons[$key] ?? 'sparkles') !!}{{ __('landing.stats.'.$key) }}</dt>
                            <dd class="ltr">{{ number_format($value) }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </section>
    @endif

    <section class="block" id="how" aria-labelledby="how-title">
        <div class="wrap">
            <div class="sec-head">
                <h2 id="how-title">{{ __('landing.how.title') }}</h2>
                <p>{{ __('landing.how.subtitle') }}</p>
            </div>
            <ol class="steps">
                @foreach (__('landing.how.steps') as $i => $step)
                    <li class="step">
                        <div class="step-mark" aria-hidden="true">
                            <span class="step-num">{{ $i + 1 }}</span>
                            <span class="step-icon">{!! $icon($step['icon']) !!}</span>
                        </div>
                        <h3>{{ $step['title'] }}</h3>
                        <p>{{ $step['body'] }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <section class="block" id="features" aria-labelledby="features-title">
        <div class="wrap">
            <div class="sec-head">
                <h2 id="features-title">{{ __('landing.features.title') }}</h2>
                <p>{{ __('landing.features.subtitle') }}</p>
            </div>
            <div class="features">
                @foreach (__('landing.features.items') as $feature)
                    <div class="feature">
                        <div class="feature-icon">{!! $icon($feature['icon']) !!}</div>
                        <h3>{{ $feature['title'] }}</h3>
                        <p>{{ $feature['body'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <section class="block" id="sectors" aria-labelledby="sectors-title">
        <div class="wrap">
            <div class="sec-head">
                <h2 id="sectors-title">{{ __('landing.sectors.title') }}</h2>
                <p>{{ __('landing.sectors.subtitle') }}</p>
            </div>
            @if ($sectors->isEmpty())
                <p class="sec-head">{{ __('landing.sectors.empty') }}</p>
            @else
                <div class="sectors">
                    @foreach ($sectors as $sector)
                        {{-- A photo of the activity when the admin uploaded one (Sectors → image); the drawn icon until then. --}}
                        @php $photo = \App\Support\Thumb::url($sector->image); @endphp
                        <div @class(['sector', 'has-photo' => $photo])>
                            @if ($photo)
                                <img src="{{ $photo }}" alt="{{ $sector->tr('name') }}" width="720" height="540" loading="lazy" decoding="async">
                            @else
                                <div class="sector-icon" aria-hidden="true">{!! $sectorIcon($sector->icon) !!}</div>
                            @endif
                            <div class="sector-label">
                                <h3>{{ $sector->tr('name') }}</h3>
                                @if ($sector->categories->isNotEmpty())
                                    <div class="count">{{ trans_choice('landing.sectors.categories', $sector->categories->count(), ['count' => $sector->categories->count()]) }}</div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    {{-- Plans for store owners. Everyone starts free; a paid plan picked here is asked for once the account exists. --}}
    @if ($plans->isNotEmpty())
        <section class="block" id="plans" aria-labelledby="plans-title">
            <div class="wrap">
                <div class="sec-head">
                    <h2 id="plans-title">{{ __('landing.plans.title') }}</h2>
                    <p>{{ __('landing.plans.subtitle') }}</p>
                </div>
                @php
                    // Every feature any plan offers, in the order of the fullest plan: each card lists them all and
                    // marks what it includes, so the difference between two plans is read across, not worked out.
                    $key = fn ($item) => $item->feature instanceof \BackedEnum ? $item->feature->value : (string) $item->feature;
                    $allFeatures = $plans->sortByDesc(fn ($p) => $p->items->count())->flatMap(fn ($p) => $p->items)
                        ->unique(fn ($item) => $key($item))->values();
                @endphp
                <div class="plans">
                    @foreach ($plans as $plan)
                        @php $own = $plan->items->keyBy(fn ($item) => $key($item)); @endphp
                        <div @class(['plan', 'is-free' => $plan->is_free])>
                            <h3>{{ $plan->tr('name') }}</h3>
                            <div class="plan-price">
                                @if ($plan->is_free)
                                    <b>{{ __('landing.plans.free') }}</b>
                                @else
                                    <b><span class="ltr">{{ number_format($plan->price) }}</span></b>
                                    <span class="plan-unit">{{ __('landing.plans.currency') }} <small>/ {{ __('landing.plans.days', ['days' => $plan->duration_days]) }}</small></span>
                                @endif
                            </div>
                            <p class="plan-desc">{{ $plan->tr('description') }}</p>
                            <ul>
                                @foreach ($allFeatures as $feature)
                                    @php $item = $own->get($key($feature)); @endphp
                                    <li @class(['is-off' => ! $item])>
                                        {!! $icon($item ? 'check-circle' : 'minus-circle') !!}
                                        <span>
                                            @unless ($item)<span class="sr-only">{{ __('landing.plans.not_included') }}: </span>@endunless
                                            {{ $feature->feature->getLabel() }}@if ($item?->value) ({{ __('landing.plans.up_to', ['count' => $item->value]) }})@endif
                                            @if ($item && ! $plan->is_free && $item->days && $item->days < $plan->duration_days)
                                                <small>· {{ __('landing.plans.days', ['days' => $item->days]) }}</small>
                                            @endif
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                            <a @class(['btn', 'btn-primary' => ! $plan->is_free, 'btn-ghost' => $plan->is_free]) href="{{ $registerUrl }}?plan={{ $plan->id }}">
                                {{ $plan->is_free ? __('landing.plans.start_free') : __('landing.plans.choose') }}
                            </a>
                        </div>
                    @endforeach
                </div>
                <p class="plans-note">{{ __('landing.plans.note') }}</p>
            </div>
        </section>
    @endif

    <section class="block" id="faq" aria-labelledby="faq-title">
        <div class="wrap">
            <div class="sec-head"><h2 id="faq-title">{{ __('landing.faq.title') }}</h2></div>
            <div class="faq">
                @foreach ($faqItems as $i => $item)
                    <details name="faq">
                        <summary>{{ $item['q'] }}</summary>
                        <p>{{ $item['a'] }}</p>
                    </details>
                @endforeach
            </div>
            <p class="faq-more">{{ __('site.page.help_title') }} <a href="{{ route('site.contact') }}">{{ __('site.nav.contact') }}</a></p>
        </div>
    </section>

    <section class="block" aria-labelledby="cta-title">
        <div class="wrap">
            <div class="final">
                <h2 id="cta-title">{{ __('landing.cta.title') }}</h2>
                <p>{{ __('landing.cta.subtitle') }}</p>
                <div class="cta-row">
                    {{-- One action here: signing in is in the bar above and in the footer below. --}}
                    <a class="btn btn-primary" href="{{ $registerUrl }}">{{ __('landing.hero.cta_join') }}</a>
                </div>
            </div>
        </div>
    </section>
    {{-- Plays the app tour in the hero; it stops while the phone is off screen. --}}
    <script nonce="{{ Vite::cspNonce() }}">
        (() => {
            const tour = document.getElementById('app-tour');
            if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
            const frames = [...tour.querySelectorAll('img')];
            let current = 0, timer = null;
            // The other screens download once the page has finished loading, so they never hold up the first view.
            const fetchFrames = () => frames.forEach((img) => { if (img.dataset.src) { img.src = img.dataset.src; delete img.dataset.src; } });
            document.readyState === 'complete' ? fetchFrames() : addEventListener('load', fetchFrames, { once: true });
            new IntersectionObserver(([entry]) => {
                clearInterval(timer);
                if (!entry.isIntersecting) return;
                timer = setInterval(() => {
                    const next = (current + 1) % frames.length;
                    if (!frames[next].complete || frames[next].dataset.src) return; // wait until it has arrived
                    frames[current].classList.remove('is-on');
                    current = next;
                    frames[current].classList.add('is-on');
                }, 2600);
            }, { threshold: .4 }).observe(tour);
        })();
    </script>
@endsection
