<?php

namespace App\Services\Friends;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Ortssuche für den Treffpunkt (Jan, 09.12.2026: „Maschsee eintippen, dort
 * soll die Karte hinspringen“). Gefragt wird Nominatim, der Suchdienst von
 * OpenStreetMap (ohne Schlüssel) — vom Server aus, nicht vom Browser: der
 * Dienst sieht so weder die IP-Adresse noch sonst etwas vom Athleten, nur
 * den Suchtext und eine grobe Gegend (auf rund 10 km gerundet), damit
 * „Maschsee“ in Hannover vor einem gleichnamigen Ort woanders steht.
 *
 * Nominatims Regeln: höchstens eine Anfrage pro Sekunde für die ganze App,
 * ein User-Agent, der sagt, wer fragt, Ergebnisse merken, und KEINE Suche
 * beim Tippen. Darum sucht die Oberfläche erst mit „Suchen“ bzw. Enter.
 * (Photon von komoot antwortet dem Netcup-Server nicht: jede Anfrage lief
 * in den Timeout, gemessen am 09.12.2026 über /diagnose/place-search.)
 *
 * Antwortet der Dienst nicht, gibt es keine Treffer; der Treffpunkt geht
 * über seinen Namen und den Tipp auf die Karte weiter.
 */
class PlaceSearch
{
    public const MIN_LENGTH = 3;
    public const MAX_LENGTH = 80;
    public const LIMIT = 5;

    public const USER_AGENT = 'Zone3 (https://zone3.run)';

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
        $base = rtrim((string) config('services.place_search.url'), '/');
        if ($base === '') {
            return [];
        }

        $params = ['q' => $query, 'format' => 'jsonv2', 'limit' => self::LIMIT, 'addressdetails' => 1, 'accept-language' => 'de'];
        $area   = '';
        if ($near) {
            // Ein Fenster von rund 150 km um die grobe Gegend: Treffer darin stehen vorn, andere bleiben möglich.
            $lat  = round((float) $near['lat'], 1);
            $lng  = round((float) $near['lng'], 1);
            $area = $lat . '|' . $lng;
            $params['viewbox'] = implode(',', [$lng - 1, $lat + 1, $lng + 1, $lat - 1]);
        }

        $key = 'place-search:' . md5(mb_strtolower($query) . '|' . $area);
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return $hit;
        }

        // Höchstens eine Anfrage pro Sekunde, über alle Athleten: die Sperre
        // läuft von selbst ab und wird nicht freigegeben.
        try {
            Cache::lock('place-search:slot', 1)->block(3);
        } catch (LockTimeoutException) {
            Log::warning('Ortssuche: zu viele Anfragen auf einmal');

            return [];
        }

        // Ein zweiter Versuch, wenn keine Antwort kommt: direkt nach einem
        // Deploy liefen die ersten zwei Anfragen in die Zeitgrenze, danach keine mehr.
        $response = null;
        foreach ([1, 2] as $attempt) {
            try {
                $response = Http::timeout(4)->connectTimeout(3)
                    ->withHeaders(['User-Agent' => self::USER_AGENT])
                    ->get($base . '/search', $params);
                break;
            } catch (\Throwable $e) {
                Log::warning('Ortssuche: Suchdienst nicht erreichbar', ['attempt' => $attempt, 'error' => $e->getMessage()]);
            }
        }
        if ($response === null) {
            return [];
        }

        if (! $response->successful()) {
            Log::warning('Ortssuche: Suchdienst antwortet mit Fehler', ['status' => $response->status()]);

            return [];
        }

        $places = $this->places((array) $response->json());
        Cache::put($key, $places, now()->addHours(self::CACHE_HOURS));

        return $places;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{name: string, detail: string, lat: float, lng: float}>
     */
    private function places(array $rows): array
    {
        $places = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_numeric($row['lat'] ?? null) || ! is_numeric($row['lon'] ?? null)) {
                continue;
            }
            $a = is_array($row['address'] ?? null) ? $row['address'] : [];

            $street = trim(($a['road'] ?? $a['pedestrian'] ?? $a['footway'] ?? $a['path'] ?? '') . ' ' . ($a['house_number'] ?? ''));
            $name   = trim((string) ($row['name'] ?? ''));
            // Eine Adresse heißt wie Straße und Hausnummer, nicht nur wie die Straße.
            if ($name === '' || ($street !== '' && str_starts_with($street, $name . ' '))) {
                $name = $street;
            }
            if ($name === '') {
                continue;
            }

            // Was den Treffer einordnet: Straße, Stadtteil, Ort, Bundesland — ohne Wiederholungen.
            $detail = collect([
                $street,
                $a['suburb'] ?? $a['city_district'] ?? $a['quarter'] ?? null,
                $a['city'] ?? $a['town'] ?? $a['village'] ?? $a['municipality'] ?? null,
                $a['state'] ?? null,
            ])
                ->map(fn ($part) => trim((string) $part))
                ->filter(fn ($part) => $part !== '' && $part !== $name)
                ->unique()->take(3)->implode(', ');

            $places[] = [
                'name'   => Str::limit($name, 80, ''),
                'detail' => $detail,
                'lat'    => round((float) $row['lat'], 5),
                'lng'    => round((float) $row['lon'], 5),
            ];
        }

        return $places;
    }
}
