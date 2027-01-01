<?php

namespace App\Services\Plan;

use App\Models\Activity;
use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\CoachVoice;
use App\Services\Run\RunWorkouts;
use Carbon\CarbonImmutable;

/**
 * Der Kennenlernlauf: der erste Lauf im ersten Plan (Jan, 04.12.2026).
 *
 * Aus der Design-Prüfung (Befund „Tag 1 ist ein Ruhetag“): wer sich anmeldet
 * und seinen Plan bekommt, fand am ersten Tag oft „Ruhe“ vor — der Moment mit
 * der meisten Lust bekam nichts zu tun. Jetzt steht dort ein kurzer lockerer
 * Lauf, und danach fragt der Coach, wie sich das Tempo angefühlt hat.
 *
 * Hier steht, **ob** ein Plan ihn bekommt und **ab wann**. Welcher Tag es
 * wird, entscheidet das Gerüst ({@see \App\Services\WeeklyPatternService}),
 * weil nur es die Verfügbarkeit kennt; Titel, Text und Ablauf setzt der
 * Validator. Die Einheit ist ein gewöhnlicher lockerer Lauf mit dem Baustein
 * {@see RunWorkouts::INTRO} — Heute, Plan, Kalender, Widget und Uhr brauchen
 * dafür nichts Eigenes.
 *
 * Die Regeln:
 *
 *   · Nur im **allerersten Plan** des Kontos (`users.first_plan_at` leer) und
 *     nur, wenn er **heute beginnt**. Wer den Start auf später legt, trainiert
 *     bis dahin mit dem Tagesvorschlag — dann kennt Zone3 ihn schon.
 *   · Nicht im Wiedereinstieg nach Krankheit: dort gibt die Leiter die ersten
 *     Läufe vor.
 *   · Am ersten Tag. Ab {@see TOO_LATE_HOUR} Uhr oder wenn heute schon
 *     gelaufen wurde: morgen — sonst begänne Tag 2 mit „Verpasst“.
 *   · Die Verfügbarkeit bleibt bindend: ist der Tag gesperrt, steht dort ein
 *     fester Termin oder schon eine eingeplante Einheit, wird es der nächste
 *     freie Tag der ersten sieben. Gibt es keinen, gibt es keinen
 *     Kennenlernlauf.
 *   · Steht er einmal im Plan, bleibt er bei einer Neuberechnung an seinem
 *     Tag. Was der Athlet verschiebt oder ändert, ist gepinnt und gehört
 *     ohnehin ihm; was er löscht, kommt nicht wieder.
 */
class IntroRun
{
    /** Ab dieser Stunde ist der erste Tag zu weit fortgeschritten für einen Lauf. */
    public const TOO_LATE_HOUR = 20;

    /** Die Frage nach dem Lauf — fest, nicht vom Modell. */
    public const QUESTION = 'Wie hat sich das Tempo angefühlt?';

    public const OPTIONS = ['Zu leicht', 'Genau richtig', 'Zu schnell'];

