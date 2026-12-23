<?php

namespace Tests\Feature;

use App\Models\AvatarItem;
use App\Models\AvatarUpgrade;
use App\Models\PointEntry;
use App\Models\User;
use App\Services\Points\AvatarShop;
use App\Services\Points\ItemUpgrades;
use App\Services\Points\Points;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Punkte, Paket P3: Teile verbessern (Einsteiger bis Profi) und der Athlet
 * wächst mit der Stufe. Nur mit Vorschau. Feste Gegenwart: 23.12.2026.
 */
class UpgradeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-23 09:00:00');
        Queue::fake();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(int $points = 0, bool $preview = true): User
    {
        $user = User::factory()->onboarded()->create(['preview_enabled' => $preview]);
        if ($points) {
            PointEntry::create([
                'user_id' => $user->id, 'key' => 'test:'.$points, 'kind' => 'session',
                'points' => $points, 'occurred_on' => '2026-11-15',
            ]);
        }

        return $user;
    }

    private function up(User $user, string $item)
    {
        return $this->actingAs($user)->postJson(route('avatar.upgrade'), ['item' => $item]);
    }

    public function test_without_preview_nothing_is_reachable(): void
    {
        $user = $this->athlete(5000, preview: false);

        $this->actingAs($user)->get(route('more.item', 'run.shoes.easy'))->assertNotFound();
        $this->up($user, 'run.shoes.easy')->assertNotFound();
        $this->assertSame(0, AvatarUpgrade::count());
    }

    public function test_only_the_main_part_of_a_sport_can_be_upgraded(): void
    {
        $user = $this->athlete(5000);

        $this->actingAs($user)->get(route('more.item', 'run.jersey.basis'))->assertNotFound();
        $this->actingAs($user)->get(route('more.item', 'bike.shoes.weiss'))->assertNotFound();
        $this->actingAs($user)->get(route('more.item', 'gibt.es.nicht'))->assertNotFound();
        $this->up($user, 'bike.shoes.weiss')->assertStatus(422)->assertJson(['message' => 'Dieses Teil lässt sich nicht verbessern.']);

        foreach (['run.shoes.easy', 'bike.wheels.alu', 'swim.suit.schwarz'] as $key) {
            $this->actingAs($user)->get(route('more.item', $key))->assertOk()
                ->assertInertia(fn (AssertableInertia $p) => $p->component('More/Item')->where('item.key', $key)->where('tier', 1)->has('stages', 4));
        }
    }

    public function test_a_part_you_do_not_own_cannot_be_upgraded(): void
    {
        $user = $this->athlete(5000);

        $this->up($user, 'run.shoes.glut')->assertStatus(422)->assertJson(['message' => 'Das Teil gehört dir noch nicht.']);
        $this->actingAs($user)->get(route('more.item', 'run.shoes.glut'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('owned', false)->where('stages.1.state', 'later'));
    }

    public function test_tiers_come_in_order_and_cost_points(): void
    {
        $user = $this->athlete(1000);

        $this->up($user, 'run.shoes.easy')->assertOk()->assertJsonPath('summary.balance', 600);
        $this->assertDatabaseHas('avatar_upgrades', ['user_id' => $user->id, 'item' => 'run.shoes.easy', 'tier' => 2, 'price_paid' => 400]);

        // Leistungssportler braucht Stufe 7; 1.000 Lebenspunkte sind Stufe 5.
        $this->assertSame(5, Points::levelFor(1000));
        $this->up($user, 'run.shoes.easy')->assertStatus(422);
        $this->assertSame(2, app(ItemUpgrades::class)->tiers($user->fresh())['run.shoes.easy'] ?? null);
    }

    public function test_not_enough_points_says_how_many_are_missing(): void
    {
        $user = $this->athlete(300);

        $this->up($user, 'run.shoes.easy')->assertStatus(422)->assertJson(['message' => 'Dafür fehlen noch 100 Punkte.']);
        $this->actingAs($user)->get(route('more.item', 'run.shoes.easy'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('stages.0.state', 'owned')->where('stages.1.state', 'short')->where('stages.1.missing', 100)->where('stages.2.state', 'later'));
    }

    public function test_spending_lowers_the_balance_never_the_level(): void
    {
        $user = $this->athlete(4000); // Stufe 9
        $before = app(Points::class)->summary($user);

        $this->up($user, 'run.shoes.easy')->assertOk();
        $this->up($user, 'run.shoes.easy')->assertOk();
        $after = app(Points::class)->summary($user->fresh());

        $this->assertSame($before['level'], $after['level']);
        $this->assertSame($before['balance'] - 1300, $after['balance']);
        $this->assertSame(1300, AvatarShop::spent($user));
    }

    public function test_profi_needs_level_twelve_and_stops_there(): void
    {
        $user = $this->athlete(9000); // Stufe 13
        AvatarItem::create(['user_id' => $user->id, 'item' => 'bike.wheels.c60', 'source' => 'buy', 'price_paid' => 0]);

        foreach ([2, 3, 4] as $tier) {
            $this->up($user, 'bike.wheels.c60')->assertOk();
        }
        $this->up($user, 'bike.wheels.c60')->assertStatus(422)->assertJson(['message' => 'Das Teil ist schon auf Profi.']);
        $this->assertSame(3, AvatarUpgrade::where('user_id', $user->id)->count());
    }

    public function test_the_worn_tier_shows_on_the_figure_and_growth_follows_the_level(): void
    {
        $user = $this->athlete(9000); // Stufe 13
        $this->up($user, 'run.shoes.easy')->assertOk();
        $this->up($user, 'run.shoes.easy')->assertOk();

        $figure = app(AvatarShop::class)->figure($user->fresh(), 'run');
        $this->assertSame(3, $figure['tiers']['shoes']);
        $this->assertSame('13', $figure['bib']);
        $this->assertTrue($figure['medal']);
        $this->assertTrue($figure['cheer']);
        $this->assertFalse($figure['gold']);

        $this->assertSame(['bib' => '', 'medal' => false, 'cheer' => false, 'gold' => false], ItemUpgrades::growthLook(1));
        $this->assertTrue(ItemUpgrades::growthLook(20)['gold']);
        $this->assertSame([true, true, true, false], array_column(ItemUpgrades::growth(13), 'reached'));
    }
}
