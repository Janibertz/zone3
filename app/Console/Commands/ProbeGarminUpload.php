<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\User;
use App\Services\Garmin\GarminClient;
use App\Services\Ride\RideFitFile;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Drei Versuche, eine Fahrt aus Zone3 Ride zu Garmin hochzuladen (Jan,
 * 30.12.2026). Vorübergehend: fällt weg, sobald die Antworten da sind.
 *
 * Garmins Unterlagen (Activity API 2.1, Training API V2 2.0) nennen keinen
 * Aufruf dafür. Die Adressen sind geraten, der Rest ist der offizielle Weg:
 * nur Garmins Partner-Schnittstelle, nur der Token der Verbindung, keine
 * Anmeldung mit Passwort. Nur für Admin-Konten und nur von Hand gestartet.
 */
class ProbeGarminUpload extends Command
{
    /** Geraten: Garmins Upload-Dienst und die Ordner der zwei bekannten APIs. */
    public const PATHS = [
        '/upload-service/upload/.fit',
        '/wellness-api/rest/activityFile',
        '/training-api/activity',
    ];

    protected $signature = 'garmin:probe-upload {user : ID eines Admin-Kontos} {--activity= : ID der Fahrt, sonst die neueste}';

    protected $description = 'Versucht dreimal, eine Ride-Fahrt über Garmins Partner-Schnittstelle hochzuladen';

    public function handle(GarminClient $garmin): int
    {
        $user       = User::findOrFail($this->argument('user'));
        $connection = $user->garminConnection;

        if (! $user->is_admin || ! $connection) {
            $this->error('Nur für ein Admin-Konto mit Garmin-Verbindung.');

            return self::FAILURE;
        }

        $ride = Activity::where('user_id', $user->id)
            ->whereNotNull('ride_start')
            ->when($this->option('activity'), fn ($q, $id) => $q->whereKey($id))
            ->orderByDesc('start_date')
            ->first();
        $file = $ride ? RideFitFile::for($ride) : null;

        if ($file === null) {
            $this->error('Keine Fahrt aus Zone3 Ride mit Messpunkten gefunden.');

            return self::FAILURE;
        }

        try {
            $token = $garmin->accessToken($connection);
            $this->report('Freigaben', implode(', ', $garmin->permissions($token)));
        } catch (Throwable $e) {
            $this->report('Verbindung', 'Fehler: ' . $e->getMessage());

            return self::FAILURE;
        }

        foreach (self::PATHS as $path) {
            try {
                $response = $this->send($token, $path, $file, RideFitFile::filename($ride));
            } catch (Throwable $e) {
                $this->report($path, 'Fehler: ' . $e->getMessage());

                continue;
            }

            // Spiegelt der Server die Anfrage zurück, stünde der Token sonst
            // in Ausgabe und Log. Ersetzt wird vor dem Kürzen.
            $body   = str_replace($token, '[Token]', $response->body());
            $target = Str::before((string) $response->header('Location'), '?');
            $this->report($path, trim('HTTP ' . $response->status() . ($target ? " nach {$target}" : '') . ' ' . Str::limit(Str::squish($body), 300)));

            // Angenommen oder „gibt es schon“: die Adresse stimmt. Weitere
            // Versuche legten die Fahrt bei Garmin höchstens doppelt an.
            if ($response->successful() || $response->status() === 409) {
                break;
            }
        }

        return self::SUCCESS;
    }

    /** Ohne Weiterleitungen: der Token geht nur an Garmins Schnittstelle. */
    private function send(string $token, string $path, string $file, string $name): Response
    {
        return Http::baseUrl(config('services.garmin.api_url'))
            ->withToken($token)
            ->acceptJson()
            ->withoutRedirecting()
            ->timeout(30)
            ->attach('file', $file, $name)
            ->post($path);
    }

    private function report(string $what, string $result): void
    {
        $this->line("{$what}: {$result}");
        Log::info('Garmin-Upload-Probe', ['what' => $what, 'result' => $result]);
    }
}
