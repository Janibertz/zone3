<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workout;
use App\Services\PaceFormat;
use App\Services\RacePredictionService;
use App\Services\Training\TrainingSetup;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Der Tab „Ich“ (Design-Prüfung Dezember 2026, Mockup „Ich“; vorher „Mehr“
 * hinter dem Avatar oben rechts, eine Liste mit 22 Zeilen).
 *
 * „Ich“ zeigt, was der Athlet über sich wissen will: Form, Rennen, Monat,
 * Coach. Was man einmal einstellt, steht eine Ebene tiefer unter
 * „Einstellungen“ (`settings()`), Rechtliches unter „Hilfe“ (`help()`).
 * Die Seiten lesen nur — rechts in jeder Zeile steht grau der Stand,
 * geändert wird im Profil. Adresse und Routenname bleiben `/mehr` / `more`.
 */
class MoreController extends Controller
{
    public function __invoke()
    {
        $user    = Auth::user();
        $profile = $user->runnerProfile;
        $vdot    = $profile?->vdot();
        $race    = $this->goal($user);
        $setup   = app(TrainingSetup::class);
        $overview = $setup->overview($user);

        return Inertia::render('More', [
            // Konzept 3 (19.12.2026): Wochenring, Sportarten und die Suche.
            'overview' => $overview,
            'sports'   => TrainingSetup::sports($profile, $overview['counts'], TrainingSetup::triathlonPlan($user->id)),
            'search'   => TrainingSetup::searchValues($user, $overview),
            'summary' => [
                'vdot'        => $vdot ? round($vdot, 1) : null,
                // Für die erledigte Einsteiger-Checkliste (Jan, 07.11.2026).
                'beta_badge'  => (bool) $user->beta_badge_at,
                'threshold'   => $this->threshold($profile),
                'form'        => $this->form($vdot, $race),
                'goal'        => $race ? $this->goalTile($race) : null,
                'month'       => $this->month($user),
                'workouts'    => Workout::where('user_id', $user->id)->count(),
                'coach'       => $user->coach?->name,
                // Gedächtnis des Coaches: Anzahl der aktiven Einträge.
                'memories'    => \App\Services\Coach\CoachMemory::active($user)->count(),
                'devices'     => $this->deviceStatus($user),
                // Das Jahr, das „Rückblick“ öffnet (WrappedService::defaultYear()).
                'wrapped_year' => app(\App\Services\WrappedService::class)->defaultYear($user),
            ],
        ]);
    }

    /** „Einstellungen“: was man einmal einrichtet. Jede Zeile führt in ihren Abschnitt des Profils. */
    public function settings()
    {
        $user  = Auth::user();
        $setup = app(TrainingSetup::class);

        return Inertia::render('More/Settings', [
            'values'  => TrainingSetup::searchValues($user, $setup->overview($user)),
            'summary' => [
                'telegram' => $user->telegram_chat_id !== null,
                'calendar' => $user->calendar_token !== null,
                'push'     => (bool) $user->push_notifications_enabled,
                'reminder' => $user->wellbeing_reminder_time ? substr($user->wellbeing_reminder_time, 0, 5) : null,
            ],
        ]);
    }

    /** „Hilfe“: Feedback, häufige Fragen und das Rechtliche. */
    public function help()
    {
        return Inertia::render('More/Help');
    }

    private function threshold($profile): ?string
    {
        return $profile?->thresholdDisplay()['pace']
            ?? ($profile?->threshold_speed ? PaceFormat::fromMinutes((float) $profile->threshold_speed) : null);
    }

    /**
     * Das Ziel, auf das der Athlet gerade hinläuft: das des aktiven Plans,
     * sonst das nächste Rennen. Dieselbe Wahl wie auf der Rennen-Seite.
     */
    private function goal(User $user): ?Event
    {
        $active = $user->activeTrainingPlan?->event;
        if ($active && $active->days_until >= 0) {
            return $active;
        }

        return $user->events()->races()->whereDate('event_date', '>=', today())->orderBy('event_date')->first();
    }

