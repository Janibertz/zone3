<?php

namespace App\Services\Points;

use App\Models\AvatarItem;
use App\Models\BestEffort;
use App\Models\PointEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Avatar-Studio und Shop (Paket P2). Die eine Stelle für Besitz, Kaufen,
 * Anziehen und die Figur. Ausgeben senkt nur den Stand, nie die Stufe: die
 * Stufe kommt aus den Lebenspunkten (`Points::summary()`).
 */
class AvatarShop
{
    /** Grund für ein Teil, das es nur zu verdienen gibt → ist er erfüllt? */
    public function earned(User $user): array
    {
        $kinds = PointEntry::where('user_id', $user->id)
            ->whereIn('kind', ['best', 'race', 'crew', 'week'])
            ->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');

        return [
            'best'    => ($kinds['best'] ?? 0) > 0,
            'race'    => ($kinds['race'] ?? 0) > 0,
            'crew4'   => ($kinds['crew'] ?? 0) >= 4,
            'weeks10' => ($kinds['week'] ?? 0) >= 10,
            'sub90'   => BestEffort::where('user_id', $user->id)->where('distance_key', 'half')
                ->where('elapsed_time', '<', 90 * 60)->exists(),
        ];
    }

    /**
     * Was verdient ist, kommt als Zeile ins Konto und bleibt — auch wenn der
     * Grund später wegfällt (Lauf gelöscht), wie eine Stufe nie sinkt.
     */
    public function grantEarned(User $user): void
    {
        $done = $this->earned($user);
        foreach (self::catalog() as $item) {
            if ($item['earn'] && ($done[$item['earn']] ?? false)) {
                AvatarItem::firstOrCreate(
                    ['user_id' => $user->id, 'item' => $item['key']],
                    ['source' => AvatarItem::SOURCE_EARN, 'price_paid' => 0],
                );
            }
        }
    }

    /** Schlüssel aller Teile, die dem Athleten gehören (Grundausstattung eingeschlossen). */
    public function owned(User $user): array
    {
        $rows = AvatarItem::where('user_id', $user->id)->pluck('source', 'item')->all();
        foreach (self::catalog() as $item) {
            if ($item['starter']) {
                $rows[$item['key']] = 'start';
            }
        }

        return $rows;
    }

    /** Alle Teile: Avatar, Raum und Platz. */
    public static function catalog(): array
    {
        return [...array_values(AvatarCatalog::all()), ...array_values(SpaceCatalog::all())];
    }

    /** Ein Teil aus Avatar-, Raum- oder Platz-Katalog. */
    public static function item(string $key): ?array
    {
        return AvatarCatalog::find($key) ?? SpaceCatalog::find($key);
    }

    public static function spent(User $user): int
    {
        return (int) AvatarItem::where('user_id', $user->id)->sum('price_paid') + ItemUpgrades::spent($user);
    }

    /** Was der Athlet je Fach trägt; Fehlendes oder nicht mehr Besessenes fällt auf die Grundausstattung. */
    public function look(User $user, string $sport, ?array $owned = null): array
    {
        $owned ??= $this->owned($user);
        $saved = $user->avatar_look[$sport] ?? [];
        $look  = AvatarCatalog::defaultLook($sport);
        foreach ($look as $slot => $default) {
            $key = $saved[$slot] ?? null;
            if ($key && isset($owned[$key]) && (AvatarCatalog::find($key)['slot'] ?? null) === $slot) {
                $look[$slot] = $key;
            }
        }

        return $look;
    }

    /**
     * Die Werte, die die Figur der Sportart zeichnet, mit der Stufe des
     * verbesserbaren Teils (`tiers`) und dem, was mit der Stufe des Athleten
     * dazukommt (Startnummer, Medaille, Jubel, Gold; P3).
     */
    public function figure(User $user, string $sport, ?array $owned = null, ?int $level = null): array
    {
        $v    = [];
        $look = $this->look($user, $sport, $owned);
        foreach ($look as $slot => $key) {
            $v[$slot] = AvatarCatalog::find($key);
        }
        $slot  = ItemUpgrades::SLOTS[$sport] ?? null;
        $tiers = $slot ? [$slot => app(ItemUpgrades::class)->tiers($user)[$look[$slot]] ?? 1] : [];
        $level ??= Points::levelFor((int) PointEntry::where('user_id', $user->id)->sum('points'));

        return ['tiers' => $tiers] + ItemUpgrades::growthLook($level) + $this->figureValues($sport, $v);
    }

