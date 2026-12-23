<?php

namespace App\Services\Points;

/**
 * Die Teile für den Avatar (Paket P2, Mockup „Avatar-Studio“, Jan 23.12.2026).
 * Je Sportart Fächer, je Fach Teile. Ein Teil ist entweder Grundausstattung
 * (ohne Preis, gehört jedem), käuflich (`price`, manche erst ab einer Stufe,
 * `level`) oder nur zu verdienen (`earn`, Grund in `EARN`). Items ändern nur
 * das Aussehen, nie etwas am Training.
 *
 * `color` ist die Farbe im Studio, `value` (wenn gesetzt) das, was die Figur
 * bekommt: leer = Teil weg („Ohne“), sonst eine Farbe oder ein Kennwort.
 */
class AvatarCatalog
{
    public const SPORTS = [
        'run'  => ['label' => 'Laufen', 'color' => '#FF7A1A', 'ink' => '#0B0B12'],
        'bike' => ['label' => 'Rad', 'color' => '#7B5CFF', 'ink' => '#FFFFFF'],
        'swim' => ['label' => 'Schwimmen', 'color' => '#00B4D8', 'ink' => '#FFFFFF'],
    ];

    public const RARITIES = [
        'basis'  => ['label' => 'Basis', 'color' => '#A8A8B8'],
        'gut'    => ['label' => 'Gut', 'color' => '#2BD67B'],
        'selten' => ['label' => 'Selten', 'color' => '#00B4D8'],
        'top'    => ['label' => 'Top', 'color' => '#C39BFF'],
        'legend' => ['label' => 'Legendär', 'color' => '#FFC21A'],
    ];

    /** Wofür es ein Teil nur zu verdienen gibt. `badge` steht groß auf der Karte im Shop. */
    public const EARN = [
        'best'    => ['badge' => 'PB', 'text' => 'für eine neue Bestzeit'],
        'race'    => ['badge' => 'Ziel', 'text' => 'für ein gelaufenes Rennen'],
        'crew4'   => ['badge' => '4×', 'text' => '4 Wochen Crew-Ziel'],
        'sub90'   => ['badge' => '1:30', 'text' => 'Halbmarathon unter 1:30'],
        'weeks10' => ['badge' => '10×', 'text' => '10 Wochen komplett'],
    ];