    /**
     * „Form: Halbmarathon in 1:34:54“ — die Prognose aus dem VDOT für die
     * Distanz des Ziels, sonst für den Halbmarathon. Ohne Modellaufruf.
     *
     * @return array{label: string, time: string}|null
     */
    private function form(?float $vdot, ?Event $goal): ?array
    {
        if (! $vdot) {
            return null;
        }

        $key = $goal && ! $goal->isOpen() && isset(RacePredictionService::ANCHORS[$goal->race_distance])
            ? $goal->race_distance
            : 'half_marathon';
        $prediction = app(RacePredictionService::class)->forVdot($vdot, $key);

        return $prediction ? ['label' => RacePredictionService::ANCHORS[$key]['label'], 'time' => $prediction['time']] : null;
    }

    /** Die Kachel „Rennen“: Tage bis zum Ziel und was es ist. */
    private function goalTile(Event $goal): array
    {
        if ($goal->isOpen()) {
            return [
                'open' => true,
                'days' => $goal->days_until,
                'line' => $goal->name . ' · ' . ($goal->hasOpenTest() ? 'bis zum 5-km-Test' : 'bis Block ' . ((int) $goal->block_number + 1)),
            ];
        }

        return [
            'open' => false,
            // Mutiges Design: „109 Tage bis Halbmarathon Hannover“.
            'name' => $goal->name,
            'days' => $goal->days_until,
            'line' => $goal->distance_label . ', ' . $goal->event_date->locale('de')->isoFormat('D. MMMM'),
        ];
    }

    /**
     * Die Kachel „Statistik“: die Laufkilometer dieses Monats. Ein Lauf ist
     * `Activity::runs()`, wie überall.
     */
    private function month(User $user): array
    {
        $runs = Activity::where('user_id', $user->id)->runs()
            ->where('start_date', '>=', now()->startOfMonth())
            ->get(['distance']);

        return [
            'label' => now()->locale('de')->isoFormat('MMMM'),
            'km'    => round($runs->sum('distance') / 1000, 1),
            'runs'  => $runs->count(),
        ];
    }

    /**
     * „Geräte & Apps" als eigene Seite hinter einer Zeile auf Mehr (Jan,
     * 10.11.2026: die Kacheln mitten in der Liste machten das Menü unstimmig).
     */
    public function devices()
    {
        $user = Auth::user();

        return Inertia::render('More/Devices', [
            'devices' => $this->deviceStatus($user),
            // Navigation, Teil 2: Telegram und Kalender-Abo stehen als Zeilen
            // unter den Kacheln (nur mit Vorschau gezeigt).
            'messaging' => [
                'telegram_available' => app(\App\Services\TelegramClient::class)->configured(),
                'telegram'           => $user->hasTelegram(),
                'calendar'           => (bool) $user->calendar_token,
            ],
            'activitySource' => $user->seesPreview() ? [
                'current' => $user->activitySource(),
                'usable'  => $user->usableActivitySources(),
            ] : null,
        ]);
    }

    /**
     * Die Geräte und Dienste mit eigener Seite unter „Geräte & Apps“
     * (Navigation, Teil 2, 01.01.2027). Schlüssel = Adresse, Wert = Name.
     */
    public const DEVICES = [
        'garmin'         => 'Garmin',
        'coros'          => 'COROS',
        'suunto'         => 'Suunto',
        'polar'          => 'Polar',
        'whoop'          => 'WHOOP',
        'intervals'      => 'intervals.icu',
        'rouvy'          => 'ROUVY',
        'apple'          => 'Apple Watch',
        'health-connect' => 'Health Connect',
        'strava'         => 'Strava',
    ];