    private function figureValues(string $sport, array $v): array
    {
        return match ($sport) {
            'bike' => [
                'helmet'   => $v['helmet']['value'],
                'glasses'  => $v['glasses']['value'],
                'jersey'   => $v['jersey']['value'],
                'shorts'   => $v['shorts']['value'],
                'shoes'    => $v['shoes']['value'],
                'frame'    => $v['frame']['value'],
                'rims'     => $v['wheels']['color'],
                'deep'     => $v['wheels']['value'] !== 'alu',
                'tape'     => $v['tape']['value'],
                'computer' => $v['computer']['value'] !== '',
                'bg'       => AvatarCatalog::SPORTS['bike']['color'],
            ],
            'swim' => [
                'cap'     => $v['cap']['value'],
                'goggles' => $v['goggles']['value'],
                'suit'    => $v['suit']['value'],
                'paddles' => $v['paddles']['value'],
                'buoy'    => $v['buoy']['value'],
                'fins'    => $v['fins']['value'],
                'bg'      => AvatarCatalog::SPORTS['swim']['color'],
            ],
            default => [
                'cap'     => $v['cap']['value'],
                'glasses' => $v['glasses']['value'],
                'jersey'  => $v['jersey']['value'],
                'accent'  => $v['jersey']['value'] === '#FFC21A' ? '#0B0B12' : '#C6F432',
                'shorts'  => $v['shorts']['value'],
                'socks'   => $v['socks']['value'],
                'shoes'   => $v['shoes']['value'],
                'watch'   => $v['watch']['value'],
                'bg'      => AvatarCatalog::SPORTS['run']['color'],
            ],
        };
    }

    /**
     * Kaufen: nur Käufliches, nur ab der Stufe, nur mit genug Punkten. Das
     * Teil wird gleich angezogen. Gibt null oder den Grund der Ablehnung.
     */
    public function buy(User $user, string $key, Points $points): ?string
    {
        $item = self::item($key);
        if (! $item || ! $item['price']) {
            return 'Das gibt es nicht zu kaufen.';
        }

        return DB::transaction(function () use ($user, $item, $points) {
            User::whereKey($user->id)->lockForUpdate()->first();
            if (AvatarItem::where('user_id', $user->id)->where('item', $item['key'])->exists()) {
                return null;
            }
            $summary = $points->summary($user);
            if ($item['level'] && $summary['level'] < $item['level']) {
                return "Gibt es ab Stufe {$item['level']}.";
            }
            if ($summary['balance'] < $item['price']) {
                return 'Dafür fehlen noch '.number_format($item['price'] - $summary['balance'], 0, ',', '.').' Punkte.';
            }
            AvatarItem::create([
                'user_id' => $user->id, 'item' => $item['key'],
                'source' => AvatarItem::SOURCE_BUY, 'price_paid' => $item['price'],
            ]);
            $this->wear($user, $item['key']);

            return null;
        });
    }

    /** Anziehen: nur, was dem Athleten gehört. */
    public function wear(User $user, string $key): bool
    {
        $item = self::item($key);
        if (! $item || ! isset($this->owned($user)[$key])) {
            return false;
        }
        $look = $user->avatar_look ?? [];
        match ($item['kind'] ?? 'avatar') {
            'raum'  => $look['raum'][$item['sport']][$item['slot']] = $key,
            'platz' => $look['platz'][$item['sport']] = $key,
            default => $look[$item['sport']][$item['slot']] = $key,
        };
        $user->forceFill(['avatar_look' => $look])->save();

        return true;
    }

    /** Alles für das Studio: Stand, Stufe, je Sportart Figur und Fächer mit Zustand je Teil. */
    public function studio(User $user, Points $points): array
    {
        $summary = $points->summary($user);
        $owned   = $this->owned($user);
        $sports  = [];
        foreach (AvatarCatalog::SPORTS as $sport => $meta) {
            $look  = $this->look($user, $sport, $owned);
            $slots = [];
            foreach (AvatarCatalog::slots($sport) as $slot => $def) {
                $slots[] = [
                    'key'   => $slot,
                    'label' => $def['label'],
                    'worn'  => $look[$slot],
                    'items' => array_map(fn ($i) => $this->present($i, $owned, $summary), $def['items']),
                ];
            }
            $sports[$sport] = $meta + [
                'figure' => $this->figure($user, $sport, $owned),
                'slots'  => $slots,
                'owned'  => array_sum(array_map(fn ($s) => count(array_filter($s['items'], fn ($i) => $i['owned'])), $slots)),
                'total'  => array_sum(array_map(fn ($s) => count($s['items']), $slots)),
            ];
        }

        return [
            'summary'    => $summary,
            'level_name' => Points::levelName($summary['level']),
            'sports'     => $sports,
        ];
    }

