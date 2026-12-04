<?php

namespace App\Services;

use App\Models\StravaAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class StravaService
{
    protected string $clientId;
    protected string $clientSecret;
    protected string $redirectUri;

    public function __construct()
    {
        $this->clientId = config('services.strava.client_id');
        $this->clientSecret = config('services.strava.client_secret');
        $this->redirectUri = config('services.strava.redirect');
    }

    public function getAuthorizationUrl(?string $state = null): string
    {
        $params = [
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri,
            'approval_prompt' => 'auto',
            'scope' => 'read,activity:read_all',
        ];

        if ($state) {
            $params['state'] = $state;
        }

        return 'https://www.strava.com/oauth/authorize?' . http_build_query($params);
    }

    /**
     * Exchange an authorization code for tokens.
     *
     * @return array{access_token:string,refresh_token:string,expires_at:int,athlete:array}
     */
    public function exchangeCodeForToken(string $code): array
    {
        $response = Http::asForm()->post('https://www.strava.com/oauth/token', [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'grant_type' => 'authorization_code',
        ]);

        $response->throw();

        return $response->json();
    }

    public function refreshToken(StravaAccount $account): StravaAccount
    {
        $response = Http::asForm()->post('https://www.strava.com/oauth/token', [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => 'refresh_token',
            'refresh_token' => $account->refresh_token,
        ]);

        $response->throw();

        $data = $response->json();

        $account->update([
            'access_token' => $data['access_token'],
            'refresh_token' => $data['refresh_token'],
            'token_expires_at' => Carbon::createFromTimestamp($data['expires_at']),
            'scope' => isset($data['scope']) ? explode(',', $data['scope']) : null,
        ]);

        return $account;
    }

    /**
     * Return a list of recent activities from Strava.
     *
     * @return array<int, array>
     */
    public function fetchRecentActivities(StravaAccount $account, int $perPage = 30): array
    {
        if ($account->token_expires_at && $account->token_expires_at->isPast()) {
            $account = $this->refreshToken($account);
        }

        $response = Http::withToken($account->access_token)
            ->get('https://www.strava.com/api/v3/athlete/activities', [
                'per_page' => $perPage,
            ]);

        $response->throw();

        $account->update(['last_synced_at' => Carbon::now()]);

        return $response->json();
    }

    /**
     * Fetch a single activity by ID from Strava.
     */
    public function fetchActivity(StravaAccount $account, int $activityId): ?array
    {
        if ($account->token_expires_at && $account->token_expires_at->isPast()) {
            $account = $this->refreshToken($account);
        }

        $response = Http::withToken($account->access_token)
            ->get("https://www.strava.com/api/v3/activities/{$activityId}");

        if ($response->failed()) return null;

        return $response->json();
    }

    /**
     * Gibt es die Aktivität bei Strava nicht mehr?
     *
     * true = Strava antwortet 404 (gelöscht), false = sie ist noch da,
     * null = unklar (Netz, 401, 429, 5xx). Nur `true` darf etwas löschen.
     */
    public function activityIsGone(StravaAccount $account, int $activityId): ?bool
    {
        try {
            if ($account->token_expires_at && $account->token_expires_at->isPast()) {
                $account = $this->refreshToken($account);
            }

            $response = Http::withToken($account->access_token)
                ->timeout(10)
                ->get("https://www.strava.com/api/v3/activities/{$activityId}");
        } catch (\Throwable $e) {
            return null;
        }

        return match (true) {
            $response->status() === 404 => true,
            $response->successful()     => false,
            default                     => null,
        };
    }

    /**
     * Zone3 bei Strava abmelden — beim Trennen und beim Löschen des Kontos.
     *
     * Vorher wurde nur die eigene Zeile gelöscht: Zone3 blieb bei Strava als
     * verbundene App stehen, mit gültigen Tokens, und der Athlet belegte
     * weiter einen der knappen Athletenplätze (Befund B18, 04.12.2026).
     *
     * `POST /oauth/revoke` gibt es seit dem 01.06.2026 und ist ab dem
     * 01.06.2027 der einzige Weg; das ältere `/oauth/deauthorize` fällt dann
     * weg. Angemeldet wird mit Client-ID und Secret, widerrufen wird über den
     * Refresh-Token — der läuft nicht ab, es braucht also keinen frischen
     * Access-Token. Strava antwortet 200, ob es den Token kannte oder nicht.
     *
     * Hängt derselbe Strava-Athlet an einem zweiten Zone3-Konto, bleibt die
     * Freigabe: ein Widerruf gilt für alle Tokens des Athleten.
     *
     * Ein Fehler hält das Trennen nie auf.
     */
    public function revoke(StravaAccount $account): bool
    {
        $token = $account->refresh_token ?: $account->access_token;
        if (! $token) {
            return false;
        }

        $shared = StravaAccount::where('strava_id', $account->strava_id)
            ->where('id', '!=', $account->id)
            ->exists();
        if ($shared) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->withBasicAuth((string) $this->clientId, (string) $this->clientSecret)
                ->timeout(10)
                ->post('https://www.strava.com/oauth/revoke', [
                    'token'           => $token,
                    'token_type_hint' => $account->refresh_token ? 'refresh_token' : 'access_token',
                ]);
        } catch (\Throwable $e) {
            Log::warning('Strava: Abmelden fehlgeschlagen', ['user_id' => $account->user_id, 'error' => $e->getMessage()]);

            return false;
        }

        if ($response->failed()) {
            Log::warning('Strava: Abmelden abgelehnt', ['user_id' => $account->user_id, 'status' => $response->status()]);

            return false;
        }

        return true;
    }
}
