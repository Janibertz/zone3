<?php

namespace App\Services\Friends;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Ortssuche für den Treffpunkt (Jan, 09.12.2026: „Maschsee eintippen, dort
 * soll die Karte hinspringen“). Gefragt wird Photon (photon.komoot.io, Daten
 * von OpenStreetMap, ohne Schlüssel) — vom Server aus, nicht vom Browser:
 * Photon sieht so weder die IP-Adresse noch sonst etwas vom Athleten, nur
 * den Suchtext und eine grobe Gegend (auf rund 10 km gerundet), damit
 * „Maschsee“ in Hannover vor einem gleichnamigen Ort woanders steht.
 *
 * Antwortet Photon nicht, gibt es keine Treffer; der Treffpunkt geht über
 * seinen Namen und den Tipp auf die Karte weiter.
 */
class PlaceSearch
{
    public const MIN_LENGTH = 3;
    public const MAX_LENGTH = 80;
    public const LIMIT = 5;

    private const CACHE_HOURS = 24;

    /**
     * @param  array{lat: float, lng: float}|null  $near
     * @return list<array{name: string, detail: string, lat: float, lng: float}>
     */
    public function search(string $query, ?array $near = null): array
    {
        $query = Str::limit(trim(preg_replace('/\s+/u', ' ', $query) ?? ''), self::MAX_LENGTH, '');
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }

        // Ohne Adresse (Browser-Tests) wird niemand gefragt.
        $base = rtrim((string) config('services.photon.url'), '/');
        if ($base === '') {
            return [];
        }

        $params = ['q' => $query, 'lang' => 'de', 'limit' => self::LIMIT];
        if ($near) {
            $params['lat'] = round((float) $near['lat'], 1);
            $params['lon'] = round((float) $near['lng'], 1);
        }

        $key = 'place-search:' . md5(mb_strtolower($query) . '|' . ($params['lat'] ?? '') . '|' . ($params['lon'] ?? ''));
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return $hit;
        }

        try {
            $response = Http::timeout(4)->connectTimeout(3)
                ->withHeaders(['User-Agent' => 'Zone3 (zone3.run)'])
                ->get($base . '/api/', $params);
        } catch (\Throwable $e) {
            Log::warning('Ortssuche: Photon nicht erreichbar', ['error' => $e->getMessage()]);

            return [];
        }

        if (! $response->successful()) {
            Log::warning('Ortssuche: Photon antwortet mit Fehler', ['status' => $response->status()]);

            return [];
        }

        $places = $this->places((array) $response->json('features', []));
        Cache::put($key, $places, now()->addHours(self::CACHE_HOURS));

        return $places;
    }

    /**
     * @param  array<int, mixed>  $features
     * @return list<array{name: string, detail: string, lat: float, lng: float}>
     */
    private function places(array $features): array
    {
        $places = [];
        foreach ($features as $feature) {
            $coords = $feature['geometry']['coordinates'] ?? null;
            $p      = $feature['properties'] ?? null;
            if (! is_array($coords) || count($coords) < 2 || ! is_numeric($coords[0]) || ! is_numeric($coords[1]) || ! is_array($p)) {
                continue;
            }

            $street = trim(($p['street'] ?? '') . ' ' . ($p['housenumber'] ?? ''));
            $name   = trim((string) ($p['name'] ?? '')) ?: $street;
            if ($name === '') {
                continue;
            }

            // Was den Treffer einordnet: Straße, Stadtteil, Stadt, Bundesland — ohne Wiederholungen.
            $detail = collect([$street, $p['district'] ?? null, $p['city'] ?? null, $p['state'] ?? null])
                ->map(fn ($part) => trim((string) $part))
                ->filter(fn ($part) => $part !== '' && $part !== $name)
                ->unique()->take(3)->implode(', ');

            $places[] = [
                'name'   => Str::limit($name, 80, ''),
                'detail' => $detail,
                'lat'    => round((float) $coords[1], 5),
                'lng'    => round((float) $coords[0], 5),
            ];
        }

        return $places;
    }
}
