<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Activity extends Model
{
    use HasFactory;

    /**
     * Was ein Lauf ist — die eine Liste für die ganze App (02.12.2026, Jan:
     * „alle Läufe zählen, egal welcher Typ“). Straße, Trail und Laufband
     * zählen in Umfang, Woche, „wann zuletzt gelaufen“, Coach, Admin und
     * Wrapped. Vorher prüften rund 30 Stellen nur `Run`, und ein Trail-Lauf
     * fiel dort aus dem Wochenumfang, mit dem der Plan gebaut wird.
     * `TrainingSession::RUN_SPORTS` und `useActivityTypes.js` (Gruppe `run`)
     * sind dieselbe Liste.
     */
    public const RUN_TYPES = ['Run', 'TrailRun', 'VirtualRun'];

    /**
     * Läufe, aus deren Tempo gerechnet wird: Schwelle, Prognose, Bestzeiten.
     * Bewusst nur die Straße — ein Trail-Lauf ist langsamer, und auf dem
     * Laufband ist die Strecke geschätzt (Jan, 02.12.2026).
     */
    public const PACE_RUN_TYPES = ['Run'];

    public const SOURCE_STRAVA = 'strava';
    public const SOURCE_GARMIN = 'garmin';
    public const SOURCE_COROS = 'coros';
    /** Von Hand hochgeladene FIT-Datei (Zwift, Garmin-Connect-Export …). */
    public const SOURCE_FILE = 'file';
    /** Trainings aus Apple Health, gelesen von der iOS-App (08.11.2026). */
    public const SOURCE_APPLE = 'apple';
    /** Polar AccessLink (13.11.2026). Kennung = Startzeit, Polars ID ist ein Hash-String. */
    public const SOURCE_POLAR = 'polar';
    /** WHOOP (13.11.2026). Kennung = Startzeit, WHOOPs ID ist eine UUID (`whoop_workout_id`). */
    public const SOURCE_WHOOP = 'whoop';
    /**
     * intervals.icu (15.11.2026), nur Zwift-Fahrten. Kennung = Startzeit,
     * intervals' ID ist ein String (`intervals_activity_id`). Keine wählbare
     * Aktivitätsquelle: Zwift-Fahrten kommen immer, wie bei Strava.
     */
    public const SOURCE_INTERVALS = 'intervals';
    /**
     * ROUVY (18.11.2026), Fahrten aus ROUVY. Kennung = Startzeit, ROUVYs ID
     * ist ein String (`rouvy_activity_id`). Keine wählbare Aktivitätsquelle:
     * ROUVY-Fahrten kommen immer, wie Zwift über intervals.icu.
     */
    public const SOURCE_ROUVY = 'rouvy';
    /**
     * Suunto Cloud API (03.12.2026). Kennung = Startzeit, Suuntos
     * `workoutKey` ist ein String (`suunto_workout_key`).
     */
    public const SOURCE_SUUNTO = 'suunto';
    /**
     * Trainings aus Health Connect, gelesen von der Android-App (08.12.2026).
     * Kennung = Startzeit wie bei Apple Health.
     */
    public const SOURCE_HEALTH_CONNECT = 'health_connect';
    /**
     * In Zone3 selbst gefahren (Zone3 Ride, 23.12.2026): der Browser bzw. die
     * App steuert den Smart-Trainer und schickt die Fahrt. Kennung = Startzeit.
     */
    public const SOURCE_RIDE = 'ride';

    /** Je Quelle die Spalte mit ihrer ID. Eine Zeile kann beide tragen. */
    public const ID_COLUMNS = [
        self::SOURCE_STRAVA => 'strava_id',
        self::SOURCE_GARMIN => 'garmin_activity_id',
        self::SOURCE_COROS  => 'coros_label_id',
        self::SOURCE_FILE   => 'file_start',
        self::SOURCE_APPLE  => 'apple_start',
        self::SOURCE_POLAR  => 'polar_start',
        self::SOURCE_WHOOP  => 'whoop_start',
        self::SOURCE_INTERVALS => 'intervals_start',
        self::SOURCE_ROUVY  => 'rouvy_start',
        self::SOURCE_SUUNTO => 'suunto_start',
        self::SOURCE_HEALTH_CONNECT => 'health_connect_start',
        self::SOURCE_RIDE => 'ride_start',
    ];

    /**
     * Nur Zeilen, die auch eine andere Quelle als Strava kennt (Strava API
     * Policy §5.3: keine Strava-Daten in KI, auch nicht im Kontextfenster).
     * Hat eine Uhr dieselbe Einheit angehängt, zählt sie. Dieselbe Regel wie
     * `TrainingLoadService::calculate(withoutStrava: true)`.
     */
    public function scopeWithoutStravaOnly($query)
    {
        return $query->where(function ($q) {
            foreach (self::ID_COLUMNS as $source => $column) {
                if ($source !== self::SOURCE_STRAVA) {
                    $q->orWhereNotNull($column);
                }
            }
        });
    }

    /** Nur Strava, keine andere Quelle: diese Zeile darf nicht in einen Prompt. */
    public function isStravaOnly(): bool
    {
        foreach (self::ID_COLUMNS as $source => $column) {
            if ($source !== self::SOURCE_STRAVA && filled($this->{$column})) {
                return false;
            }
        }

        return filled($this->strava_id);
    }

    /** Wie die Quelle in der Oberfläche heißt. */
    public const SOURCE_LABELS = [
        self::SOURCE_STRAVA => 'Strava',
        self::SOURCE_GARMIN => 'Garmin',
        self::SOURCE_COROS  => 'COROS',
        self::SOURCE_FILE   => 'FIT-Datei',
        self::SOURCE_APPLE  => 'Apple Health',
        self::SOURCE_POLAR  => 'Polar',
        self::SOURCE_WHOOP  => 'WHOOP',
        self::SOURCE_INTERVALS => 'intervals.icu',
        self::SOURCE_ROUVY  => 'ROUVY',
        self::SOURCE_SUUNTO => 'Suunto',
        self::SOURCE_HEALTH_CONNECT => 'Health Connect',
        self::SOURCE_RIDE => 'Zone3 Ride',
    ];

    /**
     * Sportfamilien für den Duplikat-Abgleich: ein Laufband-Lauf bei Garmin
     * und ein „Run“ bei Strava sind dieselbe Einheit, ein Lauf und eine
     * Fahrt zur selben Zeit nicht.
     */
    private const FAMILIES = [
        'run'  => self::RUN_TYPES,
        'ride' => ['Ride', 'VirtualRide', 'EBikeRide', 'MountainBikeRide', 'GravelRide'],
        'swim' => ['Swim'],
    ];

    protected $fillable = [
        'user_id',
        'strava_id',
        'garmin_activity_id',
        'coros_label_id',
        'file_start',
        'apple_start',
        'polar_start',
        'whoop_start',
        'whoop_workout_id',
        'intervals_start',
        'intervals_activity_id',
        'rouvy_start',
        'rouvy_activity_id',
        'suunto_start',
        'suunto_workout_key',
        'health_connect_start',
        'ride_start',
        'source',
        'device_name',
        'name',
        'description',
        'type',
        'distance',
        'moving_time',
        'elapsed_time',
        'total_elevation_gain',
        'average_speed',
        'average_watts',
        'weighted_average_watts',
        'device_watts',
        'laps',
        'strength_sets',
        'strength_sets_edited_at',
        'max_speed',
        'average_heartrate',
        'max_heartrate',
        'start_date',
        'location_city',
        'location_state',
        'location_country',
        'polyline',
        'weather',
        'best_efforts_synced_at',
        'start_lat',
        'start_lng',
    ];

    protected $casts = [
        'start_date'             => 'datetime',
        'polyline'               => 'array',
        'laps'                   => 'array',
        'strength_sets'          => 'array',
        'strength_sets_edited_at' => 'datetime',
        'weather'                => 'array',
        'best_efforts_synced_at' => 'datetime',
        'start_lat'              => 'float',
        'start_lng'              => 'float',
        'device_watts'           => 'boolean',
    ];

    /**
     * Der Name für die Oberfläche geht bei jeder Ausgabe ans Frontend mit
     * ({@see displayName()}). Gelesen wird dort `display_name`, nie `name`.
     */
    protected $appends = ['display_name'];

    /**
     * All columns except the heavy `polyline` / `laps` JSON blobs.
     * Use for list/summary queries where the route map is not rendered,
     * to avoid loading (and serializing) large GPS payloads.
     */
    public const SUMMARY_COLUMNS = [
        'id', 'user_id', 'strava_id', 'garmin_activity_id', 'coros_label_id', 'source', 'name', 'description', 'type',
        'distance', 'moving_time', 'elapsed_time', 'total_elevation_gain',
        'average_speed', 'average_watts', 'weighted_average_watts', 'device_watts', 'max_speed', 'average_heartrate',
        'start_date', 'location_city', 'location_state', 'location_country',
        'created_at', 'updated_at',
    ];

    /** Ist diese Sportart ein Lauf (Straße, Trail, Laufband)? */
    public static function isRunType(?string $type): bool
    {
        return in_array($type, self::RUN_TYPES, true);
    }

    /** Zählt diese Sportart für Tempo-Rechnungen (Schwelle, Prognose, Bestzeiten)? */
    public static function countsForPace(?string $type): bool
    {
        return in_array($type, self::PACE_RUN_TYPES, true);
    }

    public function isRun(): bool
    {
        return self::isRunType($this->type);
    }

    /** Alle Läufe. */
    public function scopeRuns($query)
    {
        return $query->whereIn('type', self::RUN_TYPES);
    }

    /** Nur Läufe, aus deren Tempo gerechnet wird. */
    public function scopePaceRuns($query)
    {
        return $query->whereIn('type', self::PACE_RUN_TYPES);
    }

    public static function sportFamily(?string $type): string
    {
        foreach (self::FAMILIES as $family => $types) {
            if (in_array($type, $types, true)) {
                return $family;
            }
        }

        return 'other:' . $type;
    }

    /**
     * `start_date` steht in der Zeitzone der App (Europe/Berlin), wie jedes
     * andere Datum in Zone3. Bis zum 22.11.2026 stand hier die UTC-Uhrzeit,
     * gelesen wurde sie aber als Berliner Zeit: Jans Lauf um 9:44 zeigte
     * 8:44, und kurz nach Mitternacht zählte ein Lauf zum Vortag. Jede Quelle
     * liefert einen Zeitpunkt mit Zone (Strava `…Z`, sonst UTC-Sekunden);
     * hier wird er einmal umgerechnet. Ein Text ohne Zone gilt als Berliner
     * Zeit.
     */
    protected function startDate(): Attribute
    {
        return Attribute::make(
            set: function ($value) {
                if ($value === null || $value === '') {
                    return null;
                }

                $date = match (true) {
                    $value instanceof DateTimeInterface => CarbonImmutable::instance($value),
                    is_numeric($value)                  => CarbonImmutable::createFromTimestampUTC((int) $value),
                    default                             => CarbonImmutable::parse($value),
                };

                return $date->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            },
        );
    }

    /**
     * Garmins eigene Namen für eine Aktivität ohne Workout: „<Ort> Laufen“.
     * Nur Wörter, die Garmin so vergibt — alles andere bleibt stehen.
     */
    private const GARMIN_TYPE_WORDS = [
        'Trail Running', 'Running', 'Walking', 'Cycling', 'Hiking',
        'Laufen', 'Gehen', 'Radfahren', 'Wandern',
    ];

    /** Apps, die „<App> - <Strecke>“ schreiben: das ist kein Ort. */
    private const NAME_PREFIX_APPS = ['zwift', 'rouvy', 'mywhoosh'];

    /**
     * Der Name, wie ihn der Athlet liest (04.12.2026, Design-Prüfung, Jan:
     * „Go“). Garmin setzt den Ort vor jeden Namen: „Hannover - Lockerer
     * Erhaltungslauf“ (Workout von der Uhr) und „Hannover Gehen“ (ohne
     * Workout). In der Liste stand so in jeder Zeile zuerst „Hannover“, und
     * der Name der Einheit war abgeschnitten. Der Ort steht auf der Karte.
     *
     * Bewusst eng: nur Zeilen, deren Name von Garmin stammt (`source`), nur
     * die beiden Muster, und links nie eine Ziffer („5 km - locker“ ist ein
     * eigener Name). Was nicht passt, bleibt, wie es ist. `name` selbst
     * bleibt unverändert: Suche, Admin und Prompts lesen ihn weiter.
     *
     * Wer nur einzelne Spalten lädt, lädt `source` mit — ohne sie bleibt der
     * Name roh.
     */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn () => self::cleanName($this->attributes['name'] ?? null, $this->attributes['source'] ?? null));
    }

    public static function cleanName(?string $name, ?string $source): string
    {
        $name = trim((string) $name);

        if ($name === '' || $source !== self::SOURCE_GARMIN) {
            return $name;
        }

        if (preg_match('/^(?<place>[^\d]{2,40}?) - (?<rest>\S.*)$/u', $name, $m)
            && ! in_array(mb_strtolower(trim($m['place'])), self::NAME_PREFIX_APPS, true)) {
            return trim($m['rest']);
        }

        foreach (self::GARMIN_TYPE_WORDS as $word) {
            if (preg_match('/^[^\d]{2,40} ' . preg_quote($word, '/') . '$/u', $name)) {
                return $word;
            }
        }

        return $name;
    }

    /** Eine Radfahrt unter dieser Strecke ist ein Weg, kein Training. */
    public const EVERYDAY_RIDE_BELOW_M = 5000;

    /** Eine Wanderung unter dieser Dauer zählt wie ein Spaziergang (wie bei der Coach-Nachricht). */
    public const EVERYDAY_HIKE_BELOW_S = 3600;

    /**
     * Alltag statt Training (04.12.2026, Design-Prüfung): Gehen, eine kurze
     * Wanderung, eine kurze Fahrt mit dem Rad (der Weg zur Arbeit). In Jans
     * Liste standen 43 Spaziergänge und 18 Fahrten unter 5 km zwischen den
     * Läufen. Die Aktivitätenliste sammelt sie je Woche in einer Zeile.
     *
     * Eine Fahrt ohne Strecke (Spinning ohne Sensor) ist kein Weg, und eine
     * Fahrt auf der Rolle nie. Gerechnet wird nur aus den Spalten der Zeile
     * (`type`, `distance`, `moving_time`).
     */
    public function isEveryday(): bool
    {
        return match (true) {
            $this->type === 'Walk' => true,
            $this->type === 'Hike' => (int) ($this->moving_time ?: $this->elapsed_time) < self::EVERYDAY_HIKE_BELOW_S,
            in_array($this->type, ['Ride', 'EBikeRide'], true)
                => $this->distance > 0 && $this->distance < self::EVERYDAY_RIDE_BELOW_M,
            default => false,
        };
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Messpunkte alle 2 s (nur Uhr-Quellen). */
    public function stream()
    {
        return $this->hasOne(ActivityStream::class);
    }

    public function bestEfforts()
    {
        return $this->hasMany(BestEffort::class);
    }

    /**
     * Woher die Zeile kam, als Name für die Oberfläche. Die Planseite schrieb
     * bis zum 30.10.2026 fest „aus Strava“ — auch unter Garmin-Läufen.
     */
    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[$this->source] ?? self::SOURCE_LABELS[self::SOURCE_STRAVA];
    }
}
