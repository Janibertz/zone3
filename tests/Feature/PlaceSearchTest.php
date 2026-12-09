<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ortssuche für den Treffpunkt (Jan, 09.12.2026): im Feld „Wo“ tippen, die
 * Karte springt zum Treffer. Gefragt wird Photon vom Server aus.
 */
class PlaceSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(bool $friends = true): User
    {
        return User::factory()->onboarded()->create(['friends_enabled' => $friends]);
    }

    private function fakePhoton(): void
    {
        Http::fake(['photon.komoot.io/*' => Http::response(['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [9.7443727, 52.3528136]],
                'properties' => ['osm_key' => 'water', 'osm_value' => 'lake', 'name' => 'Maschsee', 'city' => 'Hannover', 'state' => 'Niedersachsen', 'country' => 'Deutschland']],
            ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [9.7359488, 52.3620174]],
                'properties' => ['name' => 'Maschsee', 'street' => 'Nordufer', 'district' => 'Südstadt', 'city' => 'Hannover', 'postcode' => '30169']],
            // Eine Adresse ohne Namen heißt wie ihre Straße.
            ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [9.74, 52.36]],
                'properties' => ['street' => 'Rudolf-von-Bennigsen-Ufer', 'housenumber' => '1', 'city' => 'Hannover']],
            // Ohne Namen und ohne Koordinaten: fällt weg.
            ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [9.7, 52.3]], 'properties' => ['city' => 'Hannover']],
            ['type' => 'Feature', 'geometry' => null, 'properties' => ['name' => 'Kaputt']],
        ]])]);
    }

    public function test_a_search_returns_places_with_coordinates(): void
    {
        $this->fakePhoton();

        $places = $this->actingAs($this->user())
            ->getJson(route('friends.meetups.places', ['q' => 'Maschsee', 'lat' => 52.3712, 'lng' => 9.7334]))
            ->assertOk()->json('places');

        $this->assertCount(3, $places);
        $this->assertSame(['name' => 'Maschsee', 'detail' => 'Hannover, Niedersachsen', 'lat' => 52.35281, 'lng' => 9.74437], $places[0]);
        $this->assertSame('Nordufer, Südstadt, Hannover', $places[1]['detail']);
        $this->assertSame('Rudolf-von-Bennigsen-Ufer 1', $places[2]['name']);
        $this->assertSame('Hannover', $places[2]['detail']);
    }

    public function test_photon_gets_the_text_and_only_a_rough_area(): void
    {
        $this->fakePhoton();

        $this->actingAs($this->user())
            ->getJson(route('friends.meetups.places', ['q' => 'Maschsee', 'lat' => 52.37123, 'lng' => 9.73341]))->assertOk();

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return str_starts_with($request->url(), 'https://photon.komoot.io/api/')
                && $data['q'] === 'Maschsee' && $data['lang'] === 'de'
                && (float) $data['lat'] === 52.4 && (float) $data['lon'] === 9.7
                && array_keys($data) === ['q', 'lang', 'limit', 'lat', 'lon'];
        });
    }

    public function test_the_same_search_asks_photon_once(): void
    {
        $this->fakePhoton();
        $user = $this->user();

        $this->actingAs($user)->getJson(route('friends.meetups.places', ['q' => 'Maschsee']))->assertOk();
        $this->actingAs($user)->getJson(route('friends.meetups.places', ['q' => ' maschsee ']))->assertOk()->assertJsonCount(3, 'places');

        Http::assertSentCount(1);
    }

    public function test_a_short_text_asks_nobody(): void
    {
        Http::fake();

        $this->actingAs($this->user())->getJson(route('friends.meetups.places', ['q' => 'Ma']))
            ->assertOk()->assertExactJson(['places' => []]);

        Http::assertNothingSent();
    }

    public function test_a_failing_search_service_returns_no_places(): void
    {
        Http::fake(['photon.komoot.io/*' => Http::sequence()->push('', 503)->push(['features' => []])]);
        $user = $this->user();

        $this->actingAs($user)->getJson(route('friends.meetups.places', ['q' => 'Maschsee']))
            ->assertOk()->assertExactJson(['places' => []]);

        // Ein Ausfall wird nicht gemerkt: die nächste Suche fragt wieder.
        $this->actingAs($user)->getJson(route('friends.meetups.places', ['q' => 'Maschsee']))->assertOk();
        Http::assertSentCount(2);
    }

    public function test_the_search_is_only_for_accounts_with_friends(): void
    {
        Http::fake();

        $this->getJson(route('friends.meetups.places', ['q' => 'Maschsee']))->assertUnauthorized();
        $this->actingAs($this->user(friends: false))->getJson(route('friends.meetups.places', ['q' => 'Maschsee']))->assertNotFound();

        Http::assertNothingSent();
    }
}
