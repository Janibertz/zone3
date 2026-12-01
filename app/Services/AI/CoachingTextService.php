<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Log;
use App\Services\PaceFormat;

/**
 * Alle erzeugten Texte rund ums Training: Tagesempfehlung, Tagesnachricht,
 * Wochenrueckblick, Rennprognose, Renn-Strategie und -Analyse, Jahresrueckblick.
 */
class CoachingTextService
{
    use TalksToOpenAI;

    /**
     * Build a German weather context block for coaching prompts.
     * Returns '' when no weather is available so prompts stay clean.
     */
    private function weatherContext(?array $weather, bool $coachingHint = true): string
    {
        if (! $weather || ! isset($weather['temp_c'])) {
            return '';
        }

        $parts = ["{$weather['description']}, {$weather['temp_c']}°C"];
        if (($weather['apparent_c'] ?? null) !== null && $weather['apparent_c'] !== $weather['temp_c']) {
            $parts[] = "gefühlt {$weather['apparent_c']}°C";
        }
        if (($weather['precip_prob'] ?? null) !== null) {
            $parts[] = "Regenwahrscheinlichkeit {$weather['precip_prob']}%";
        }
        if (($weather['wind_kmh'] ?? null) !== null) {
            $parts[] = "Wind {$weather['wind_kmh']} km/h";
        }
        $line = implode(', ', $parts);

        $hint = $coachingHint
            ? ' Berücksichtige das in der Empfehlung (bei Hitze >25°C langsamere Pace, Hydration, frühere Tageszeit; bei Kälte <2°C längeres Aufwärmen/Kleidung; bei Regen/Sturm/Gewitter Vorsicht oder Indoor-Alternative).'
            : '';

        return "Wetter heute am Trainingsort: {$line}.{$hint}\n";
    }

