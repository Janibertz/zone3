<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Friends\PlaceSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ortssuche für den Treffpunkt (Jan, 09.12.2026): im Feld „Wo“ tippen, die
 * Karte springt zum Treffer. Gefragt wird Nominatim (OpenStreetMap) vom Server aus.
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

    private function fakeSearch(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([
            ['name' => 'Maschsee', 'lat' => '52.3528136', 'lon' => '9.7443727', 'category' => 'water', 'type' => 'lake',
                'address' => ['lake' => 'Maschsee', 'city_district' => 'Südstadt-Bult', 'city' => 'Hannover', 'state' => 'Niedersachsen', 'country' => 'Deutschland']],
            ['name' => 'Nordufer', 'lat' => '52.3620353', 'lon' => '9.7356459',
                'address' => ['road' => 'Nordufer', 'suburb' => 'Südstadt', 'city' => 'Hannover', 'state' => 'Niedersachsen', 'postcode' => '30169']],
            // Eine Adresse heißt wie Straße und Hausnummer.
            ['name' => '', 'lat' => '52.36', 'lon' => '9.74',
                'address' => ['road' => 'Rudolf-von-Bennigsen-Ufer', 'house_number' => '1', 'city' => 'Hannover']],
            // Ein Dorf ohne Stadt.
            ['name' => 'Sportplatz', 'lat' => '52.2', 'lon' => '9.9', 'address' => ['village' => 'Ahlten', 'state' => 'Niedersachsen']],
            // Ohne Namen bzw. ohne Koordinaten: fällt weg.
            ['name' => '', 'lat' => '52.3', 'lon' => '9.7', 'address' => ['city' => 'Hannover']],
            ['name' => 'Kaputt', 'address' => []],
        ])]);
    }

    public function test_a_search_returns_places_with_coordinates(): void
    {
        $this->fakeSearch();

        $places = $this->actingAs($this->user())
            ->getJson(route('friends.meetups.places', ['q' => 'Maschsee', 'lat' => 52.3712, 'lng' => 9.7334]))
            ->assertOk()->json('places');

        $this->assertCount(4, $places);
        $this->assertSame(['name' => 'Maschsee', 'detail' => 'Südstadt-Bult, Hannover, Niedersachsen', 'lat' => 52.35281, 'lng' => 9.74437], $places[0]);
        $this->assertSame('Nordufer', $places[1]['name']);
        $this->assertSame('Südstadt, Hannover, Niedersachsen', $places[1]['detail']);
        $this->assertSame('Rudolf-von-Bennigsen-Ufer 1', $places[2]['name']);
        $this->assertSame('Hannover', $places[2]['detail']);
        $this->assertSame('Ahlten, Niedersachsen', $places[3]['detail']);
    }

    public function test_the_service_gets_the_text_and_only_a_rough_area(): void
    {
        $this->fakeSearch();

        $this->actingAs($this->user())
            ->getJson(route('friends.meetups.places', ['q' => 'Musterweg 3', 'lat' => 52.37123, 'lng' => 9.73341]))->assertOk();

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return str_starts_with($request->url(), 'https://nominatim.openstreetmap.org/search')
                && $data['q'] === 'Musterweg 3' && $data['accept-language'] === 'de'
                // Die Gegend ist auf eine Nachkommastelle gerundet (52,4 / 9,7), das Fenster ein Grad darum.
                && $data['viewbox'] === '8.7,53.4,10.7,51.4'
                && array_keys($data) === ['q', 'format', 'limit', 'addressdetails', 'accept-language', 'viewbox']
                && $request->hasHeader('User-Agent', PlaceSearch::USER_AGENT);
        });
    }

    public function test_the_same_search_asks_the_service_once(): void
    {
        $this->fakeSearch();
        $user = $this->user();

        $this->actingAs($user)->getJson(route('friends.meetups.places', ['q' => 'Maschsee']))->assertOk();
        $this->actingAs($user)->getJson(route('friends.meetups.places', ['q' => ' maschsee ']))->assertOk()->assertJsonCount(4, 'places');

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
        Http::fake(['nominatim.openstreetmap.org/*' => Http::sequence()->push('', 503)->push([])]);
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

    public function test_a_search_without_an_answer_is_tried_a_second_time(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response([['name' => 'Maschsee', 'lat' => '52.35', 'lon' => '9.74', 'address' => ['city' => 'Hannover']]]);
        });

        $this->actingAs($this->user())->getJson(route('friends.meetups.places', ['q' => 'Maschsee']))
            ->assertOk()->assertJsonPath('places.0.name', 'Maschsee');
        $this->assertSame(2, $calls);
    }
}
