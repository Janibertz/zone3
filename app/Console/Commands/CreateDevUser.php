<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Account\ConnectedServices;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ein Konto zum Ausprobieren in der Produktion (seit 01.01.2027). Jan: „Ich
 * möchte mit meinem Konto dies nicht machen. Das wird live zum Trainieren
 * genutzt.“ Neues hinter der Vorschau (Onboarding, Navigation …) lässt sich
 * so an einem Konto ansehen, das niemandem gehört.
 *
 * Das Konto hat Vorschau, keinen Plan, kein Ziel, keinen Coach und ein
 * offenes Onboarding, wie direkt nach der Anmeldung. Es ist NICHT das
 * Demo-Konto für Apples Prüfung (`demo:create`) und nicht das Testkonto der
 * Browser-Tests (`testdev:create`, nur außerhalb der Produktion).
 *
 *   php artisan dev:create                  # dev@zone3.run, Passwort wird ausgegeben
 *
 * Die Adresse ist fest: ein frei wählbares Argument hätte mit `--reset`
 * jedes Athletenkonto löschen können.
 *   php artisan dev:create --reset          # alles weg, wieder am Anfang, Passwort bleibt
 *   php artisan dev:create --reset --password=…   # dazu ein neues Passwort
 *
 * `--reset` meldet vorher bei jedem verbundenen Anbieter ab und löscht das
 * Konto samt allem, was daran hängt, ohne Eintrag unter „Gelöschte Konten“.
 */
class CreateDevUser extends Command
{
    public const EMAIL = 'dev@zone3.run';

    protected $signature = 'dev:create {--password= : Sonst wird eins erzeugt} {--reset : Bestehendes Konto löschen und neu anlegen}';

    protected $description = 'Konto zum Ausprobieren anlegen (Vorschau an, Onboarding offen)';

    public function handle(ConnectedServices $services): int
    {
        $email    = self::EMAIL;
        $existing = User::where('email', $email)->first();
        // Beim Zurücksetzen bleibt das Passwort (Jan, 01.01.2027: „Bitte kein
        // neues Passwort, sondern nur das Konto auf default Einstellungen
        // setzen und pw behalten.“). Nur `--password` setzt ein neues.
        $keepHash = $existing && ! $this->option('password') ? $existing->getAuthPassword() : null;
        $password = $this->option('password') ?: Str::password(16, symbols: false);

        if ($existing && ! $this->option('reset')) {
            $this->error("{$email} gibt es schon. Mit --reset wird es auf den Anfang gesetzt.");

            return self::FAILURE;
        }
        if ($existing && $existing->is_admin) {
            $this->error("{$email} ist ein Admin-Konto und wird nicht angefasst.");

            return self::FAILURE;
        }
        if ($existing) {
            $services->disconnectAll($existing);
            $this->quietlyDelete($existing);
        }

        $user = new User(['email' => $email]);
        $user->forceFill([
            'name'                    => 'Dev Zone3',
            // Der alte Hash geht unverändert durch: der Cast `hashed` hasht
            // einen Hash nicht noch einmal.
            'password'                => $keepHash ?: $password,
            'preview_enabled'         => true,
            'email_verified_at'       => now(),
            'waitlisted_at'           => null,
            'onboarding_completed_at' => null,
            'first_plan_at'           => null,
            'ai_coach_consent_at'     => null,
            'coach_id'                => null,
            // Auf einem iPhone mit dem echten Konto räumte WorkoutKit sonst
            // dessen Trainings von der Uhr (das Dev-Konto hat keinen Plan).
            'apple_watch_sync'        => false,
        ])->save();

        $this->info("Konto bereit: {$email}");
        $this->line($keepHash ? 'Passwort bleibt wie bisher.' : "Passwort: {$password}");
        $this->line('Anmelden über „Schon ein Konto mit Passwort?“ auf /login. Danach steht das Onboarding offen.');
        $this->warn('Keine echte Uhr verbinden, die schon an einem anderen Zone3-Konto hängt: ein Anbieter erlaubt oft nur eine Verbindung.');
        $this->warn('Nur in einem eigenen Browserprofil oder privaten Fenster benutzen und dort keine Mitteilungen einschalten: sonst gehen die Mitteilungen dieses Geräts an das Dev-Konto. Nicht in der App auf dem eigenen iPhone.');

        return self::SUCCESS;
    }

    /**
     * Wie der Löschweg eines Kontos, aber ohne Modell-Ereignis: sonst stünde
     * jedes Zurücksetzen unter „Gelöschte Konten“.
     */
    private function quietlyDelete(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->purgeLoose();
            User::whereKey($user->id)->delete();
        });
    }
}
