<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Push an die Android-App über Firebase Cloud Messaging (HTTP v1). Das
 * Gegenstück zu ApnsClient: WebView kennt keinen Web-Push, also braucht die
 * App einen eigenen Weg.
 *
 * Angemeldet wird mit dem Dienstkonto des Firebase-Projekts
 * (FCM_SERVICE_ACCOUNT = Inhalt der JSON-Datei aus Projekteinstellungen →
 * Dienstkonten). Daraus entsteht ein RS256-JWT, das Google gegen einen
 * Zugriffstoken für eine Stunde tauscht.
 */
class FcmClient
{
    public const SENT  = 'sent';
    public const GONE  = 'gone';   // Token gilt nicht mehr (App gelöscht, neu installiert)
    public const ERROR = 'error';

    /** Kanal für Mitteilungen; die App legt ihn beim Einschalten an (usePush.js). */
    public const CHANNEL = 'zone3';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** Google gibt den Zugriffstoken für 60 min aus; neu holen nach 50. */
    private const TOKEN_TTL_SECONDS = 50 * 60;

    /** Antwort auf den letzten Versand — für Log und Admin. */
    public ?string $lastReason = null;

    public function configured(): bool
    {
        return $this->account() !== null;
    }

    public function send(string $deviceToken, string $title, string $body, string $url = '/dashboard'): string
    {
        $this->lastReason = null;
        $account = $this->account();
        if ($account === null) {
            $this->lastReason = 'nicht eingerichtet';
            return self::ERROR;
        }

        try {
            $response = Http::timeout(10)
                ->withToken($this->accessToken($account))
                ->post("https://fcm.googleapis.com/v1/projects/{$account['project_id']}/messages:send", [
                    'message' => [
                        'token'        => $deviceToken,
                        'notification' => ['title' => $title, 'body' => $body],
                        // Ein Tipp auf die Mitteilung öffnet diese Seite
                        // (AuthenticatedLayout, pushNotificationActionPerformed).
                        'data'         => ['url' => $url],
                        'android'      => [
                            'priority'     => 'HIGH',
                            'notification' => [
                                'channel_id' => self::CHANNEL,
                                'color'      => '#0071E3',
                            ],
                        ],
                    ],
                ]);
        } catch (\Throwable $e) {
            Log::warning('FCM: Versand fehlgeschlagen', ['error' => $e->getMessage()]);
            $this->lastReason = mb_substr('Netz: ' . $e->getMessage(), 0, 80);
            return self::ERROR;
        }

        if ($response->successful()) {
            $this->lastReason = 'sent';
            return self::SENT;
        }

        $status  = (string) $response->json('error.status');
        $message = (string) $response->json('error.message');
        $codes   = collect($response->json('error.details') ?? [])->pluck('errorCode')->filter()->all();
        $this->lastReason = mb_substr(trim($response->status() . ' ' . ($codes[0] ?? $status)), 0, 80);

        // Das Token kennt Firebase nicht mehr, oder es gehört zu einem
        // anderen Projekt: es wird nie wieder funktionieren.
        if (in_array('UNREGISTERED', $codes, true)
            || in_array('SENDER_ID_MISMATCH', $codes, true)
            || ($status === 'INVALID_ARGUMENT' && str_contains($message, 'registration token'))) {
            Log::info('FCM: Token ungültig', ['status' => $response->status(), 'codes' => $codes]);
            return self::GONE;
        }

        if ($response->status() === 401) {
            Cache::forget($this->cacheKey($account));
        }

        Log::warning('FCM: abgelehnt', ['status' => $response->status(), 'codes' => $codes, 'message' => mb_substr($message, 0, 200)]);

        return self::ERROR;
    }

    /**
     * Das Dienstkonto aus FCM_SERVICE_ACCOUNT, oder null. Coolify speichert
     * mehrzeilige Werte je nach Eingabe anders (echte Umbrüche statt \n,
     * Anführungszeichen drumherum, oder die Datei Base64-kodiert) — alles
     * davon wird hier angenommen.
     *
     * @return array{project_id:string, client_email:string, private_key:string, token_uri:string}|null
     */
    public function account(): ?array
    {
        $raw = trim((string) config('services.fcm.service_account'), " \t\r\n\"'");
        if ($raw === '') {
            return null;
        }

        if (! str_starts_with($raw, '{')) {
            $decoded = base64_decode(preg_replace('/\s+/', '', $raw), true);
            if ($decoded !== false && str_starts_with(ltrim($decoded), '{')) {
                $raw = trim($decoded);
            }
        }

        $data = json_decode($raw, true);
        if (! is_array($data)) {
            // Echte Zeilenumbrüche im Schlüssel machen das JSON ungültig.
            $data = json_decode(str_replace(["\r\n", "\n", "\r"], ['\n', '\n', ''], $raw), true);
        }

        if (! is_array($data) || blank($data['project_id'] ?? null) || blank($data['client_email'] ?? null) || blank($data['private_key'] ?? null)) {
            return null;
        }

        return [
            'project_id'   => (string) $data['project_id'],
            'client_email' => (string) $data['client_email'],
            'private_key'  => ApnsClient::normalizePem((string) $data['private_key']),
            'token_uri'    => (string) ($data['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
        ];
    }

    private function cacheKey(array $account): string
    {
        return 'fcm:access-token:' . sha1($account['client_email']);
    }

    private function accessToken(array $account): string
    {
        return Cache::remember($this->cacheKey($account), self::TOKEN_TTL_SECONDS, function () use ($account) {
            $now    = time();
            $header = $this->base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $this->base64url(json_encode([
                'iss'   => $account['client_email'],
                'scope' => self::SCOPE,
                'aud'   => $account['token_uri'],
                'iat'   => $now,
                'exp'   => $now + 3600,
            ]));
            $input = "{$header}.{$claims}";

            $key = openssl_pkey_get_private($account['private_key']);
            if ($key === false || ! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('FCM: private_key im Dienstkonto ist kein gültiger Schlüssel.');
            }

            $response = Http::asForm()->timeout(10)->post($account['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $input . '.' . $this->base64url($signature),
            ]);

            $token = $response->json('access_token');
            if (! $response->successful() || ! is_string($token) || $token === '') {
                throw new \RuntimeException('FCM: Google gibt keinen Zugriffstoken (' . $response->status() . ' ' . $response->json('error') . ')');
            }

            return $token;
        });
    }

    private function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