    /** sport => fach => [Bezeichnung, Teile]. Teil: [key, Name, Farbe, Seltenheit, Extras]. */
    private const DATA = [
        'run' => [
            'cap' => ['Kopf', [
                ['ohne', 'Ohne', '#2A2A35', 'basis', ['value' => '']],
                ['nacht', 'Nacht', '#0B0B12', 'gut', []],
                ['signal', 'Signal', '#FF7A1A', 'gut', ['price' => 300]],
                ['crew', 'Crew', '#7B5CFF', 'top', ['earn' => 'crew4']],
                ['weiss', 'Weiß', '#F5F1EA', 'gut', ['price' => 180]],
                ['lila', 'Lila Visor', '#C39BFF', 'selten', ['price' => 500, 'level' => 4]],
            ]],
            'glasses' => ['Brille', [
                ['kanal', 'Kanal', '#0A84FF', 'gut', []],
                ['ohne', 'Ohne', '#2A2A35', 'basis', ['value' => '']],
                ['spiegel', 'Spiegel', '#FFC21A', 'selten', ['price' => 700]],
                ['stealth', 'Stealth', '#16161E', 'top', ['price' => 1100]],
                ['pink', 'Pink', '#FF7FBF', 'gut', ['price' => 250]],
                ['lime', 'Lime verspiegelt', '#C6F432', 'top', ['price' => 1300, 'level' => 6]],
            ]],
            'jersey' => ['Trikot', [
                ['zone', 'Zone Orange', '#FF7A1A', 'basis', []],
                ['intervall', 'Intervall', '#FF4D6D', 'gut', []],
                ['kanal', 'Kanal', '#0A84FF', 'selten', ['price' => 600]],
                ['sub90', 'Sub 90', '#FFC21A', 'legend', ['earn' => 'sub90']],
                ['lime', 'Lime', '#C6F432', 'gut', ['price' => 350]],
                ['nacht', 'Nachtlauf', '#16161E', 'top', ['price' => 1500, 'level' => 7]],
            ]],
            'shorts' => ['Hose', [
                ['nacht', 'Nacht', '#1C1C26', 'basis', []],
                ['lime', 'Split-Short Lime', '#C6F432', 'gut', ['price' => 200]],
                ['lila', 'Tight Lila', '#7B5CFF', 'selten', ['price' => 450]],
                ['weiss', 'Weiß', '#F5F1EA', 'basis', []],
                ['orange', 'Orange', '#FF7A1A', 'gut', ['price' => 200]],
                ['gold', 'Gold', '#FFC21A', 'top', ['price' => 1200, 'level' => 6]],
            ]],
            'socks' => ['Socken', [
                ['kurz', 'Kurz', '#2A2A35', 'basis', ['value' => '']],
                ['kompression', 'Kompression', '#FF7FBF', 'gut', ['price' => 150]],
                ['lime', 'Lime hoch', '#C6F432', 'gut', ['price' => 150]],
                ['streifen', 'Streifen', '#FFC21A', 'selten', ['price' => 400]],
                ['weiss', 'Weiß hoch', '#F5F1EA', 'basis', []],
                ['pink', 'Pink hoch', '#FF7FBF', 'gut', ['price' => 150]],
            ]],
            'shoes' => ['Schuhe', [
                ['easy', 'Easy', '#2BD67B', 'basis', []],
                ['blitz', 'Blitz', '#FFC21A', 'selten', ['price' => 700]],
                ['glut', 'Glut', '#FF4D6D', 'top', ['price' => 1400]],
                ['bestzeit', 'Bestzeit', '#0A84FF', 'legend', ['earn' => 'best']],
                ['nacht', 'Nacht', '#16161E', 'gut', ['price' => 400]],
                ['lila', 'Lila Carbon', '#C39BFF', 'legend', ['price' => 2600, 'level' => 10]],
            ]],
            'watch' => ['Uhr', [
                ['schwarz', 'Schwarz', '#0B0B12', 'basis', []],
                ['titan', 'Titan', '#A8A8B8', 'selten', ['price' => 800]],
                ['lime', 'Lime', '#C6F432', 'gut', ['price' => 250]],
                ['gold', 'Gold', '#FFC21A', 'legend', ['earn' => 'race']],
                ['orange', 'Orange', '#FF7A1A', 'gut', ['price' => 250]],
                ['blau', 'Blau', '#0A84FF', 'selten', ['price' => 600]],
            ]],
        ],
        'bike' => [
            'helmet' => ['Helm', [
                ['weiss', 'Weiß', '#FFFFFF', 'basis', []],
                ['aero', 'Aero Schwarz', '#16161E', 'selten', ['price' => 900]],
                ['orange', 'Orange', '#FF7A1A', 'gut', ['price' => 300]],
                ['bergkoenig', 'Bergkönig', '#FF4D6D', 'legend', ['earn' => 'weeks10']],
                ['lime', 'Lime', '#C6F432', 'top', ['price' => 1200, 'level' => 6]],
            ]],
            'glasses' => ['Brille', [
                ['kanal', 'Kanal', '#0A84FF', 'gut', []],
                ['spiegel', 'Spiegel', '#FFC21A', 'selten', ['price' => 700]],
                ['lila', 'Lila', '#C39BFF', 'gut', ['price' => 250]],
                ['stealth', 'Stealth', '#16161E', 'top', ['price' => 1100]],
            ]],
            'jersey' => ['Trikot', [
                ['zone', 'Zone Orange', '#FF7A1A', 'basis', []],
                ['gelb', 'Gelb', '#FFC21A', 'top', ['earn' => 'crew4']],
                ['berg', 'Bergtrikot', '#FF4D6D', 'selten', ['price' => 650]],
                ['kanal', 'Kanal', '#0A84FF', 'gut', []],
                ['nacht', 'Nacht', '#16161E', 'legend', ['price' => 2800, 'level' => 10]],
            ]],
            'shorts' => ['Trägerhose', [
                ['nacht', 'Nacht', '#1C1C26', 'basis', []],
                ['lila', 'Lila', '#7B5CFF', 'gut', ['price' => 250]],
                ['weiss', 'Weiß', '#F5F1EA', 'selten', ['price' => 500]],
                ['lime', 'Lime', '#C6F432', 'gut', ['price' => 250]],
            ]],
            'shoes' => ['Radschuhe', [
                ['weiss', 'Weiß', '#FFFFFF', 'basis', []],
                ['carbon', 'Carbon', '#16161E', 'top', ['price' => 1300]],
                ['neon', 'Neon', '#C6F432', 'selten', ['price' => 600]],
                ['pink', 'Pink', '#FF7FBF', 'gut', []],
                ['orange', 'Orange', '#FF7A1A', 'gut', ['price' => 300]],
            ]],
            'frame' => ['Rahmen', [
                ['alu', 'Alu Lila', '#7B5CFF', 'basis', []],
                ['aero', 'Aero Rot', '#FF4D6D', 'top', ['price' => 2400]],
                ['titan', 'Titan', '#A8A8B8', 'legend', ['price' => 3200, 'level' => 10]],
                ['gruen', 'Grün', '#2BD67B', 'gut', []],
            ]],
            'wheels' => ['Laufräder', [
                ['alu', 'Alu Speichen', '#A8A8B8', 'basis', ['value' => 'alu']],
                ['c45', 'Carbon 45', '#0B0B12', 'selten', ['value' => 'c45']],
                ['c60', 'Carbon 60 Lime', '#C6F432', 'top', ['price' => 1600, 'value' => 'c60']],
                ['scheibe', 'Scheibe Gold', '#FFC21A', 'legend', ['earn' => 'race', 'value' => 'disc']],
            ]],
            'tape' => ['Lenkerband', [
                ['orange', 'Orange', '#FF7A1A', 'basis', []],
                ['weiss', 'Weiß', '#FFFFFF', 'basis', []],
                ['pink', 'Pink', '#FF7FBF', 'gut', ['price' => 120]],
                ['lime', 'Lime', '#C6F432', 'gut', ['price' => 120]],
                ['gold', 'Gold', '#FFC21A', 'selten', ['price' => 400]],
            ]],
            'computer' => ['Radcomputer', [
                ['mit', 'Mit', '#0B0B12', 'gut', ['value' => 'on']],
                ['ohne', 'Ohne', '#2A2A35', 'basis', ['value' => '']],
                ['gross', 'Groß Farbe', '#0A84FF', 'selten', ['price' => 550, 'value' => 'on']],
                ['dunkel', 'Ohne Display', '#2A2A35', 'basis', ['value' => '']],
            ]],
        ],
        'swim' => [
            'cap' => ['Badekappe', [
                ['rot', 'Rot', '#FF4D6D', 'basis', []],
                ['lime', 'Lime', '#C6F432', 'gut', []],
                ['gold', 'Silikon Gold', '#FFC21A', 'selten', ['price' => 400]],
                ['freiwasser', 'Freiwasser Orange', '#FF7A1A', 'gut', ['price' => 200]],
                ['weiss', 'Weiß', '#FFFFFF', 'basis', []],
                ['lila', 'Lila', '#C39BFF', 'gut', ['price' => 200]],
                ['nacht', 'Nacht', '#16161E', 'top', ['price' => 900, 'level' => 6]],
            ]],
            'goggles' => ['Schwimmbrille', [
                ['gelb', 'Gelb', '#FFC21A', 'basis', []],
                ['spiegel', 'Verspiegelt', '#0A84FF', 'selten', ['price' => 500]],
                ['rauch', 'Rauch', '#16161E', 'gut', ['price' => 200]],
                ['pink', 'Pink', '#FF7FBF', 'gut', ['price' => 200]],
                ['klar', 'Klar', '#F5F1EA', 'basis', []],
                ['gold', 'Gold verspiegelt', '#FFC21A', 'top', ['price' => 1000, 'level' => 6]],
                ['lime', 'Lime', '#C6F432', 'gut', ['price' => 200]],
            ]],
            'suit' => ['Anzug', [
                ['schwarz', 'Schwarz', '#0B0B12', 'basis', []],
                ['wettkampf', 'Wettkampf Lila', '#7B5CFF', 'top', ['price' => 1200]],
                ['kanal', 'Kanal', '#0A84FF', 'gut', ['price' => 300]],
                ['rekord', 'Rekord', '#FFC21A', 'legend', ['earn' => 'best']],
                ['pink', 'Pink', '#FF7FBF', 'gut', ['price' => 300]],
                ['orange', 'Orange', '#FF7A1A', 'selten', ['price' => 650]],
                ['lime', 'Lime', '#C6F432', 'legend', ['price' => 2400, 'level' => 10]],
            ]],
            'paddles' => ['Paddles', [
                ['ohne', 'Ohne', '#2A2A35', 'basis', ['value' => '']],
                ['orange', 'Orange', '#FF7A1A', 'gut', []],
                ['lime', 'Lime', '#C6F432', 'gut', ['price' => 150]],
                ['blau', 'Groß Blau', '#0A84FF', 'selten', ['price' => 350]],
                ['pink', 'Pink', '#FF7FBF', 'gut', ['price' => 150]],
                ['gold', 'Gold', '#FFC21A', 'top', ['price' => 800, 'level' => 6]],
                ['lila', 'Lila', '#7B5CFF', 'selten', ['price' => 350]],
            ]],
            'buoy' => ['Pullbuoy', [
                ['ohne', 'Ohne', '#2A2A35', 'basis', ['value' => '']],
                ['gelb', 'Gelb', '#FFC21A', 'basis', []],
                ['pink', 'Pink', '#FF7FBF', 'gut', ['price' => 120]],
                ['gruen', 'Grün', '#2BD67B', 'gut', ['price' => 120]],
                ['orange', 'Orange', '#FF7A1A', 'gut', ['price' => 120]],
                ['blau', 'Blau', '#0A84FF', 'gut', ['price' => 120]],
                ['gold', 'Gold', '#FFC21A', 'selten', ['price' => 350]],
            ]],
            'fins' => ['Flossen', [
                ['lila', 'Lila', '#7B5CFF', 'basis', []],
                ['ohne', 'Ohne', '#2A2A35', 'basis', ['value' => '']],
                ['pink', 'Kurz Pink', '#FF7FBF', 'gut', ['price' => 250]],
                ['carbon', 'Carbon', '#16161E', 'top', ['price' => 900]],
                ['lime', 'Lime', '#C6F432', 'gut', ['price' => 250]],
                ['gold', 'Gold', '#FFC21A', 'selten', ['price' => 500]],
                ['blau', 'Lang Blau', '#0A84FF', 'top', ['price' => 900, 'level' => 6]],
            ]],
        ],
    ];

