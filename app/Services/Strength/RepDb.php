<?php

namespace App\Services\Strength;

/**
 * Übersetzt RepDB-Einträge in unseren Kraft-Katalog (01.12.2026).
 *
 * RepDB (https://repdb.co, kostenlose Stufe) liefert 708 Übungen mit
 * deutschem Text und Zeichnungen in einem Stil: Start- und Endpose, bei
 * Halte- und Dehnübungen ein Bild. Die Daten liegen in
 * `database/data/strength/repdb.json`, die Bilder in
 * `public/images/exercises/<id>-<pose>.webp` — im Betrieb fragt Zone3
 * RepDB nie.
 *
 * Lizenz (RepDB Free Tier v1.0): Nutzung in Apps und Websites mit sichtbarem
 * Link „Exercise data by RepDB (repdb.co)" (steht auf der Mehr-Seite), keine
 * Weitergabe als Datensatz oder API, die Bilder nie als Vorlage für
 * Bild-KI. Übungsnamen an das Sprachmodell zu geben ist davon nicht berührt.
 */
class RepDb
{
    public const CREDIT = 'Exercise data by RepDB (repdb.co)';
    public const URL = 'https://repdb.co';

    /** RepDB-Muskeln → Flächen der Körpergrafik ({@see Muscles::LABELS}). */
    public const MUSCLES = [
        'gluteus_maximus'           => 'glutes',
        'gluteus_medius'            => 'glutes',
        'abductors'                 => 'glutes',
        'hamstrings'                => 'hamstrings',
        'quadriceps'                => 'quads',
        'adductors'                 => 'adductors',
        'anterior_deltoid'          => 'shoulders',
        'lateral_deltoid'           => 'shoulders',
        'posterior_deltoid'         => 'shoulders',
        'infraspinatus_teres_minor' => 'shoulders',
        'supraspinatus'             => 'shoulders',
        'triceps_brachii'           => 'triceps',
        'biceps_brachii'            => 'biceps',
        'brachialis'                => 'biceps',
        'brachioradialis'           => 'biceps',
        'erector_spinae'            => 'lower_back',
        'quadratus_lumborum'        => 'lower_back',
        'trapezius'                 => 'traps',
        'rhomboids'                 => 'traps',
        'rectus_abdominis'          => 'abs',
        'transverse_abdominis'      => 'abs',
        'obliques'                  => 'obliques',
        'pectoralis_major'          => 'chest',
        'serratus_anterior'         => 'chest',
        'latissimus_dorsi'          => 'lats',
        'hip_flexors'               => 'hip_flexors',
        'gastrocnemius'             => 'calves',
        'soleus'                    => 'calves',
        'tibialis_anterior'         => 'shins',
    ];

    /** RepDB-Geräte, die zu Hause gehen. Alles andere ist „Studio". */
    private const EQUIPMENT = [
        'dumbbell'        => 'dumbbells',
        'kettlebell'      => 'kettlebell',
        'resistance_band' => 'band',
        'loop_band'       => 'band',
        // Bank, Kiste und Ball ersetzt zu Hause ein Stuhl, eine Treppe, ein Sofa.
        'flat_bench'      => 'bodyweight',
        'plyo_box'        => 'bodyweight',
    ];

    /** @return list<array> */
    public static function exercises(): array
    {
        static $list = null;

        return $list ??= json_decode(file_get_contents(database_path('data/strength/repdb.json')), true)['exercises'];
    }

    /** Unser Schlüssel für eine neue RepDB-Übung: `single-leg-calf-raise` → `single_leg_calf_raise`. */
    public static function key(string $id): string
    {
        return substr(str_replace('-', '_', $id), 0, 60);
    }

    /** @return list<string> */
    public static function equipment(?string $equipment): array
    {
        if ($equipment === null) {
            return ['bodyweight'];
        }

        return [self::EQUIPMENT[$equipment] ?? 'gym'];
    }

    public static function group(array $x): string
    {
        $primary = $x['primary'] ?? [];

        return match (true) {
            $x['category'] === 'stretching'                                    => 'mobilitaet',
            $x['category'] === 'plyometrics', $x['category'] === 'cardio'      => 'sprung',
            $x['body_part'] === 'lower_legs'                                   => 'waden',
            $x['body_part'] === 'core'                                         => 'rumpf',
            $x['body_part'] === 'upper_legs' => array_intersect($primary, ['quadriceps', 'adductors']) !== [] ? 'beine' : 'huefte',
            in_array($x['body_part'], ['back', 'full_body'], true)
                && array_intersect($primary, ['gluteus_maximus', 'hamstrings']) !== [] => 'huefte',
            $x['body_part'] === 'back' && $primary === ['erector_spinae']      => 'rumpf',
            default                                                            => 'oberkoerper',
        };
    }

    /** Sätze und Wiederholungen als Vorgabe für das Grundprogramm. */
    public static function defaults(array $x): array
    {
        $side = $x['unilateral'] ? ' je Seite' : '';

        return match (true) {
            $x['category'] === 'stretching' && $x['force'] === 'static' => [2, '30 s'.$side],
            $x['category'] === 'stretching'                             => [2, '10'.$side],
            $x['force'] === 'static'                                    => [3, '30 s'.$side],
            $x['category'] === 'plyometrics'                            => [3, '8'.$side],
            default                                                     => [3, '10'.$side],
        };
    }

    /** @return array{primary: list<string>, secondary: list<string>} */
    public static function muscles(array $x): array
    {
        $map = fn (array $list) => array_values(array_unique(array_filter(array_map(fn ($m) => self::MUSCLES[$m] ?? null, $list))));

        return Muscles::clean($map($x['primary'] ?? []), $map($x['secondary'] ?? []));
    }

    /** Öffentliche Adresse eines Bildes; die Dateien liegen unter public/. */
    public static function imageUrl(string $repdbId, string $pose): string
    {
        return '/images/exercises/'.$repdbId.'-'.$pose.'.webp';
    }
}
