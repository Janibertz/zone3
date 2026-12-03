<?php

namespace App\Services\Suunto;

use App\Models\SuuntoConnection;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Transport zur Suunto Cloud API (apizone.suunto.com, Doku vom 02.12.2026).
 *
 * - **OAuth2 mit Refresh-Token**, Code und Refresh mit Basic-Auth
 *   (Client-ID:Secret) bei `cloudapi-oauth.suunto.com`. Der Access-Token ist
 *   ein JWT und gilt 24 h; sein Claim `user` (auch `user` in der Antwort) ist
 *   der Suunto-Benutzername, den der Webhook nennt. Ob eine Erneuerung einen
 *   neuen Refresh-Token liefert, sagt die Doku nicht — erneuert wird darum
 *   wie bei WHOOP unter einer Sperre pro Athlet, und ein fehlender neuer
 *   Refresh-Token lässt den alten stehen.
 * - **Jeder API-Aufruf** braucht zusätzlich `Ocp-Apim-Subscription-Key`
 *   (Developer API: 10 Aufrufe/min, 200/Woche; Production unbegrenzt).
 * - Antworten der Workout- und Guide-API sind `{error, payload, metadata}`.
 * - Trennen: `GET /oauth/deauthorize?client_id=…` mit dem Token des Athleten.
 */
class SuuntoClient
{
    public function configured(): bool
    {
        return filled(config('services.suunto.client_id'))
            && filled(config('services.suunto.client_secret'))
            && filled(config('services.suunto.subscription_key'));
    }

    /**
     * Ob der Athlet Suunto sieht. Solange Suunto der Weitergabe an OpenAI
     * nicht schriftlich zugestimmt hat (Vertrag §11), nur Admins — sonst alle.
     */
    public function availableFor(?User $user): bool
    {
        if (! $this->configured() || ! $user) {
            return false;
        }

        return (bool) config('services.suunto.public') || (bool) $user->is_admin || (bool) $user->suuntoConnection;
    }

    /** Ob Startseite, FAQ und Coach Suunto nennen dürfen (erst nach Suuntos Zustimmung zur KI). */
    public function publiclyListed(): bool
    {
        return $this->configured() && (bool) config('services.suunto.public');
    }

    private function api(): string
    {
        return rtrim((string) config('services.suunto.api_url'), '/');
    }

    public function authorizationUrl(string $state): string
    {
        return config('services.suunto.auth_url') . '?' . http_build_query([
            'response_type' => 'code',
            'client_id'     => config('services.suunto.client_id'),
            'redirect_uri'  => config('services.suunto.redirect'),
            'state'         => $state,
        ]);
    }

    /** @return array{access_token:string, refresh_token:?string, expires_in:int, user:?string} */
    public function exchangeCode(string $code): array
    {
        return $this->tokenRequest([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => config('services.suunto.redirect'),
        ]);
    }

    /** Felder für `suunto_connections` aus einer Token-Antwort. */
    public static function tokenFields(array $token): array
    {
        return array_filter([
            'access_token'  => $token['access_token'],
            'refresh_token' => $token['refresh_token'] ?? null,
            'expires_at'    => now()->addSeconds((int) ($token['expires_in'] ?? 86400)),
            'scopes'        => $token['scope'] ?? null,
        ], fn ($v) => $v !== null);
    }

    /** Der Suunto-Benutzername: `user` in der Antwort, sonst der Claim im JWT. */
    public static function username(array $token): ?string
    {
        if (filled($token['user'] ?? null)) {
            return (string) $token['user'];
        }

        $parts = explode('.', (string) ($token['access_token'] ?? ''));
        if (count($parts) < 2) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);

