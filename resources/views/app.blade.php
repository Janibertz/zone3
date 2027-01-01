<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        {{-- Zoom bleibt erlaubt. Hier stand `maximum-scale=1, user-scalable=no`
             mit der Begruendung „Zone3 ist eine App, keine Webseite" — und mit
             dem Zusatz, iOS ignoriere es ohnehin. Der Zusatz stimmt: iOS Safari
             missachtet beides seit iOS 10 absichtlich, damit Pinch-Zoom als
             Bedienhilfe erhalten bleibt. Android Chrome haelt sich daran.
             Unterm Strich hatte die Zeile auf der Hauptplattform keine Wirkung
             und auf der anderen nur die, jemandem das Vergroessern zu verbieten.

             Die Ursache des Zoom-Sprungs ist unabhaengig davon behoben: Felder
             haben unter 640px 16px (.z-input und die Regel in app.css).

             `interactive-widget=resizes-content` laesst die Android-Tastatur den
             Layout-Viewport verkleinern, so wie iOS es ohnehin tut — sonst
             liegt ein unten angeheftetes Eingabefeld hinter der Tastatur. --}}
        {{-- Startseite am iPhone (Jan, 01.01.2027: „Ich möchte Zoom auf der
             Startseite weg haben“): Safari zoomte beim Tipp in das Zeitfeld des
             Rechners hinein. `maximum-scale=1` verhindert nur diesen Sprung;
             Pinch-Zoom bleibt auf iOS erlaubt (Safari missachtet die Grenze dafür).
             Nur auf der Startseite und nur für iPhone/iPad, damit Android dort
             nicht das Vergrößern verliert. --}}
        @php($iosLanding = ($page['component'] ?? null) === 'Welcome' && preg_match('/iPhone|iPad|iPod/', (string) request()->userAgent()))
        <meta name="viewport" content="width=device-width, initial-scale=1{{ $iosLanding ? ', maximum-scale=1' : '' }}, viewport-fit=cover, interactive-widget=resizes-content">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <!-- PWA -->
        {{-- Die Statusleiste nimmt ihre Farbe von hier, und sie muss die Farbe
             GANZ OBEN auf der Seite treffen — nicht die Markenfarbe. Hier
             stand das Indigo #6366f1, waehrend die Seite #f9fafb bzw. #09090e
             ist. `useDarkMode.js::apply()` korrigierte das, aber erst wenn Vue
             laeuft: beim Start vom Homescreen ist genau der erste Frame der,
             in dem man die Statusleiste ansieht, und der war indigo.

             Eine Angabe, nicht zwei nach `prefers-color-scheme`: Zone3 schaltet
             per Klasse auf <html>, eine Media-Angabe wuerde also die manuelle
             Wahl ignorieren. Den richtigen Wert setzt das Theme-Skript unten
             noch vor dem ersten Paint; `useDarkMode.js` haelt ihn danach
             synchron. Die drei Stellen muessen dieselben Farben benutzen. --}}
        <meta name="theme-color" content="#f5f1ea">

        {{-- Theme vor dem ersten Paint — muss im <head> laufen, sonst blitzt
             das falsche Thema auf. Steht bewusst HINTER dem theme-color-Tag:
             das Skript setzt es synchron mit, und ein Tag, das noch nicht
             geparst ist, findet `querySelector` nicht.
             Spiegelt Composables/useDarkMode.js — synchron halten. --}}
        <script>
            (function () {
                var theme = localStorage.getItem('zone3-theme');
                if (['system', 'light', 'dark'].indexOf(theme) === -1) {
                    var legacy = localStorage.getItem('zone3-dark-mode');
                    theme = legacy === 'true' ? 'dark' : legacy === 'false' ? 'light' : 'system';
                }
                var dark = theme === 'system'
                    ? window.matchMedia('(prefers-color-scheme: dark)').matches
                    : theme === 'dark';
                document.documentElement.classList.toggle('dark', dark);
                document.documentElement.style.colorScheme = dark ? 'dark' : 'light';

                var tag = document.querySelector('meta[name="theme-color"]');
                if (tag) tag.setAttribute('content', dark ? '#0b0b12' : '#f5f1ea');
            })();
        </script>
        {{-- Ladebild beim Start (Mockup „Zone3 Lade-Animation“, B „Bahnrunde“,
             Jan 06.12.2026). Steht vor Vue im HTML, damit vom ersten Paint an
             etwas läuft statt einer schwarzen Fläche; app.js blendet es aus,
             sobald die erste Seite steht. Erscheint erst nach 150 ms, damit ein
             schneller Start nicht flackert. Ohne Vite (eigene Kopie der
             Bewegung aus app.css), Farben wie ZoneLoader.vue. --}}
        <style>
            #boot-loader{position:fixed;inset:0;z-index:100;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:28px;background:#f5f1ea;opacity:0;animation:z3-boot-in .2s ease-out .15s forwards;transition:opacity .3s cubic-bezier(.23,1,.32,1)}
            html.dark #boot-loader{background:#0b0b12}
            #boot-loader .t{stroke:#ece7de}html.dark #boot-loader .t{stroke:#2a2a35}
            #boot-loader .a{stroke:#ff7a1a}
            #boot-loader .i{stroke:#0b0b12}html.dark #boot-loader .i{stroke:#fff}
            #boot-loader .d{fill:#0071e3}html.dark #boot-loader .d{fill:#0a84ff}
            #boot-loader .l{animation:z3-boot-lap 1.4s linear infinite}
            #boot-loader .l2{animation-delay:-.09s}
            #boot-loader p{margin:0;font:15px/1.4 "Inter Variable",-apple-system,system-ui,sans-serif;color:#6a6662}html.dark #boot-loader p{color:#9494a0}
            @keyframes z3-boot-lap{to{stroke-dashoffset:-100}}
            @keyframes z3-boot-in{to{opacity:1}}
        </style>
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="Zone3">
        {{-- Smart App Banner (Safari auf dem iPhone), nur auf der Startseite.
             Muss im ersten HTML stehen — per JS nachgereicht liest Safari ihn
             nicht. In der App selbst (WKWebView) zeigt iOS ihn nie. --}}
        @if (($page['component'] ?? null) === 'Welcome')
            <meta name="apple-itunes-app" content="app-id=6832175374">
        @endif
        <link rel="manifest" href="/manifest.json">
        <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="icon" href="/favicon.ico" sizes="48x48">

        @if (($page['component'] ?? null) === 'Share/Session' && ! empty($page['props']['og']))
            {{-- Vorschau des Links in WhatsApp, Telegram, Signal (Einheiten teilen) --}}
            <meta property="og:title" content="{{ $page['props']['og']['title'] }}">
            <meta property="og:description" content="{{ $page['props']['og']['description'] ?? 'Mit Zone3 laufen' }}">
            <meta property="og:url" content="{{ $page['props']['og']['url'] }}">
            <meta property="og:image" content="{{ $page['props']['og']['image'] }}">
            <meta property="og:site_name" content="Zone3">
            <meta property="og:type" content="website">
            <meta name="twitter:card" content="summary_large_image">
        @endif
        <title inertia>{{ config('app.name', 'Zone3') }}</title>

        <!-- Fonts -->

        <!-- Scripts -->
        @routes
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        <div id="boot-loader" role="status" aria-label="Zone3 lädt">
            <span style="position:relative;display:block;width:200px;height:120px" aria-hidden="true">
                <svg style="position:absolute;inset:0" width="200" height="120" viewBox="0 0 200 120"><rect class="t" x="6" y="6" width="188" height="108" rx="54" fill="none" stroke-width="6"/><rect class="a l l2" x="6" y="6" width="188" height="108" rx="54" pathLength="100" fill="none" stroke-opacity=".35" stroke-width="6" stroke-linecap="round" stroke-dasharray="14 86"/><rect class="a l" x="6" y="6" width="188" height="108" rx="54" pathLength="100" fill="none" stroke-width="6" stroke-linecap="round" stroke-dasharray="4 96"/></svg>
                <svg style="position:absolute;left:80px;top:35px" width="40" height="50" viewBox="25 19 50 62"><g transform="translate(50 50) scale(0.88) translate(-54.5 -50.5)"><path class="i" d="M33 22 H48 A13.5 13.5 0 0 1 48 49 A15 15 0 0 1 48 79 H34" fill="none" stroke-width="11" stroke-linecap="round" stroke-linejoin="round"/><circle class="d" cx="75" cy="78" r="6.5"/></g></svg>
            </span>
            <p>{{ ($page['component'] ?? null) === 'Dashboard' ? 'Dein Tag wird geladen' : 'Einen Moment' }}</p>
        </div>
        {{-- Notnagel: startet Vue gar nicht (Fehler im Bundle), soll das
             Ladebild die Fehlermeldung nicht für immer verdecken. --}}
        <script>setTimeout(function () { var b = document.getElementById('boot-loader'); if (b) b.remove(); }, 15000);</script>
        @inertia

        <script>
            if ('serviceWorker' in navigator) {
                window.addEventListener('load', () => {
                    navigator.serviceWorker.register('/sw.js').catch(() => {});
                });
                // When a new SW takes control (after update), reload to apply new assets
                let swRefreshing = false;
                navigator.serviceWorker.addEventListener('controllerchange', () => {
                    if (!swRefreshing) { swRefreshing = true; window.location.reload(); }
                });
            }
        </script>
    </body>
</html>
