<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Coach;
use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\StravaAccount;
use App\Services\Health\HealthSources;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'onboarding_completed_at', 'is_admin', 'is_active',
    'apple_sub', 'waitlisted_at', 'signup_source',
    'push_notifications_enabled', 'wellbeing_reminder_time', 'notify_threshold_pace', 'notify_plan_updated',
    'notify_monthly_review', 'notify_coach_checkins',
    'avatar', 'bio', 'location', 'birth_year', 'favorite_distance', 'coach_id',
    'ai_daily_limit', 'ai_daily_budget_eur', 'activity_source', 'garmin_workout_sync', 'apple_watch_sync', 'strava_allowed', 'friends_enabled', 'friend_code', 'triathlon_enabled', 'ride_enabled', 'preview_enabled',
    'newsletter_opt_in', 'unsubscribe_token',
    'telegram_chat_id', 'telegram_link_token', 'telegram_linked_at', 'calendar_token', 'widget_token',
    'dashboard_layout', 'apple_health_consent_at', 'apple_health_synced_at', 'apple_activities_synced_at',
    'health_connect_consent_at', 'health_connect_synced_at', 'health_connect_activities_synced_at',
    'moment_week_seen', 'moment_race_seen', 'moment_wrapped_seen', 'wrapped_opened', 'review_prompted_at'])]
