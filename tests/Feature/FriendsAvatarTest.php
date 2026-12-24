<?php

namespace Tests\Feature;

use App\Models\AvatarItem;
use App\Models\AvatarUpgrade;
use App\Models\PointEntry;
use App\Models\User;
use App\Services\Friends\Crews;
use App\Services\Friends\Friends;
use App\Services\Points\AvatarShowcase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Punkte P3: Freunde und Crew sehen Avatar, Raum und Platz — nie den
 * Punktestand, und nur mit Vorschau.
 */
class FriendsAvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-23 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(string $name, bool $preview = false): User
    {
        return User::factory()->onboarded()->create(['name' => $name, 'friends_enabled' => true, 'preview_enabled' => $preview]);
    }

    public function test_a_friend_page_shows_avatar_room_and_place_only_with_preview(): void
    {
        $jan  = $this->athlete('Jan Anders', true);
        $lena = $this->athlete('Lena Muster');
        $tim  = $this->athlete('Tim Beispiel');
        app(Friends::class)->connect($jan, $lena);
        app(Friends::class)->connect($tim, $lena);
        PointEntry::create(['user_id' => $lena->id, 'key' => 'session:1', 'kind' => 'session', 'points' => 1234, 'occurred_on' => '2026-12-20']);

        $this->actingAs($jan)->get(route('friends.show', $lena))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('avatar.run.figure')
                ->has('avatar.bike.place.scene')
                ->has('avatar.swim.room.scene')
                ->where('avatar.run.room.name', 'Laufkeller'));

        $json = json_encode($this->actingAs($jan)->get(route('friends.show', $lena))->viewData('page')['props']['avatar']);
        $this->assertStringNotContainsString('1234', $json, 'Der Punktestand bleibt beim Athleten.');
        $this->assertStringNotContainsString('balance', $json);

        $this->actingAs($tim)->get(route('friends.show', $lena))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('avatar', null));
    }

    public function test_the_crew_page_shows_figures_and_whats_new(): void
    {
        $jan  = $this->athlete('Jan Anders', true);
        $lena = $this->athlete('Lena Muster');
        $tim  = $this->athlete('Tim Beispiel');
        $f    = app(Friends::class);
        $f->connect($jan, $lena);
        $f->connect($jan, $tim);
        $f->connect($lena, $tim);
        $crews = app(Crews::class);
        $crew  = $crews->create($jan, 'Morgenläufer', [$lena->id, $tim->id], 80);
        $crews->accept($crew, $lena);
        $crews->accept($crew, $tim);

        AvatarItem::create(['user_id' => $lena->id, 'item' => 'run.shoes.glut', 'source' => 'buy', 'price_paid' => 300]);
        AvatarUpgrade::create(['user_id' => $jan->id, 'item' => 'run.shoes.easy', 'tier' => 2, 'price_paid' => 400]);
        // Älter als sieben Tage: steht nicht mehr unter „Neu bei euch“.
        AvatarItem::create(['user_id' => $tim->id, 'item' => 'run.shoes.glut', 'source' => 'buy', 'price_paid' => 300])
            ->forceFill(['created_at' => now()->subDays(10)])->save();

        $this->actingAs($jan)->get(route('friends.crews.show', $crew))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('avatars.figures.'.$lena->id)
                ->has('avatars.figures.'.$jan->id)
                ->where('avatars.hint.left', 4)
                ->has('avatars.news', 2)
                ->where('avatars.news', fn ($news) => collect($news)->pluck('first')->sort()->values()->all() === ['Du', 'Lena']));

        $news = app(AvatarShowcase::class)->news([$lena->id => 'Lena', $jan->id => 'Jan'], $jan->id);
        $texts = collect($news)->pluck('text')->implode(' | ');
        $this->assertStringContainsString('hat sich die Schuhe „', $texts);
        $this->assertStringContainsString('hast die Schuhe „', $texts);
        $this->assertStringContainsString('auf Amateur verbessert', $texts);

        // Höchstens zwei Zeilen je Person.
        foreach (['run.socks.kompression', 'run.glasses.spiegel', 'run.jersey.lime'] as $key) {
            AvatarItem::create(['user_id' => $jan->id, 'item' => $key, 'source' => 'buy', 'price_paid' => 10]);
        }
        $per = collect(app(AvatarShowcase::class)->news([$lena->id => 'Lena', $jan->id => 'Jan'], $jan->id))->countBy('user_id');
        $this->assertSame(2, $per[$jan->id]);
        $this->assertSame(1, $per[$lena->id]);

        $this->actingAs($lena)->get(route('friends.crews.show', $crew))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('avatars', null));
    }
}
