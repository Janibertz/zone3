<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\SessionRecommendation;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\CoachTools;
use App\Services\LiveActivity\LiveActivityService;
use App\Services\Plan\WeekPreview;
use App\Services\Release\BigUpdate;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Das große Update (Jan, 29.12.2026: „Lass uns das neue Design am 31.12.2026
 * um 00:00 droppen“): ein Zeitpunkt in `app_settings` schaltet das mutige
 * Design für alle frei. Was sonst hinter der Vorschau steht (Wochenvorschau,
 * Punkte, offene Coach-Vorschläge), bleibt dort.
 */
class BigUpdateTest extends TestCase
{
    use RefreshDatabase;

    /** Ein Donnerstag, damit die Wochenvorschau fällig wäre. */
    private const BEFORE = '2026-12-24 06:00:00';

    private const DROP = '2026-12-31 00:00';

    /** Der Donnerstag danach. */
    private const AFTER = '2026-12-31 06:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at(self::BEFORE);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
        // Der Zeitpunkt liegt 30 s im Cache; die Uhr der Tests springt.
        app(BigUpdate::class)->forget();
    }

    /** @return array{0: User, 1: TrainingPlan, 2: Event} */
    private function athlete(bool $preview = false): array
    {
        $user = User::factory()->onboarded()->create(['preview_enabled' => $preview]);
        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $i => $d) {
            $days[$d] = ['available' => $i !== 4, 'duration_min' => $i === 6 ? 150 : 60];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.4, 'weekly_availability' => $days]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon',
            'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29, 'plan_start_date' => '2026-11-30',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();

        return [$user->fresh(), $plan, $event];
    }

    private function sessionToday(TrainingPlan $plan, array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => now()->toDateString(), 'type' => 'tempo_run', 'title' => 'Schwelle',
            'distance_km' => 11.4, 'duration_min' => 58, 'pace_target' => '4:12 min/km', 'zone' => 4,
            'intensity' => 'high', 'status' => 'planned',
        ]);
    }

    private function sharedBold(User $user): array
    {
        $seen = [];
        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(function (AssertableInertia $page) use (&$seen) {
                $seen = [$page->toArray()['props']['auth']['bold'], $page->toArray()['props']['auth']['preview']];
            });

        return $seen;
    }

    // ── Der Zeitpunkt ─────────────────────────────────────────────────────

    public function test_without_a_date_only_the_preview_sees_the_bold_design(): void
    {
        [$plain]   = $this->athlete();
        [$preview] = $this->athlete(preview: true);

        $update = app(BigUpdate::class);

        $this->assertNull($update->liveAt());
        $this->assertFalse($update->live());
        $this->assertFalse($plain->seesBold());
        $this->assertTrue($preview->seesBold());
        $this->assertFalse($update->bold(null));

        $this->assertSame([false, false], $this->sharedBold($plain));
        $this->assertSame([true, true], $this->sharedBold($preview));
    }

    public function test_a_date_in_the_future_changes_nothing_yet(): void
    {
        [$plain] = $this->athlete();
        app(BigUpdate::class)->set(self::DROP);

        $this->assertSame('2026-12-31 00:00', app(BigUpdate::class)->liveAt()->format('Y-m-d H:i'));
        $this->assertFalse(app(BigUpdate::class)->live());
        $this->assertFalse($plain->seesBold());
        $this->assertSame([false, false], $this->sharedBold($plain));

        // Eine Sekunde vorher noch nicht, zur vollen Stunde ja.
        $this->at('2026-12-30 23:59:59');
        $this->assertFalse(app(BigUpdate::class)->live());
        $this->at('2026-12-31 00:00:00');
        $this->assertTrue(app(BigUpdate::class)->live());
    }

    public function test_from_the_date_on_everybody_sees_the_bold_design_and_the_preview_stays_off(): void
    {
        [$plain] = $this->athlete();
        app(BigUpdate::class)->set(self::DROP);
        $this->at(self::AFTER);

        $this->assertTrue(app(BigUpdate::class)->live());
        $this->assertTrue($plain->seesBold());
        $this->assertTrue(app(BigUpdate::class)->bold(null));
        $this->assertFalse($plain->seesPreview());
        $this->assertSame([true, false], $this->sharedBold($plain));
    }

    public function test_points_follow_the_same_date(): void
    {
        [$plain] = $this->athlete();
        $this->assertFalse(app(BigUpdate::class)->points($plain));

        app(BigUpdate::class)->set(self::DROP);
        $this->at(self::AFTER);

        $this->assertTrue(app(BigUpdate::class)->points($plain));
    }

    public function test_an_empty_or_broken_value_means_never(): void
    {
        app(BigUpdate::class)->set(self::DROP);
        app(BigUpdate::class)->set(null);
        $this->at(self::AFTER);
        $this->assertNull(app(BigUpdate::class)->liveAt());
        $this->assertFalse(app(BigUpdate::class)->live());

        AppSetting::set(BigUpdate::KEY, 'bald');
        app(BigUpdate::class)->forget();
        $this->assertNull(app(BigUpdate::class)->liveAt());
        $this->assertFalse(app(BigUpdate::class)->live());
    }

    // ── Widget und Live Activity ──────────────────────────────────────────

    public function test_the_widget_carries_the_colours_for_everybody_after_the_date(): void
    {
        [$user, $plan] = $this->athlete();
        $this->sessionToday($plan);

        $before = app(WidgetPayload::class)->build($user);
        $this->assertArrayNotHasKey('bold', $before);
        $this->assertArrayNotHasKey('fill', $before['days'][0]['items'][0]);

        app(BigUpdate::class)->set(self::DROP);
        $this->at(self::AFTER);
        $this->sessionToday($plan);

        $feed = app(WidgetPayload::class)->build($user->fresh());
        $this->assertTrue($feed['bold']);
        $this->assertSame(['#FFC21A', '#0B0B12'], [$feed['days'][0]['items'][0]['fill'], $feed['days'][0]['items'][0]['ink']]);
        $this->assertArrayHasKey('track', $feed['race']);
    }

    public function test_the_live_activity_carries_the_colours_for_everybody_after_the_date(): void
    {
        [$user, $plan] = $this->athlete();
        $this->sessionToday($plan);

        $this->assertArrayNotHasKey('fill', app(LiveActivityService::class)->state($user, CarbonImmutable::today()) ?? []);

        app(BigUpdate::class)->set(self::DROP);
        $this->at(self::AFTER);
        $this->sessionToday($plan);

        $state = app(LiveActivityService::class)->state($user->fresh(), CarbonImmutable::today());
        $this->assertSame('#FFC21A', $state['fill'] ?? null);
    }

    // ── Was nicht mit freigeschaltet wird ─────────────────────────────────

    public function test_the_week_preview_stays_behind_the_preview_switch(): void
    {
        [$plain, , $event] = $this->athlete();
        [$preview]         = $this->athlete(preview: true);
        app(BigUpdate::class)->set(self::DROP);
        $this->at(self::AFTER);

        $this->assertTrue($plain->seesBold());
        $this->assertNull(app(WeekPreview::class)->current($plain));
        $this->assertNotNull(app(WeekPreview::class)->current($preview));

        $this->actingAs($plain)->get(route('events.plan.show', $event->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('weekPreview', null));
    }

    public function test_the_points_pages_open_with_the_big_update(): void
    {
        [$plain]   = $this->athlete();
        [$preview] = $this->athlete(preview: true);
        app(BigUpdate::class)->set(self::DROP);

        // Vorher nur mit Vorschau …
        $this->at(self::BEFORE);
        foreach (['/mehr/punkte', '/mehr/shop', '/mehr/raum', '/mehr/platz'] as $path) {
            $this->actingAs($plain)->get($path)->assertNotFound();
        }
        $this->actingAs($preview)->get('/mehr/punkte')->assertOk();
        $this->actingAs($plain)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pointsCard', null)->where('auth.points', false));
        $this->assertStringNotContainsString('Wofür gibt es Punkte', json_encode(\App\Services\Content\Faq::structuredData(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Punkte', \App\Services\Coach\ZoneFacts::block());

        // … danach für alle (Punkte, Shop, Raum, Platz; Jan 29.12.2026).
        $this->at(self::AFTER);
        $this->actingAs($plain)->get('/mehr/punkte')->assertOk();
        $this->actingAs($plain)->get('/mehr/shop')->assertOk();
        $this->actingAs($plain)->get('/mehr/raum')->assertOk();
        $this->actingAs($plain)->get('/mehr/platz')->assertOk();
        $this->actingAs($plain)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.points', true));
        $this->assertStringContainsString('Wofür gibt es Punkte', json_encode(\App\Services\Content\Faq::structuredData(), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Punkte', \App\Services\Coach\ZoneFacts::block());
    }

    public function test_an_open_coach_proposal_stays_behind_the_preview_switch(): void
    {
        [$plain, $plan] = $this->athlete();
        app(BigUpdate::class)->set(self::DROP);
        $this->at(self::AFTER);
        $this->sessionToday($plan, ['type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'duration_min' => null, 'pace_target' => null, 'zone' => null, 'intensity' => 'low']);

        $out = app(CoachTools::class)->execute($plain, 'plan_change', ['mode' => 'propose', 'steps' => [
            ['op' => 'set', 'date' => now()->toDateString(), 'sport' => 'bike', 'duration_min' => 60],
        ]]);

        $this->assertFalse(json_decode($out['message'], true)['ok']);
        $this->assertSame(0, SessionRecommendation::count());
    }

    // ── Admin und Diagnose ────────────────────────────────────────────────

    public function test_an_admin_sets_and_clears_the_date(): void
    {
        config(['auth.admin_mfa' => false]);
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);
        [$plain] = $this->athlete();

        $this->actingAs($plain)->patch(route('admin.settings.big-update'), ['live_at' => '2026-12-31T00:00'])->assertForbidden();
        $this->assertNull(app(BigUpdate::class)->liveAt());

        $this->actingAs($admin)->patch(route('admin.settings.big-update'), ['live_at' => '2026-12-31T00:00'])->assertRedirect();
        $this->assertSame('2026-12-31T00:00:00+01:00', app(BigUpdate::class)->liveAt()->toIso8601String());

        $this->actingAs($admin)->patch(route('admin.settings.big-update'), ['live_at' => 'irgendwann'])->assertSessionHasErrors('live_at');
        $this->assertNotNull(app(BigUpdate::class)->liveAt());

        $this->actingAs($admin)->patch(route('admin.settings.big-update'), ['live_at' => null])->assertRedirect();
        $this->assertNull(app(BigUpdate::class)->liveAt());
    }

    public function test_the_settings_page_shows_the_date_for_the_field(): void
    {
        config(['auth.admin_mfa' => false, 'services.openai.api_key' => null]);
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);
        app(BigUpdate::class)->set(self::DROP);

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('config.big_update_live_at', '2026-12-31T00:00')
                ->where('config.big_update_live', false));
    }

    public function test_the_diagnosis_shows_the_date_and_whether_it_is_live(): void
    {
        $token = str_repeat('d', 40);
        config(['services.diagnose.token' => $token]);
        app(BigUpdate::class)->set(self::DROP);

        $env = $this->getJson('/diagnose/system', ['Authorization' => "Bearer {$token}"])->assertOk()->json('environment');
        $this->assertSame('2026-12-31T00:00:00+01:00', $env['big_update_live_at']);
        $this->assertFalse($env['big_update_live']);

        $this->at(self::AFTER);
        $env = $this->getJson('/diagnose/system', ['Authorization' => "Bearer {$token}"])->assertOk()->json('environment');
        $this->assertTrue($env['big_update_live']);
    }

    // ── Wächter ───────────────────────────────────────────────────────────

    /**
     * Das Design fragt `useBold()`, nie `usePreview()`: sonst bliebe eine
     * Seite am 31.12. im alten Look. `usePreview()` und `auth.preview`
     * dürfen nur noch Dateien lesen, die hier mit Grund stehen (etwas, das
     * NICHT mit dem großen Update für alle kommt).
     */
    public function test_no_page_asks_the_preview_for_its_design(): void
    {
        $allowed = [
            // Die Zeile „Punkte“ unter Ich: Punkte hängen an ihrem eigenen Schalter.
            'Pages/More.vue',
            'Composables/usePreview.js',
            // Navigation, Teil 1 (01.01.2027): kein Design, bleibt auch nach
            // dem großen Update nur in der Vorschau. Die Seiten fragen `useNewNav()`.
            'Composables/useNewNav.js',
            // Onboarding eine Frage je Seite (01.01.2027): kein Design, Jan
            // will es zuerst nur in der Vorschau, auch nach dem großen Update.
            // Die Seite fragt `useOneQuestionOnboarding()`.
            'Composables/useOneQuestionOnboarding.js',
            // Regler je Tag (01.01.2027): kein Design, nur in der Vorschau,
            // auch nach dem großen Update. Die Seiten fragen `useSliderWeek()`.
            'Composables/useDaySliders.js',
            // „Warum heute?“ und „Passt / Ändern“ (02.01.2027): kein Design, nur
            // in der Vorschau, auch nach dem großen Update. Die Bausteine fragen `useWhyToday()`.
            'Composables/useWhyToday.js',
        ];

        $found = [];
        foreach (File::allFiles(resource_path('js')) as $file) {
            $code = $file->getContents();
            if (preg_match('/usePreview\s*\(|auth\??\.preview\b/', $code)) {
                $found[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($found);
        $extra = array_values(array_diff($found, $allowed));

        $this->assertSame([], $extra, 'Liest die Vorschau statt useBold(): ' . implode(', ', $extra));

        // Und wer `bold`/`desk` rechnet, liest tatsächlich `useBold()`.
        foreach (['Pages/Dashboard.vue', 'Pages/Events/Plan.vue', 'Layouts/AuthenticatedLayout.vue', 'Components/CoachSlideOver.vue'] as $path) {
            $this->assertStringContainsString('useBold()', File::get(resource_path("js/{$path}")), $path);
        }
        // Die Punkte-Zeile unter Ich liest ihren eigenen Schalter (`auth.points`).
        $more = File::get(resource_path('js/Pages/More.vue'));
        $this->assertSame(0, preg_match_all('/auth\??\.preview\b/', $more));
        $this->assertStringNotContainsString('usePreview', $more);
    }

    public function test_the_server_asks_the_preview_only_for_what_stays_behind_it(): void
    {
        // Widget und Live Activity sind Design: dort steht `seesBold()`.
        $widget = File::get(app_path('Services/Widget/WidgetPayload.php'));
        $this->assertStringNotContainsString('seesPreview()', $widget);
        $this->assertStringContainsString('seesBold()', $widget);
    }
}
