<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rückblick {{ $periodLabel }}</title>
<style>
  body { margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
  .wrapper { width: 100%; background-color: #f1f5f9; padding: 32px 16px; box-sizing: border-box; }
  .card { max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 16px; overflow: hidden; box-shadow: 0 4px 24px rgba(0,0,0,0.08); }
  .header { background: #000000; padding: 28px 32px; }



  .content { padding: 32px; color: #1e293b; font-size: 15px; line-height: 1.6; }
  .content h1 { font-size: 22px; font-weight: 700; color: #0f172a; margin: 0 0 6px; }
  .sub { color: #64748b; font-size: 14px; margin: 0 0 24px; }
  .stat-table { width: 100%; border-collapse: separate; border-spacing: 8px; margin: 0 0 8px; }
  .stat { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 4px; text-align: center; }
  @media (max-width: 420px) { .wrapper { padding: 16px 8px; } .content { padding: 24px 16px; } .stat-table { border-spacing: 4px; } .stat-big { font-size: 22px; } }
  .stat-big { font-size: 26px; font-weight: 800; color: #0058B8; line-height: 1; }
  .stat-label { font-size: 12px; color: #64748b; margin-top: 6px; }
  .hl { margin: 24px 0 0; }
  .hl-row { padding: 12px 0; border-top: 1px solid #f1f5f9; display: flex; }
  .hl-emoji { font-size: 18px; width: 32px; }
  .hl-label { color: #64748b; font-size: 13px; }
  .hl-value { color: #0f172a; font-weight: 700; }
  .cta { display: inline-block; background: #0058B8; color: #ffffff !important; text-decoration: none; font-weight: 700; font-size: 15px; padding: 13px 28px; border-radius: 12px; margin: 28px 0 4px; }
  .footer { background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px 32px; }
  .footer p { font-size: 12px; color: #94a3b8; margin: 0 0 4px; line-height: 1.5; }
  .footer a { color: #0071E3; font-size: 12px; text-decoration: none; }
</style>
</head>
<body>
<div class="wrapper">
  <div class="card">
    <div class="header">
      <img src="{{ url('brand/zone3-wortmarke-weiss@2x.png') }}" width="115" height="28" alt="Zone3." style="display:block;border:0">
    </div>

    <div class="content">
      <h1>Dein Rückblick: {{ $periodLabel }}</h1>
      <p class="sub">Hi {{ $recipientName }}, der Monat ist im Kasten. Hier deine Zahlen.</p>

      @php
        $sessions = (int) ($stats['totals']['sessions'] ?? 0);
        $km       = (int) ($stats['totals']['km'] ?? 0);
        $hours    = (int) ($stats['totals']['hours'] ?? 0);
        $tiles    = [];
        if ($km > 0) { $tiles[] = [number_format($km, 0, ',', '.'), 'Kilometer']; }
        $tiles[] = [$sessions, $sessions === 1 ? 'Einheit' : 'Einheiten'];
        if ($hours > 0) { $tiles[] = [$hours, $hours === 1 ? 'Stunde' : 'Stunden']; }
      @endphp
      <table class="stat-table" role="presentation">
        <tr>
          @foreach($tiles as [$value, $label])
            <td class="stat" width="{{ intdiv(100, count($tiles)) }}%">
              <div class="stat-big">{{ $value }}</div>
              <div class="stat-label">{{ $label }}</div>
            </td>
          @endforeach
        </tr>
      </table>

      @if(!empty($stats['mix']['headline']))
        <p style="margin:16px 0 0;">{{ $stats['mix']['headline'] }}</p>
      @endif

      @if(!empty($stats['top']))
        <div class="hl">
          @foreach(array_slice($stats['top'], 0, 4) as $card)
            <div class="hl-row">
              <span><span class="hl-label">{{ $card['title'] }}:</span> <span class="hl-value" style="white-space:nowrap;">{{ trim($card['value'] . ' ' . ($card['unit'] ?? '')) }}</span>@if(!empty($card['when'])) · {{ preg_replace('/(?<!·) (?!·)/u', "\u{00A0}", $card['when']) }}@endif</span>
            </div>
          @endforeach
        </div>
      @endif

      <div style="text-align:center;">
        <a href="{{ $reviewUrl }}" class="cta">Vollen Rückblick ansehen →</a>
      </div>
    </div>

    <div class="footer">
      <p>Du erhältst diese E-Mail, weil dein Monatsrückblick aktiviert ist.</p>
      <p><a href="{{ $settingsUrl }}">Monatsrückblick in den Einstellungen deaktivieren</a></p>
      <p>Zone3 · Dein KI-Coach</p>
    </div>
  </div>
</div>
</body>
</html>