    /**
     * Eine Geräteseite: Stand, Freigaben, „Plan auf die Uhr“, Trennen und
     * „Aktivitäten kommen von“. Nur mit Vorschau; ohne steht das alles im
     * Profil unter Verbindungen. Verbinden und Trennen laufen über die
     * Routen der Anbieter, die auf `/profile` zurückführen und von dort mit
     * ihrer Rückmeldung hierher weitergereicht werden.
     */
    public function device(string $provider)
    {
        $user = Auth::user();
        abort_unless($user->seesPreview(), 404);
        // Nur was unter „Geräte & Apps“ auch als Kachel oder Zeile steht:
        // ein Anbieter ohne Zugang auf diesem Server (oder Suunto für
        // Nicht-Admins vor der Freigabe) hat keine Seite.
        abort_unless($this->deviceOffered($user, $provider), 404);

        $props = \App\Services\Account\ConnectionProps::for($user);

        return match ($provider) {
            'telegram' => Inertia::render('More/DeviceTelegram', [
                'telegram' => $props['telegram'],
                'briefing' => substr((string) ($user->wellbeing_reminder_time ?? '08:00'), 0, 5),
                'coach'    => $user->coach?->name,
            ]),
            'kalender' => Inertia::render('More/DeviceCalendar', [
                'calendarFeed' => $props['calendarFeed'],
            ]),
            'fit'      => Inertia::render('More/DeviceFit'),
            default    => array_key_exists($provider, self::DEVICES)
                ? Inertia::render('More/Device', [...$props, 'provider' => $provider, 'name' => self::DEVICES[$provider]])
                : abort(404),
        };
    }

    /** „Freunde einladen“: der eigene Link und wer schon darüber kam. */
    public function invite()
    {
        $user   = Auth::user();
        $invite = Invitation::referralFor($user);

        return Inertia::render('More/Invite', [
            'invite' => [
                'url'       => $invite->isUsable() ? $invite->url() : null,
                'status'    => $invite->status(),
                'used'      => $invite->uses_count,
                'max'       => $invite->max_uses,
                'expires'   => $invite->expires_at->toDateString(),
                // Nur Vornamen: die Freunde sind anderer Leute Konten.
                'friends'   => $invite->redeemers()->orderBy('id')->pluck('name')
                    ->map(fn ($n) => Str::before(trim($n), ' '))->values(),
            ],
        ]);
    }

    /**
     * Ob „Geräte & Apps“ diesen Anbieter zeigt. Dieselbe Regel wie die
     * Kacheln (`deviceStatus()`: null = nicht angeboten), damit keine Seite
     * erreichbar ist, die es dort nicht gibt.
     */
    private function deviceOffered($user, string $provider): bool
    {
        if (in_array($provider, ['kalender', 'fit', 'garmin', 'apple', 'health-connect'], true)) {
            return true;
        }
        if ($provider === 'telegram') {
            return app(\App\Services\TelegramClient::class)->configured() || $user->hasTelegram();
        }
        $status = $this->deviceStatus($user);
        $key    = $provider;

        return array_key_exists($key, $status) && $status[$key] !== null;
    }

    /** Stand der Uhren und Datenquellen — für die Kacheln und die Zeile auf Mehr. */
    private function deviceStatus($user): array
    {
        return [
            'garmin'       => (bool) $user->garminConnection,
            // null = auf diesem Server nicht eingeschaltet (COROS_ENABLED).
            'coros'        => config('services.coros.enabled') ? (bool) $user->corosConnection : null,
            // null = auf diesem Server nicht eingerichtet (POLAR_CLIENT_ID).
            'polar'        => app(\App\Services\Polar\PolarClient::class)->configured() ? (bool) $user->polarConnection : null,
            'whoop'        => app(\App\Services\Whoop\WhoopClient::class)->configured() ? (bool) $user->whoopConnection : null,
            // null = nicht eingerichtet oder (bis Suunto der KI zustimmt) nur für Admins.
            'suunto'       => app(\App\Services\Suunto\SuuntoClient::class)->availableFor($user) ? (bool) $user->suuntoConnection : null,
            'intervals'    => app(\App\Services\Intervals\IntervalsClient::class)->configured() ? (bool) $user->intervalsConnection : null,
            'rouvy'        => app(\App\Services\Rouvy\RouvyClient::class)->configured() ? (bool) $user->rouvyConnection : null,
            // null = Strava für diesen Athleten nicht freigeschaltet.
            'strava'       => $user->canUseStrava() ? (bool) $user->stravaAccount : null,
            'apple_health' => $user->apple_health_consent_at !== null,
            'health_connect' => $user->health_connect_consent_at !== null,
            // null = nicht angeboten (Plan geht automatisch auf die Garmin-Uhr).
            'apple_watch'  => $user->offersAppleWatch() ? (bool) ($user->apple_watch_sync ?? true) : null,
        ];
    }
}
