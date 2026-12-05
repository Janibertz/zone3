<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\CoachMessage;
use App\Models\Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Das Konto für die Browser-Tests (seit 15.11.2026, tests/e2e).
 *
 * Bewusst getrennt vom Demo-Konto der App-Prüfung (`demo:create`, Jan): eigene
 * Adresse, eigener Name, und nur außerhalb der Produktion. Plan und Rennen
 * baut derselbe Weg wie beim Demo-Konto (Katalog, kein Modellaufruf); dazu
 * kommen ein paar erfundene Läufe und eine Coach-Nachricht, damit Aktivitäten,
 * Aktivitätsseite und Chat nicht leer sind.
 *
 *   php artisan testdev:create                   # testdev@zone3.test / testdev-passwort
 *
 * Dazu ein zweites, leeres Konto (seit 05.12.2026): frisch angemeldet, das
 * Onboarding noch vor sich. Der Browser-Test geht damit die vier Schritte
 * durch, ohne sie abzuschließen — so sieht es beim nächsten Lauf wieder aus
 * wie neu.
 */
class CreateTestDevUser extends Command
{
    public const EMAIL    = 'testdev@zone3.test';
    public const PASSWORD = 'testdev-passwort';

    /** Das leere Konto für das Onboarding. */
    public const NEW_EMAIL    = 'testneu@zone3.test';
    public const NEW_PASSWORD = 'testneu-passwort';

    protected $signature = 'testdev:create {--force : Auch in der Produktion}';

    protected $description = 'Testkonto „Testdev“ für die Browser-Tests anlegen (nicht in der Produktion)';

    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Das Testkonto gehört nicht in die Produktion.');

            return self::FAILURE;
        }

        $exists = User::where('email', self::EMAIL)->exists();
        $code   = Artisan::call('demo:create', [
            'email'      => self::EMAIL,
            '--password' => self::PASSWORD,
            '--reset'    => $exists,
        ]);
        if ($code !== self::SUCCESS) {
            $this->error(trim(Artisan::output()));

            return self::FAILURE;
        }

        $user = User::where('email', self::EMAIL)->firstOrFail();
        $user->forceFill([
            'name'                => 'Testdev Läufer',
            'ai_coach_consent_at' => now(),
        ])->save();

        Event::where('user_id', $user->id)->update(['name' => 'Testdev-Halbmarathon']);

        Activity::where('user_id', $user->id)->delete();
        CoachMessage::where('user_id', $user->id)->delete();

        // Drei Läufe in den letzten Tagen. Quelle „Datei“: so kommt keine
        // Strava- oder Garmin-Logik ins Spiel.
        $runs = [
            [1, 'Lockerer Lauf', 8200, 2820, 142],
            [3, 'Schwelle', 10400, 3180, 161],
            [6, 'Langer Lauf', 16100, 5890, 146],
        ];
        foreach ($runs as [$daysAgo, $name, $meters, $seconds, $hr]) {
            $start = CarbonImmutable::today()->subDays($daysAgo)->setTime(7, 30);
            Activity::create([
                'user_id'           => $user->id,
                'source'            => Activity::SOURCE_FILE,
                'file_start'        => $start->getTimestamp(),
                'name'              => $name,
                'type'              => 'Run',
                'distance'          => $meters,
                'moving_time'       => $seconds,
                'elapsed_time'      => $seconds + 40,
                'average_speed'     => round($meters / $seconds, 3),
                'average_heartrate' => $hr,
                'start_date'        => $start,
            ]);
        }

        // Zwei Spaziergänge: die Aktivitätenliste sammelt sie in einer Zeile
        // (04.12.2026), und der Browser-Test klappt sie auf. Auf Heute zählt
        // Gehen nicht.
        foreach ([[12, 15, 'Mittagsrunde', 1900, 1380], [18, 40, 'Abendrunde', 1200, 900]] as [$hour, $minute, $name, $meters, $seconds]) {
            $start = CarbonImmutable::today()->subDays(2)->setTime($hour, $minute);
            Activity::create([
                'user_id'       => $user->id,
                'source'        => Activity::SOURCE_FILE,
                'file_start'    => $start->getTimestamp(),
                'name'          => $name,
                'type'          => 'Walk',
                'distance'      => $meters,
                'moving_time'   => $seconds,
                'elapsed_time'  => $seconds + 30,
                'average_speed' => round($meters / $seconds, 3),
                'start_date'    => $start,
            ]);
        }

        // Gedächtnis (Stufe 3): zwei erfundene Einträge, einer davon mit
        // „Gemerkt: …“ unter der Coach-Nachricht.
        \App\Models\MemoryEntry::where('user_id', $user->id)->delete();
        $early = \App\Models\MemoryEntry::create(['user_id' => $user->id, 'kind' => 'vorliebe', 'text' => 'Läuft ungern vor 7 Uhr', 'source' => 'chat']);
        \App\Models\MemoryEntry::create(['user_id' => $user->id, 'kind' => 'beschwerde', 'text' => 'Knie zwickt bei langen Läufen bergab',
            'source' => 'chat', 'valid_until' => CarbonImmutable::today()->addDays(10)]);

        CoachMessage::create([
            'user_id' => $user->id,
            'role'    => 'assistant',
            'content' => 'Willkommen im Testkonto. Diese Nachricht hat kein Modell geschrieben.',
            'actions' => [['type' => 'memory', 'memory_id' => $early->id, 'label' => 'Gemerkt: Läuft ungern vor 7 Uhr']],
        ]);

        $this->newAccount();

        $this->info('Testkonto bereit: '.self::EMAIL.' · neues Konto: '.self::NEW_EMAIL);

        return self::SUCCESS;
    }

    /** Ein Konto direkt nach der Anmeldung: kein Ziel, kein Coach, kein Plan. */
    private function newAccount(): void
    {
        $user = User::firstOrNew(['email' => self::NEW_EMAIL]);
        $user->forceFill([
            'name'                    => 'Lena Neu',
            'password'                => self::NEW_PASSWORD,
            'email_verified_at'       => now(),
            'waitlisted_at'           => null,
            'onboarding_completed_at' => null,
            'first_plan_at'           => null,
            'ai_coach_consent_at'     => null,
            'coach_id'                => null,
        ])->save();

        // Ein zweiter Lauf setzt es zurück, statt das Konto zu löschen (eine
        // Löschung stünde in `account_deletions`).
        \App\Models\TrainingSession::where('user_id', $user->id)->delete();
        \App\Models\TrainingPlan::where('user_id', $user->id)->delete();
        Event::where('user_id', $user->id)->delete();
        \App\Models\RunnerProfile::where('user_id', $user->id)->delete();
    }
}
