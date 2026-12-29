<?php

namespace App\Services\Points;

use App\Models\PointEntry;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Was die Seiten Trainingsraum und Trainingsplatz bekommen (Paket P3).
 * Kaufen und Wählen laufen über `AvatarShop::buy()` / `wear()`, dieselben
 * Punkte wie im Shop. Kein Modell, keine Gesundheitsdaten.
 */
class SpaceView
{
    public function __construct(private readonly AvatarShop $shop) {}

    /** Gewählter Schlüssel je Fach im Raum, nur was dem Athleten gehört. */
    public function roomLook(User $user, string $sport, ?array $owned = null): array
    {
        $owned ??= $this->shop->owned($user);
        $saved = ($user->avatar_look['raum'][$sport] ?? []);
        $look  = [];
        foreach (SpaceCatalog::roomSlots($sport) as $slot => [, , $opts]) {
            $key = $saved[$slot] ?? null;
            if (! $key || ! isset($owned[$key]) || (SpaceCatalog::find($key)['slot'] ?? null) !== $slot) {
                $key = "raum.$sport.$slot.".(SpaceCatalog::ROOM_DEFAULTS[$sport][$slot] ?? $opts[0][0]);
            }
            $look[$slot] = $key;
        }

        return $look;
    }

    /** Werte für die Zeichnung: Fach => Wert (Farbe oder Art). */
    public function roomScene(User $user, string $sport, ?array $owned = null): array
    {
        return array_map(fn ($k) => SpaceCatalog::find($k)['value'], $this->roomLook($user, $sport, $owned));
    }

    public function placeKey(User $user, string $sport, ?array $owned = null): string
    {
        $owned ??= $this->shop->owned($user);
        $key = $user->avatar_look['platz'][$sport] ?? null;

        return $key && isset($owned[$key]) && SpaceCatalog::find($key) ? $key : 'platz.'.$sport.'.'.SpaceCatalog::PLACES[$sport][0][0];
    }

    /** Szene und Beschriftung des gewählten Platzes. */
    public function place(User $user, string $sport, ?array $owned = null, bool $forFriend = false): array
    {
        $item = SpaceCatalog::find($this->placeKey($user, $sport, $owned));

        return [
            'key'     => $item['key'],
            'scene'   => $item['value'],
            'title'   => SpaceCatalog::SCENE_TITLES[$item['value']],
            // Freunde lesen nie den Namen eines Rennens (CLAUDE.md P3).
            'caption' => $item['earn'] === 'race' && ! $forFriend ? ($this->lastRaceName($user) ?? $item['name']) : $item['name'],
        ];
    }

    public function room(User $user, Points $points): array
    {
        $summary  = $points->summary($user);
        $owned    = $this->shop->owned($user);
        $trophies = min(3, PointEntry::where('user_id', $user->id)->where('kind', 'race')->count());
        $sports   = [];
        foreach (SpaceCatalog::ROOM_NAMES as $sport => $name) {
            $look  = $this->roomLook($user, $sport, $owned);
            $slots = [];
            foreach (SpaceCatalog::roomSlots($sport) as $slot => [$label, $hint]) {
                $slots[] = [
                    'key' => $slot, 'label' => $label, 'hint' => $hint,
                    'items' => array_map(fn ($i) => $this->present($i, $owned, $summary, $look[$slot]),
                        array_values(array_filter(SpaceCatalog::all(), fn ($i) => $i['kind'] === 'raum' && $i['sport'] === $sport && $i['slot'] === $slot))),
                ];
            }
            $scene    = array_map(fn ($k) => SpaceCatalog::find($k)['value'], $look);
            $sports[$sport] = [
                'label'  => AvatarCatalog::SPORTS[$sport]['label'],
                'color'  => AvatarCatalog::SPORTS[$sport]['color'] ?? '#FF7A1A',
                'ink'    => AvatarCatalog::SPORTS[$sport]['ink'] ?? '#0B0B12',
                'name'   => $name,
                'scene'  => $scene,
                'slots'  => $slots,
                'pieces' => count(array_filter($scene, fn ($v) => $v !== 'none')),
                'rarest' => $this->rarest($look),
            ];
        }

        return [
            'summary'    => $summary,
            'level_name' => Points::levelName($summary['level']),
            'sports'     => $sports,
            'trophies'   => $trophies,
            'poster'     => $this->poster($user),
        ];
    }