    /**
     * Was das Gerüst über den Kennenlernlauf wissen muss, oder null.
     *
     * @return array{on?: string, from?: string, skip?: list<string>, text: string}|null
     */
    public function forPlan(User $user, Event $event, CarbonImmutable $windowFrom, CarbonImmutable $windowTo, ?array $comeback, ?CarbonImmutable $now = null): ?array
    {
        $now   = $now ?? CarbonImmutable::now();
        $today = $now->startOfDay();
        $text  = self::text($user);

        // Er steht schon im Plan und gehört noch dem Plan (nicht gepinnt):
        // dann bleibt er, wo er ist.
        $standing = TrainingSession::where('user_id', $user->id)
            ->where('event_id', $event->id)
            ->where('status', 'planned')
            ->whereNull('pinned_at')
            ->where('type', 'easy_run')
            ->where('workout_variant', RunWorkouts::INTRO)
            ->whereDate('planned_date', '>=', $windowFrom->toDateString())
            ->whereDate('planned_date', '<=', $windowTo->toDateString())
            ->orderBy('planned_date')
            ->first();

        $ranToday = Activity::where('user_id', $user->id)
            ->runs()
            ->whereDate('start_date', $today->toDateString())
            ->exists();
        $late = $now->hour >= self::TOO_LATE_HOUR || $ranToday;

        if ($standing) {
            $on = $standing->planned_date->format('Y-m-d');

            return ['on' => $on, 'text' => $text, 'quiet_before' => $on, 'busy' => self::busy($user, $windowFrom, $on)];
        }

        if ($user->first_plan_at !== null || $comeback || ! $windowFrom->isSameDay($today)) {
            // Vor dem ersten Lauf steht nichts, auch bei einer Neuberechnung
            // (Jan, 01.01.2027: Onboarding um 21 Uhr, Intervalle am selben
            // Abend). Grenze ist der Kennenlernlauf, auch gepinnt (Coach,
            // verschoben); ist er weg, der erste Plantag nach 20 Uhr oder
            // nach einem Lauf.
            if ($comeback || ! $windowFrom->isSameDay($today) || $user->first_plan_at === null) {
                return null;
            }
            $pinned = TrainingSession::where('user_id', $user->id)
                ->where('event_id', $event->id)
                ->where('status', 'planned')
                ->where('workout_variant', RunWorkouts::INTRO)
                ->whereDate('planned_date', '>', $today->toDateString())
                ->whereDate('planned_date', '<=', $windowTo->toDateString())
                ->orderBy('planned_date')
                ->value('planned_date');
            $quiet = $pinned
                ? CarbonImmutable::parse($pinned)->format('Y-m-d')
                : ($late && $user->first_plan_at->isSameDay($today) ? $today->addDay()->toDateString() : null);

            return $quiet ? ['quiet_before' => $quiet, 'busy' => self::busy($user, $windowFrom, $quiet)] : null;
        }

        $from = $late ? $windowFrom->addDay() : $windowFrom;

        // Tage, an denen schon etwas steht — vor dem ersten Plan kann das nur
        // etwas Eingeplantes sein (Builder, Coach, angenommener Vorschlag).
        $skip = TrainingSession::where('user_id', $user->id)
            ->where('type', '!=', 'rest')
            ->whereIn('status', ['planned', 'completed'])
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<=', $from->addDays(6)->toDateString())
            ->get(['planned_date'])
            ->map(fn ($s) => $s->planned_date->format('Y-m-d'))
            ->unique()
            ->values()
            ->all();

        return ['from' => $from->toDateString(), 'skip' => $skip, 'text' => $text];
    }

    /**
     * Tage vor dem Kennenlernlauf, an denen schon etwas Eigenes steht
     * (gepinnt, ohne Plan, erledigt): die bleiben, wie sie sind.
     *
     * @return list<string>
     */
    private static function busy(User $user, CarbonImmutable $from, string $before): array
    {
        return TrainingSession::currentFor($user)
            ->where('type', '!=', 'rest')
            ->whereIn('status', ['planned', 'completed'])
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<', $before)
            ->get(['planned_date', 'status', 'pinned_at', 'training_plan_id'])
            ->filter(fn ($s) => $s->pinned_at !== null || $s->status === 'completed' || $s->training_plan_id === null)
            ->map(fn ($s) => $s->planned_date->format('Y-m-d'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Der Satz zur Einheit. Mit einer Uhr oder App, die den Lauf liefert,
     * lernt der Coach Tempo und Puls kennen; ohne fragt er danach. Mit
     * `$spoken` sagt der Coach denselben Satz in der Ich-Form.
     */
    public static function text(User $user, bool $spoken = false): string
    {
        $coach  = trim((string) $user->coach?->name);
        $source = $user->usableActivitySources() !== [];

        // In der Sprechblase des Coaches („Dein Plan steht“) spricht er
        // selbst; „Danach fragt Max“ aus Max’ Mund läse sich falsch.
        // Dort hat jeder Coach seine Fassung ({@see CoachVoice}); die Zusage
        // ist bei allen dieselbe.
        if ($spoken) {
            return $source
                ? CoachVoice::line($user->coach, 'intro_run_watch', 'Ganz locker, du kannst dabei reden. Ich lerne dabei dein Tempo und deinen Puls kennen.')
                : CoachVoice::line($user->coach, 'intro_run_plain', 'Ganz locker, du kannst dabei reden. Danach frage ich dich, wie es sich angefühlt hat.');
        }

        if ($source) {
            return 'Ganz locker, du kannst dabei reden. '.($coach !== '' ? $coach : 'Dein Coach').' lernt dein Tempo und deinen Puls kennen.';
        }

        return 'Ganz locker, du kannst dabei reden. Danach fragt '.($coach !== '' ? $coach : 'dein Coach').', wie es sich angefühlt hat.';
    }

    /**
     * Der erste Plan ist gespeichert. Ab jetzt ist das Konto kein neues mehr —
     * auch wenn Rennen, Plan und Einheiten später gelöscht werden.
     */
    public static function rememberFirstPlan(int $userId): void
    {
        User::whereKey($userId)->whereNull('first_plan_at')->update(['first_plan_at' => now()]);
    }
}
