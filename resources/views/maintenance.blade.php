<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0b0b12">
<meta name="robots" content="noindex">
<title>Zone3 · Wartung</title>
{{-- Ohne Vite und ohne app.css: während der Wartung kann genau das fehlen. --}}
<style>
*{box-sizing:border-box;margin:0;padding:0}
html,body{background:#0b0b12;color:#f5f1ea}
body{font-family:Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;min-height:100vh;min-height:100dvh;display:flex;justify-content:center;padding:calc(env(safe-area-inset-top) + 48px) 24px calc(env(safe-area-inset-bottom) + 32px);-webkit-text-size-adjust:100%}
main{width:100%;max-width:380px;display:flex;flex-direction:column;align-items:center;text-align:center}
.track{position:relative;width:200px;height:120px;border-radius:60px;border:6px solid #2a2a36;margin-top:12px}
.track b{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:40px;font-weight:900}
.dot{position:absolute;width:16px;height:16px;border-radius:8px;background:#0a84ff;box-shadow:0 0 18px #0a84ff;top:-11px;left:92px;offset-path:inset(-3px round 63px);animation:run 3.2s linear infinite}
@keyframes run{from{offset-distance:0%}to{offset-distance:100%}}
@media (prefers-reduced-motion:reduce){.dot{animation:none}}
.when{margin-top:34px;font-size:13px;font-weight:900;letter-spacing:.08em;text-transform:uppercase;color:#ffc21a}
h1{font-size:38px;font-weight:900;letter-spacing:-.035em;line-height:1.02;margin-top:8px}
p.lead{font-size:16px;line-height:1.4;color:#b9b6c6;margin-top:12px}
.note{margin-top:10px;font-size:15px;line-height:1.4;color:#f5f1ea}
.card{align-self:stretch;margin-top:22px;background:#1c1c26;border-radius:20px;padding:14px 16px;text-align:left;display:flex;flex-direction:column;gap:8px}
.card small{font-size:12px;font-weight:800;color:#9a97a8}
.card div{font-size:15px;font-weight:600}
.btn{align-self:stretch;margin-top:16px;height:52px;border-radius:26px;background:#ff7a1a;color:#0b0b12;font-size:16px;font-weight:900;display:flex;align-items:center;justify-content:center;text-decoration:none;-webkit-tap-highlight-color:transparent}
.btn:active{opacity:.85}
.foot{font-size:13px;color:#9a97a8;margin-top:14px}
[hidden]{display:none!important}
</style>
</head>
<body>
<main>
  <div class="track" aria-hidden="true"><span class="dot"></span><b>3</b></div>
  <div class="when">Wartung{{ ($state['line'] ?? '') !== '' ? ' · ' . $state['line'] : '' }}</div>
  <h1>Wir schrauben kurz.</h1>
  <p class="lead">Zone3 bekommt gerade ein Update. Deine Uhr zeichnet ganz normal auf, der Lauf kommt danach an.</p>
  @if (! empty($state['text']))
    <p class="note">{{ $state['text'] }}</p>
  @endif
  <div class="card" id="saved" hidden>
    <small>Geht trotzdem</small>
    <div>✓&nbsp; Heute und Plan, gespeicherter Stand</div>
    <div>✓&nbsp; Tagesform eintragen</div>
    <div>✓&nbsp; Kraft abhaken</div>
  </div>
  <a class="btn" id="open" href="/dashboard?stand=gespeichert" hidden>Gespeicherten Stand öffnen</a>
  <div class="foot">Wir prüfen jede Minute, ob es weitergeht.</div>
</main>
<script>
(function () {
  // Den Knopf gibt es nur, wenn dieses Gerät Heute schon einmal geladen hat.
  if ('caches' in window && navigator.serviceWorker && navigator.serviceWorker.controller) {
    caches.match('/dashboard').then(function (hit) {
      if (hit) { document.getElementById('saved').hidden = false; document.getElementById('open').hidden = false; }
    }).catch(function () {});
  }
  function check() {
    fetch('/wartung/status', { headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (s) { if (!s.active) location.replace('/dashboard'); })
      .catch(function () {});
  }
  setInterval(check, 60000);
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') check(); });
})();
</script>
</body>
</html>
