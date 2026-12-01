<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StrengthExercise;
use App\Models\StrengthExerciseAlias;
use App\Services\Strength\Muscles;
use App\Services\Strength\StrengthCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Der Kraft-Katalog im Admin (05.11.2026, seit 01.12.2026 aus RepDB).
 *
 * Alle 708 RepDB-Übungen stehen im Katalog, der Admin schaltet sie an und
 * aus und passt Name, Gruppe, Vorgaben, Muskeln und die Garmin-Zuordnung an.
 * Ausführung und Bilder kommen von RepDB, damit alles einen Stil hat — neue
 * Übungen von Hand gibt es deshalb nicht mehr (Jan). Gelöscht wird nie: alte
 * Einheiten verweisen über den Schlüssel auf die Übung, und eine gelöschte
 * Übung stünde dort ohne Bild und Ausführung. „Aus" nimmt sie nur aus der
 * Auswahl für neue Einheiten.
 */
class AdminStrengthExerciseController extends Controller
{
    public function index(StrengthCatalog $catalog): Response
    {
        return Inertia::render('Admin/StrengthExercises/Index', [
            'exercises' => $catalog->all()->map(fn (StrengthExercise $e) => [
                'id'              => $e->id,
                'key'             => $e->key,
                'name'            => $e->name,
                'group'           => $e->group,
                'equipment'       => $e->equipment ?? [],
                'level'           => $e->level,
                'default_sets'    => $e->default_sets,
                'default_reps'    => $e->default_reps,
                'default_load'    => $e->default_load,
                'active'          => $e->active,
                'garmin_category' => $e->garmin_category,
                'garmin_name'     => $e->garmin_name,
                'muscles'         => Muscles::clean($e->muscles['primary'] ?? [], $e->muscles['secondary'] ?? []),
                'images'          => $e->images(),
            ])->values(),
            'groups'    => StrengthExercise::GROUPS,
            'equipment' => StrengthExercise::EQUIPMENT,
            'levels'    => StrengthExercise::LEVELS,
            'garmin'    => StrengthExercise::garminExercises(),
            'muscles'   => Muscles::LABELS,
        ]);
    }

    public function update(Request $request, StrengthExercise $exercise): RedirectResponse
    {
        $data = $this->validated($request);
        $garmin = $this->pullGarmin($data);

        $exercise->update($data);
        $exercise->setAlias(StrengthExerciseAlias::GARMIN, $garmin);

        return back()->with('success', "„{$exercise->name}“ gespeichert.");
    }

    public function toggle(StrengthExercise $exercise): RedirectResponse
    {
        $exercise->update(['active' => ! $exercise->active]);

        return back()->with('success', $exercise->active
            ? "„{$exercise->name}“ ist wieder in der Auswahl."
            : "„{$exercise->name}“ kommt in neuen Einheiten nicht mehr vor.");
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name'           => 'required|string|max:120',
            'group'          => ['required', Rule::in(array_keys(StrengthExercise::GROUPS))],
            'equipment'      => 'required|array|min:1',
            'equipment.*'    => [Rule::in(array_keys(StrengthExercise::EQUIPMENT))],
            'level'          => ['required', Rule::in(array_keys(StrengthExercise::LEVELS))],
            'default_sets'   => 'required|integer|min:1|max:10',
            'default_reps'   => 'required|string|max:30',
            'default_load'   => 'nullable|string|max:60',
            'garmin_category' => ['nullable', Rule::in(array_keys(StrengthExercise::garminExercises()))],
            'garmin_name'    => ['nullable', 'required_with:garmin_category', function ($attr, $value, $fail) use ($request) {
                $names = StrengthExercise::garminExercises()[$request->input('garmin_category')] ?? [];
                if ($value !== null && ! in_array($value, $names, true)) {
                    $fail('Diesen Namen kennt Garmin in der Kategorie nicht.');
                }
            }],
            'muscles'             => 'nullable|array',
            'muscles.primary'     => 'nullable|array',
            'muscles.primary.*'   => [Rule::in(array_keys(Muscles::LABELS))],
            'muscles.secondary'   => 'nullable|array',
            'muscles.secondary.*' => [Rule::in(array_keys(Muscles::LABELS))],
        ]);

        // Für die Körpergrafik. Ein Muskel ist entweder Haupt- oder Nebenmuskel.
        // Ohne Angabe bleibt, was da ist.
        if ($request->has('muscles')) {
            $data['muscles'] = Muscles::clean($data['muscles']['primary'] ?? [], $data['muscles']['secondary'] ?? []);
        }

        return $data;
    }

    /** Garmins Kategorie und Name aus dem Formular → eine Kennung der Zuordnung. */
    private function pullGarmin(array &$data): ?string
    {
        $key = StrengthExerciseAlias::garminKey($data['garmin_category'] ?? null, $data['garmin_name'] ?? null);
        unset($data['garmin_category'], $data['garmin_name']);

        return $key;
    }
}
