<?php

namespace App\Http\Controllers;

use App\Jobs\ImportSuuntoHealthJob;
use App\Jobs\ImportSuuntoWorkoutJob;
use App\Jobs\SyncSuuntoJob;
use App\Models\Activity;
use App\Models\SuuntoConnection;
use App\Models\SuuntoWebhookEvent;
use App\Models\User;
use App\Services\Suunto\SuuntoClient;
use App\Services\Suunto\SuuntoDisconnector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Die Suunto-Verbindung: verbinden, Rückweg, trennen, Webhook.
 *
 * Derselbe Ablauf wie bei WHOOP und Polar: der `state` liegt im Cache, der
 * Rückweg läuft ohne Anmeldung (iOS öffnet ihn aus der Homescreen-App in
 * Safari). **Ohne Einwilligung keine Verbindung.**
 *
 * `GET /suunto/connect` ist die Adresse, die Suunto im Partnerportal als
 * „Connect URL“ verlangt: sie führt angemeldet zu Profil → Verbindungen
 * (dort steht die Einwilligung), sonst über die Anmeldung dorthin.
 */
class SuuntoController extends Controller
{
    private const CACHE_PREFIX = 'suunto-oauth:';
    private const PENDING_MINUTES = 10;

    public function __construct(
        private readonly SuuntoClient $client,
        private readonly SuuntoDisconnector $disconnector,
    ) {}

    public function entry(Request $request): RedirectResponse
    {
        // Mit Vorschau die Seite „Suunto“ unter Geräte & Apps (Navigation, Teil 2).
        if ($request->user()?->seesPreview()) {
            return redirect()->route('more.device', 'suunto');
        }

        return redirect()->to(route('profile.edit', ['section' => 'connections']) . '#conn-suunto');
    }

    public function connect(Request $request): Response
    {
        abort_unless($this->client->availableFor($request->user()), 404);
        $request->validate(['ai_consent' => 'accepted'], ['ai_consent.accepted' => 'Ohne Einwilligung kann Zone3 keine Daten von Suunto übernehmen.']);

        OnboardingController::rememberConnectStep($request);

        $state = Str::random(40);
        Cache::put(self::CACHE_PREFIX . $state, ['user_id' => $request->user()->id], now()->addMinutes(self::PENDING_MINUTES));

        return Inertia::location($this->client->authorizationUrl($state));
    }