    public function generateTodayRecommendation(?array $runnerProfile, ?array $yesterdayActivity, ?array $wellbeingEntry, ?array $goal, array $progress, array $upcomingEvents = [], ?array $todayAvailability = null, ?array $weather = null, ?array $returnToRun = null, ?array $planStart = null, ?array $health = null, ?array $readiness = null, ?string $memory = null): ?array
    {
        $profileText = $runnerProfile ? "Runner Profile:\n- LTHR: {$runnerProfile['threshold_heart_rate']} bpm\n- Max HR: {$runnerProfile['max_heart_rate']} bpm\n" : "Kein Runner Profile vorhanden.\n";
        // Die Tempi aus dem VDOT, wie im Plan. Vorher stand hier nur die
        // gemessene Schwelle — oft leer —, und das Modell erfand für einen
        // HM-unter-1:30-Läufer „locker 9:00–10:00".
        if (! empty($runnerProfile['paces'])) {
            $p = $runnerProfile['paces'];
            $profileText .= "- Trainingstempi (aus dem VDOT, verbindlich): locker {$p['easy']} min/km, Schwelle {$p['threshold']} min/km, Intervalle {$p['interval']} min/km\n";
        } elseif (! empty($runnerProfile['threshold_speed'])) {
            $profileText .= "- Schwellenpace: {$runnerProfile['threshold_speed']} min/km\n";
        }
        $activityText = $yesterdayActivity ? "Letzte Aktivität (gestern, " . ($yesterdayActivity['type'] ?? 'unbekannt') . "):\n- " . round($yesterdayActivity['distance']/1000,2) . " km in " . PaceFormat::hms($yesterdayActivity['moving_time']) . " · Pace: " . ($yesterdayActivity['average_speed'] ? PaceFormat::fromSpeed($yesterdayActivity['average_speed']) : '—') . "\n" : "Keine Aktivität von gestern.\n";
        $wellbeingText = $wellbeingEntry ? "Tagesform heute: Energie {$wellbeingEntry['energy_level']}/10, Schlaf {$wellbeingEntry['sleep_quality']}/10, Muskelkater {$wellbeingEntry['muscle_soreness']}/10, Stress {$wellbeingEntry['stress_level']}/10\n" : "Keine Tagesform eingetragen.\n";
        // Die Notiz stand nie im Prompt. Was der Athlet dort schreibt
        // („Weisheitszahn-OP"), ist oft das Wichtigste des Tages.
        if (! empty($wellbeingEntry['notes'])) {
            $wellbeingText .= 'Notiz des Athleten: "' . mb_substr($wellbeingEntry['notes'], 0, 500) . "\" — nimm sie ernst, sie kann jede andere Regel überstimmen.\n";
        }
        // Die Werte der Uhr von heute Nacht. Bis 18.11.2026 sah der
        // Tagesvorschlag nur die Tagesform — Jans Garmin empfahl einen
        // Ruhetag, Zone3 einen lockeren Lauf.
        if (! empty($health['has_data'])) {
            $wellbeingText .= "Gemessene Werte der Uhr (heute Nacht, gegen die eigene Grundlinie):\n- " . implode("\n- ", $health['lines']) . "\n";
            if (! empty($health['flags'])) {
                $wellbeingText .= 'Auffällig: ' . implode(', ', $health['flags']) . ". Die Messwerte wiegen schwerer als das Gefühl.\n";
            }
        }
        if ($readiness) {
            $wellbeingText .= \App\Services\Readiness\ReadinessService::promptLine($readiness) . "\n";
        }
        $goalText = $goal ? "Ziel: {$goal['name']} (bis {$goal['end_date']})\n" : "Kein aktives Ziel.\n";

        // Upcoming events / taper logic
        $eventsText = '';
        $taperWarning = '';
        if (!empty($upcomingEvents)) {
            $lines = array_map(
                fn ($e) => "- {$e['name']} ({$e['distance_label']}) am {$e['event_date']} (in {$e['days_until']} Tagen)",
                $upcomingEvents
            );
            $eventsText = "Kommende Wettkämpfe:\n" . implode("\n", $lines) . "\n";

            $nearest = $upcomingEvents[0];
            $daysUntil = $nearest['days_until'];
            if ($daysUntil <= 1) {
                $taperWarning = "WICHTIG: Wettkampf morgen oder heute! Kein Training — nur lockeres Einlaufen erlaubt. Empfehle rest oder sehr kurzes easy_run.\n";
            } elseif ($daysUntil <= 3) {
                $taperWarning = "WICHTIG: Wettkampf in {$daysUntil} Tagen! Nur leichtes Regenerationstraining, kein intensiver Reiz. Maximal easy_run, Zone 1–2.\n";
            } elseif ($daysUntil <= 7) {
                $taperWarning = "WICHTIG: Wettkampf in {$daysUntil} Tagen — Tapering-Phase! Kein hartes Training (kein interval, kein tempo_run, kein progressive_run, kein test_run). Nur easy_run oder rest.\n";
            }
        } else {
            $eventsText = "Keine kommenden Wettkämpfe.\n";
        }

        // Today's availability
        $availabilityText = '';
        if ($todayAvailability !== null) {
            if ($todayAvailability['available'] ?? false) {
                $maxMin = $todayAvailability['duration_min'] ?? null;
                $availabilityText = $maxMin
                    ? "Heutige Verfügbarkeit: maximal {$maxMin} Minuten. duration_min darf das NICHT überschreiten.\n"
                    : "Heute verfügbar für Training.\n";
                if (! empty($todayAvailability['fixed'])) {
                    $f = $todayAvailability['fixed'];
                    $availabilityText .= "Heute steht ein fester Termin an: " . ($f['label'] ?? 'Fester Termin') . " (" . ($f['type'] ?? 'interval') . "). Schlage genau diesen Termin vor (gleicher type, Titel = Name des Termins) und keine zweite Laufeinheit.\n";
                }
            } else {
                $availabilityText = "Heute laut Profil kein Training geplant. Empfehle rest.\n";
            }

            if (! empty($todayAvailability['tomorrow_fixed'])) {
                $f = $todayAvailability['tomorrow_fixed'];
                $availabilityText .= "Morgen steht ein fester Termin an: " . ($f['label'] ?? 'Fester Termin') . " (" . ($f['type'] ?? 'interval') . ")."
                    . (in_array($f['type'] ?? 'interval', ['interval', 'tempo_run', 'race_prep'], true)
                        ? " Heute deshalb nichts Hartes, höchstens locker.\n"
                        : "\n");
            }
        }

        $weatherText = $this->weatherContext($weather);

        // Return-to-run build-up: today's session must respect the current step.
        $returnToRunText = '';
        if ($returnToRun && isset($returnToRun['step'])) {
            $label = $returnToRun['trigger_label'] ?? 'Pause';
            $step  = (int) $returnToRun['step'];
            $total = (int) ($returnToRun['total_steps'] ?? 5);
            if ($step >= $total) {
                $returnToRunText = "WIEDEREINSTIEG (nach {$label}): Stufe {$step}/{$total} — der Athlet ist zurück im Normalbetrieb, normale Intensität ist wieder möglich.\n";
            } else {
                $c = $returnToRun['current'] ?? [];
                $returnToRunText = "WICHTIG — WIEDEREINSTIEG nach {$label} (Stufe {$step} von {$total}): Der Athlet baut nach einer Pause behutsam wieder auf. "
                    . "Die heutige Empfehlung MUSS dieser Stufe entsprechen: type=\"" . ($c['type'] ?? 'easy_run') . "\", Zone " . ($c['zone'] ?? '1–2') . ", maximal " . ($c['max_min'] ?? 30) . " Minuten. "
                    . ($c['rule'] ?? '') . " Diese Vorgabe hat Vorrang vor anderen Überlegungen (außer ein Ruhetag ist nötig).\n";
            }
        }

        // Die Zeit bis zum Planstart (09.11.2026, Jan: „Ich beginne erst zum
        // 30.11. … ich bekomme aber keine täglichen Vorschläge mehr"). Bis
        // dahin schreibt der Plan nichts; der Tagesvorschlag überbrückt —
        // ohne den Plan vorwegzunehmen.
        $planStartText = $planStart
            ? "PLANSTART: Der Trainingsplan für {$planStart['race']} beginnt am {$planStart['date']} (in {$planStart['days']} Tagen). Bis dahin die Form halten: überwiegend locker, Umfang nicht steigern, nichts, was den Start gefährdet. Eine kurze lebhafte Einheit ist in Ordnung, wenn die Tagesform es hergibt.\n"
            : '';

        // Stufe 3: was sich der Coach gemerkt hat (Beschwerden zuerst). Es
        // färbt die Wahl, die Zahlen oben und die Regeln gehen vor.
        $memoryText = $memory
            ? "Was du dir über den Athleten gemerkt hast (Vorlieben, Beschwerden, Umstände — berücksichtige es bei der Wahl; Messwerte, Wettkämpfe und Regeln oben gehen vor):\n{$memory}\n"
            : '';

        $prompt = <<<PROMPT
Du bist ein präziser Lauf-Coach. Erstelle eine Trainingsempfehlung für heute als JSON-Objekt.

{$profileText}
{$activityText}
{$wellbeingText}
{$goalText}
{$eventsText}
{$taperWarning}
{$availabilityText}
{$returnToRunText}
{$planStartText}
{$memoryText}{$weatherText}
Antworte NUR mit einem JSON-Objekt (kein Markdown, kein Text davor/danach):
{
  "type": "easy_run|tempo_run|interval|long_run|progressive_run|test_run|rest",
  "title": "Kurzer Titel der Einheit",
  "description": "2-3 Sätze Erklärung warum und wie. Nur auf bevorstehende Wettkämpfe eingehen, keine vergangenen Ereignisse erwähnen.",
  "distance_km": 8.0,
  "duration_min": 50,
  "pace_target": "5:30",
  "zone": 2,
  "intensity": "low|medium|high"
}
PROMPT;

        $content = $this->ai->chat('recommendation', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Antworte ausschließlich mit dem angeforderten JSON-Objekt.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.4, 1000, 30, $this->ai->mini());

        if (!$content) return null;

        $content = preg_replace('/^```(?:json)?\s*/i', '', trim($content));
        $content = preg_replace('/\s*```$/', '', $content);
        $parsed  = json_decode(trim($content), true);

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * Adjust an existing structured recommendation harder or softer.
     * Returns adjusted recommendation array or null on failure.
     */
    public function adjustTodayRecommendation(array $current, string $direction, ?array $runnerProfile, ?array $wellbeingEntry): ?array
    {
        $directionText = $direction === 'harder'
            ? 'Mache die Einheit HÄRTER: mehr Distanz (+15-25%), schnellere Pace, höhere Zone, oder Wechsel zu einem intensiveren Typ (z.B. easy_run → tempo_run).'
            : 'Mache die Einheit SOFTER: weniger Distanz (-15-25%), langsamere Pace, niedrigere Zone, oder Wechsel zu einem ruhigeren Typ (z.B. tempo_run → easy_run).';
        // „Trotzdem trainieren" auf dem Readiness-Ruhetag.
        if ($direction === 'harder' && ($current['type'] ?? null) === 'rest') {
            $directionText = 'Der Athlet möchte trotz niedriger Readiness trainieren. Schlage einen kurzen, lockeren Lauf vor: type easy_run, Zone 1–2, höchstens 30 Minuten, intensity low.';
        }

        $wellbeingText = $wellbeingEntry ? "Tagesform: Energie {$wellbeingEntry['energy_level']}/10, Muskelkater {$wellbeingEntry['muscle_soreness']}/10\n" : '';
        $profileText = $runnerProfile ? "Schwellenpace: {$runnerProfile['threshold_speed']} min/km\n" : '';

        $currentJson = json_encode($current, JSON_UNESCAPED_UNICODE);

        $prompt = <<<PROMPT
Aktuelle Einheit:
{$currentJson}

{$profileText}{$wellbeingText}
Aufgabe: {$directionText}

Antworte NUR mit dem angepassten JSON-Objekt (gleiche Felder wie die Eingabe):
PROMPT;

        $content = $this->ai->chat('adjust_recommendation', [
            ['role' => 'system', 'content' => 'Du bist ein Lauf-Coach. Antworte ausschließlich mit dem angeforderten JSON-Objekt.'],
            ['role' => 'user',   'content' => $prompt],
        ], 0.3, 1000, 30, $this->ai->mini());

        if (!$content) return null;

        $content = preg_replace('/^```(?:json)?\s*/i', '', trim($content));
        $content = preg_replace('/\s*```$/', '', $content);
        $parsed  = json_decode(trim($content), true);

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * Generate a short daily motivational message from the coach.
     * Considers today's session type, upcoming events, and coach personality.
     * Returns a plain string (1–2 sentences) or null on failure.
     */
    public function generateDailyMessage(?string $sessionType, ?string $sessionTitle, ?array $upcomingEvents, ?array $weather = null): ?string
    {
        $sessionText = $sessionType
            ? "Heutige geplante Einheit: {$sessionTitle} (Typ: {$sessionType}).\n"
            : "Heute kein spezifisches Training geplant.\n";

        $eventsText = '';
        if (!empty($upcomingEvents)) {
            $nearest = $upcomingEvents[0];
            $eventsText = "Nächster Wettkampf: {$nearest['name']} in {$nearest['days_until']} Tagen.\n";
        }

        $weatherText = $this->weatherContext($weather, false);

        $prompt = <<<PROMPT
{$sessionText}{$eventsText}{$weatherText}
Schreib eine kurze, motivierende Botschaft (1–2 Sätze) für den Läufer für heute. Sprich ihn direkt an (du). Beziehe das Wetter nur ein, wenn es bemerkenswert ist (sehr warm, kalt, Regen, Sturm). Kein Emoji, keine Anführungszeichen. Nur den reinen Text.
PROMPT;

        $content = $this->ai->chat('daily_message', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Du bist ein ermutigender Lauf-Coach. Antworte nur mit dem reinen Motivationstext.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.8, 700, 30, $this->ai->mini());

        return $content ? trim($content) : null;
    }

    /**
     * Der Wochenrückblick (Stufe 4 „Lernen“, seit 01.12.2026): Sonntagnacht,
     * kleines Modell. Er steht Montag auf Heute, und der Coach liest die
     * letzten vier im Chat — eine Quelle für beides.
     *
     * Eingang: Plan gegen Erledigtes, Aktivitäten ohne Strava-only-Zeilen
     * (Policy §5.3), Tagesform, was der Athlet im Chat geschrieben hat, und
     * die Muster ({@see \App\Services\Coach\CoachPatterns}).
     */
    public function generateWeeklyReview(\App\Models\User $user, string $weekStart, string $weekEnd): ?string
    {
        $activities = $user->activities()
            ->withoutStravaOnly()
            ->whereDate('start_date', '>=', $weekStart)
            ->whereDate('start_date', '<=', $weekEnd)
            ->orderBy('start_date')
            ->get();

        $sessions = \App\Models\TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', '>=', $weekStart)
            ->whereDate('planned_date', '<=', $weekEnd)
            ->where('type', '!=', 'rest')
            ->with('activity')
            ->orderBy('planned_date')->orderBy('sort_order')
            ->get();

        $wellbeing = $user->wellbeingEntries()
            ->whereDate('date', '>=', $weekStart)
            ->whereDate('date', '<=', $weekEnd)
            ->get();

        // Was der Athlet selbst geschrieben hat (ohne Text aus Bildern oder
        // weitergeleiteten Nachrichten — das ist Fremdtext).
        $said = \App\Models\CoachMessage::where('user_id', $user->id)
            ->where('role', 'user')
            ->whereDate('created_at', '>=', $weekStart)
            ->whereDate('created_at', '<=', $weekEnd)
            ->orderBy('created_at')
            ->get()
            ->map(fn ($m) => trim((string) $m->content))
            ->filter()
            ->take(-25)
            ->map(fn ($t) => '- ' . \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', $t), 240))
            ->implode("\n");

        if ($activities->isEmpty() && $sessions->isEmpty() && $wellbeing->isEmpty() && $said === '') {
            return null;
        }

        $statusWord = fn ($s) => match (true) {
            $s->status === 'completed' => 'erledigt',
            $s->status === 'skipped'   => 'ausgelassen' . ($s->skip_reason ? " ({$s->skip_reason})" : ''),
            default                    => 'nicht gemacht',
        };
        $planLines = $sessions->map(function ($s) use ($statusWord) {
            $day   = $s->planned_date->locale('de')->isoFormat('dd');
            $title = $s->planned_snapshot['title'] ?? $s->title;
            $extra = '';
            if ($s->status === 'completed' && $s->activity && ! $s->activity->isStravaOnly() && $s->activity->distance > 0) {
                $extra = ', gelaufen ' . number_format($s->activity->distance / 1000, 1, ',', '') . ' km';
                if ($planned = (float) ($s->planned_snapshot['distance_km'] ?? 0)) {
                    $extra .= ' von ' . number_format($planned, 1, ',', '') . ' km';
                }
            }
            if ($s->rating) $extra .= ", Bewertung {$s->rating}/5";
            if ($s->effort_perceived) $extra .= ", Anstrengung {$s->effort_perceived}/10";

            return "- {$day} {$title}: {$statusWord($s)}{$extra}";
        })->implode("\n");

        $linked = $sessions->pluck('activity_id')->filter()->flip();
        $extraLines = $activities->reject(fn ($a) => isset($linked[$a->id]))->map(function ($a) {
            $day = $a->start_date->locale('de')->isoFormat('dd');
            $km  = $a->distance > 0 ? ', ' . number_format($a->distance / 1000, 1, ',', '') . ' km' : '';

            return "- {$day} {$a->name} ({$a->type}){$km}, " . (int) round(($a->moving_time ?? 0) / 60) . ' min';
        })->implode("\n");

        $runKm = $activities->filter(fn ($a) => in_array($a->type, \App\Models\TrainingSession::RUN_SPORTS, true))
            ->sum(fn ($a) => ($a->distance ?? 0) / 1000);

        $wellbeingLine = '';
        if ($wellbeing->isNotEmpty()) {
            $sick = $wellbeing->where('is_sick', true)->count();
            $wellbeingLine = 'Tagesform im Schnitt: Energie ' . round($wellbeing->avg('energy_level'), 1) . '/10, Schlaf ' . round($wellbeing->avg('sleep_quality'), 1)
                . '/10, Muskelkater ' . round($wellbeing->avg('muscle_soreness'), 1) . '/10' . ($sick > 0 ? ", {$sick} Tage krank" : '');
        }

        $patterns = implode("\n", array_map(fn ($l) => "- {$l}", app(\App\Services\Coach\CoachPatterns::class)->facts($user, \Carbon\CarbonImmutable::parse($weekEnd)->addDay())));

        $from = \Carbon\Carbon::parse($weekStart)->format('d.m.');
        $to   = \Carbon\Carbon::parse($weekEnd)->format('d.m.');
        $blocks = array_filter([
            $planLines !== '' ? "Plan dieser Woche:\n{$planLines}" : 'Kein Plan diese Woche.',
            $extraLines !== '' ? "Zusätzlich trainiert:\n{$extraLines}" : null,
            'Gelaufen insgesamt: ' . number_format($runKm, 1, ',', '') . ' km',
            $wellbeingLine ?: null,
            $said !== '' ? "Was der Athlet dir diese Woche geschrieben hat:\n{$said}" : null,
            $patterns !== '' ? "Muster über die letzten Wochen (von Zone3 erkannt):\n{$patterns}" : null,
        ]);
        $data = implode("\n\n", $blocks);

        $prompt = <<<PROMPT
Schreibe deinem Athleten den Rückblick auf seine Trainingswoche {$from}–{$to}. Er liest ihn Montag in der App, und du selbst liest ihn in den nächsten Wochen wieder, wenn er dir schreibt — halte also fest, was zählt.

{$data}

So schreibst du:
- Höchstens 120 Wörter, drei kurze Absätze, direkte Ansprache (du).
- 1. Was lief (Plan gegen Erledigtes, ehrlich, ohne Übertreibung).
- 2. Was auffiel: Tagesform, ausgefallene oder gekürzte Einheiten und was er dazu geschrieben hat. Ein Muster nur, wenn es diese Woche wieder zu sehen war.
- 3. Ein konkreter Gedanke für die nächste Woche.
- Erfinde nichts, was oben nicht steht. Höchstens drei Zahlen. Kein Markdown, keine Überschriften, kein Emoji.
PROMPT;

        $this->forUser($user->id);

        $text = $this->ai->chat('weekly_review', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Antworte auf Deutsch, kurz und präzise.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.7, 1500, 60, $this->ai->mini(), background: true);

        return ($text && trim($text) !== '') ? trim($text) : null;
    }

    /**
     * Generate a short celebratory PR message from the coach.
     */
    public function generatePrMessage(\App\Models\Activity $activity): ?string
    {
        $km      = number_format(($activity->distance ?? 0) / 1000, 2);
        $min     = round(($activity->moving_time ?? 0) / 60);
        $h       = (int) ($min / 60);
        $m       = $min % 60;
        $timeStr = $h > 0 ? "{$h}h {$m}min" : "{$m}min";
        $name    = $activity->name;

        $prompt = "Der Athlet hat gerade einen neuen persönlichen Rekord aufgestellt: \"{$name}\" – {$km} km in {$timeStr}. " .
                  "Schreib eine kurze, enthusiastische Glückwunschbotschaft als Coach (2–3 Sätze, direkte Anrede, auf Deutsch, mit passendem Emoji).";

        return $this->ai->chat('coach_pr', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Du bist ein begeisterter Lauf-Coach. Feiere echte Leistungen deines Athleten.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.9, 700, 30, $this->ai->mini(), background: true);
    }

    /**
     * Generate a short AI coaching recommendation based on the race prediction.
     *
     * @param array $predictionData  Output from PredictFinishTimeService::predict()
     * @param array $eventData       ['name', 'race_distance', 'target_time_formatted', 'days_until']
     * @param array $recentSessions  Last 5 completed/planned sessions [{type, distance_km, status}]
     * @return string|null
     */
    public function generateRacePredictionText(
        array  $predictionData,
        array  $eventData,
        array  $recentSessions = [],
    ): ?string {
        $predicted = $predictionData['predicted_finish_time'];
        $pace      = $predictionData['predicted_pace'];
        $trend     = $predictionData['prediction_trend'] ?? null;
        $deltaSec  = $predictionData['prediction_target_delta_sec'] ?? null;
        $runCount  = $predictionData['prediction_run_count'] ?? null;
        $basis     = $predictionData['prediction_basis'] ?? null;
        $fromVdot  = $basis !== null;

        // Mit VDOT ist der Trend der Verlauf der Schwelle, sonst die
        // Riegel-Hochrechnung der letzten Läufe. Ohne Trend keine Zeile.
        $trendText = match ($trend) {
            'improving' => $fromVdot ? 'Die Schwelle ist in den letzten Wochen schneller geworden.' : 'Der Athlet verbessert sich – aktuelle Läufe sind schneller als ältere.',
            'declining' => $fromVdot ? 'Die Schwelle ist in den letzten Wochen langsamer geworden.' : 'Die Leistung sinkt leicht – aktuelle Läufe sind langsamer als ältere.',
            'stable'    => $fromVdot ? 'Die Schwelle ist in den letzten Wochen stabil.' : 'Die Leistung ist stabil.',
            default     => null,
        };
        $basisLine = $fromVdot
            ? "Basiert auf: VDOT {$basis}"
            : "Basiert auf: {$runCount} Läufen der letzten 90 Tage";
        $trendLine = $trendText ? "\nTrend: {$trendText}" : '';

        $deltaText = '';
        if ($deltaSec !== null) {
            $absSec    = abs($deltaSec);
            $h         = (int)($absSec / 3600);
            $m         = (int)(($absSec % 3600) / 60);
            $s         = $absSec % 60;
            $formatted = $h > 0
                ? sprintf('%d:%02d:%02d', $h, $m, $s)
                : sprintf('%d:%02d', $m, $s);
            $deltaText = $deltaSec >= 0
                ? "Die Prognose liegt {$formatted} unter der Zielzeit – der Athlet ist auf Kurs."
                : "Der Athlet liegt {$formatted} hinter der Zielzeit zurück.";
        }

        $sessionsText = '';
        if (! empty($recentSessions)) {
            $lines = array_map(fn ($s) => "- {$s['type']} ({$s['distance_km']} km, Status: {$s['status']})", $recentSessions);
            $sessionsText = "\nLetzte Trainingseinheiten:\n" . implode("\n", $lines);
        }

        $prompt = <<<PROMPT
Du bist ein persönlicher Lauf-Coach. Schreibe eine kurze, motivierende Empfehlung (2–3 Sätze) auf Deutsch.

Event: {$eventData['name']} ({$eventData['race_distance']}) in {$eventData['days_until']} Tagen
Zielzeit: {$eventData['target_time_formatted']}
Prognostizierte Finishzeit: {$predicted} (Pace: {$pace}/km)
{$basisLine}{$trendLine}
{$deltaText}{$sessionsText}

Schreibe die Empfehlung direkt (kein "Hallo", keine Einleitung). Maximal 3 Sätze. Sei konkret: Nenne welche Trainingsart hilft und warum. Keine Emojis.
PROMPT;

        return $this->ai->chat('race_prediction_text', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Du bist ein erfahrener Lauf-Coach. Antworte immer auf Deutsch. Sei direkt, sachlich und motivierend. Keine Emojis. Max. 3 Sätze.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.6, 800, 45, $this->ai->mini(), background: true);
    }

    /**
     * Race-day pacing & fueling strategy text.
     *
     * @param array       $eventData ['name', 'race_distance', 'target_time_formatted', 'days_until']
     * @param string      $goalPace  e.g. "5:00"
     * @param array|null  $weather   Output of WeatherService::forUser(), optional
     */
    public function generateRaceStrategy(array $eventData, string $goalPace, ?array $weather = null): ?string
    {
        $weatherText = '';
        if ($weather && isset($weather['temp_c'])) {
            $weatherText = "\nWetter am Ort: {$weather['description']}, {$weather['temp_c']}°C"
                . (($weather['precip_prob'] ?? null) !== null ? ", Regen {$weather['precip_prob']}%" : '')
                . (($weather['wind_kmh'] ?? null) !== null ? ", Wind {$weather['wind_kmh']} km/h" : '')
                . '.';
        }

        $prompt = <<<PROMPT
Du bist ein persönlicher Lauf-Coach. Schreibe eine kompakte Renntag-Strategie (3–5 Sätze) auf Deutsch.

Wettkampf: {$eventData['name']} ({$eventData['race_distance']}) in {$eventData['days_until']} Tagen
Zielzeit: {$eventData['target_time_formatted']}
Zielpace: {$goalPace}/km{$weatherText}

Gehe konkret ein auf: (1) Pacing — gleichmäßig oder leicht negativer Split, erste Kilometer bewusst kontrolliert; (2) Verpflegung passend zur Distanz (bei Halbmarathon/Marathon Gels/Kohlenhydrate + Trinken, bei 5–10 km kaum nötig); (3) ein mentaler Cue für die harte Phase. Falls Wetter genannt und relevant ist (Hitze/Kälte/Regen/Wind), gib einen kurzen Hinweis. Direkt, ohne Einleitung, keine Emojis.
PROMPT;

        return $this->ai->chat('race_strategy', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Du bist ein erfahrener Lauf-Coach. Antworte auf Deutsch, direkt und konkret. Keine Emojis. Max. 5 Sätze.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.6, 900, 45, $this->ai->mini());
    }

    /**
     * Post-race analysis text comparing target vs. actual and pacing.
     *
     * @param array       $eventData  ['name', 'race_distance']
     * @param string|null $targetTime formatted target time (or null)
     * @param array       $actual     ['time', 'pace', 'distance_km', 'splits_text'?]
     */
    public function generateRaceAnalysis(array $eventData, ?string $targetTime, array $actual): ?string
    {
        $targetText = $targetTime ? "Zielzeit: {$targetTime}" : 'Keine Zielzeit gesetzt';
        $splitsText = ! empty($actual['splits_text']) ? "\nSplits (km-weise):\n{$actual['splits_text']}" : '';

        $prompt = <<<PROMPT
Du bist ein persönlicher Lauf-Coach. Schreibe eine Renn-Auswertung (4–6 Sätze) auf Deutsch.

Wettkampf: {$eventData['name']} ({$eventData['race_distance']})
{$targetText}
Tatsächliche Zeit: {$actual['time']} (Pace {$actual['pace']}/km, {$actual['distance_km']} km){$splitsText}

Werte konkret aus: (1) Ziel vs. Ist — Ziel erreicht? Wie groß die Abweichung; (2) Pacing-Konsistenz — gleichmäßig gelaufen oder am Ende eingebrochen (nutze die Splits, falls vorhanden); (3) was gut lief; (4) 1–2 konkrete Learnings fürs nächste Rennen. Direkt, ehrlich und motivierend. Keine Emojis.
PROMPT;

        return $this->ai->chat('race_analysis', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Du bist ein erfahrener Lauf-Coach. Antworte auf Deutsch, ehrlich und konstruktiv. Keine Emojis. 4–6 Sätze.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.6, 1000, 45, $this->ai->mini());
    }

    /**
     * Personal "Wrapped" retrospective text for a period.
     *
     * @param array  $stats       Output of WrappedService::generate()
     * @param string $periodLabel e.g. "2026" or "Juni 2026"
     */
    public function generateWrappedReview(array $stats, string $periodLabel): ?string
    {
        $t = $stats['totals'] ?? [];
        $lines = [
            "Zeitraum: {$periodLabel}",
            'Läufe: ' . ($t['runs'] ?? 0) . ', Distanz: ' . ($t['km'] ?? 0) . ' km, Zeit: ' . ($t['hours'] ?? 0)
                . ' h, Höhenmeter: ' . ($t['elevation'] ?? 0) . ' m, aktive Tage: ' . ($t['active_days'] ?? 0),
        ];
        if (! empty($stats['longest_run']))      $lines[] = "Längster Lauf: {$stats['longest_run']['km']} km";
        if (! empty($stats['fastest_run']))      $lines[] = "Schnellster Lauf: Pace {$stats['fastest_run']['pace']}/km über {$stats['fastest_run']['km']} km";
        if (! empty($stats['favorite_weekday'])) $lines[] = "Lieblings-Wochentag: {$stats['favorite_weekday']['label']}";
        if (! empty($stats['longest_streak']))   $lines[] = "Längste Serie: {$stats['longest_streak']} Tage in Folge";
        if (! empty($stats['prs']['count']))     $lines[] = "Neue persönliche Rekorde: {$stats['prs']['count']}";
        if (! empty($stats['vs_previous'])) {
            $d = $stats['vs_previous']['delta_pct'];
            $lines[] = "Vergleich zu {$stats['vs_previous']['prev_label']}: " . ($d >= 0 ? "+{$d}" : $d) . '% km';
        }
        $data = implode("\n", $lines);

        $prompt = <<<PROMPT
Daten des Athleten für den Rückblick:
{$data}

Schreibe einen kurzen, persönlichen und motivierenden Rückblick (3–5 Sätze) auf Deutsch. Sprich den Athleten direkt an (du). Hebe 1–2 Highlights hervor und schließe ermutigend ab. Keine Aufzählung, kein Markdown, nur Fließtext.
PROMPT;

        return $this->ai->chat('wrapped_review', [
            ['role' => 'system', 'content' => $this->ai->systemPrompt('Du bist ein motivierender Lauf-Coach. Antworte auf Deutsch, warm und persönlich. Nur Fließtext.')],
            ['role' => 'user',   'content' => $prompt],
        ], 0.8, 900, 45, $this->ai->mini());
    }

}
