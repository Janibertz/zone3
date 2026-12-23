<?php

namespace App\Services\Points;

/**
 * Trainingsraum und Trainingsplatz (Paket P3, 23.12.2026, Boards „Raum“ und
 * „Trainingsplatz“ im Canvas „Zone3 Punkte und Avatar“). Die eine Stelle für
 * alles, was man in Raum und Platz kaufen, verdienen und auswählen kann.
 *
 * Schlüssel `raum.<sport>.<fach>.<name>` und `platz.<sport>.<name>`, nie
 * umbenennen: sie stehen in `avatar_items`. Gekauft wird mit denselben Punkten
 * wie im Shop, gewählt wird in `users.avatar_look['raum'|'platz']`.
 * Basis = Grundausstattung, gehört jedem. Stufen wie im Avatar-Katalog:
 * Selten ab Stufe 3, Top ab Stufe 6.
 */
class SpaceCatalog
{
    public const ROOM_NAMES = ['run' => 'Laufkeller', 'bike' => 'Schmerzhöhle', 'swim' => 'Beckenrand'];

    private const WALL = ['WAND', 'Farbe', [
        ['beton', 'Beton', '#3A3A46', 'basis', '#3A3A46'],
        ['nachtblau', 'Nachtblau', '#1B2A5A', 'gut', '#1B2A5A', 150],
        ['wald', 'Wald', '#1E4A36', 'gut', '#1E4A36', 200],
        ['ziegel', 'Ziegel', '#7A3324', 'selten', '#7A3324', 400],
    ]];

    private const FLOOR = ['BODEN', 'Matten und Holz', [
        ['gummi', 'Gummi', '#22222C', 'basis', '#22222C'],
        ['holz', 'Holz', '#6B4A2E', 'gut', '#6B4A2E', 300],
        ['tartan', 'Tartan', '#B8452E', 'top', '#B8452E', 900],
    ]];

    private const NEON = ['LICHT', 'leuchtet beim Training', [
        ['aus', 'Aus', '#2A2A35', 'basis', 'none'],
        ['orange', 'Orange', '#FF7A1A', 'gut', '#FF7A1A', 150],
        ['lime', 'Lime', '#C6F432', 'selten', '#C6F432', 350],
        ['pink', 'Pink', '#FF4D6D', 'selten', '#FF4D6D', 350],
    ]];

    private const POSTER = ['POSTER', 'dein nächstes Rennen', [
        ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
        ['rennen', 'Dein Rennen', '#FFC21A', 'gut', 'race', 150],
        ['sub90', 'Sub 90', '#C6F432', 'legend', 'sub', 0, 'sub90'],
    ]];

    private const SHELF = ['REGAL', 'Pokale aus Rennen', [
        ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
        ['pokale', 'Pokalregal', '#C8792E', 'gut', 'shelf', 200],
        ['medaillen', 'Medaillenwand', '#FFC21A', 'selten', 'medals', 0, 'race'],
    ]];

    private const FAN = ['VENTILATOR', 'Pflicht drinnen', [
        ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
        ['klein', 'Klein', '#A8A8B8', 'basis', 'small'],
        ['turbo', 'Turbo', '#C6F432', 'selten', 'big', 600],
    ]];

    private const SCREEN = ['BILDSCHIRM', 'zeigt dein Workout', [
        ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
        ['tablet', 'Tablet', '#16161E', 'basis', 'tab'],
        ['fernseher', 'Fernseher', '#0A84FF', 'gut', 'tv', 300],
        ['leinwand', 'Leinwand', '#7B5CFF', 'top', 'wall', 1500],
    ]];

    private const DECO = ['KRAFT-ECKE', 'Matte, Kettlebell, Pflanze', [
        ['leer', 'Leer', '#2A2A35', 'basis', 'none'],
        ['matte', 'Matte', '#7B5CFF', 'basis', 'mat'],
        ['pflanze', 'Matte + Pflanze', '#2BD67B', 'gut', 'both', 250],
    ]];

