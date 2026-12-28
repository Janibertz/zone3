<?php

namespace App\Http\Controllers;

use App\Jobs\RecommendForWellbeingJob;
use App\Models\WellbeingEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;

class WellbeingController extends Controller
{
    /**
     * Der heutige Eintrag, sonst null. Bis 04.12.2026 kam ohne Eintrag ein
     * erfundener mit lauter 5en zurück, und das Formular startete damit
     * vorausgefüllt — gegen „ohne Vorauswahl“ (Befund P2-14).
     */
    public function today()
    {
        $entry = Auth::user()->wellbeingEntries()
            ->whereDate('date', Carbon::today())
            ->first();

        return response()->json($entry);
    }

    /**
     * Store wellbeing entry for today
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'energy_level' => 'required|integer|min:1|max:10',
            'mood' => 'required|integer|min:1|max:10',
            'sleep_quality' => 'required|integer|min:1|max:10',
            'muscle_soreness' => 'required|integer|min:1|max:10',
            'stress_level' => 'required|integer|min:1|max:10',
            'notes' => 'nullable|string|max:500',
            'is_sick' => 'boolean',
            'is_injured' => 'boolean',
            // Ohne Netz eingetragen (28.12.2026): der Tag, an dem es war, und wann.
            'date' => 'nullable|date_format:Y-m-d|after_or_equal:'.Carbon::today()->subDays(7)->toDateString().'|before_or_equal:'.Carbon::today()->toDateString(),
            'recorded_at' => 'nullable|date',
            'force' => 'boolean',
        ]);

        $user = Auth::user();
        $today = Carbon::today();
        $day = isset($validated['date']) ? Carbon::parse($validated['date'])->startOfDay() : $today;

        // Find existing entry for the day or create new
        $entry = $user->wellbeingEntries()
            ->whereDate('date', $day)
            ->first() ?? new WellbeingEntry(['date' => $day]);

        // Aus der Warteschlange: wurde der Tag inzwischen woanders eingetragen,
        // entscheidet der Athlet (Board H), statt still zu überschreiben.
        $recorded = isset($validated['recorded_at']) ? Carbon::parse($validated['recorded_at']) : null;
        if ($request->hasHeader('X-Zone3-Queued') && $recorded && $entry->exists
            && $entry->updated_at?->gt($recorded) && empty($validated['force'])) {
            return response()->json([
                'message'  => 'Für diesen Tag ist schon eine Tagesform eingetragen.',
                'conflict' => [
                    'at'     => $entry->updated_at->toIso8601String(),
                    'theirs' => $this->summary($entry->toArray()),
                    'mine'   => $this->summary($validated),
                ],
            ], 409);
        }

        unset($validated['date'], $validated['recorded_at'], $validated['force']);
        $entry->fill($validated);
        $entry->user_id = $user->id;
        $entry->save();

        // Prüft die heutige Planeinheit — auch beim Ändern der Tagesform.
        // Ein nachgereichter Eintrag von gestern prüft nichts mehr.
        $hasPlannedSession = $day->isSameDay($today) && RecommendForWellbeingJob::start($user, $entry);

        $message = $hasPlannedSession
            ? 'Tagesform gespeichert! Der Coach prüft deine heutige Einheit.'
            : 'Tagesform gespeichert! 💪';

        return response()->json([
            'success'       => true,
            'message'       => $message,
            'entry'         => $entry,
            'status'        => $entry->getStatus(),
            'score'         => $entry->getWellbeingScore(),
            'plan_adjusted' => $hasPlannedSession,
            'check_id'      => $hasPlannedSession ? $entry->id : null,
        ]);
    }

    /**
     * Wie ist die Prüfung der heutigen Einheit ausgegangen? `pending`,
     * `changed` (Vorschlag liegt auf Heute), `unchanged`, `failed`, oder
     * null, wenn nichts bekannt ist.
     */
    public function check(WellbeingEntry $entry)
    {
        abort_unless($entry->user_id === Auth::id(), 404);

        return response()->json(['status' => RecommendForWellbeingJob::status($entry->id)]);
    }

    /** „Energie 8 · Schlaf 7 …“ für die Wahl bei einer Doppelung. */
    private function summary(array $v): array
    {
        return array_filter([
            'Energie'     => $v['energy_level'] ?? null,
            'Schlaf'      => $v['sleep_quality'] ?? null,
            'Kater'       => $v['muscle_soreness'] ?? null,
            'Stress'      => $v['stress_level'] ?? null,
        ], fn ($x) => $x !== null);
    }
}
