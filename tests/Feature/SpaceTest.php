<?php

namespace Tests\Feature;

use App\Models\AvatarItem;
use App\Models\PointEntry;
use App\Models\User;
use App\Services\Points\AvatarCatalog;
use App\Services\Points\SpaceCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Punkte, Paket P3: Trainingsraum und Trainingsplatz, nur mit Vorschau.
 * Dieselben Punkte und dieselben Endpunkte wie der Shop. Feste Gegenwart.
 */
class SpaceTest extends TestCase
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
        $user = User::factory()->onboarded()->create(['name' => 'Jan Anders', 'preview_enabled' => $preview]);
        if ($points) {
            PointEntry::create([
                'user_id' => $user->id, 'key' => 'test:'.$points, 'kind' => 'session',
                'points' => $points, 'occurred_on' => '2026-11-15',
            ]);
        }

        return $user;
    }

    public function test_without_preview_room_and_place_are_404(): void
    {
        $user = $this->athlete(1000, preview: false);
        $this->actingAs($user)->get(route('more.room'))->assertNotFound();
        $this->actingAs($user)->get(route('more.place'))->assertNotFound();
    }

    public function test_keys_are_unique_and_never_clash_with_the_avatar_catalog(): void
    {
        $keys = array_keys(SpaceCatalog::all());
        $this->assertSame(count($keys), count(array_unique($keys)));
        $this->assertEmpty(array_intersect($keys, array_keys(AvatarCatalog::all())));
        foreach (SpaceCatalog::all() as $item) {
            $this->assertLessThanOrEqual(60, strlen($item['key']), $item['key']);
            $this->assertArrayHasKey($item['rarity'], AvatarCatalog::RARITIES);
            if ($item['earn']) {
                $this->assertArrayHasKey($item['earn'], AvatarCatalog::EARN);
                $this->assertNull($item['price'], $item['key']);
            }
        }
    }

    public function test_every_sport_has_a_room_and_a_free_place(): void
    {
        foreach (array_keys(AvatarCatalog::SPORTS) as $sport) {
            $this->assertArrayHasKey($sport, SpaceCatalog::ROOM_NAMES);
            $starters = array_filter(SpaceCatalog::all(), fn ($i) => $i['kind'] === 'platz' && $i['sport'] === $sport && $i['starter']);
            $this->assertCount(1, $starters, $sport);
        }
    }

    public function test_the_room_page_shows_all_three_rooms_with_starter_pieces(): void
    {
        $user = $this->athlete();
        $this->actingAs($user)->get(route('more.room', ['sport' => 'bike']))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('More/Room')
                ->where('sport', 'bike')
                ->where('sports.run.name', 'Laufkeller')
                ->where('sports.bike.name', 'Schmerzhöhle')
                ->where('sports.swim.name', 'Beckenrand')
                ->where('sports.bike.scene.rig', 'roller')
                ->where('poster.big', 'ZIEL')
                ->etc());
    }

    public function test_buying_a_room_piece_spends_points_and_puts_it_in_the_room(): void
    {
        $user = $this->athlete(1000);
        $key = 'raum.run.wall.nachtblau';
        $this->assertNotNull(SpaceCatalog::find($key));

        $this->actingAs($user)->postJson(route('avatar.buy'), ['item' => $key])->assertOk();

        $this->assertDatabaseHas('avatar_items', ['user_id' => $user->id, 'item' => $key, 'price_paid' => 150]);
        $this->assertSame($key, $user->fresh()->avatar_look['raum']['run']['wall']);
        $this->actingAs($user)->get(route('more.room'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('summary.balance', 850)->etc());
    }

    public function test_a_place_from_a_race_can_only_be_earned(): void
    {
        $user = $this->athlete(5000);
        $race = collect(SpaceCatalog::all())->first(fn ($i) => $i['kind'] === 'platz' && $i['earn'] === 'race');

        $this->actingAs($user)->postJson(route('avatar.buy'), ['item' => $race['key']])->assertStatus(422);
        $this->assertDatabaseMissing('avatar_items', ['user_id' => $user->id, 'item' => $race['key']]);
    }

    public function test_choosing_a_place_moves_the_avatar(): void
    {
        $user = $this->athlete(1000);
        $this->actingAs($user)->postJson(route('avatar.buy'), ['item' => 'platz.run.wald'])->assertOk();
        $this->assertSame('platz.run.wald', $user->fresh()->avatar_look['platz']['run']);

        $this->actingAs($user)->get(route('more.place'))->assertInertia(fn (AssertableInertia $p) => $p
            ->component('More/Place')
            ->where('sports.run.place.scene', 'forest')
            ->etc());

        $this->actingAs($user)->postJson(route('avatar.wear'), ['item' => 'platz.run.bahn'])->assertOk();
        $this->assertSame('platz.run.bahn', $user->fresh()->avatar_look['platz']['run']);
    }

    public function test_space_pieces_stay_out_of_studio_and_shop(): void
    {
        $user = $this->athlete(1000);
        AvatarItem::create(['user_id' => $user->id, 'item' => 'raum.run.wall.nachtblau', 'source' => AvatarItem::SOURCE_BUY, 'price_paid' => 150]);

        $this->actingAs($user)->get(route('more.avatar'))->assertOk();
        $this->actingAs($user)->get(route('more.shop'))->assertOk()
            ->assertDontSee('raum.run.wall', false);
    }
}
