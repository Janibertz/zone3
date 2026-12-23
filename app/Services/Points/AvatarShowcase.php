<?php

namespace App\Services\Points;

use App\Models\AvatarItem;
use App\Models\AvatarUpgrade;
use App\Models\PointEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Was Freunde und Crew von Avatar, Raum und Platz sehen (Paket P3, nur in
 * der Vorschau). Die eine Stelle dafür: Figur, Platz, Raum und „Neu bei
 * euch“. Nie der Punktestand, nie wofür es Punkte gab, nie der Name eines
 * Rennens (das Poster im Raum bleibt allgemein).
 */
class AvatarShowcase
{
    public const SPORTS = ['run', 'bike', 'swim'];

    public const NEWS_DAYS = 7;

    public function __construct(
        private readonly AvatarShop $shop,
        private readonly SpaceView $space,
    ) {}

    /** Avatar, Platz und Raum eines Freunds, je Sportart. */
    public function person(User $user): array
    {
        $owned = $this->shop->owned($user);
        $level = Points::levelFor((int) PointEntry::where('user_id', $user->id)->sum('points'));
        $out   = [];
        foreach (self::SPORTS as $sport) {
            $place = $this->space->place($user, $sport, $owned);
            $out[$sport] = [
                'figure' => $this->shop->figure($user, $sport, $owned, $level),
                'place'  => ['scene' => $place['scene'], 'caption' => $place['caption'], 'title' => $place['title']],
                'room'   => ['name' => SpaceCatalog::ROOM_NAMES[$sport], 'scene' => $this->space->roomScene($user, $sport, $owned)],
            ];
        }

        return $out;
    }

    /** Die Laufen-Figur je Mitglied, für die Karte der Crew. */
    public function figures(Collection $users): array
    {
        return $users->mapWithKeys(fn (User $u) => [$u->id => $this->shop->figure($u, 'run')])->all();
    }

    /**
     * „Neu bei euch“: geholte, verdiente und verbesserte Teile der letzten
     * sieben Tage, neueste zuerst.
     *
     * @param  array<int, string>  $names  Konto-ID => Vorname
     */
    public function news(array $names, ?int $meId = null, int $limit = 6): array
    {
        $ids   = array_keys($names);
        $since = CarbonImmutable::now()->subDays(self::NEWS_DAYS);
        $rows  = [];

        foreach (AvatarItem::whereIn('user_id', $ids)->where('created_at', '>=', $since)->latest()->limit(30)->get() as $row) {
            $item = AvatarShop::item($row->item);
            if (! $item) {
                continue;
            }
            $rows[] = [
                'user_id' => $row->user_id,
                'at'      => $row->created_at,
                'text'    => $this->phrase($item).' '.($row->source === 'earn' ? 'verdient' : 'geholt'),
                'verb'    => 'hat sich',
            ];
        }
        foreach (AvatarUpgrade::whereIn('user_id', $ids)->where('created_at', '>=', $since)->latest()->limit(30)->get() as $row) {
            $item = AvatarShop::item($row->item);
            if (! $item) {
                continue;
            }
            $rows[] = [
                'user_id' => $row->user_id,
                'at'      => $row->created_at,
                'text'    => $this->phrase($item).' auf '.ItemUpgrades::TIERS[$row->tier]['name'].' verbessert',
                'verb'    => 'hat',
            ];
        }

        usort($rows, fn ($a, $b) => $b['at'] <=> $a['at']);
        // Höchstens zwei Zeilen je Person, sonst füllt einer die ganze Liste.
        $per  = [];
        $kept = [];
        foreach ($rows as $r) {
            $per[$r['user_id']] = ($per[$r['user_id']] ?? 0) + 1;
            if ($per[$r['user_id']] <= 2) {
                $kept[] = $r;
            }
        }
        $rows = $kept;

        return array_map(fn ($r) => [
            'user_id' => $r['user_id'],
            'first'   => $r['user_id'] === $meId ? 'Du' : $names[$r['user_id']],
            'me'      => $r['user_id'] === $meId,
            'text'    => ($r['user_id'] === $meId ? ['hat sich' => 'hast dir', 'hat' => 'hast'][$r['verb']] : $r['verb']).' '.$r['text'].'.',
            'at'      => $r['at']->toIso8601String(),
        ], array_slice($rows, 0, $limit));
    }

    /**
     * Wie viele geschaffte Crew-Wochen dem Betrachter noch zur Kappe „Crew“
     * fehlen (verdienbar ab vier, `crew4`), oder null, wenn sie schon da ist.
     */
    public function crewHint(User $viewer): ?array
    {
        $done = PointEntry::where('user_id', $viewer->id)->where('kind', 'crew')->count();

        return $done >= 4 ? null : ['left' => 4 - $done, 'text' => 'Noch '.(4 - $done).' geschaffte Crew-'.(4 - $done === 1 ? 'Woche' : 'Wochen').', dann gibt es die Kappe „Crew“.'];
    }

    /** „die Schuhe „Glut““, „„Neon“ für die Schmerzhöhle“ … */
    private function phrase(array $item): string
    {
        $name = '„'.$item['name'].'“';
        if (str_starts_with($item['key'], 'platz.')) {
            return 'den Platz '.$name;
        }
        if (str_starts_with($item['key'], 'raum.')) {
            return $name.' für '.self::ROOMS[$item['sport']];
        }
        if ($item['slot'] === 'cap' && $item['sport'] === 'run') {
            return 'den Kopfschmuck '.$name;
        }
        $label = AvatarCatalog::slots($item['sport'])[$item['slot']]['label'] ?? 'Teil';

        return (self::ARTICLES[$item['slot']] ?? 'das').' '.$label.' '.$name;
    }

    private const ROOMS = ['run' => 'den Laufkeller', 'bike' => 'die Schmerzhöhle', 'swim' => 'den Beckenrand'];

    private const ARTICLES = [
        'cap' => 'die', 'glasses' => 'die', 'jersey' => 'das', 'shorts' => 'die', 'socks' => 'die', 'shoes' => 'die',
        'watch' => 'die', 'helmet' => 'den', 'frame' => 'den', 'wheels' => 'die', 'tape' => 'das', 'computer' => 'den',
        'goggles' => 'die', 'suit' => 'den', 'paddles' => 'die', 'buoy' => 'den', 'fins' => 'die',
    ];
}
