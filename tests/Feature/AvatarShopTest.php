<?php

namespace Tests\Feature;

use App\Models\AvatarItem;
use App\Models\PointEntry;
use App\Models\User;
use App\Services\Points\AvatarCatalog;
use App\Services\Points\Points;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Punkte, Paket P2: Avatar-Studio und Shop, nur mit Vorschau. Ausgeben senkt
 * den Stand, nie die Stufe. Feste Gegenwart: Mittwoch, 23.12.2026.
 */
class AvatarShopTest extends TestCase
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

    /** Punkte vor dem Zählstart: `Points::sync()` fasst sie nicht an. */
    private function athlete(int $points = 0, bool $preview = true): User
    {
        $user = User::factory()->onboarded()->create(['name' => 'Jan Anders', 'preview_enabled' => $preview]);
        if ($points) {
            PointEntry::create([
                'user_id' => $user->id, 'key' => 'test:'.$points, 'kind' => 'session',
                'points' => $points, 'occurred_on' => '2026-11-15',
            ]);
        }

        return $user;
    }

    private function buy(User $user, string $item)
    {
        return $this->actingAs($user)->postJson(route('avatar.buy'), ['item' => $item]);
    }

    public function test_without_preview_nothing_is_reachable(): void
    {
        $user = $this->athlete(1000, preview: false);

        $this->actingAs($user)->get(route('more.avatar'))->assertNotFound();
        $this->actingAs($user)->get(route('more.shop'))->assertNotFound();
        $this->buy($user, 'run.cap.signal')->assertNotFound();
        $this->assertSame(0, AvatarItem::count());
    }

    public function test_buying_lowers_the_balance_but_never_the_level(): void
    {
        $user = $this->athlete(1000);
        $before = app(Points::class)->summary($user);
        $this->assertSame(5, $before['level']);

        $this->buy($user, 'run.cap.signal')->assertOk();

        $after = app(Points::class)->summary($user);
        $this->assertSame(700, $after['balance']);
        $this->assertSame(300, $after['spent']);
        $this->assertSame(1000, $after['lifetime']);
        $this->assertSame(5, $after['level']);
        $this->assertSame('run.cap.signal', $user->fresh()->avatar_look['run']['cap'], 'Gekauft wird gleich angezogen.');
    }

    public function test_buying_twice_costs_once(): void
    {
        $user = $this->athlete(1000);
        $this->buy($user, 'run.cap.signal')->assertOk();
        $this->buy($user, 'run.cap.signal')->assertOk();

        $this->assertSame(1, AvatarItem::where('user_id', $user->id)->count());
        $this->assertSame(700, app(Points::class)->summary($user)['balance']);
    }

    public function test_not_enough_points_is_refused(): void
    {
        $user = $this->athlete(200);

        $this->buy($user, 'run.cap.signal')->assertStatus(422)->assertJson(['message' => 'Dafür fehlen noch 100 Punkte.']);
        $this->assertSame(0, AvatarItem::count());
    }

    public function test_an_item_waits_for_its_level(): void
    {
        $titan = collect(AvatarCatalog::all())->firstWhere('level', 10);
        $user = $this->athlete(4000); // Stufe 9, genug Punkte

        $this->buy($user, $titan['key'])->assertStatus(422)->assertJson(['message' => 'Gibt es ab Stufe 10.']);
    }

    public function test_earn_only_items_cannot_be_bought(): void
    {
        $earn = collect(AvatarCatalog::all())->firstWhere('earn', 'best');
        $user = $this->athlete(9000);

        $this->buy($user, $earn['key'])->assertStatus(422)->assertJson(['message' => 'Das gibt es nicht zu kaufen.']);
        $this->buy($user, 'gibt.es.nicht')->assertStatus(422);
    }

    public function test_an_earned_item_is_granted_and_stays(): void
    {
        $user = $this->athlete();
        PointEntry::create([
            'user_id' => $user->id, 'key' => 'best:1', 'kind' => 'best', 'points' => 100, 'occurred_on' => '2026-11-20',
        ]);
        $earn = collect(AvatarCatalog::all())->firstWhere('earn', 'best');

        $this->actingAs($user)->get(route('more.shop'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('More/Shop')
                ->where('earn', fn ($list) => collect($list)->firstWhere('key', $earn['key'])['owned'] === true));

        $row = AvatarItem::where('user_id', $user->id)->where('item', $earn['key'])->first();
        $this->assertSame(AvatarItem::SOURCE_EARN, $row->source);
        $this->assertSame(0, (int) $row->price_paid, 'Verdientes kostet nichts.');

        $this->actingAs($user)->postJson(route('avatar.wear'), ['item' => $earn['key']])->assertOk();
    }

    public function test_wearing_needs_ownership(): void
    {
        $user = $this->athlete(1000);

        $this->actingAs($user)->postJson(route('avatar.wear'), ['item' => 'run.cap.signal'])->assertStatus(422);
        $this->assertNull($user->fresh()->avatar_look);
    }

    public function test_the_default_look_needs_no_purchase(): void
    {
        $user = $this->athlete();

        $this->actingAs($user)->get(route('more.avatar', ['sport' => 'bike']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('More/Avatar')
                ->where('sport', 'bike')
                ->where('summary.balance', 0)
                ->has('sports.run.figure.jersey')
                ->has('sports.bike.figure.frame')
                ->has('sports.swim.figure.suit')
                ->where('sports.run.slots.0.worn', fn ($key) => AvatarCatalog::find($key)['starter'] === true));

        foreach (array_keys(AvatarCatalog::SPORTS) as $sport) {
            foreach (AvatarCatalog::defaultLook($sport) as $key) {
                $this->assertTrue(AvatarCatalog::find($key)['starter'], "$key gehört zur Grundausstattung");
            }
        }
    }

    public function test_every_catalog_item_is_complete(): void
    {
        $keys = [];
        foreach (AvatarCatalog::all() as $item) {
            $this->assertArrayHasKey($item['sport'], AvatarCatalog::SPORTS);
            $this->assertArrayHasKey($item['rarity'], AvatarCatalog::RARITIES);
            $this->assertFalse($item['price'] && $item['earn'], "{$item['key']}: kaufen oder verdienen, nicht beides");
            if ($item['earn']) {
                $this->assertArrayHasKey($item['earn'], AvatarCatalog::EARN);
            }
            $keys[] = $item['key'];
        }
        $this->assertSame(count($keys), count(array_unique($keys)));
        foreach (array_keys(AvatarCatalog::SPORTS) as $sport) {
            $count = count(array_filter(AvatarCatalog::all(), fn ($i) => $i['sport'] === $sport));
            $this->assertGreaterThanOrEqual(35, $count, "$sport hat rund 40 Teile");
        }
    }

    public function test_the_shop_page_shows_hero_and_offers(): void
    {
        $user = $this->athlete(1000);

        $this->actingAs($user)->get(route('more.shop'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('More/Shop')
                ->where('summary.balance', 1000)
                ->where('level_name', 'Dranbleiben')
                ->has('hero.figure')
                ->has('offers.run')->has('offers.bike')->has('offers.swim')
                ->where('offers.run.0.affordable', true));
    }

    public function test_the_points_card_and_page_carry_the_look(): void
    {
        $user = $this->athlete(1000);
        $this->buy($user, 'run.cap.signal')->assertOk();
        $color = AvatarCatalog::find('run.cap.signal')['value'];

        $this->actingAs($user)->get(route('more.points'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('avatar.cap', $color));
    }
}
