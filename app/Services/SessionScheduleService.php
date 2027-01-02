<?php

namespace App\Services;

use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Eine Einheit verschieben oder loeschen — vom Athleten selbst, per Geste.
 *
 * Gewuenscht am 28.10.2026: „Wenn ich in Zone3 das Training verschiebe oder
 * loesche, soll das an Garmin gehen." In der Oberflaeche ging beides bis
 * dahin gar nicht, nur ueber den Coach-Chat. Jetzt: in der Liste lange
 * druecken und auf einen anderen Tag ziehen, nach links wischen zum Loeschen.
 * Die Uhr folgt ueber den `TrainingSessionObserver`.
 *
 * Mit Vorschau fragt die Seite vorher „Tauschen oder zusätzlich?“ (Jan,
 * 02.01.2027, siehe clash()); „zusätzlich“ ist das Verschieben unten.
 *
 * Anders als der Coach raeumt ein Verschieben den Zieltag nicht frei. Der
 * Coach haelt „ein Lauf pro Tag" ein, weil er sonst zwei Laeufe plant, wo
 * einer gemeint war; wer selbst einen zweiten Lauf auf einen Tag zieht, will
 * genau das (Jan: „Ich moechte den Sportler nicht einschraenken"). Nur ein
 * Ruhetag am Zieltag faellt weg — Ruhe und Lauf zugleich ist ein Widerspruch.
 */
class SessionScheduleService
{
    /** Was sich verschieben und loeschen laesst: geplant, kein Ruhetag, kein Rennen. */
    public static function canChange(TrainingSession $session): bool
    {
        return $session->status === 'planned'
            && ! in_array($session->type, ['rest', 'race_prep'], true);
    }

    /**
     * Was sich auf einen anderen Tag legen lässt: wie {@see canChange()},
     * dazu eine verpasste Einheit — nachholen bleibt möglich (Jan,
     * 04.12.2026). Am neuen Tag ist sie wieder geplant.
     */
    public static function canMove(TrainingSession $session): bool
    {
        return $session->isOpen()
            && ! in_array($session->type, ['rest', 'race_prep'], true);
    }

    /**
     * Steht am Zieltag schon ein Lauf, fragt die Seite „Tauschen oder
     * zusätzlich?“ (Jan, 02.01.2027). Liefert den anderen Lauf und ob ein
     * Tausch geht, sonst null. Kraft, Rad und Schwimmen neben einem Lauf sind
     * kein Zusammenstoß. Tauschen geht nur mit genau einem Lauf dort, der sich
     * selbst verlegen lässt (kein Rennen, kein fester Termin), und nur, wenn
     * der frei werdende Tag nicht schon vorbei ist.
     *
     * @return array{id:int,title:string,swap:bool}|null
     */
    public function clash(TrainingSession $session, string $date): ?array
    {
        if (! $session->isRun() || ! self::canMove($session)
            || $session->planned_date->toDateString() === $date) {
            return null;
        }

        $runs = $this->runsOn($session->user_id, $date, $session->id);
        if ($runs->isEmpty()) {
            return null;
        }

        $other = $runs->first();
        $from = $session->planned_date->toDateString();
        $swap = $runs->count() === 1
            && $other->status === 'planned'
            && self::canMove($other)
            && ! $other->isFixedAppointment()
            && ! $session->isFixedAppointment()
            && $from >= today()->toDateString()
            && $date >= today()->toDateString()
            // Am frei werdenden Tag steht sonst noch ein Lauf (Doppel-Schwelle).
            && $this->runsOn($session->user_id, $from, $session->id)->isEmpty();

        return [
            'id'    => $other->id,
            'title' => $other->titleWithDayPart(),
            'runs'  => $runs->count(),
            'swap'  => $swap,
            // Am Renntag kommt kein Lauf dazu (Jan, 02.01.2027): das Blatt bietet nur „Abbrechen“.
            'race'  => $runs->contains(fn (TrainingSession $s) => $s->type === 'race_prep'),
        ];
    }

    /** Offene Läufe und Rennen eines Tages, ohne `$except`. */
    private function runsOn(int $userId, string $date, int $except)
    {
        return TrainingSession::currentFor($userId)
            ->whereDate('planned_date', $date)
            ->whereIn('status', TrainingSession::OPEN)
            ->where('id', '!=', $except)
            ->orderBy('sort_order')
            ->get()
            ->filter(fn (TrainingSession $s) => $s->isRun() || $s->type === 'race_prep')
            ->values();
    }

    /**
     * Tauschen: die gezogene Einheit auf `$date`, der Lauf dort auf den Tag,
     * den sie frei macht. Beide sind danach gepinnt. Nur, was {@see clash()}
     * als tauschbar meldet: beide offen und verschiebbar, kein Rennen, kein
     * fester Termin, kein vergangener Tag.
     */
    public function swap(TrainingSession $session, string $date): void
    {
        if (! self::canMove($session)) {
            throw new InvalidArgumentException('Diese Einheit lässt sich nicht mehr ändern.');
        }
        $clash = $this->clash($session, $date);
        if (! $clash || ! $clash['swap']) {
            throw new InvalidArgumentException('Tauschen geht hier nicht.');
        }

        $other = TrainingSession::findOrFail($clash['id']);
        $from = $session->planned_date->toDateString();
        $user = $session->user;

        DB::transaction(function () use ($session, $other, $date, $from, $user) {
            // Ein Ruhetag an einem der beiden Tage widerspräche dem Lauf dort.
            TrainingSession::where('user_id', $user->id)
                ->where(fn ($q) => $q->whereDate('planned_date', $date)->orWhereDate('planned_date', $from))
                ->where('status', 'planned')
                ->where('type', 'rest')
                ->get()
                ->each->delete();

            $session->update([
                'planned_date' => $date,
                'status'       => 'planned',
                'sort_order'   => (int) $other->sort_order,
                'pinned_at'    => now(),
            ]);
            $other->update([
                'planned_date' => $from,
                'sort_order'   => (int) TrainingSession::where('user_id', $user->id)
                    ->whereDate('planned_date', $from)->where('id', '!=', $other->id)->max('sort_order') + 1,
                'pinned_at'    => now(),
            ]);
        });

        $this->forgetRecommendation($user);
    }

    public function move(TrainingSession $session, string $date): void
    {
        if (! self::canMove($session)) {
            throw new InvalidArgumentException('Diese Einheit lässt sich nicht mehr ändern.');
        }

        $from = $session->planned_date->toDateString();
        if ($from === $date) {
            return;
        }
        if ($date < today()->toDateString()) {
            throw new InvalidArgumentException('In die Vergangenheit lässt sich nichts verschieben.');
        }

        $user = $session->user;

        TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', $date)
            ->where('status', 'planned')
            ->where('type', 'rest')
            ->get()
            ->each->delete();

        // Die Schritte bleiben: die Einheit ist dieselbe, nur an einem
        // anderen Tag. Hinter alles, was dort schon steht.
        $session->update([
            'planned_date' => $date,
            // Eine verpasste Einheit ist am neuen Tag wieder geplant.
            'status'       => 'planned',
            'sort_order'   => (int) TrainingSession::where('user_id', $user->id)
                ->whereDate('planned_date', $date)->max('sort_order') + 1,
            'pinned_at'    => now(),
        ]);

        if ($session->training_plan_id) {
            $this->sealVacatedDay($user, $from, 'verschoben');
        }

        $this->forgetRecommendation($user);

        if (! $session->training_plan_id) {
            self::clearTodayIfLeft($user, $from);
        }
    }

    public function delete(TrainingSession $session): void
    {
        $this->guard($session);

        $user = $session->user;
        $date = $session->planned_date->toDateString();
        $hadPlan = (bool) $session->training_plan_id;

        $session->delete();

        if ($hadPlan) {
            $this->sealVacatedDay($user, $date, 'gestrichen');
        }

        $this->forgetRecommendation($user);

        if (! $hadPlan) {
            self::clearTodayIfLeft($user, $date);
        }
    }

    /**
     * Ohne Plan gibt es keinen Ruhetag, der den Tag füllt. Ist heute nichts
     * mehr eingeplant, bleibt Heute leer, statt sofort einen neuen
     * Tagesvorschlag zu schreiben (Jan, 28.11.2026: „Leer, Vorschlag nur auf
     * Wunsch“). Gilt fürs Löschen, für „Kein Training heute“ und fürs
     * Verschieben weg von heute (Jan, 29.11.2026).
     */
    public static function clearTodayIfLeft(User $user, string $date): void
    {
        if ($date !== today()->toDateString()) {
            return;
        }

        $stillPlanned = TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', $date)
            ->whereNull('training_plan_id')
            ->where('status', 'planned')
            ->exists();

        if (! $stillPlanned) {
            $user->runnerProfile?->update(['today_cleared_on' => $date]);
        }
    }

    /**
     * Ein Tag, dem die letzte Einheit genommen wurde, bekommt einen Ruhetag.
     *
     * Genau hier entstand das Loch im Plan, und der Hergang ist banal: Jan
     * hatte das Mittwochstraining aus Zeitgruenden abgesagt, die Neuberechnung
     * legte es auf Donnerstag, und dann sagte er dem Coach, er schaffe es
     * doch noch am Mittwoch. Der Coach schob die Einheit zurueck — und
     * `move_training_session` setzte nur `planned_date` um. Der Donnerstag
     * blieb leer zurueck, ohne dass irgendjemand nachsah.
     *
     * Die Kontrolle in `RegeneratePlanJob::sealGaps()` faengt das nicht: sie
     * laeuft in der Neuberechnung, und hier wird keine ausgeloest. Der Tag
     * muss dort geschlossen werden, wo er geleert wird — im Coach-Chat und
     * bei einer Geste in der Liste.
     *
     * Ein Ruhetag ist die ehrliche Darstellung — an dem Tag steht jetzt kein
     * Training. Ein Loch behauptet dagegen gar nichts und sieht in der App
     * aus wie ein Fehler, was es ja auch war.
     */
    public function sealVacatedDay(User $user, string $date, string $why): void
    {
        $stillThere = TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', $date)
            ->exists();

        if ($stillThere) {
            return;
        }

        // Ohne aktiven Plan haette der Ruhetag keinen, an dem er haengt — die
        // Planseite laedt nur Einheiten des aktiven Plans, er waere unsichtbar.
        $plan = TrainingPlan::where('user_id', $user->id)
            ->where('is_active', true)
            ->latest()
            ->first();

        if (! $plan) {
            return;
        }

        TrainingSession::create([
            'user_id'          => $user->id,
            'training_plan_id' => $plan->id,
            'event_id'         => $plan->event_id,
            'planned_date'     => $date,
            'status'           => 'planned',
            'sort_order'       => 0,
            'type'             => 'rest',
            'title'            => 'Ruhetag',
            'description'      => "Die Einheit dieses Tages wurde {$why}.",
            'intensity'        => 'rest',
        ]);
    }

    private function guard(TrainingSession $session): void
    {
        if (! self::canChange($session)) {
            throw new InvalidArgumentException('Diese Einheit lässt sich nicht mehr ändern.');
        }
    }

    /** Die Tagesempfehlung kannte noch den alten Stand. */
    private function forgetRecommendation(User $user): void
    {
        $user->runnerProfile?->update([
            'today_recommendation' => null,
            'recommendation_date'  => null,
        ]);
    }
}