#[Hidden(['password', 'remember_token', 'unsubscribe_token', 'apple_sub',
    'telegram_chat_id', 'telegram_link_token', 'calendar_token', 'widget_token', 'friend_code',
    'admin_mfa_secret', 'admin_mfa_recovery_codes', 'admin_mfa_last_step', 'avatar_look'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Freunde sind für alle offen (19.12.2026). Die Vorgabe steht auch hier,
     * nicht nur in der Spalte: ein gerade angelegtes Modell kennt die
     * Vorgabe der Datenbank noch nicht.
     */
    protected $attributes = ['friends_enabled' => true];

    /**
     * Alles andere hängt per `cascadeOnDelete` am Konto. Nur zwei Tabellen
     * sind `nullOnDelete`, damit Statistik und Webhook-Protokoll das Konto
     * überleben — `ai_logs` trägt dabei den vollständigen Prompt samt
     * Trainingsdaten und Chatnachrichten. /privacy verspricht, dass mit dem
     * Konto alles verschwindet. Beide Löschwege (Profil, Admin) laufen über
     * `$user->delete()`, also gehört es hierher.
     */
    /**
     * Was beim Löschen eines Kontos ohne Fremdschlüssel liegen bliebe. Auch
     * `dev:create --reset`, das ohne Modell-Ereignis löscht, ruft das.
     */
    public function purgeLoose(): void
    {
        AiLog::where('user_id', $this->id)->delete();
        StravaWebhookEvent::where('user_id', $this->id)->delete();
        GarminWebhookEvent::where('user_id', $this->id)->delete();
        if ($this->avatar) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($this->avatar);
        }
    }

    protected static function booted(): void
    {
        static::deleting(fn (User $user) => $user->purgeLoose());

        // Jede Löschung hinterlässt eine Zeile ohne Namen (`AccountDeletion`).
        static::deleted(function (User $user) {
            AccountDeletion::record($user, $user->deletionContext ?? []);
        });
    }

    /**
     * Wer löscht und warum, gesetzt vom Löschweg direkt vor `delete()`.
     * Keine Spalte — nur für den `deleted`-Hook.
     *
     * @var array{by?: string, admin_id?: int|null, impersonating?: bool, reason?: string|null}|null
     */
    public ?array $deletionContext = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'             => 'datetime',
            'onboarding_completed_at'       => 'datetime',
            'points_synced_at'              => 'datetime',
            'is_admin'                      => 'boolean',
            'admin_mfa_secret'              => 'encrypted',
            'admin_mfa_recovery_codes'      => 'encrypted:array',
            'admin_mfa_confirmed_at'        => 'datetime',
            'admin_mfa_last_step'           => 'integer',
            'has_password'                  => 'boolean',
            'ai_coach_consent_at'           => 'datetime',
            'is_active'                     => 'boolean',
            'waitlisted_at'                 => 'datetime',
            'seen_app_on'                   => 'date',
            'seen_homescreen_on'            => 'date',
            'seen_browser_on'               => 'date',
            'password'                      => 'hashed',
            'push_notifications_enabled'    => 'boolean',
            'notify_threshold_pace'         => 'boolean',
            'notify_plan_updated'           => 'boolean',
            'notify_monthly_review'         => 'boolean',
            'notify_coach_checkins'         => 'boolean',
            'newsletter_opt_in'             => 'boolean',
            'telegram_linked_at'            => 'datetime',
            'dashboard_layout'              => 'array',
            'garmin_workout_sync'           => 'boolean',
            'apple_watch_sync'              => 'boolean',
            'strava_allowed'                => 'boolean',
            'friends_enabled'               => 'boolean',
            'triathlon_enabled'             => 'boolean',
            'ride_enabled'                  => 'boolean',
            'preview_enabled'               => 'boolean',
            'avatar_look'                   => 'array',
            'starter_plan_viewed_at'        => 'datetime',
            'starter_dismissed_at'          => 'datetime',
            'beta_badge_at'                 => 'datetime',
            'moment_week_seen'              => 'date',
            'review_prompted_at'            => 'datetime',
            'first_plan_at'                 => 'datetime',
            'apple_health_consent_at'       => 'datetime',
            'apple_health_synced_at'        => 'datetime',
            'apple_activities_synced_at'    => 'datetime',
            'health_connect_consent_at'     => 'datetime',
            'health_connect_synced_at'      => 'datetime',
            'health_connect_activities_synced_at' => 'datetime',
        ];
    }

    /** Wartet das Konto auf die Freischaltung? Siehe {@see \App\Services\Auth\Access}. */
    public function isWaitlisted(): bool
    {
        return $this->waitlisted_at !== null && ! $this->is_admin;
    }

    /**
     * Darf der Athlet Strava sehen und verbinden?
     *
     * Neue Athleten nicht (Jan, 03.11.2026: Strava hat keine freien Plätze,
     * die Werbung holt Garmin-Läufer); ein Admin schaltet es frei. Wer
     * schon verbunden ist, behält es.
     */
    public function canUseStrava(): bool
    {
        return (bool) $this->strava_allowed || $this->stravaAccount()->exists();
    }

    /** Freunde: seit 19.12.2026 für alle offen; ein Admin kann sie je Konto ausblenden. */
    public function hasFriends(): bool
    {
        return (bool) $this->friends_enabled && $this->is_active !== false && ! $this->isWaitlisted();
    }

    /**
     * Triathlon ist eine geschlossene Beta (Jan, 20.12.2026): nur wen ein
     * Admin freischaltet, sieht Triathlon in der Zielwahl.
     */
    public function hasTriathlon(): bool
    {
        return (bool) $this->triathlon_enabled && $this->is_active !== false && ! $this->isWaitlisted();
    }

    /**
     * Zone3 Ride (eigener Indoor-Trainer) ist eine geschlossene Beta
     * (Jan, 23.12.2026): nur wen ein Admin freischaltet, sieht „Jetzt fahren“.
     */
    public function hasRide(): bool
    {
        return (bool) $this->ride_enabled && $this->is_active !== false && ! $this->isWaitlisted();
    }

    /**
     * Vorschau (Jan, 23.12.2026: „erst nur an mich ausrollen, bis es perfekt
     * ist“): sichtbare Umbauten stehen zuerst nur für Konten, die ein Admin
     * dafür einschaltet. Wer etwas Neues baut, fragt hier und im Frontend
     * `auth.preview` (`usePreview.js`); nach Jans Okay fällt die Abfrage weg.
     */
    public function seesPreview(): bool
    {
        return (bool) $this->preview_enabled && $this->is_active !== false && ! $this->isWaitlisted();
    }

    /**
     * Das mutige Design: ab dem großen Update für alle, vorher nur mit
     * Vorschau ({@see \App\Services\Release\BigUpdate::bold()}). Im Frontend
     * `auth.bold` (`useBold.js`). Was nicht mit dem großen Update kommt
     * (Wochenvorschau, offene Coach-Vorschläge), fragt weiter `seesPreview()`.
     */
    public function seesBold(): bool
    {
        return app(\App\Services\Release\BigUpdate::class)->bold($this);
    }

    public function friendSetting()
    {
        return $this->hasOne(FriendSetting::class);
    }

    /** Ob der Coach diesen Athleten auch per Telegram erreicht. */
    public function hasTelegram(): bool
    {
        return $this->telegram_chat_id !== null;
    }

    public function coach()
    {
        return $this->belongsTo(Coach::class);
    }

    public function stravaAccount()
    {
        return $this->hasOne(StravaAccount::class);
    }

    public function garminConnection()
    {
        return $this->hasOne(GarminConnection::class);
    }

    public function corosConnection()
    {
        return $this->hasOne(CorosConnection::class);
    }

    public function polarConnection()
    {
        return $this->hasOne(PolarConnection::class);
    }

    public function whoopConnection()
    {
        return $this->hasOne(\App\Models\WhoopConnection::class);
    }

    public function suuntoConnection()
    {
        return $this->hasOne(\App\Models\SuuntoConnection::class);
    }

    public function intervalsConnection()
    {
        return $this->hasOne(\App\Models\IntervalsConnection::class);
    }

    public function rouvyConnection()
    {
        return $this->hasOne(\App\Models\RouvyConnection::class);
    }

    /** Legt Zone3 die naechsten Plantage selbst in den COROS-Kalender? */
    public function syncsPlanToCoros(): bool
    {
        return (bool) $this->corosConnection?->workout_sync;
    }

    /**
     * Woher Aktivitäten kommen. Eine Quelle pro Athlet (Entscheidung vom
     * 27.10.2026), damit nie zwei Wege dieselbe Einheit anlegen.
     *
     * Die eigene Wahl gilt, solange die Quelle liefern kann: Strava
     * verbunden, bei Garmin mit Aktivitäts-Freigabe. Sonst die Quelle, die
     * liefern kann — wer Garmin wählt und die Freigabe in Garmin Connect
     * abschaltet, fällt auf Strava zurück, statt nichts mehr zu bekommen.
     */
    public function activitySource(): string
    {
        $usable = $this->usableActivitySources();

        if (in_array($this->activity_source, $usable, true)) {
            return $this->activity_source;
        }

        return $usable[0] ?? Activity::SOURCE_STRAVA;
    }

    /**
     * Die Quellen, die gerade liefern können, Strava zuerst.
     *
     * @return list<string>
     */
    public function usableActivitySources(): array
    {
        return array_values(array_filter([
            $this->stravaAccount ? Activity::SOURCE_STRAVA : null,
            $this->garminConnection?->allows(GarminConnection::ACTIVITY) ? Activity::SOURCE_GARMIN : null,
            // COROS liest nur mit Einwilligung (Schalter „Daten übernehmen“).
            $this->corosConnection?->readsData() ? Activity::SOURCE_COROS : null,
            // Apple Health liest die iOS-App, Health Connect die Android-App, je mit Einwilligung.
            $this->apple_health_consent_at ? Activity::SOURCE_APPLE : null,
            $this->health_connect_consent_at ? Activity::SOURCE_HEALTH_CONNECT : null,
            // Polar: verbunden heisst eingewilligt (reines Lesen).
            $this->polarConnection?->readsData() ? Activity::SOURCE_POLAR : null,
            // WHOOP: verbunden heisst eingewilligt (reines Lesen).
            $this->whoopConnection?->readsData() ? Activity::SOURCE_WHOOP : null,
            // Suunto: verbunden heisst eingewilligt.
            $this->suuntoConnection?->readsData() ? Activity::SOURCE_SUUNTO : null,
        ]));
    }

    /**
     * Kommen Erholungswerte an — von einer Uhr oder vom Telefon (Apple Health,
     * Health Connect, je mit Einwilligung). Alle schreiben in
     * `garmin_daily_metrics`.
     */
    public function receivesHealthMetrics(): bool
    {
        return HealthSources::leading($this) !== null;
    }

    /**
     * Erholungswerte von einer Uhr mit eigener Anbindung (Garmin, COROS, Suunto, WHOOP, Polar).
     * Die haben Vorrang vor Apple Health und Health Connect: zwei Quellen
     * messen eine Nacht nie gleich, und Apple misst die HRV anders (SDNN statt RMSSD).
     */
    public function receivesWatchHealthMetrics(): bool
    {
        return HealthSources::watch($this) !== null;
    }

    /** Workouts gehen ueber die Training API — offizielle Verbindung mit Workout-Freigabe. */
    public function sendsWorkoutsViaGarminApi(): bool
    {
        return (bool) $this->garminConnection?->allows(GarminConnection::WORKOUTS);
    }

    /**
     * Die Apple Watch als Ziel für Einheiten (Knopf, WorkoutKit). Nicht,
     * solange Zone3 den Plan selbst auf die Garmin-Uhr legt — sonst stünden
     * dieselben Läufe auf zwei Uhren. Ist „Plan automatisch auf die Uhr“
     * bei Garmin aus, gibt es die Watch auch neben Garmin (Jan, 09.11.2026;
     * vorher sperrte schon die Workout-Freigabe allein).
     */
    public function offersAppleWatch(): bool
    {
        return ! $this->syncsPlanToGarmin();
    }

    /** Haelt Zone3 die naechsten Plantage selbst im Garmin-Kalender aktuell? */
    public function syncsPlanToGarmin(): bool
    {
        // Ein frisch angelegtes Modell kennt den Datenbank-Standard (an) noch nicht.
        return ($this->garmin_workout_sync ?? true) && $this->sendsWorkoutsViaGarminApi();
    }

    public function events()
    {
        return $this->hasMany(Event::class);
    }

    public function trainingPlans()
    {
        return $this->hasMany(TrainingPlan::class);
    }

    /** Gedächtnis des Coaches (Stufe 3). */
    public function memories()
    {
        return $this->hasMany(MemoryEntry::class);
    }

    public function coachMessages()
    {
        return $this->hasMany(CoachMessage::class);
    }

    public function trainingSessions()
    {
        return $this->hasMany(TrainingSession::class);
    }

    public function activeTrainingPlan()
    {
        return $this->hasOne(TrainingPlan::class)->where('is_active', true)->latest();
    }

    /**
     * Der aktive Plan beginnt erst später (Planstart aus dem Interview): bis
     * dahin überbrückt der Tagesvorschlag (09.11.2026). Null, wenn kein
     * Plan aktiv ist oder er schon läuft.
     *
     * @return array{race: string, date: string, days: int}|null
     */
    public function planStartsLater(): ?array
    {
        $event = $this->activeTrainingPlan?->event;
        $start = $event?->plan_start_date;
        if (! $start || ! $start->isAfter(today())) {
            return null;
        }

        return [
            'race' => $event->name,
            'date' => $start->locale('de')->isoFormat('dd, D. MMMM'),
            'days' => (int) today()->diffInDays($start),
        ];
    }

    public function activities()
    {
        return $this->hasMany(Activity::class);
    }

    public function runnerProfile()
    {
        return $this->hasOne(RunnerProfile::class);
    }

    public function wellbeingEntries()
    {
        return $this->hasMany(WellbeingEntry::class);
    }

    public function pushSubscriptions()
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
