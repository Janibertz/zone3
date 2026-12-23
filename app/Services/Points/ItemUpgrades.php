<?php

namespace App\Services\Points;

use App\Models\AvatarUpgrade;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Teile verbessern (Punkte, Paket P3, Board „Upgrade“, Jan 23.12.2026: Stufen
 * nach Sportlerniveau statt „Glut I–III“). Je Sportart lässt sich das Hauptteil
 * vom Einsteiger bis zum Profi verbessern: Laufschuhe, Laufräder, Schwimmanzug.
 * Stufe 1 hat jeder mit dem Teil, jede weitere kostet Punkte und gilt nur für
 * dieses eine Teil. Nur Optik, wie alles im Shop.
 */
class ItemUpgrades
{
    /** Stufe => Name, Preis, ab welcher Stufe (Lebenspunkte). */
    public const TIERS = [
        1 => ['name' => 'Einsteiger', 'price' => 0, 'level' => null],
        2 => ['name' => 'Amateur', 'price' => 400, 'level' => null],
        3 => ['name' => 'Leistungssportler', 'price' => 900, 'level' => 7],
        4 => ['name' => 'Profi', 'price' => 1600, 'level' => 12],
    ];

    /** Welche Fächer sich verbessern lassen, je Sportart eins. */
    public const SLOTS = ['run' => 'shoes', 'bike' => 'wheels', 'swim' => 'suit'];

    /** Was jede Stufe am Teil zeigt; der Satz der Stufe und die Kurzform als Chip. */
    public const PERKS = [
        'shoes' => [
            1 => ['Grundmodell, in deinem Schrank', 'Grundmodell'],
            2 => ['Carbonplatte sichtbar in der Sohle', 'Carbonplatte'],
            3 => ['leuchtende Sohle, Flammen beim Laufen', 'Flammen'],
            4 => ['Goldkante und dein Name auf der Ferse', 'Goldkante + Name'],
        ],
        'wheels' => [
            1 => ['Grundsatz, wie gekauft', 'Grundsatz'],
            2 => ['Carbon-Muster auf den Flanken', 'Carbon-Muster'],
            3 => ['leuchtende Flanken beim Fahren', 'Leuchtflanken'],
            4 => ['Goldkante und dein Name auf der Felge', 'Goldkante + Name'],
        ],
        'suit' => [
            1 => ['Trainingsanzug, wie gekauft', 'Trainingsanzug'],
            2 => ['Wettkampfschnitt mit Streifen', 'Wettkampfschnitt'],
            3 => ['Leuchtnaht, die im Wasser glimmt', 'Leuchtnaht'],
            4 => ['Goldnaht und dein Name auf der Brust', 'Goldnaht + Name'],
        ],
    ];

    /** Ob sich ein Teil verbessern lässt: Hauptfach der Sportart, kein „Ohne“. */
    public static function upgradable(?array $item): bool
    {
        return $item !== null
            && ($item['kind'] ?? 'avatar') === 'avatar'
            && (self::SLOTS[$item['sport']] ?? null) === $item['slot']
            && $item['value'] !== '';
    }

    /** Je Teil die höchste gekaufte Stufe; was fehlt, ist Stufe 1. */
    public function tiers(User $user): array
    {
        return AvatarUpgrade::where('user_id', $user->id)
            ->selectRaw('item, max(tier) as tier')->groupBy('item')
            ->pluck('tier', 'item')->map(fn ($t) => (int) $t)->all();
    }

    public static function spent(User $user): int
    {
        return (int) AvatarUpgrade::where('user_id', $user->id)->sum('price_paid');
    }