    public function callback(Request $request): Response
    {
        $state   = (string) $request->query('state');
        $pending = $state !== '' ? Cache::pull(self::CACHE_PREFIX . $state) : null;

        if ($request->filled('error')) {
            return $this->finish($request, false, 'Suunto-Verbindung abgebrochen.');
        }
        if (! $pending) {
            return $this->finish($request, false, 'Suunto-Verbindung abgelaufen. Bitte noch einmal verbinden.');
        }
        if ($request->user() && $request->user()->id !== $pending['user_id']) {
            return $this->finish($request, false, 'Diese Suunto-Verbindung wurde von einem anderen Konto gestartet.');
        }

        $user = User::find($pending['user_id']);
        if (! $user || ! $request->filled('code')) {
            return $this->finish($request, false, 'Suunto hat die Verbindung nicht bestätigt. Bitte noch einmal verbinden.');
        }

        try {
            $token    = $this->client->exchangeCode((string) $request->query('code'));
            $username = SuuntoClient::username($token);
        } catch (Throwable $e) {
            Log::warning('Suunto-Verbindung fehlgeschlagen', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return $this->finish($request, false, 'Suunto hat die Verbindung nicht bestätigt. Bitte später noch einmal versuchen.');
        }

        if (! $username) {
            Log::warning('Suunto-Verbindung: kein Benutzername im Token', ['user_id' => $user->id]);

            return $this->finish($request, false, 'Suunto hat keinen Benutzer genannt. Bitte später noch einmal versuchen.');
        }

        // Ein Suunto-Konto gehört genau einem Athleten.
        if (SuuntoConnection::where('suunto_username', $username)->where('user_id', '!=', $user->id)->exists()) {
            return $this->finish($request, false, 'Dieses Suunto-Konto ist schon mit einem anderen Zone3-Konto verbunden.');
        }

        SuuntoConnection::updateOrCreate(['user_id' => $user->id], SuuntoClient::tokenFields($token) + [
            'suunto_username'      => $username,
            'ai_consent_at'        => now(),
            'activities_synced_at' => null,
            'health_synced_at'     => null,
            'last_error'           => null,
            'last_error_at'        => null,
        ]);

        // Suunto als einzige Quelle: dann gleich die gewählte.
        if ($user->fresh()->usableActivitySources() === [Activity::SOURCE_SUUNTO]) {
            $user->forceFill(['activity_source' => Activity::SOURCE_SUUNTO])->save();
        }

        Log::info('Suunto verbunden', ['user_id' => $user->id]);
        SyncSuuntoJob::dispatch($user->id);

        return $this->finish($request, true, 'Suunto verbunden.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $this->disconnector->disconnect($request->user());

        return redirect()->route('profile.edit')
            ->with('suunto_status', ['type' => 'success', 'message' => 'Suunto getrennt. Die übernommenen Daten sind gelöscht.']);
    }

    /**
     * Suunto meldet Neues. Signiert: Hex(HMAC-SHA256(Body, Notification
     * Secret)) in `X-HMAC-SHA256-Signature`. Antwort innerhalb von 2 s, sonst
     * stellt Suunto erneut zu und schaltet bei zu vielen Fehlern ab — darum
     * nur prüfen, protokollieren und in die Queue.
     */
    public function webhook(Request $request): Response
    {
        $type     = (string) $request->input('type');
        $username = (string) $request->input('username');
        $key      = (string) $request->input('workout.workoutKey', '');

        $record = SuuntoWebhookEvent::create([
            'type'            => Str::limit($type ?: 'unknown', 40, ''),
            'suunto_username' => $username !== '' ? Str::limit($username, 128, '') : null,
            'entity_id'       => $key !== '' ? Str::limit($key, 64, '') : null,
            'outcome'         => 'received',
        ]);

        if (! $this->verifies($request)) {
            $record->update(['outcome' => 'bad_signature']);
            Log::warning('Suunto-Webhook: Signatur passt nicht');

            return response()->noContent(401);
        }

        $connection = $username !== '' ? SuuntoConnection::where('suunto_username', $username)->first() : null;
        if (! $connection) {
            $record->update(['outcome' => 'unknown_user']);

            return response()->noContent(200);
        }

        $outcome = match ($type) {
            'WORKOUT_CREATED' => $this->queueWorkout($connection, (array) $request->input('workout', []), $request->input('gear.name'), $record->id),
            'SUUNTO_247_SLEEP_CREATED', 'SUUNTO_247_RECOVERY_CREATED'
                => $this->queueHealth($connection, $type, (array) $request->input('samples', []), $record->id),
            default => 'ignored',
        };

        $record->update(['outcome' => $outcome]);

        return response()->noContent(200);
    }

    public function verifies(Request $request): bool
    {
        $secret    = (string) config('services.suunto.webhook_secret');
        $signature = strtolower(trim((string) $request->header('X-HMAC-SHA256-Signature')));

        if ($secret === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    private function queueWorkout(SuuntoConnection $connection, array $workout, mixed $device, int $eventId): string
    {
        if (empty($workout['workoutKey']) || empty($workout['startTime'])) {
            return 'invalid';
        }

        ImportSuuntoWorkoutJob::dispatch($connection->user_id, $workout, is_string($device) ? $device : null, $eventId);

        return 'queued';
    }

    private function queueHealth(SuuntoConnection $connection, string $type, array $samples, int $eventId): string
    {
        if ($samples === []) {
            return 'empty';
        }

        ImportSuuntoHealthJob::dispatch($connection->user_id, $type, array_values(array_filter($samples, 'is_array')), $eventId);

        return 'queued';
    }

    private function finish(Request $request, bool $ok, string $message): Response
    {
        if ($request->user()) {
            return redirect()->route($request->user()->onboarding_completed_at ? 'profile.edit' : 'onboarding')
                ->with('suunto_status', ['type' => $ok ? 'success' : 'error', 'message' => $message]);
        }

        return Inertia::render('Garmin/Callback', ['ok' => $ok, 'message' => $message, 'service' => 'Suunto'])->toResponse($request);
    }
}