    /** Fächer je Raum: [Schlüssel => [Label, Hinweis, [[name, Anzeige, Farbe, Seltenheit, Wert, Preis?, earn?]]]]. */
    public static function roomSlots(string $sport): array
    {
        return match ($sport) {
            'run' => [
                'wall' => self::WALL, 'floor' => self::FLOOR, 'neon' => self::NEON,
                'tread' => ['LAUFBAND', 'für Regentage', [
                    ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
                    ['laufband', 'Laufband', '#A8A8B8', 'basis', 'flat'],
                    ['steigung', 'Mit Steigung', '#FF7A1A', 'selten', 'incline', 800],
                    ['curved', 'Curved', '#FFC21A', 'top', 'curved', 1400],
                ]],
                'rack' => ['SCHUHREGAL', 'deine Paare', [
                    ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
                    ['regal', 'Regal', '#C8792E', 'gut', 'rack', 150],
                ]],
                'screen' => self::SCREEN, 'fan' => self::FAN, 'poster' => self::POSTER,
                'shelf' => self::SHELF, 'deco' => self::DECO,
            ],
            'bike' => [
                'wall' => self::WALL, 'floor' => self::FLOOR, 'neon' => self::NEON,
                'rig' => ['RAD', 'auf dem Trainer', [
                    ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
                    ['rolle', 'Rolle', '#A8A8B8', 'basis', 'roller'],
                    ['smart', 'Smart-Trainer', '#C6F432', 'selten', 'smart', 900],
                    ['aero', 'Smart + Aero-Rad', '#FF4D6D', 'top', 'aero', 1800],
                ]],
                'screen' => self::SCREEN, 'fan' => self::FAN, 'poster' => self::POSTER,
                'shelf' => self::SHELF, 'deco' => self::DECO,
            ],
            'swim' => [
                'wall' => ['WAND', 'Fliesen', [
                    ['weiss', 'Weiß', '#D9E8EE', 'basis', '#D9E8EE'],
                    ['tuerkis', 'Türkis', '#2A9DB5', 'gut', '#2A9DB5', 150],
                    ['mosaik', 'Mosaik Blau', '#1B4F8A', 'selten', '#1B4F8A', 400],
                ]],
                'floor' => ['BODEN', 'rutschfest', [
                    ['fliese', 'Fliese', '#B9C8CE', 'basis', '#B9C8CE'],
                    ['holzrost', 'Holzrost', '#6B4A2E', 'gut', '#6B4A2E', 250],
                ]],
                'pool' => ['AUSSICHT', 'durchs Fenster', [
                    ['p25', 'Hallenbad 25 m', '#00B4D8', 'basis', 'p25'],
                    ['p50', '50-m-Becken', '#0A84FF', 'selten', 'p50', 700],
                    ['see', 'See', '#0A5A78', 'top', 'lake', 1200],
                ]],
                'locker' => ['SPIND', 'mit deinem Namen', [
                    ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
                    ['grau', 'Grau', '#7A8A90', 'basis', '#7A8A90'],
                    ['orange', 'Orange', '#FF7A1A', 'gut', '#FF7A1A', 200],
                ]],
                'bench' => ['BANK', 'Flossen, Brett, Kappe', [
                    ['ohne', 'Ohne', '#2A2A35', 'basis', 'none'],
                    ['zeug', 'Bank mit Zeug', '#C8A36B', 'gut', 'bench', 150],
                ]],
                'neon' => self::NEON, 'poster' => self::POSTER, 'shelf' => self::SHELF,
            ],
            default => [],
        };
    }

    /** Was ein neuer Raum zeigt: nur Grundausstattung. */
    public const ROOM_DEFAULTS = [
        'run'  => ['tread' => 'laufband', 'screen' => 'tablet', 'fan' => 'klein', 'deco' => 'matte'],
        'bike' => ['rig' => 'rolle', 'screen' => 'tablet', 'fan' => 'klein', 'deco' => 'matte'],
        'swim' => ['locker' => 'grau'],
    ];

    /** Plätze je Sportart: [name, Anzeige, Farbe, Seltenheit, Szene, Preis?, earn?]. */
    public const PLACES = [
        'run' => [
            ['bahn', 'Tartanbahn', '#B8452E', 'basis', 'track'],
            ['wald', 'Waldweg', '#2E6B47', 'gut', 'forest', 300],
            ['nacht', 'Stadt bei Nacht', '#16161E', 'selten', 'city', 700],
            ['rennen', 'Strecke deines Rennens', '#FFC21A', 'legend', 'city', 0, 'race'],
        ],
        'bike' => [
            ['pass', 'Pass im Abendlicht', '#7B5CFF', 'basis', 'road'],
            ['gravel', 'Gravel im Wald', '#2E6B47', 'gut', 'forest', 400],
            ['nacht', 'Stadt bei Nacht', '#16161E', 'selten', 'city', 700],
        ],
        'swim' => [
            ['becken', '50-m-Becken', '#00B4D8', 'basis', 'pool'],
            ['see', 'See bei Sonnenaufgang', '#0A5A78', 'selten', 'lake', 600],
        ],
    ];

    public const SCENE_TITLES = ['track' => 'Bahn', 'forest' => 'Wald', 'city' => 'Nachtstadt', 'pool' => 'Becken', 'lake' => 'See', 'road' => 'Pass'];

    private static ?array $all = null;

    /** Alle Teile von Raum und Platz, nach Schlüssel. */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $all = [];
        foreach (array_keys(self::ROOM_NAMES) as $sport) {
            foreach (self::roomSlots($sport) as $slot => [$label, $hint, $opts]) {
                foreach ($opts as $o) {
                    $item = self::make("raum.$sport.$slot.{$o[0]}", 'raum', $sport, $slot, $o);
                    $all[$item['key']] = $item;
                }
            }
            foreach (self::PLACES[$sport] as $o) {
                $item = self::make("platz.$sport.{$o[0]}", 'platz', $sport, 'platz', $o);
                $all[$item['key']] = $item;
            }
        }

        return self::$all = $all;
    }

    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    private static function make(string $key, string $kind, string $sport, string $slot, array $o): array
    {
        $price = $o[5] ?? 0;
        $earn  = $o[6] ?? null;
        $level = match ($o[3]) {
            'selten' => 3,
            'top'    => 6,
            default  => null,
        };

        return [
            'key' => $key, 'kind' => $kind, 'sport' => $sport, 'slot' => $slot, 'name' => $o[1],
            'color' => $o[2], 'rarity' => $o[3], 'value' => $o[4],
            'price' => $earn ? null : ($price ?: null),
            'level' => $earn || ! $price ? null : $level,
            'earn' => $earn, 'starter' => ! $price && ! $earn,
        ];
    }
}