    /** Alle Fächer einer Sportart: fach => ['label' => …, 'items' => [Teil, …]]. */
    public static function slots(string $sport): array
    {
        $out = [];
        foreach (self::DATA[$sport] ?? [] as $slot => [$label, $items]) {
            $out[$slot] = [
                'label' => $label,
                'items' => array_map(fn ($row) => self::item($sport, $slot, $row), $items),
            ];
        }

        return $out;
    }

    /** Ein Teil über seinen Schlüssel `sport.fach.teil`, sonst null. */
    public static function find(string $key): ?array
    {
        [$sport, $slot, $name] = array_pad(explode('.', $key, 3), 3, null);
        foreach (self::DATA[$sport][$slot][1] ?? [] as $row) {
            if ($row[0] === $name) {
                return self::item($sport, $slot, $row);
            }
        }

        return null;
    }

    /** Jedes Teil aller Sportarten. */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::DATA) as $sport) {
            foreach (self::slots($sport) as $slot) {
                array_push($out, ...$slot['items']);
            }
        }

        return $out;
    }

    /** Wo die Grundausstattung nicht das erste Teil ist (wie im Mockup). */
    private const DEFAULTS = ['run.cap' => 'nacht', 'bike.wheels' => 'c45'];

    /** Die Grundausstattung: je Fach das erste Teil, außer in `DEFAULTS`. */
    public static function defaultLook(string $sport): array
    {
        $look = [];
        foreach (self::DATA[$sport] ?? [] as $slot => [, $items]) {
            $look[$slot] = "{$sport}.{$slot}.".(self::DEFAULTS["{$sport}.{$slot}"] ?? $items[0][0]);
        }

        return $look;
    }

    private static function item(string $sport, string $slot, array $row): array
    {
        [$key, $name, $color, $rarity, $extra] = $row;
        $price = $extra['price'] ?? null;
        $earn  = $extra['earn'] ?? null;

        return [
            'key'     => "{$sport}.{$slot}.{$key}",
            'sport'   => $sport,
            'slot'    => $slot,
            'name'    => $name,
            'color'   => $color,
            'value'   => array_key_exists('value', $extra) ? $extra['value'] : $color,
            'rarity'  => $rarity,
            'price'   => $price,
            'level'   => $extra['level'] ?? null,
            'earn'    => $earn,
            'starter' => $price === null && $earn === null,
        ];
    }
}
