{{-- Zwischenseite für Links aus Telegram (28.11.2026). Telegram öffnet Links
     in seinem eigenen Browser (SFSafariViewController), und dort greifen
     Universal Links nie. Ein eigenes Schema (zone3://) dagegen schon: iOS
     fragt „In Zone3 öffnen?“. In der App selbst (Capacitor-Brücke) und in
     der Homescreen-App geht es ohne Halt weiter. Bewusst ohne Vite. --}}
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f5f1ea" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0b0b12" media="(prefers-color-scheme: dark)">
    <meta name="robots" content="noindex">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <title>{{ $title }} · Zone3</title>
    <script>
        (function () {
            var standalone = window.navigator.standalone === true
                || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
            if (window.Capacitor || standalone) {
                window.location.replace(@json($web));
            }
        })();
    </script>
    <style>
        :root { --bg:#f5f1ea; --card:#fff; --ink:#0b0b12; --ink3:#6a6662; --accent:#ff7a1a; --on:#0b0b12; --fill:#ece7de; }
        @media (prefers-color-scheme: dark) { :root { --bg:#0b0b12; --card:#1c1c26; --ink:#fff; --ink3:#9494a0; --accent:#ff7a1a; --on:#0b0b12; --fill:#2a2a35; } }
        * { box-sizing:border-box; }
        html, body { margin:0; height:100%; background:var(--bg); color:var(--ink);
            font-family: -apple-system, BlinkMacSystemFont, "Inter", "Segoe UI", sans-serif; -webkit-text-size-adjust:100%; }
        main { min-height:100%; display:flex; align-items:center; justify-content:center;
            padding: max(24px, env(safe-area-inset-top)) 16px max(24px, env(safe-area-inset-bottom)); }
        .card { width:100%; max-width:400px; background:var(--card); border-radius:20px; padding:32px 24px; text-align:center; }
        h1 { margin:0; font-size:28px; line-height:34px; font-weight:800; letter-spacing:-0.03em; }
        p { margin:10px 0 0; font-size:17px; line-height:1.4; color:var(--ink3); }
        a.btn { display:block; margin-top:24px; padding:14px 16px; border-radius:14px; background:var(--accent); color:var(--on);
            font-size:17px; font-weight:600; text-decoration:none; -webkit-tap-highlight-color:transparent;
            -webkit-user-select:none; user-select:none; -webkit-touch-callout:none; }
        a.btn.plain { margin-top:10px; background:var(--fill); color:var(--ink); }
        a.btn:active { opacity:.8; }
        .dot { color:#0a84ff; }
        .brand { font-weight:800; font-size:20px; letter-spacing:-0.03em; margin-bottom:20px; }
    </style>
</head>
<body>
<main>
    <div class="card">
        <div class="brand">Zone3<span class="dot">.</span></div>
        <h1>{{ $title }}</h1>
        <p>Öffne Zone3 in der App. Ohne App geht es auch im Browser weiter.</p>
        <a class="btn" href="{{ $app }}">In der Zone3-App öffnen</a>
        <a class="btn plain" href="{{ $web }}">Im Browser weiter</a>
    </div>
</main>
</body>
</html>
