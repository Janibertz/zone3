<?php

namespace Tests\Feature;

use App\Models\Coach;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\AI\OpenAIClient;
use App\Services\Coach\CoachVoice;
use App\Services\OnboardingTexts;
use App\Services\Plan\IntroRun;
use App\Services\TelegramBriefing;
use App\Services\Today\TodayExtras;
use App\Services\WebPushService;
use Database\Seeders\CoachSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Die vier Coaches sprechen verschieden und arbeiten gleich (Jan, 05.12.2026).
 *
 * Geprüft wird: die Texte stehen an einer Stelle im Code und kommen von dort
 * in die Tabelle; jeder Coach hat seine eigene Haltung statt einer für alle;
 * die festen Sätze haben je Coach eine Fassung, in der dieselben Zahlen
 * stehen; ohne Coach bleibt jeder Satz, wie er war; im Admin lässt sich
 * nichts mehr ändern, was der nächste Deploy überschreibt.
 */
class CoachVoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 08:00:00'); // ein Montag
        $this->seed(CoachSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(?string $coach, string $name = 'Lena Läufer'): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now(), 'name' => $name]);
        $user->forceFill(['coach_id' => $coach ? Coach::where('slug', $coach)->value('id') : null])->save();
        $user->runnerProfile()->create(['threshold_speed' => 4.5]);

        return $user->fresh();
    }

    // ---- Eine Stelle für die Texte ----------------------------------------

    public function test_the_seeder_writes_the_four_coaches_from_the_code(): void
    {
        $this->assertSame(['alex', 'lasse', 'max', 'sara'], Coach::orderBy('slug')->pluck('slug')->all());

        foreach (CoachVoice::COACHES as $slug => $voice) {
            $coach = Coach::where('slug', $slug)->first();
            $this->assertSame($voice['name'], $coach->name);
            $this->assertSame($voice['description'], $coach->description);
            $this->assertSame($voice['personality'] . ' ' . $voice['stance'], $coach->personality_prompt);
        }
    }

    /** Der Seeder läuft bei jedem Deploy: derselbe Coach, dieselbe ID, der Text aus dem Code. */
    public function test_a_second_run_keeps_the_ids_and_restores_the_texts(): void
    {
        $ids = Coach::orderBy('slug')->pluck('id', 'slug')->all();
        Coach::where('slug', 'max')->update(['personality_prompt' => 'Im Admin geändert.']);

        $this->seed(CoachSeeder::class);

        $this->assertSame($ids, Coach::orderBy('slug')->pluck('id', 'slug')->all());
        $this->assertSame(4, Coach::count());
        $this->assertStringStartsWith('Du bist Max', Coach::where('slug', 'max')->value('personality_prompt'));
    }

    /** Sonst spräche ein Coach an einer Stelle plötzlich neutral. */
    public function test_every_coach_has_every_fixed_line(): void
    {
        foreach (CoachVoice::COACHES as $slug => $voice) {
            $this->assertSame(
                array_keys(CoachVoice::LINES),
                array_keys($voice['lines']),
                "{$slug}: die festen Sätze sind nicht vollständig oder in anderer Reihenfolge",
            );
            foreach ($voice['lines'] as $key => $text) {
                $this->assertNotSame('', trim($text), "{$slug}.{$key} ist leer");
            }
        }
    }

    /**
     * Eine Fassung ändert den Ton, nicht die Zahlen: wo die Vorgabe einen
     * Platzhalter trägt, trägt ihn jede Fassung — und keinen anderen.
     */
    public function test_a_coach_line_carries_the_same_facts_as_the_default(): void
    {
        $facts = [
            'intro'            => ['name'],
            'welcome_named'    => ['name'],
            'week_start'       => ['planned', 'open'],
            'week_open'        => ['done', 'planned', 'open'],
            'week_done'        => ['done'],
            'briefing_hello'   => ['name'],
        ];

        foreach (CoachVoice::COACHES as $slug => $voice) {
            foreach ($voice['lines'] as $key => $text) {
                preg_match_all('/\{(\w+)\}/', $text, $m);
                $found = array_values(array_unique($m[1]));
                $want  = $facts[$key] ?? [];
                if (in_array($key, ['push_checkin', 'push_week'], true)) {
                    // Der Coach darf sich nennen, muss aber nicht.
                    $found = array_values(array_diff($found, ['coach']));
                }
                sort($found);
                sort($want);
                $this->assertSame($want, $found, "{$slug}.{$key}: andere Platzhalter als die Vorgabe");
            }

            // Push: Titel und Text, getrennt durch einen Strich.
            foreach (['push_checkin', 'push_week'] as $key) {
                $this->assertCount(2, explode('|', $voice['lines'][$key]), "{$slug}.{$key} braucht „Titel|Text“");
            }
            // Der Kennenlernlauf-Satz steht hinter „Heute nur 30 Minuten: “ und
            // beginnt bei jedem gleich — die Zusage ist dieselbe.
            foreach (['intro_run_watch', 'intro_run_plain'] as $key) {
                $this->assertStringStartsWith('Ganz locker, du kannst dabei reden.', $voice['lines'][$key]);
            }
            // Telegram setzt den Ruhetag fett, bei jedem Coach.
            $this->assertStringStartsWith('**Heute: Ruhetag.**', $voice['lines']['briefing_rest']);
        }
    }

    // ---- Haltung -----------------------------------------------------------

    /** Bis 05.12.2026 bekam jeder Coach „Sei ehrgeizig … ehrgeizigeres Ziel“. */
    public function test_each_coach_has_his_own_stance_instead_of_one_for_all(): void
    {
        $ai = app(OpenAIClient::class);

        $max = $ai->withCoach(Coach::where('slug', 'max')->value('personality_prompt'))->systemPrompt('AUFGABE');
        $this->assertStringContainsString('Du bist Max', $max);
        $this->assertStringContainsString('Du drängst nicht.', $max);
        $this->assertStringContainsString(CoachVoice::BASE, $max);
        $this->assertStringNotContainsString('Sei ehrgeizig', $max);
        $this->assertStringNotContainsString('ermutige ihn ausdrücklich', $max);
        $this->assertStringEndsWith('AUFGABE', $max);

        $alex = $ai->withCoach(Coach::where('slug', 'alex')->value('personality_prompt'))->systemPrompt('AUFGABE');
        $this->assertStringContainsString('ermutigst du ihn ausdrücklich', $alex);

        $lasse = $ai->withCoach(Coach::where('slug', 'lasse')->value('personality_prompt'))->systemPrompt('AUFGABE');
        $this->assertStringContainsString('nur vor, wenn er danach fragt', $lasse);

        // Ohne Coach bleibt die bisherige Grundhaltung.
        $none = $ai->withCoach(null)->systemPrompt('AUFGABE');
        $this->assertStringStartsWith('Coaching-Grundhaltung:', $none);
    }

    // ---- Feste Sätze -------------------------------------------------------

    private function week(float $planned, float $done, int $open, bool $covers = true): array
    {
        return ['runs' => 3, 'planned_km' => $planned, 'run_km' => $done, 'open_runs' => $open, 'missed_runs' => 0, 'plan_covers_week' => $covers, 'days' => []];
    }

    public function test_the_sentence_on_today_sounds_like_the_coach(): void
    {
        $extras = app(TodayExtras::class);

        $lines = [];
        foreach (['alex', 'sara', 'max', 'lasse', null] as $coach) {
            $user = $this->athlete($coach);
            $lines[$coach ?? 'none'] = [
                'done'  => $extras->coachLine($user, $this->week(24, 24.3, 0), null),
                'open'  => $extras->coachLine($user, $this->week(24, 6.2, 2), null),
                'start' => $extras->coachLine($user, $this->week(24, 0, 1), null),
            ];
        }

        // Ohne Coach genau wie vorher.
        $this->assertSame('Diese Woche steht: 24,3 km gelaufen. Gut gemacht.', $lines['none']['done']);
        $this->assertSame('Diese Woche 6,2 von 24 km. Noch 2 Einheiten, dann steht die Woche.', $lines['none']['open']);
        $this->assertSame('Diese Woche sind 24 km geplant, in einer Einheit. Fang locker an.', $lines['none']['start']);

        $this->assertSame('Diese Woche steht: 24,3 km gelaufen. Stark!', $lines['alex']['done']);
        $this->assertSame('Diese Woche steht: 24,3 km gelaufen. Wochenziel erreicht.', $lines['sara']['done']);
        $this->assertSame('Diese Woche steht: 24,3 km gelaufen. Schön, dass du drangeblieben bist.', $lines['max']['done']);
        $this->assertSame('Diese Woche steht: 24,3 km gelaufen. Gut.', $lines['lasse']['done']);

        // Dieselben Zahlen bei jedem.
        foreach (['alex', 'sara', 'max', 'lasse'] as $coach) {
            $this->assertStringStartsWith('Diese Woche 6,2 von 24 km. Noch 2 Einheiten', $lines[$coach]['open'], $coach);
            $this->assertStringStartsWith('Diese Woche sind 24 km geplant, in einer Einheit.', $lines[$coach]['start'], $coach);
        }
        $this->assertCount(5, array_unique(array_column($lines, 'open')));
    }

    /** Ein Coach, den der Code nicht kennt (ein Test, ein alter Eintrag), spricht neutral. */
    public function test_an_unknown_coach_speaks_the_default(): void
    {
        $coach = Coach::create([
            'name' => 'Kim', 'slug' => 'kim', 'specialty' => 'motivator', 'tagline' => 'Los.', 'description' => 'Neu.',
            'avatar_color' => 'blue', 'avatar_initials' => 'KI', 'personality_prompt' => 'Freundlich.',
        ]);
        $user = $this->athlete(null);
        $user->forceFill(['coach_id' => $coach->id])->save();

        $this->assertSame(
            'Diese Woche steht: 24,3 km gelaufen. Gut gemacht.',
            app(TodayExtras::class)->coachLine($user->fresh(), $this->week(24, 24.3, 0), null),
        );
        $this->assertFalse(CoachVoice::has($coach, 'intro'));
    }

    public function test_the_intro_run_sentence_has_a_version_per_coach(): void
    {
        $none = IntroRun::text($this->athlete(null), spoken: true);
        $this->assertSame('Ganz locker, du kannst dabei reden. Danach frage ich dich, wie es sich angefühlt hat.', $none);

        $this->assertSame(
            'Ganz locker, du kannst dabei reden. Danach sagst du mir kurz, wie es war.',
            IntroRun::text($this->athlete('lasse'), spoken: true),
        );
        $this->assertSame(
            'Ganz locker, du kannst dabei reden. Danach frage ich dich, wie es dir damit ging.',
            IntroRun::text($this->athlete('max'), spoken: true),
        );

        // Die Beschreibung an der Einheit (dritte Person) bleibt für alle gleich.
        $this->assertSame(
            'Ganz locker, du kannst dabei reden. Danach fragt Lasse, wie es sich angefühlt hat.',
            IntroRun::text($this->athlete('lasse')),
        );
    }

    public function test_the_morning_briefing_greets_in_the_coach_voice(): void
    {
        $briefing = app(TelegramBriefing::class);

        $none = $briefing->today($this->athlete(null), morning: true);
        $this->assertStringStartsWith("Guten Morgen, Lena!\n\n", $none);
        $this->assertStringContainsString('Wie fühlst du dich heute? Trag kurz deine Tagesform in der App ein.', $none);

        $lasse = $briefing->today($this->athlete('lasse'), morning: true);
        $this->assertStringStartsWith("Moin, Lena.\n\n", $lasse);
        $this->assertStringContainsString('Wie sieht es heute aus?', $lasse);

        $max = $briefing->today($this->athlete('max'), morning: true);
        $this->assertStringContainsString('Wie geht es dir heute?', $max);

        // Ohne „morgens“ (z. B. /heute) kein Gruß, bei keinem.
        $this->assertStringNotContainsString('Moin', $briefing->today($this->athlete('lasse')));
    }

    /** Lasse bekam bis 05.12.2026 die neutrale Fassung: `ultra` stand nicht in der Liste. */
    public function test_the_checkin_push_has_a_version_for_every_coach(): void
    {
        $sent = [];
        $this->mock(WebPushService::class, function ($m) use (&$sent) {
            $m->shouldReceive('sendToUser')->andReturnUsing(function ($user, $title, $body, $url) use (&$sent) {
                $sent[$user->coach?->slug ?? 'none'] = [$title, $body, $url];
            });
        });

        foreach (['alex', 'sara', 'max', 'lasse', null] as $coach) {
            $user = $this->athlete($coach);
            $user->forceFill(['push_notifications_enabled' => true, 'wellbeing_reminder_time' => '08:00'])->save();
            PushSubscription::create(['user_id' => $user->id, 'endpoint' => 'https://push.example/' . $user->id, 'public_key' => 'p', 'auth_token' => 'a']);
        }

        $this->artisan('push:wellbeing-reminders')->assertSuccessful();

        $this->assertCount(5, $sent);
        $this->assertSame(['Wie sieht es heute aus? 🌲', 'Lasse fragt nach deiner Tagesform. Dauert eine halbe Minute.', '/tagesform'], $sent['lasse']);
        $this->assertSame('Bereit für heute? 💪', $sent['alex'][0]);
        $this->assertStringStartsWith('Sara: ', $sent['sara'][1]);
        $this->assertStringStartsWith('Max möchte wissen', $sent['max'][1]);
        $this->assertSame('Wie geht es dir heute? 💪', $sent['none'][0]);
        $this->assertCount(5, array_unique(array_column($sent, 0)));
    }

    // ---- Coach-Wahl --------------------------------------------------------

    public function test_each_coach_introduces_himself_in_the_onboarding(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => null, 'name' => 'Lena Läufer']);

        $this->actingAs($user)->get('/onboarding')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('coachNote', CoachVoice::NOTE)
                ->has('coaches', 4)
                ->where('coaches', function ($coaches) {
                    $intro = collect($coaches)->pluck('intro', 'slug');

                    return str_starts_with($intro['lasse'], 'Moin {name}, ich bin Lasse.')
                        && str_starts_with($intro['sara'], 'Hallo {name}, ich bin Sara.')
                        && $intro->unique()->count() === 4
                        // Die Persönlichkeit selbst geht nie an die Seite.
                        && ! array_key_exists('personality_prompt', collect($coaches)->first());
                }));
    }

    /** Ein im Admin geänderter Text des Schritts gilt für alle vier — sonst wäre das Feld wirkungslos. */
    public function test_a_custom_step_text_replaces_the_coach_intros(): void
    {
        OnboardingTexts::save(['coach' => 'Hallo {name}, hier ist {coach}.']);
        $this->assertTrue(OnboardingTexts::isCustom('coach'));
        $this->assertFalse(OnboardingTexts::isCustom('goal'));

        $user = User::factory()->create(['onboarding_completed_at' => null]);

        $this->actingAs($user)->get('/onboarding')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('coachTexts.coach', 'Hallo {name}, hier ist {coach}.')
                ->where('coaches', fn ($coaches) => collect($coaches)->every(fn ($c) => $c['intro'] === null)));
    }

    /** Die Beschreibungen versprechen keinen anderen Plan; der Hinweis sagt es ausdrücklich. */
    public function test_the_profile_says_that_the_plan_is_the_same_with_every_coach(): void
    {
        $user = $this->athlete('sara');

        $this->actingAs($user)->get('/profile')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('coachNote', CoachVoice::NOTE));

        foreach (CoachVoice::COACHES as $slug => $voice) {
            $this->assertDoesNotMatchRegularExpression('/\bPl[aä]n/u', $voice['description'], "{$slug}: die Beschreibung verspricht etwas über den Plan");
        }
    }

    // ---- Gesichter ----------------------------------------------------------

    public function test_every_coach_has_a_portrait(): void
    {
        $map = file_get_contents(resource_path('js/Composables/useCoachAvatar.js'));

        foreach (array_keys(CoachVoice::COACHES) as $slug) {
            $file = resource_path("images/coaches/{$slug}.svg");
            $this->assertFileExists($file, "{$slug}: kein Porträt");
            $this->assertStringContainsString('viewBox="0 0 120 120"', file_get_contents($file));
            $this->assertStringContainsString("import {$slug} from '../../images/coaches/{$slug}.svg'", $map, "{$slug}: Porträt nicht in useCoachAvatar.js");
        }
    }

    /** Ohne Slug findet die Seite das Porträt nicht und zeigt Initialen. */
    public function test_every_page_gets_the_slug_of_the_coach(): void
    {
        $user = $this->athlete('sara');

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('coach.slug', 'sara'));

        $this->actingAs($user)->get('/profile')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('activeCoach.slug', 'sara')
                ->where('coaches.0.slug', fn ($slug) => isset(CoachVoice::COACHES[$slug])));
    }

    /** Den Coach zeichnet `CoachAvatar`, keine Seite baut den Kreis selbst. */
    public function test_only_the_avatar_component_draws_the_coach(): void
    {
        $own = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js')));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'vue' || str_ends_with($file->getPathname(), 'Coach/CoachAvatar.vue')) {
                continue;
            }
            if (preg_match('/coachAvatarStyle|coachInitials|\{\{\s*coach\??\.avatar_initials/', file_get_contents($file->getPathname()))) {
                $own[] = $file->getFilename();
            }
        }

        $this->assertSame([], $own, 'Eigene Coach-Kreise statt CoachAvatar');
    }

    // ---- Admin: nur lesen ---------------------------------------------------

    public function test_the_admin_reads_the_texts_and_cannot_change_them(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $coach = Coach::where('slug', 'max')->first();

        $this->actingAs($admin)->get("/admin/coaches/{$coach->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('voice.base', CoachVoice::BASE)
                ->where('voice.stance', CoachVoice::COACHES['max']['stance'])
                ->has('voice.lines', count(CoachVoice::LINES)));

        $this->actingAs($admin)->put("/admin/coaches/{$coach->id}", [
            'name' => 'Max', 'tagline' => 'x', 'description' => 'x', 'personality_prompt' => 'Geändert.',
        ])->assertStatus(405);

        $this->assertStringStartsWith('Du bist Max', $coach->fresh()->personality_prompt);
    }
}