    /** Alles für den Shop: Stand, Stufenkarte, Angebot der Woche, Angebote je Sportart, nur Verdienbares. */
    public function shop(User $user, Points $points): array
    {
        $summary = $points->summary($user);
        $owned   = $this->owned($user);
        $all     = AvatarCatalog::all();

        $offers = [];
        foreach (array_keys(AvatarCatalog::SPORTS) as $sport) {
            $list = array_values(array_filter($all, fn ($i) => $i['sport'] === $sport && $i['price']));
            usort($list, fn ($a, $b) => $a['price'] <=> $b['price']);
            $offers[$sport] = array_map(fn ($i) => $this->present($i, $owned, $summary), $list);
        }

        // Ein Teil der Woche: reihum aus Selten, Top und Legendär, fest je Kalenderwoche.
        $special = array_values(array_filter($all, fn ($i) => $i['price'] && in_array($i['rarity'], ['selten', 'top', 'legend'], true)));
        $week    = (int) CarbonImmutable::today()->format('oW');
        $hero    = $this->present($special[$week % count($special)], $owned, $summary);
        $heroFigure = $this->figure($user, $hero['sport'], $owned);
        $heroFigure = $this->tryOn($heroFigure, $hero);

        // Was die nächste Stufe freischaltet.
        $unlocks = array_values(array_map(fn ($i) => $i['name'],
            array_filter($all, fn ($i) => $i['level'] === $summary['next_level'])));

        $earn = array_map(function ($i) use ($owned) {
            return [
                'key'   => $i['key'],
                'name'  => $i['name'],
                'slot'  => AvatarCatalog::slots($i['sport'])[$i['slot']]['label'],
                'sport' => AvatarCatalog::SPORTS[$i['sport']]['label'],
                'badge' => AvatarCatalog::EARN[$i['earn']]['badge'],
                'text'  => AvatarCatalog::EARN[$i['earn']]['text'],
                'owned' => isset($owned[$i['key']]),
            ];
        }, array_values(array_filter($all, fn ($i) => $i['earn'])));

        return [
            'summary'     => $summary,
            'level_name'  => Points::levelName($summary['level']),
            'unlocks'     => $unlocks,
            'hero'        => $hero + ['figure' => $heroFigure],
            'sports'      => array_map(fn ($m) => $m, AvatarCatalog::SPORTS),
            'offers'      => $offers,
            'earn'        => $earn,
        ];
    }

    /** Ein Teil mit seinem Zustand für dieses Konto. */
    private function present(array $item, array $owned, array $summary): array
    {
        $isOwned = isset($owned[$item['key']]);
        $locked  = $item['level'] && $summary['level'] < $item['level'];

        return [
            'key'          => $item['key'],
            'sport'        => $item['sport'],
            'slot'         => $item['slot'],
            'slot_label'   => AvatarCatalog::slots($item['sport'])[$item['slot']]['label'],
            'name'         => $item['name'],
            'color'        => $item['color'],
            'rarity'       => AvatarCatalog::RARITIES[$item['rarity']]['label'],
            'rarity_color' => AvatarCatalog::RARITIES[$item['rarity']]['color'],
            'price'        => $item['price'],
            'level'        => $item['level'],
            'earn'         => $item['earn'] ? AvatarCatalog::EARN[$item['earn']]['text'] : null,
            'owned'        => $isOwned,
            'locked'       => (bool) $locked,
            'affordable'   => ! $isOwned && ! $locked && $item['price'] && $summary['balance'] >= $item['price'],
            'missing'      => $item['price'] ? max(0, $item['price'] - $summary['balance']) : 0,
        ];
    }

    /** Die Figur mit einem anprobierten Teil. */
    /** Die Figur mit einem anderen Teil zur Probe (Teil der Woche, Seite eines Teils). */
    public function tryOn(array $figure, array $item): array
    {
        if (isset($figure['tiers'][$item['slot']])) {
            $figure['tiers'][$item['slot']] = 1;
        }
        $raw = AvatarCatalog::find($item['key']);
        $prop = match ($item['slot']) {
            'wheels' => 'rims', default => $item['slot'],
        };
        if ($item['slot'] === 'wheels') {
            $figure['rims'] = $raw['color'];
            $figure['deep'] = $raw['value'] !== 'alu';
        } elseif ($item['slot'] === 'computer') {
            $figure['computer'] = $raw['value'] !== '';
        } else {
            $figure[$prop] = $raw['value'];
            if ($prop === 'jersey' && $item['sport'] === 'run') {
                $figure['accent'] = $raw['value'] === '#FFC21A' ? '#0B0B12' : '#C6F432';
            }
        }

        return $figure;
    }
}
