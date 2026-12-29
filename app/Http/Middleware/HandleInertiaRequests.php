<?php

namespace App\Http\Middleware;

use App\Models\Coach;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    /**
     * Die App im Voraus laden — aber nur fuer angemeldete Nutzer.
     *
     * `Vite::prefetch()` stand global im AppServiceProvider. Damit hing an
     * jeder Seite ein Rattenschwanz von 61 prefetch-Links, auch an der
     * Startseite: Wer zone3.run zum ersten Mal aufruft und noch gar kein
     * Konto hat, lud im Hintergrund die komplette Anwendung herunter —
     * Dashboard, Aktivitaeten, Workouts, Kalender. Auf dem Telefon ueber
     * Mobilfunk ist das genau die Wartezeit, die niemand versteht.
     *
     * Wer angemeldet ist, profitiert davon: dort ist der naechste Klick
     * wirklich eine dieser Seiten.
     */
    public function handle(Request $request, \Closure $next)
    {
        if ($request->user()) {
            \Illuminate\Support\Facades\Vite::prefetch(concurrency: 3);
        }

        return parent::handle($request, $next);
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),

            /*
             * Die Rueckmeldung nach einer Aktion.
             *
             * Zwanzig Controller setzen `->with('success', …)` und vierzehn
             * Vue-Seiten lesen `props.flash` — geteilt wurde es nie. Jede
             * Bestaetigung der ganzen Anwendung ist seit jeher still
             * verschluckt worden: „Freigabe zurueckgenommen", „Plan-Luecken
             * geschlossen", „Messwerte verworfen". Niemand hat es gemeldet,
             * weil eine fehlende Meldung wie eine Aktion ohne Nachricht
             * aussieht und nicht wie ein Fehler.
             *
             * Als Closure, damit die Session erst beim Rendern gelesen wird.
             */
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error'   => $request->session()->get('error'),
            ],

            // Zahl am Postfach und Punkt an System in der Admin-Leiste —
            // nur auf Admin-Seiten, sonst kostet jede App-Seite die Abfragen.
            'adminNav' => fn () => $request->user()?->is_admin && $request->routeIs('admin.*') && ! $request->routeIs('admin.mfa.*')
                ? app(\App\Services\Admin\AdminInsights::class)->nav()
                : null,

            // Wartung (28.12.2026): Ankündigung auf Heute, für Admins auch „läuft“.
            'maintenance' => fn () => app(\App\Services\Maintenance\Maintenance::class)->forClient(),

            'auth' => [
                'user'           => $this->userProps($request->user()),
                'isAdmin'        => (bool) $request->user()?->is_admin,
                // Einwilligung in die KI-Auswertung (OpenAI). false = einmal fragen
                // (AiConsentSheet), nur nach dem Onboarding — dort steht sie im Coach-Schritt.
                'aiConsent'      => ! $request->user() || $request->user()->ai_coach_consent_at !== null || ! $request->user()->onboarding_completed_at,
                // Einheiten koennen auf die Garmin-Uhr — ueber die Training
                // API, mit Workout-Freigabe.
                'garminConnected'=> (bool) $request->user()?->sendsWorkoutsViaGarminApi(),
                // Zone3 legt die naechsten sieben Plantage selbst in den
                // Garmin-Kalender; dann braucht die Einheit keinen Senden-Knopf.
                'garminSync'     => (bool) $request->user()?->syncsPlanToGarmin(),
                // Radeinheiten gehen über intervals.icu von selbst nach Zwift.
                'zwiftSync'      => (bool) $request->user()?->intervalsConnection,
                // Und über ROUVY in dessen Bibliothek.
                'rouvySync'      => (bool) $request->user()?->rouvyConnection,
                // Dasselbe fuer COROS, aber nur heute und morgen (MCP kann
                // im Kalender nicht loeschen, siehe CorosWorkoutSync).
                'corosSync'      => (bool) $request->user()?->syncsPlanToCoros(),
                // Strava nur nach Freischaltung durch einen Admin (Jan, 03.11.2026).
                'strava'         => (bool) $request->user()?->canUseStrava(),
                // Freunde: für alle offen (19.12.2026), je Konto im Admin ausblendbar.
                'friends'        => (bool) $request->user()?->hasFriends(),
                // Triathlon: geschlossene Beta, je Konto im Admin freigeschaltet (20.12.2026).
                'triathlon'      => (bool) $request->user()?->hasTriathlon(),
                // Zone3 Ride: geschlossene Beta, je Konto im Admin freigeschaltet (23.12.2026).
                'ride'           => (bool) $request->user()?->hasRide(),
                // Vorschau: noch nicht abgenommene Umbauten, je Konto im Admin (23.12.2026).
                'preview'        => (bool) $request->user()?->seesPreview(),
                // Mutiges Design: mit Vorschau, ab dem großen Update für alle (29.12.2026).
                'bold'           => app(\App\Services\Release\BigUpdate::class)->bold($request->user()),
                // Punkte, Shop und Avatar: eine Stelle, `Points::enabledFor()`.
                'points'         => $request->user() ? app(\App\Services\Points\Points::class)->enabledFor($request->user()) : false,
                // Irgendeine Garmin-Verbindung, unabhängig von den Freigaben.
                'garminLinked'   => (bool) $request->user()?->garminConnection,
                // Apple Health (iOS-App) und Health Connect (Android-App): was
                // die App lesen und schicken soll (null = keine Einwilligung,
                // dann liest sie nichts).
                'appleHealth'    => \App\Http\Controllers\PhoneHealthController::state($request->user(), \App\Services\PhoneHealth\Platform::apple()),
                'healthConnect'  => \App\Http\Controllers\PhoneHealthController::state($request->user(), \App\Services\PhoneHealth\Platform::healthConnect()),
                // Apple Watch per WorkoutKit: null = keine Watch-Einheiten (Garmin
                // ist verbunden), sonst ob die App die nächsten Tage selbst einplant.
                'appleWatch'     => \App\Http\Controllers\AppleWatchController::state($request->user()),
                // Laeuft gerade eine Uebernahme? Dann gehoert das sichtbar
                // auf jede Seite — sonst haelt man fremde Daten fuer eigene
                // und aendert im Zweifel etwas am falschen Account.
                'impersonating'  => $request->session()->has(
                    \App\Http\Controllers\Admin\AdminImpersonationController::SESSION_KEY
                ),
            ],
            'coach' => function () use ($request) {
                $user = $request->user();
                if (! $user) return null;
                $coach = $user->coach;
                if (! $coach) return null;
                return [
                    'id'              => $coach->id,
                    'name'            => $coach->name,
                    // Über den Slug findet die Seite das Porträt (`useCoachAvatar.js`).
                    'slug'            => $coach->slug,
                    'specialty'       => $coach->specialty,
                    'tagline'         => $coach->tagline,
                    'avatar_color'    => $coach->avatar_color,
                    'avatar_initials' => $coach->avatar_initials,
                ];
            },
            'activePlan' => function () use ($request) {
                if (! $request->user()) return null;
                $plan = TrainingPlan::where('user_id', $request->user()->id)
                    ->where('is_active', true)
                    ->whereHas('event', fn ($q) => $q->where('event_date', '>=', now()->toDateString()))
                    ->with('event:id,name')
                    ->first();
                if (! $plan) return null;
                return ['event_id' => $plan->event_id, 'event_name' => $plan->event->name ?? 'Trainingsplan'];
            },
        ];
    }

    /**
     * Whitelist der User-Felder, die ins Frontend dürfen.
     *
     * Bewusst explizit statt `$request->user()`: das ganze Model zu teilen hat
     * u. a. die entschlüsselten Garmin-Zugangsdaten des alten Logins in jedes
     * Inertia-Payload gelegt.
     *
     * @return array<string, mixed>|null
     */
    protected function userProps(?User $user): ?array
    {
        if (! $user) return null;

        return [
            'id'                => $user->id,
            'name'              => $user->name,
            'email'             => $user->email,
            'email_verified_at' => $user->email_verified_at,
            'avatar'            => $user->avatar,
            'bio'               => $user->bio,
            'location'          => $user->location,
            'birth_year'        => $user->birth_year,
            'favorite_distance' => $user->favorite_distance,
            'newsletter_opt_in' => $user->newsletter_opt_in,
            'coach_id'          => $user->coach_id,
            'created_at'        => $user->created_at,
        ];
    }
}
