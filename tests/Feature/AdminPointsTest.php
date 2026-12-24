<?php

namespace Tests\Feature;

use App\Models\PointEntry;
use App\Models\User;
use App\Services\Points\Points;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Punkte im Admin (Jan, 24.12.2026): Stand, Verlauf, vergeben, zurücknehmen. */
class AdminPointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_athlete_page_shows_points_and_their_history(): void
    {
        $admin   = User::factory()->create(['is_admin' => true]);
        $athlete = User::factory()->onboarded()->create(['preview_enabled' => true]);
        PointEntry::create(['user_id' => $athlete->id, 'key' => 'week:2026-12-14', 'kind' => 'week', 'points' => 50, 'occurred_on' => '2026-12-20']);

        $this->actingAs($admin)->get(route('admin.users.show', $athlete))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('points.summary.lifetime', 50)
                ->where('points.enabled', true)
                ->has('points.weeks', 12)
                ->where('points.entries.0.title', 'Woche geschafft'));
    }

    public function test_an_admin_grants_points_that_no_sync_takes_away(): void
    {
        $admin   = User::factory()->create(['is_admin' => true]);
        $athlete = User::factory()->onboarded()->create(['preview_enabled' => true]);

        $this->actingAs($admin)->post(route('admin.users.points.grant', $athlete), ['points' => 25000, 'reason' => 'Zum Testen'])
            ->assertRedirect()->assertSessionHas('success');

        app(Points::class)->sync($athlete);

        $entry = PointEntry::where('user_id', $athlete->id)->sole();
        $this->assertSame(Points::ADMIN, $entry->kind);
        $this->assertSame(25000, app(Points::class)->summary($athlete)['balance']);
        $this->assertSame('Von Zone3', app(Points::class)->line($entry)['title']);
        $this->assertSame('Zum Testen', app(Points::class)->line($entry)['detail']);
        $this->assertGreaterThan(12, app(Points::class)->summary($athlete)['level']);

        $this->actingAs($admin)->delete(route('admin.users.points.revoke', [$athlete, $entry]))->assertRedirect();
        $this->assertSame(0, PointEntry::where('user_id', $athlete->id)->count());
    }

    public function test_only_admins_grant_and_only_granted_points_can_be_revoked(): void
    {
        $admin   = User::factory()->create(['is_admin' => true]);
        $athlete = User::factory()->onboarded()->create();

        $this->actingAs($athlete)->post(route('admin.users.points.grant', $athlete), ['points' => 100])->assertForbidden();
        $this->actingAs($admin)->post(route('admin.users.points.grant', $athlete), ['points' => 0])->assertSessionHasErrors('points');

        $earned = PointEntry::create(['user_id' => $athlete->id, 'key' => 'week:2026-12-14', 'kind' => 'week', 'points' => 50, 'occurred_on' => '2026-12-20']);
        $this->actingAs($admin)->delete(route('admin.users.points.revoke', [$athlete, $earned]))->assertNotFound();
    }
}