    public function places(User $user, Points $points): array
    {
        $summary = $points->summary($user);
        $owned   = $this->shop->owned($user);
        $sports  = [];
        foreach (array_keys(SpaceCatalog::PLACES) as $sport) {
            $current = $this->placeKey($user, $sport, $owned);
            $sports[$sport] = [
                'label'  => AvatarCatalog::SPORTS[$sport]['label'],
                'color'  => AvatarCatalog::SPORTS[$sport]['color'] ?? '#FF7A1A',
                'ink'    => AvatarCatalog::SPORTS[$sport]['ink'] ?? '#0B0B12',
                'place'  => $this->place($user, $sport, $owned),
                'figure' => $this->shop->figure($user, $sport, $owned),
                'items'  => array_map(fn ($i) => $this->present($i, $owned, $summary, $current),
                    array_values(array_filter(SpaceCatalog::all(), fn ($i) => $i['kind'] === 'platz' && $i['sport'] === $sport))),
            ];
        }

        return [
            'summary'    => $summary,
            'level_name' => Points::levelName($summary['level']),
            'sports'     => $sports,
        ];
    }

    private function present(array $item, array $owned, array $summary, string $current): array
    {
        $own    = isset($owned[$item['key']]);
        $locked = ! $own && $item['level'] && $summary['level'] < $item['level'];

        return [
            'key'          => $item['key'],
            'name'         => $item['name'],
            'color'        => $item['color'],
            'rarity'       => AvatarCatalog::RARITIES[$item['rarity']]['label'],
            'rarity_color' => AvatarCatalog::RARITIES[$item['rarity']]['color'],
            'owned'        => $own,
            'active'       => $item['key'] === $current,
            'price'        => $item['price'],
            'level'        => $item['level'],
            'locked'       => $locked,
            'affordable'   => ! $own && ! $locked && $item['price'] && $summary['balance'] >= $item['price'],
            'earn'         => $item['earn'] ? AvatarCatalog::EARN[$item['earn']]['text'] : null,
            'missing'      => $item['price'] ? max(0, $item['price'] - $summary['balance']) : 0,
        ];
    }

    /** Seltenstes Teil im Raum, für die Karte „Raum-Stufe“. */
    private function rarest(array $look): string
    {
        $order = array_keys(AvatarCatalog::RARITIES);
        $best  = 0;
        foreach ($look as $key) {
            $best = max($best, (int) array_search(SpaceCatalog::find($key)['rarity'], $order, true));
        }

        return AvatarCatalog::RARITIES[$order[$best]]['label'];
    }

    /** Das Poster zeigt das nächste Rennen; ohne Rennen „Dein Ziel“. */
    private function poster(User $user): array
    {
        $race = $user->events()->races()->whereDate('event_date', '>=', CarbonImmutable::today())->orderBy('event_date')->first();
        if (! $race) {
            return ['big' => 'ZIEL', 'small' => 'DEIN RENNEN'];
        }
        $km  = (float) $race->race_km;
        $big = match (true) {
            abs($km - 21.0975) < 0.5 => 'HM',
            abs($km - 42.195) < 0.5  => 'M',
            default                  => round($km).'K',
        };

        return ['big' => $big, 'small' => mb_strtoupper(CarbonImmutable::parse($race->event_date)->locale('de')->translatedFormat('j. F'))];
    }

    private function lastRaceName(User $user): ?string
    {
        return $user->events()->races()->whereDate('event_date', '<', CarbonImmutable::today())->orderByDesc('event_date')->value('name');
    }
}
