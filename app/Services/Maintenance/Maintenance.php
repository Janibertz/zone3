<?php

namespace App\Services\Maintenance;

use App\Models\AppSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Wartung (Jan, 28.12.2026, Mockup „Zone3 Wartung und Offline“): vorher
 * ankündigen, währenddessen ein eigener Bildschirm statt eines Fehlers.
 *
 * Die eine Stelle für den Zustand. Gespeichert in `app_settings`:
 *  - `maintenance_starts_at` / `maintenance_ends_at` (ISO, App-Zeitzone)
 *  - `maintenance_text` (freiwillig, steht bei Ankündigung und Bildschirm)
 *  - `maintenance_banner_hours` (wie lange vorher der Hinweis steht)
 *  - `maintenance_telegram` ('1' = einmal per Telegram ankündigen)
 *  - `maintenance_announced` (Beginn, zu dem schon angekündigt wurde)
 *  - `maintenance_mode` ('1' = „Wartung jetzt starten“, gilt bis „beenden“)
 *
 * Aktiv ist sie, wenn ein Admin sie gestartet hat oder das Zeitfenster
 * läuft. Ein vorbeigegangenes Fenster ist einfach vorbei.
 */
class Maintenance
{
    public const CACHE_KEY = 'maintenance:settings';

    public const KEYS = [
        'maintenance_mode', 'maintenance_starts_at', 'maintenance_ends_at', 'maintenance_text',
        'maintenance_banner_hours', 'maintenance_telegram', 'maintenance_announced',
    ];

    public const DEFAULT_BANNER_HOURS = 12;

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return Cache::remember(self::CACHE_KEY, 30, function () {
            $out = array_fill_keys(self::KEYS, null);
            foreach (AppSetting::whereIn('key', self::KEYS)->get() as $row) {
                $out[$row->key] = $row->value;
            }

            return $out;
        });
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function startsAt(): ?Carbon
    {
        return $this->time('maintenance_starts_at');
    }

    public function endsAt(): ?Carbon
    {
        return $this->time('maintenance_ends_at');
    }

    public function text(): ?string
    {
        $t = trim((string) ($this->settings()['maintenance_text'] ?? ''));

        return $t === '' ? null : $t;
    }

    public function bannerHours(): int
    {
        $h = (int) ($this->settings()['maintenance_banner_hours'] ?? 0);

        return $h > 0 ? $h : self::DEFAULT_BANNER_HOURS;
    }

    public function announcesOnTelegram(): bool
    {
        return ($this->settings()['maintenance_telegram'] ?? '0') === '1';
    }

    public function startedByHand(): bool
    {
        return ($this->settings()['maintenance_mode'] ?? '0') === '1';
    }

    public function isActive(?Carbon $now = null): bool
    {
        if ($this->startedByHand()) {
            return true;
        }
        $now ??= now();
        $start = $this->startsAt();
        $end = $this->endsAt();

        return $start && $end && $now->gte($start) && $now->lt($end);
    }

    /** Die Ankündigung steht: Beginn in der Zukunft, aber innerhalb der Vorlaufzeit. */
    public function isAnnounced(?Carbon $now = null): bool
    {
        $now ??= now();
        $start = $this->startsAt();
        if ($this->isActive($now) || ! $start || $now->gte($start)) {
            return false;
        }

        return $now->gte($start->copy()->subHours($this->bannerHours()));
    }

    /**
     * Was das Frontend bekommt (geteilt als `maintenance`), oder null.
     * `id` ändert sich mit dem Zeitfenster, damit ein weggetippter Hinweis
     * bei einer neuen Wartung wieder erscheint.
     */
    public function forClient(): ?array
    {
        $phase = $this->isActive() ? 'now' : ($this->isAnnounced() ? 'soon' : null);
        if (! $phase) {
            return null;
        }

        $start = $this->startsAt();
        $end = $this->endsAt();

        return [
            'phase'     => $phase,
            'id'        => substr(sha1(($start?->toIso8601String() ?? 'hand') . '|' . ($end?->toIso8601String() ?? '')), 0, 12),
            'starts_at' => $start?->toIso8601String(),
            'ends_at'   => $end?->toIso8601String(),
            'line'      => $this->line(),
            'text'      => $this->text(),
        ];
    }

    /** „heute Nacht, 02:00 bis 02:30 Uhr“ bzw. „bis ca. 02:30 Uhr“. */
    public function line(): string
    {
        $start = $this->startsAt();
        $end = $this->endsAt();

        if ($this->isActive()) {
            return $end && $end->isFuture() ? 'bis ca. ' . $end->format('H:i') . ' Uhr' : 'gleich wieder da';
        }
        if (! $start) {
            return '';
        }

        $day = match (true) {
            $start->isToday() && $start->hour >= 18 => 'heute Abend',
            $start->isToday() => 'heute',
            $start->isTomorrow() && $start->hour < 6 => 'heute Nacht',
            $start->isTomorrow() => 'morgen',
            default => $start->locale('de')->isoFormat('dd D.M.'),
        };

        return $day . ', ' . $start->format('H:i') . ($end ? ' bis ' . $end->format('H:i') : '') . ' Uhr';
    }

    /** @param array{starts_at: ?string, ends_at: ?string, text: ?string, banner_hours: ?int, telegram: bool} $data */
    public function schedule(array $data): void
    {
        AppSetting::set('maintenance_starts_at', $data['starts_at'] ? Carbon::parse($data['starts_at'])->toIso8601String() : null);
        AppSetting::set('maintenance_ends_at', $data['ends_at'] ? Carbon::parse($data['ends_at'])->toIso8601String() : null);
        AppSetting::set('maintenance_text', $data['text'] ?? null);
        AppSetting::set('maintenance_banner_hours', (string) ($data['banner_hours'] ?? self::DEFAULT_BANNER_HOURS));
        AppSetting::set('maintenance_telegram', ! empty($data['telegram']) ? '1' : '0');
        $this->forget();
    }

    /** „Wartung jetzt starten“: gilt bis „beenden“, das Ende bleibt eine Schätzung. */
    public function startNow(?string $endsAt = null): void
    {
        AppSetting::set('maintenance_mode', '1');
        AppSetting::set('maintenance_starts_at', now()->toIso8601String());
        if ($endsAt) {
            AppSetting::set('maintenance_ends_at', Carbon::parse($endsAt)->toIso8601String());
        }
        $this->forget();
    }

    /** Beenden und vergessen: auch ein geplantes Fenster fällt weg. */
    public function end(): void
    {
        AppSetting::set('maintenance_mode', '0');
        AppSetting::set('maintenance_starts_at', null);
        AppSetting::set('maintenance_ends_at', null);
        $this->forget();
    }

    public function announcedFor(): ?string
    {
        return $this->settings()['maintenance_announced'] ?? null;
    }

    public function markAnnounced(): void
    {
        AppSetting::set('maintenance_announced', $this->startsAt()?->toIso8601String());
        $this->forget();
    }

    private function time(string $key): ?Carbon
    {
        $v = $this->settings()[$key] ?? null;
        if (! $v) {
            return null;
        }
        try {
            return Carbon::parse($v)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