    /**
     * Die nächste Stufe kaufen: nur ein eigenes, verbesserbares Teil, nur die
     * nächste Stufe, nur ab der Stufe, nur mit genug Punkten. Gibt null oder
     * den Grund der Ablehnung.
     */
    public function upgrade(User $user, string $key, AvatarShop $shop, Points $points): ?string
    {
        $item = AvatarShop::item($key);
        if (! self::upgradable($item)) {
            return 'Dieses Teil lässt sich nicht verbessern.';
        }

        return DB::transaction(function () use ($user, $item, $shop, $points) {
            User::whereKey($user->id)->lockForUpdate()->first();
            if (! isset($shop->owned($user)[$item['key']])) {
                return 'Das Teil gehört dir noch nicht.';
            }
            $next = ($this->tiers($user)[$item['key']] ?? 1) + 1;
            $tier = self::TIERS[$next] ?? null;
            if (! $tier) {
                return 'Das Teil ist schon auf Profi.';
            }
            $summary = $points->summary($user);
            if ($tier['level'] && $summary['level'] < $tier['level']) {
                return "{$tier['name']} gibt es ab Stufe {$tier['level']}.";
            }
            if ($summary['balance'] < $tier['price']) {
                return 'Dafür fehlen noch '.number_format($tier['price'] - $summary['balance'], 0, ',', '.').' Punkte.';
            }
            AvatarUpgrade::create([
                'user_id' => $user->id, 'item' => $item['key'], 'tier' => $next, 'price_paid' => $tier['price'],
            ]);

            return null;
        });
    }

    /** Alles für die Seite eines Teils: Stufen mit Zustand, Chips, Wachsen des Athleten. */
    public function detail(User $user, string $key, AvatarShop $shop, Points $points): ?array
    {
        $item = AvatarShop::item($key);
        if (! self::upgradable($item)) {
            return null;
        }
        $owned   = $shop->owned($user);
        $summary = $points->summary($user);
        $mine    = isset($owned[$key]);
        $tier    = $mine ? ($this->tiers($user)[$key] ?? 1) : 0;
        $perks   = self::PERKS[$item['slot']];

        $stages = [];
        foreach (self::TIERS as $n => $t) {
            $state = match (true) {
                $n <= $tier => 'owned',
                ! $mine || $n > $tier + 1 => 'later',
                $t['level'] && $summary['level'] < $t['level'] => 'locked',
                $summary['balance'] < $t['price'] => 'short',
                default => 'buyable',
            };
            $stages[] = $t + ['tier' => $n, 'text' => $perks[$n][0], 'state' => $state,
                'missing' => max(0, $t['price'] - $summary['balance'])];
        }

        $figure = $shop->tryOn($shop->figure($user, $item['sport'], $owned, $summary['level']), $item);
        $figure['tiers'] = [$item['slot'] => max(1, $tier)];

        return [
            'item'       => $item + [
                'rarity_color' => AvatarCatalog::RARITIES[$item['rarity']]['color'] ?? '#A8A8B8',
                'rarity_label' => AvatarCatalog::RARITIES[$item['rarity']]['label'] ?? '',
                'slot_label'   => ['shoes' => 'Schuhe', 'wheels' => 'Laufräder', 'suit' => 'Anzug'][$item['slot']],
            ],
            'owned'      => $mine,
            'worn'       => $shop->look($user, $item['sport'], $owned)[$item['slot']] === $key,
            'tier'       => $tier,
            'tier_name'  => self::TIERS[max(1, $tier)]['name'],
            'stages'     => $stages,
            'perks'      => array_map(fn ($n) => ['text' => $perks[$n][1], 'done' => $n <= $tier], array_keys($perks)),
            'figure'     => $figure,
            'summary'    => $summary,
            'level_name' => Points::levelName($summary['level']),
            'growth'     => $this->growth($summary['level']),
        ];
    }

    /** „Dein Athlet wächst mit“: was ab welcher Stufe dazukommt. */
    public static function growth(int $level): array
    {
        return array_map(fn ($g) => $g + ['reached' => $level >= $g['level']], [
            ['level' => 1, 'name' => 'Anfang', 'text' => 'Deine Figur, wie sie startet'],
            ['level' => 5, 'name' => 'Startnummer, Uhr', 'text' => 'Startnummer mit deiner Stufe'],
            ['level' => 10, 'name' => 'Medaille, Jubel-Pose', 'text' => 'Medaille um den Hals, Arme hoch'],
            ['level' => 20, 'name' => 'Goldglanz, eigene Spur', 'text' => 'Goldener Rand und deine Spur'],
        ]);
    }

    /** Was die Figur bei einer Stufe zusätzlich trägt (für jede Sportart gleich). */
    public static function growthLook(int $level): array
    {
        return [
            'bib'   => $level >= 5 ? (string) $level : '',
            'medal' => $level >= 10,
            'cheer' => $level >= 10,
            'gold'  => $level >= 20,
        ];
    }
}
