<?php

namespace App\Models;

use App\Services\Strength\RepDb;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Eine Übung aus dem Kraft-Katalog (siehe `StrengthCatalog`).
 *
 * `key` ist, was das Modell wählt und was an der Einheit gespeichert wird —
 * er ändert sich nie. Ausführung, Schritte, Tipps und Bilder kommen von RepDB
 * (siehe `RepDb`); Name, Gruppe, Vorgaben und Muskeln darf der Admin ändern,
 * eine Einheit zeigt dann den neuen Stand.
 */
class StrengthExercise extends Model
{
    public const GROUPS = [
        'beine' => 'Beine',
        'huefte' => 'Hüfte & Gesäß',
        'waden' => 'Waden & Füße',
        'rumpf' => 'Rumpf',
        'oberkoerper' => 'Oberkörper',
        'sprung' => 'Sprungkraft',
        'mobilitaet' => 'Mobilität',
    ];

    public const EQUIPMENT = [
        'bodyweight' => 'Körpergewicht',
        'band' => 'Band',
        'dumbbells' => 'Kurzhanteln',
        'kettlebell' => 'Kettlebell',
        'gym' => 'Studio',
    ];

    public const LEVELS = [
        'beginner' => 'Einsteiger',
        'intermediate' => 'Fortgeschritten',
        'advanced' => 'Erfahren',
    ];

    /**
     * Garmins Übungsliste (FIT-Profil, `@garmin/fitsdk`): Kategorie → Namen.
     * Nur was hier steht, darf in `garmin_category`/`garmin_name` — ein
     * Tippfehler ließe Garmin das ganze Workout ablehnen.
     *
     * @return array<string, list<string>>
     */
    public static function garminExercises(): array
    {
        static $list = null;

        return $list ??= json_decode(file_get_contents(database_path('data/strength/garmin-exercises.json')), true);
    }

    protected $fillable = [
        'key', 'name', 'instructions', 'group', 'equipment', 'level',
        'default_sets', 'default_reps', 'default_load', 'active', 'sort', 'muscles',
        'repdb_id', 'steps', 'tips', 'tags', 'variation', 'unilateral', 'force_type', 'poses',
    ];

    protected $casts = [
        'equipment' => 'array',
        'muscles' => 'array',
        'active' => 'boolean',
        'default_sets' => 'integer',
        'sort' => 'integer',
        'steps' => 'array',
        'tips' => 'array',
        'tags' => 'array',
        'poses' => 'array',
        'unilateral' => 'boolean',
    ];

    public function aliases(): HasMany
    {
        return $this->hasMany(StrengthExerciseAlias::class);
    }

    /** Die Kennung eines Anbieters, z. B. `HIP_RAISE/KETTLEBELL_SWING` für Garmin. */
    public function aliasFor(string $provider): ?string
    {
        return $this->aliases->firstWhere('provider', $provider)?->external_key;
    }

    /** Garmins Kategorie — aus der Zuordnung, nicht mehr aus einer Spalte. */
    public function getGarminCategoryAttribute(): ?string
    {
        $key = $this->aliasFor(StrengthExerciseAlias::GARMIN);

        return $key ? explode('/', $key, 2)[0] : null;
    }

    public function getGarminNameAttribute(): ?string
    {
        $key = $this->aliasFor(StrengthExerciseAlias::GARMIN);

        return $key && str_contains($key, '/') ? explode('/', $key, 2)[1] : null;
    }

    /**
     * Die Kennung eines Anbieters setzen (null entfernt sie). Eine Kennung,
     * die schon an einer anderen Übung hängt, wandert hierher — der Rückweg
     * aus der Uhr-Datei muss eindeutig bleiben.
     */
    public function setAlias(string $provider, ?string $externalKey): void
    {
        $this->aliases()->where('provider', $provider)->delete();

        if ($externalKey !== null && $externalKey !== '') {
            StrengthExerciseAlias::where('provider', $provider)->where('external_key', $externalKey)->delete();
            $this->aliases()->create(['provider' => $provider, 'external_key' => $externalKey]);
        }

        $this->unsetRelation('aliases');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }

    /**
     * Die Bilder im RepDB-Stil: Start- und Endpose, bei Halte- und
     * Dehnübungen nur eins (dann ist `start` dieses Bild und `end` null).
     *
     * @return array{start: ?string, end: ?string}
     */
    public function images(): array
    {
        $poses = $this->poses ?? [];
        if (! $this->repdb_id || $poses === []) {
            return ['start' => null, 'end' => null];
        }

        $start = in_array('start', $poses, true) ? 'start' : $poses[0];
        $end = in_array('peak', $poses, true) ? 'peak' : null;

        return [
            'start' => RepDb::imageUrl($this->repdb_id, $start),
            'end'   => $end ? RepDb::imageUrl($this->repdb_id, $end) : null,
        ];
    }
}