        return is_array($claims) && filled($claims['user'] ?? null) ? (string) $claims['user'] : null;
    }

    /** Zugang bei Suunto beenden. 401/404 = war schon weg. */
    public function deauthorize(SuuntoConnection $connection): void
    {
        $response = Http::withToken($this->token($connection))->acceptJson()->timeout(20)
            ->get((string) config('services.suunto.deauth_url'), ['client_id' => config('services.suunto.client_id')]);

        if (! $response->successful() && ! in_array($response->status(), [401, 403, 404], true)) {
            throw new SuuntoException('Suunto-Trennen: HTTP ' . $response->status(), $response->status());
        }
    }

    // ── Trainings ───────────────────────────────────────────────────────────

    /**
     * Trainings seit $since (nach Startzeit), neueste zuerst.
     *
     * @return list<array>
     */
    public function workouts(SuuntoConnection $connection, \DateTimeInterface $since, int $limit = 100): array
    {
        $response = $this->request($connection)->timeout(30)->get($this->api() . '/v3/workouts/', [
            'since'                      => \Carbon\Carbon::instance($since)->getTimestampMs(),
            'limit'                      => $limit,
            'filter-by-modification-time' => 'false',
        ]);
        $this->guard($response, 'Trainingsliste');

        return array_values(array_filter((array) ($response->json('payload') ?? []), 'is_array'));
    }

    public function workout(SuuntoConnection $connection, string $key): ?array
    {
        $response = $this->request($connection)->timeout(30)->get($this->api() . '/v3/workouts/' . rawurlencode($key));
        if ($response->status() === 404) {
            return null;
        }
        $this->guard($response, 'Training');

        $payload = $response->json('payload');

        return is_array($payload) ? $payload : null;
    }

    /** Die FIT-Datei eines Trainings, null = keine. */
    public function fit(SuuntoConnection $connection, string $key): ?string
    {
        $response = $this->request($connection)->timeout(60)->accept('*/*')
            ->get($this->api() . '/v3/workouts/' . rawurlencode($key) . '/fit');
        if ($response->status() === 404) {
            return null;
        }
        $this->guard($response, 'FIT-Datei');

        return $response->body() !== '' ? $response->body() : null;
    }

    // ── 24/7 ────────────────────────────────────────────────────────────────

    /** @return list<array{timestamp:string, entryData:array}> */
    public function sleep(SuuntoConnection $connection, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->samples($connection, 'sleep', $from, $to);
    }

    /** @return list<array{timestamp:string, entryData:array}> */
    public function recovery(SuuntoConnection $connection, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->samples($connection, 'recovery', $from, $to);
    }

    /** Höchstens 28 Tage je Abruf (Doku). */
    private function samples(SuuntoConnection $connection, string $kind, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $response = $this->request($connection)->timeout(30)->get($this->api() . '/247samples/' . $kind, [
            'from' => \Carbon\Carbon::instance($from)->getTimestampMs(),
            'to'   => \Carbon\Carbon::instance($to)->getTimestampMs(),
        ]);
        $this->guard($response, '24/7 ' . $kind);

        $json = $response->json();

        return array_values(array_filter((array) (isset($json['payload']) ? $json['payload'] : $json), 'is_array'));
    }

    // ── SuuntoPlus Guides ───────────────────────────────────────────────────

    /** Legt einen Guide an und gibt seine ID zurück. */
    public function createGuide(SuuntoConnection $connection, string $zip): string
    {
        $response = $this->request($connection)->timeout(30)
            ->withBody($zip, 'application/zip')->post($this->api() . '/v2/guides/files');
        $this->guard($response, 'Guide anlegen');

        $id = (string) $response->json('payload.id');
        if ($id === '') {
            throw new SuuntoException('Suunto lieferte keine Guide-ID.');
        }

        return $id;
    }

    /** Ersetzt den Inhalt eines Guides. false = gibt es bei Suunto nicht mehr. */
    public function updateGuide(SuuntoConnection $connection, string $id, string $zip): bool
    {
        $response = $this->request($connection)->timeout(30)
            ->withBody($zip, 'application/zip')->put($this->api() . '/v2/guides/files/' . rawurlencode($id));
        if ($response->status() === 404) {
            return false;
        }
        $this->guard($response, 'Guide ändern');

        return true;
    }

    /**
     * Die Guides des Athleten, nach `externalId` — für den Fall 409 (Suunto
     * kennt die Kennung schon, unsere Zeile aber nicht mehr).
     *
     * @return array<string, string> externalId => id
     */
    public function guideIds(SuuntoConnection $connection): array
    {
        $response = $this->request($connection)->timeout(30)->get($this->api() . '/v2/guides/items');
        $this->guard($response, 'Guides lesen');

        $out = [];
        foreach ((array) ($response->json('payload') ?? []) as $item) {
            if (is_array($item) && filled($item['externalId'] ?? null) && filled($item['id'] ?? null)) {
                $out[(string) $item['externalId']] = (string) $item['id'];
            }
        }

        return $out;
    }

    public function deleteGuide(SuuntoConnection $connection, string $id): void
    {
        $response = $this->request($connection)->timeout(20)->delete($this->api() . '/v2/guides/files/' . rawurlencode($id));
        if ($response->status() !== 404) {
            $this->guard($response, 'Guide löschen');
        }
    }

    // ────────────────────────────────────────────────────────────────────────

    private function request(SuuntoConnection $connection): PendingRequest
    {
        return Http::withToken($this->token($connection))
            ->withHeaders(['Ocp-Apim-Subscription-Key' => (string) config('services.suunto.subscription_key')])
            ->acceptJson();
    }

    /** Ein gültiger Access-Token; erneuert, wenn er in zehn Minuten abläuft. */
    public function token(SuuntoConnection $connection): string
    {
        if ($connection->expires_at && $connection->expires_at->gt(now()->addMinutes(10))) {
            return $connection->access_token;
        }

        $this->refresh($connection);

        return $connection->access_token;
    }

    public function refresh(SuuntoConnection $connection): void
    {
        Cache::lock('suunto-refresh:' . $connection->user_id, 30)->block(20, function () use ($connection) {
            $connection->refresh();

            if ($connection->expires_at && $connection->expires_at->gt(now()->addMinutes(10))) {
                return;
            }
            if (! $connection->refresh_token) {
                throw new SuuntoException('Suunto: kein Refresh-Token, bitte neu verbinden.', 401);
            }

            try {
                $token = $this->tokenRequest([
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $connection->refresh_token,
                ]);
            } catch (SuuntoException $e) {
                $connection->update(['last_error' => Str::limit($e->getMessage(), 250), 'last_error_at' => now()]);
                throw $e;
            }

            $connection->update(self::tokenFields($token));
        });
    }

    private function tokenRequest(array $fields): array
    {
        try {
            $response = Http::withBasicAuth((string) config('services.suunto.client_id'), (string) config('services.suunto.client_secret'))
                ->asForm()->acceptJson()->timeout(20)
                ->post((string) config('services.suunto.token_url'), $fields);
        } catch (Throwable $e) {
            throw new SuuntoException('Suunto nicht erreichbar: ' . $e->getMessage());
        }

        $token = $response->json();
        if (! $response->successful() || empty($token['access_token'])) {
            throw new SuuntoException('Suunto hat den Token abgelehnt: HTTP ' . $response->status() . ' ' . Str::limit($response->body(), 200), $response->status());
        }

        return $token;
    }

    private function guard(Response $response, string $what): void
    {
        if (! $response->successful()) {
            throw new SuuntoException("Suunto {$what}: HTTP {$response->status()} " . Str::limit($response->body(), 200), $response->status());
        }
    }
}
