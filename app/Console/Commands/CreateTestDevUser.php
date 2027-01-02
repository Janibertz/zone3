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
    public const FRIEND_EMAIL = 'testfreund@zone3.test';
    public const FRIEND_TWO_EMAIL = 'testfreund2@zone3.test';

    /** Der Link des offenen Laufs der Testfreundin (`/lauf/<token>`). */
    public const OPEN_RUN_TOKEN = 'testlauf-offen-0000000000000000';

    /** Lenas geteilte Einheit (Einheiten teilen, 14.12.2026), fest für den Browser-Test. */
    public const SHARE_TOKEN = 'testteilen000001';
    public const NEW_PASSWORD = 'testneu-passwort';

    /** Onboarding mit einer Frage je Seite (01.01.2027, nur in der Vorschau): leeres Konto mit Vorschau. */
    public const NEW_PREVIEW_EMAIL    = 'testneu2@zone3.test';
    public const NEW_PREVIEW_PASSWORD = 'testneu2-passwort';

    /** Punkte, Paket P1 (23.12.2026): ein drittes Konto mit eingeschalteter Vorschau. */
    public const POINTS_EMAIL    = 'testpunkte@zone3.test';
    public const POINTS_PASSWORD = 'testpunkte-passwort';

    /** Punkte P3: Paulas Freunde und Crew, eigene Konten, damit Testdevs Crew-Reiter gleich bleibt. */
    public const POINTS_FRIENDS = ['testpunkte-ole@zone3.test' => 'Ole Punktefreund', 'testpunkte-mia@zone3.test' => 'Mia Punktefreundin'];

    protected $signature = 'testdev:create {--force : Auch in der Produktion}';

    protected $description = 'Testkonto „Testdev“ für die Browser-Tests anlegen (nicht in der Produktion)';

    /** Je Browser-Projekt eine Radeinheit: die Fahrt erledigt sie, und iPhone und Desktop laufen gegen dieselbe Datenbank. */
    /** Ohne Netz (28.12.2026): eigenes Konto, die Tagesform von heute stört sonst die anderen Tests. */
    public const OFFLINE_EMAIL    = 'testoffline@zone3.test';
    public const OFFLINE_PASSWORD = 'testoffline-passwort';

    public const RIDE_TITLES = ['Sweet Spot 2 × 3', 'Sweet Spot am Abend'];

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
            // Der Rückblick steht vom 20.12. bis Ende Januar als Vollbild über
            // Heute und schluckt jeden Tipp der Browser-Tests (20.12.2026).
            // Sein eigener Test öffnet /rueckblick direkt.
            'moment_wrapped_seen' => now()->month === 1 ? now()->year - 1 : now()->year,
            'wrapped_opened'      => now()->month === 1 ? now()->year - 1 : now()->year,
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

        $this->friend($user);
        $this->ride($user);
        $this->thresholdHistory($user);
        $this->workouts($user);
        $this->newAccount();
        $this->newAccount(self::NEW_PREVIEW_EMAIL, self::NEW_PREVIEW_PASSWORD, 'Nora Neu', preview: true);
        $this->pointsAccount();
        $this->offlineAccount();

        $this->info('Testkonto bereit: '.self::EMAIL.' · neues Konto: '.self::NEW_EMAIL);

        return self::SUCCESS;
    }

    /**
     * Eigene Workouts, je Sportart eins aus den Vorlagen des Builders: die
     * Liste unter Workouts zeigt so alle vier Kartenarten.
     */
    private function workouts(User $user): void
    {
        $templates = app(\App\Services\Workouts\WorkoutTemplates::class);
        $profile = $user->runnerProfile()->first();
        $picks = [
            collect(\App\Services\Workouts\WorkoutTemplates::running())->firstWhere('key', 'schwelle_3x10'),
            collect($templates->cyclingFor($profile))->firstWhere('key', 'rad_sweetspot_3x12'),
            collect($templates->strengthFor($profile))->first(),
            collect($templates->swimmingFor($user))->first(fn ($t) => str_contains($t['name'], 'Schwelle')),
        ];

        \App\Models\Workout::where('user_id', $user->id)->delete();
        foreach (array_filter($picks) as $t) {
            $type = $t['type'];
            $pool = (int) ($t['pool_length_m'] ?? 25);
            $blocks = match (true) {
                $type === \App\Models\Workout::TYPE_BIKE => \App\Services\Bike\BikeWorkoutResolver::normalizeBlocks($t['blocks']),
                $type === \App\Models\Workout::TYPE_SWIM => \App\Services\Swim\SwimWorkoutResolver::normalizeBlocks($t['blocks'], $pool),
                in_array($type, \App\Models\Workout::STRENGTH_TYPES, true) => app(\App\Services\Strength\StrengthWorkoutResolver::class)->normalizeBlocks($t['blocks'], $type),
                default => \App\Services\WorkoutPaceResolver::normalizeBlocks($t['blocks']),
            };
            $seconds = match (true) {
                $type === \App\Models\Workout::TYPE_SWIM => app(\App\Services\Swim\SwimWorkoutResolver::class)->estimate($blocks, $pool, $user)[1],
                in_array($type, \App\Models\Workout::STRENGTH_TYPES, true) => \App\Services\Strength\StrengthWorkoutResolver::durationSec($blocks),
                default => \App\Models\Workout::computeDurationSec($blocks),
            };
            $metres = in_array($type, [\App\Models\Workout::TYPE_SWIM, ...\App\Models\Workout::STRENGTH_TYPES], true) ? 0 : \App\Models\Workout::computeDistanceM($blocks);

            \App\Models\Workout::create([
                'user_id'                => $user->id,
                'name'                   => $t['name'],
                'type'                   => $type,
                'pool_length_m'          => $type === \App\Models\Workout::TYPE_SWIM ? $pool : null,
                'blocks'                 => $blocks,
                'tags'                   => [],
                'estimated_distance_km'  => $metres > 0 ? round($metres / 1000, 2) : null,
                'estimated_duration_min' => $seconds > 0 ? (int) ceil($seconds / 60) : null,
            ]);
        }
    }

    /**
     * Schwelle im Verlauf (Statistik → Form, 30.12.2026): sechs Messungen
     * über fünf Monate, die letzte = die Schwelle des Profils (4:45), dazu der
     * heutige Stand der geltenden Schwelle.
     */
    private function thresholdHistory(User $user): void
    {
        $paces = [[150, 5.05], [120, 4.98], [100, 4.92], [60, 4.85], [30, 4.80], [3, 4.75]];
        $history = array_map(fn ($p) => [
            'date'           => CarbonImmutable::today()->subDays($p[0])->format('d.m.Y'),
            'pace'           => $p[1],
            'pace_formatted' => \App\Services\PaceFormat::fromMinutes($p[1]),
            'confidence'     => 'medium',
        ], $paces);

        $profile = \App\Models\RunnerProfile::where('user_id', $user->id)->first();
        $profile?->forceFill(['threshold_pace_history' => $history])->save();

        \App\Models\ThresholdSnapshot::where('user_id', $user->id)->delete();
        if ($profile) {
            \App\Services\Run\ThresholdTrend::record($profile->refresh());
        }
    }

    /**
     * Zone3 Ride (Paket R1, 23.12.2026): freigeschaltet, mit FTP und zwei
     * kurzen Radeinheiten in zwei und drei Tagen (ohne Plan, zusätzlich). Der
     * Browser-Test fährt sie mit dem Simulator im Zeitraffer.
     */
    private function ride(User $user): void
    {
        $user->forceFill(['ride_enabled' => true])->save();
        \App\Models\RunnerProfile::updateOrCreate(['user_id' => $user->id], ['ftp' => 250]);

        \App\Models\TrainingSession::where('user_id', $user->id)->whereIn('title', self::RIDE_TITLES)->delete();
        foreach (self::RIDE_TITLES as $i => $title) {
            \App\Models\TrainingSession::create([
                'user_id'      => $user->id,
                'planned_date' => CarbonImmutable::today()->addDays(2 + $i)->toDateString(),
                'type'         => 'cross_training',
                'sport_type'   => 'VirtualRide',
                'title'        => $title,
                'intensity'    => 'hard',
                'duration_min' => 11,
                'status'       => 'planned',
                'pinned_at'    => now(),
                'steps'        => [
                    ['type' => 'warmup', 'label' => 'Einfahren', 'duration_min' => 2, 'power_low' => 0.5, 'power_high' => 0.7, 'repetitions' => null],
                    ['type' => 'work', 'label' => 'Sweet Spot', 'duration_min' => 3, 'power_low' => 0.88, 'power_high' => 0.92, 'repetitions' => 2],
                    ['type' => 'rest', 'label' => 'Locker', 'duration_min' => 1, 'power_low' => 0.55, 'power_high' => 0.55, 'repetitions' => 2],
                    ['type' => 'cooldown', 'label' => 'Ausfahren', 'duration_min' => 1, 'power_low' => 0.6, 'power_high' => 0.45, 'repetitions' => null],
                ],
            ]);
        }
    }

    /**
     * Freunde (Paket A, 09.12.2026): das Testkonto ist freigeschaltet und hat
     * eine Freundin, die ihre Woche zeigt, gestern gelaufen ist, morgen etwas
     * vorhat und heute anfeuert. So prüft der Browser-Test Timeline,
     * Anfeuern, Bestenliste und den Block auf Heute.
     */
    private function friend(User $user): void
    {
        // Ohne Modell-Ereignis: sonst stünde das Testkonto unter „Gelöschte Konten“.
        User::where('email', self::FRIEND_EMAIL)->delete();
        // Das Testkonto hat eigene Freunde; die Freundin aus `demo:create` geht wieder.
        User::where('email', CreateDemoUser::FRIEND_EMAIL)->delete();
        \App\Models\Cheer::where('to_user_id', $user->id)->delete();

        $user->forceFill(['friends_enabled' => true])->save();

        $friend = User::factory()->create([
            'name' => 'Lena Testfreundin', 'email' => self::FRIEND_EMAIL, 'onboarding_completed_at' => now(),
        ]);
        $friend->forceFill(['friends_enabled' => true])->save();

        $friends = app(\App\Services\Friends\Friends::class);
        $friends->connect($user, $friend);
        $friends->setPlanLevel($friend, $user, 'week');

        $today = CarbonImmutable::today();
        $start = $today->subDay()->setTime(18, 5);
        $run   = Activity::create([
            'user_id' => $friend->id, 'source' => Activity::SOURCE_FILE, 'file_start' => $start->getTimestamp(),
            'name' => 'Abendrunde am Kanal', 'type' => 'Run', 'distance' => 9300, 'moving_time' => 3050, 'elapsed_time' => 3100,
            'average_speed' => 3.05, 'start_date' => $start,
        ]);
        $base = ['user_id' => $friend->id, 'intensity' => 'low', 'pinned_at' => now()];
        \App\Models\TrainingSession::create($base + [
            'planned_date' => $today->subDay()->toDateString(), 'type' => 'easy_run', 'title' => 'Locker am Kanal', 'status' => 'completed',
            'activity_id' => $run->id, 'distance_km' => 9.3, 'duration_min' => 51, 'rating' => 4, 'friends_note' => 'Endlich wieder ohne Regen.',
        ]);
        \App\Models\TrainingSession::create($base + [
            'planned_date' => $today->addDay()->toDateString(), 'type' => 'tempo_run', 'title' => 'Schwelle 3 × 10 min', 'status' => 'planned',
            'intensity' => 'high', 'distance_km' => 11, 'duration_min' => 60,
        ]);

        \App\Models\Cheer::create([
            'from_user_id' => $friend->id, 'to_user_id' => $user->id, 'for_date' => $today->toDateString(),
            'session_title' => 'Heute', 'message' => 'Zieh durch!', 'delivered_at' => now(),
        ]);

        // Paket B: Lena lädt zu einem offenen Lauf ein (übermorgen, mit Punkt
        // auf der Karte). Der Link ist fest, damit der Browser-Test ihn kennt.
        \App\Models\Meetup::where('host_id', $user->id)->orWhere('open_token', self::OPEN_RUN_TOKEN)->delete();
        $meetup = \Illuminate\Database\Eloquent\Model::withoutEvents(fn () => app(\App\Services\Friends\Meetups::class)->create($friend, [
            'title' => 'Lockere Runde am See', 'type' => 'easy_run', 'duration_min' => 50,
            'starts_at' => $today->addDays(2)->setTime(18, 30)->toDateTimeString(),
            'place_name' => 'Maschsee Nordufer', 'lat' => 52.3601, 'lng' => 9.7405,
            'friends' => [$user->id], 'is_open' => true,
        ]));
        $meetup->forceFill(['open_token' => self::OPEN_RUN_TOKEN])->save();

        $this->crew($user, $friend);
    }

    /**
     * Paket C (11.12.2026): Lena hat die Crew „Morgenläufer“ gegründet, das
     * Testkonto und Tim sind dabei; die letzte Woche ist abgeschlossen. Tim
     * lädt außerdem in eine zweite Crew ein, damit der Reiter eine Einladung zeigt.
     */
    private function crew(User $user, User $lena): void
    {
        User::where('email', self::FRIEND_TWO_EMAIL)->delete();
        $tim = User::factory()->create(['name' => 'Tim Testfreund', 'email' => self::FRIEND_TWO_EMAIL, 'onboarding_completed_at' => now()]);
        $tim->forceFill(['friends_enabled' => true])->save();

        $friends = app(\App\Services\Friends\Friends::class);
        $friends->connect($user, $tim);
        $friends->connect($lena, $tim);

        $today = CarbonImmutable::today();
        \App\Models\TrainingSession::create([
            'user_id' => $tim->id, 'intensity' => 'low', 'pinned_at' => now(), 'planned_date' => $today->toDateString(),
            'type' => 'easy_run', 'title' => 'Lockerer Lauf', 'status' => 'planned', 'distance_km' => 8, 'duration_min' => 45,
        ]);

        $crews = app(\App\Services\Friends\Crews::class);
        $crew  = $crews->create($lena, 'Morgenläufer', [$user->id, $tim->id], 85);
        $crews->accept($crew, $user);
        $crews->accept($crew, $tim);

        $last = $today->startOfWeek()->subWeek();
        \App\Models\CrewWeek::create([
            'crew_id' => $crew->id, 'week_start' => $last->toDateString(), 'suggested_pct' => 80, 'target_pct' => 80,
            'done' => 9, 'total' => 10, 'pct' => 90, 'reached' => true, 'complete_ids' => [$lena->id, $tim->id],
            'closed_at' => $last->addDays(6)->setTime(20, 0),
        ]);

        // Crew-Chat (13.12.2026): ein kurzer Verlauf, die letzte Nachricht ungelesen.
        $chat = app(\App\Services\Friends\CrewChat::class);
        $first = $chat->post($crew, $lena, 'Morgen 6:30 am See, wer ist dabei?');
        $chat->react($first, $tim, 'thumb');
        $own = $chat->post($crew, $user, 'Ich bin dabei.');
        $new = $chat->post($crew, $tim, 'Ich schaffe es erst um 7. Lauft schon mal los.');
        // Zeiten von Hand, damit Tims Nachricht nach dem letzten Lesen liegt.
        \App\Models\CrewMember::where('crew_id', $crew->id)->update(['joined_at' => now()->subHours(5)]);
        \App\Models\CrewMessage::where('crew_id', $crew->id)->where('kind', \App\Models\CrewMessage::SYSTEM)->update(['created_at' => now()->subHours(4)]);
        $first->forceFill(['created_at' => now()->subHours(3)])->save();
        $own->forceFill(['created_at' => now()->subHours(2)])->save();
        \App\Models\CrewMember::where('crew_id', $crew->id)->where('user_id', $user->id)->update(['chat_read_at' => now()->subHours(2)]);
        $new->forceFill(['created_at' => now()->subMinutes(10)])->save();

        $this->share($crew, $lena);

        $crews->create($tim, 'Feierabendrunde', [$user->id, $lena->id], 80);
    }

    /**
     * Einheiten teilen (14.12.2026): Lena teilt ihre Schwelle von morgen in
     * „Morgenläufer“ und bietet Mitlaufen an; der Link ist öffentlich.
     */
    private function share(\App\Models\Crew $crew, User $lena): void
    {
        \App\Models\SessionShare::where('token', self::SHARE_TOKEN)->delete();
        $session = \App\Models\TrainingSession::where('user_id', $lena->id)->where('type', 'tempo_run')->first();
        if (! $session) {
            return;
        }
        app(\App\Services\Run\SessionStructure::class)->apply($session, 'schwelle_bloecke');
        $session->save();

        $shares = app(\App\Services\Friends\SessionShares::class);
        $shares->send($lena, $session, [], [$crew->id], 'Wer kommt mit?', false, false, ['time' => '06:30', 'place' => 'Maschsee Nord']);
        $share = \App\Models\SessionShare::where('training_session_id', $session->id)->first();
        $share->forceFill(['token' => self::SHARE_TOKEN, 'public' => true])->save();
        \App\Models\CrewMessage::where('session_share_id', $share->id)->update(['created_at' => now()->subMinutes(30)]);
    }

    /** Ein Konto direkt nach der Anmeldung: kein Ziel, kein Coach, kein Plan. */
    private function newAccount(string $email = self::NEW_EMAIL, string $password = self::NEW_PASSWORD, string $name = 'Lena Neu', bool $preview = false): void
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill([
            'name'                    => $name,
            'password'                => $password,
            'preview_enabled'         => $preview,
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

    /**
     * Punkte (Paket P1) stehen nur hinter der Vorschau. Das Testkonto bleibt
     * ohne, darum ein eigenes Konto mit Vorschau und zwei erledigten
     * Planeinheiten (heute und gestern): je Browser-Projekt eine Punkte-Karte.
     */
    private function offlineAccount(): void
    {
        $exists = User::where('email', self::OFFLINE_EMAIL)->exists();
        if (Artisan::call('demo:create', ['email' => self::OFFLINE_EMAIL, '--password' => self::OFFLINE_PASSWORD, '--reset' => $exists]) !== self::SUCCESS) {
            $this->error(trim(Artisan::output()));

            return;
        }
        $user = User::where('email', self::OFFLINE_EMAIL)->firstOrFail();
        $user->forceFill([
            'name'                => 'Olli Offline',
            'ai_coach_consent_at' => now(),
            'moment_wrapped_seen' => now()->month === 1 ? now()->year - 1 : now()->year,
            'wrapped_opened'      => now()->month === 1 ? now()->year - 1 : now()->year,
        ])->save();
        \App\Models\WellbeingEntry::where('user_id', $user->id)->delete();
    }

    private function pointsAccount(): void
    {
        $exists = User::where('email', self::POINTS_EMAIL)->exists();
        if (Artisan::call('demo:create', ['email' => self::POINTS_EMAIL, '--password' => self::POINTS_PASSWORD, '--reset' => $exists]) !== self::SUCCESS) {
            $this->error(trim(Artisan::output()));

            return;
        }

        $user = User::where('email', self::POINTS_EMAIL)->firstOrFail();
        $user->forceFill([
            'name'                => 'Paula Punkte',
            'ai_coach_consent_at' => now(),
            'preview_enabled'     => true,
            'moment_wrapped_seen' => now()->month === 1 ? now()->year - 1 : now()->year,
            'wrapped_opened'      => now()->month === 1 ? now()->year - 1 : now()->year,
        ])->save();

        Activity::where('user_id', $user->id)->delete();
        \App\Models\PointEntry::where('user_id', $user->id)->delete();
        \App\Models\AvatarItem::where('user_id', $user->id)->delete();
        $user->forceFill(['avatar_look' => null])->save();

        // Paket P2: vierzig geschaffte Wochen vor dem Zählstart (2.000 Punkte),
        // damit Shop und Studio etwas zum Kaufen haben. `Points::sync()` fasst
        // nichts vor dem Zählstart an.
        $start = CarbonImmutable::parse(\App\Services\Points\Points::START)->startOfWeek();
        for ($w = 1; $w <= 40; $w++) {
            $monday = $start->subWeeks($w);
            \App\Models\PointEntry::create([
                'user_id' => $user->id, 'key' => 'week:'.$monday->toDateString(), 'kind' => 'week',
                'points' => 50, 'occurred_on' => $monday->addDays(6)->toDateString(), 'seen_at' => now(),
            ]);
        }
        $plan = \App\Models\TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();

        foreach ([[0, 'Schwelle 3 × 10 min', 'tempo_run', 10200, 3060], [1, 'Lockerer Lauf', 'easy_run', 8100, 2880]] as [$daysAgo, $title, $type, $meters, $seconds]) {
            $day   = CarbonImmutable::today()->subDays($daysAgo);
            $start = $day->setTime(7, 0);
            $run   = Activity::create([
                'user_id' => $user->id, 'source' => Activity::SOURCE_FILE, 'file_start' => $start->getTimestamp(),
                'name' => $title, 'type' => 'Run', 'distance' => $meters, 'moving_time' => $seconds, 'elapsed_time' => $seconds + 30,
                'average_speed' => round($meters / $seconds, 3), 'start_date' => $start,
            ]);
            \App\Models\TrainingSession::where('user_id', $user->id)->whereDate('planned_date', $day->toDateString())->delete();
            \App\Models\TrainingSession::create([
                'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id,
                'planned_date' => $day->toDateString(), 'type' => $type, 'title' => $title, 'status' => 'completed',
                'activity_id' => $run->id, 'distance_km' => round($meters / 1000, 1), 'duration_min' => (int) round($seconds / 60),
                'intensity' => $type === 'easy_run' ? 'low' : 'high',
            ]);
        }

        $this->pointsRunHistory($user);

        $this->pointsCrew($user);

        // „Schwelle im Verlauf“ wird nur für Konten mit dem mutigen Design
        // gerechnet; Paula hat die Vorschau, also prüft der Browser-Test sie hier.
        $this->thresholdHistory($user);

        $this->recoveryValues($user);
    }

    /**
     * Wochenkurve (02.01.2027): Paula hat fünf volle Wochen mit Läufen vor der
     * laufenden, sonst kennt der Umfang keinen Deckel und die Karte „Dein Weg
     * bis …“ fehlt. Nur Aktivitäten, keine Einheiten (die zählen für Punkte).
     */
    private function pointsRunHistory(User $user): void
    {
        $monday = CarbonImmutable::today()->startOfWeek();
        for ($w = 5; $w >= 1; $w--) {
            foreach ([[1, 7.0], [3, 8.5], [6, 13.0]] as [$day, $km]) {
                $start   = $monday->subWeeks($w)->addDays($day)->setTime(18, 0);
                $seconds = (int) round($km * 360);
                Activity::create([
                    'user_id' => $user->id, 'source' => Activity::SOURCE_FILE, 'file_start' => $start->getTimestamp(),
                    'name' => 'Lauf', 'type' => 'Run', 'distance' => $km * 1000, 'moving_time' => $seconds,
                    'elapsed_time' => $seconds + 20, 'average_speed' => round($km * 1000 / $seconds, 3), 'start_date' => $start,
                ]);
            }
        }
    }

    /**
     * Navigation, Teil 1 (01.01.2027): Paula hat Erholungswerte (Apple
     * Health), damit „Körper“ auf Heute Kacheln hat, die zur Erholung führen.
     * Der Browser-Test `navigation.spec.js` geht diesen Weg. Nur Werte, die
     * auch Apple liefert; keine Uhr, kein Abruf.
     */
    private function recoveryValues(User $user): void
    {
        $user->forceFill(['apple_health_consent_at' => now()])->save();
        for ($d = 13; $d >= 0; $d--) {
            \App\Models\GarminDailyMetric::rowFor($user->id, CarbonImmutable::today()->subDays($d)->toDateString(), 'apple')->fill([
                'hrv' => 48 + ($d % 5), 'resting_hr' => 52 + ($d % 3), 'sleep_hours' => 7.2 + ($d % 4) / 10,
            ])->save();
        }
    }

    /**
     * Punkte P3: Paula hat zwei Freunde in einer Crew. Ole hat sich gestern
     * Schuhe geholt, das steht unter „Neu bei euch“.
     */
    private function pointsCrew(User $paula): void
    {
        $paula->forceFill(['friends_enabled' => true])->save();
        \App\Models\Crew::where('founder_id', $paula->id)->delete();
        $friends = app(\App\Services\Friends\Friends::class);
        $people  = [];
        foreach (self::POINTS_FRIENDS as $email => $name) {
            User::where('email', $email)->delete();
            $u = User::factory()->create(['name' => $name, 'email' => $email, 'onboarding_completed_at' => now()]);
            $u->forceFill(['friends_enabled' => true])->save();
            $friends->connect($paula, $u);
            $people[] = $u;
        }
        $friends->connect($people[0], $people[1]);

        $crews = app(\App\Services\Friends\Crews::class);
        $crew  = $crews->create($paula, 'Punkteläufer', [$people[0]->id, $people[1]->id], 80);
        $crews->accept($crew, $people[0]);
        $crews->accept($crew, $people[1]);

        \App\Models\AvatarItem::create(['user_id' => $people[0]->id, 'item' => 'run.shoes.glut', 'source' => 'buy', 'price_paid' => 300])
            ->forceFill(['created_at' => now()->subDay()])->save();
        $people[0]->forceFill(['avatar_look' => ['run' => ['shoes' => 'run.shoes.glut']]])->save();
    }
}
