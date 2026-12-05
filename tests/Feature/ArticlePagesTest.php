<?php

namespace Tests\Feature;

use App\Services\Content\Articles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ratgeber und Blog: öffentliche Blade-Seiten aus Markdown-Dateien.
 */
class ArticlePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_lists_and_the_first_articles_are_public(): void
    {
        $this->get('/ratgeber')->assertOk()->assertSee('Laufen im Winter');
        $this->get('/blog')->assertOk()->assertSee('Neu in Zone3');
        $this->get('/ratgeber/laufen-im-winter')->assertOk()
            ->assertSee('Zwiebelprinzip')
            ->assertSee('application/ld+json', false)
            ->assertSee('ref=ratgeber', false);
        $this->get('/ratgeber/gibt-es-nicht')->assertNotFound();
    }

    public function test_the_sitemap_lists_every_article(): void
    {
        $this->get('/sitemap.xml')->assertOk()
            ->assertHeader('Content-Type', 'application/xml')
            ->assertSee(route('articles.show', ['kind' => 'ratgeber', 'slug' => 'laufen-im-winter']), false);
    }

    public function test_front_matter_is_read_and_html_is_stripped(): void
    {
        $a = Articles::parse('ratgeber', 'probe', "---\ntitle: Titel: mit Doppelpunkt\ndate: 2026-11-01\n---\n## Kopf\n\n<script>x</script>Text");

        $this->assertSame('Titel: mit Doppelpunkt', $a['title']);
        $this->assertStringContainsString('<h2>Kopf</h2>', $a['html']);
        $this->assertStringNotContainsString('<script>', $a['html']);
    }

    public function test_the_faq_is_public_with_structured_data_and_in_the_sitemap(): void
    {
        $this->get('/faq')->assertOk()
            ->assertSee('Häufige Fragen')
            ->assertSee('Was kostet Zone3?')
            ->assertSee('"@type":"FAQPage"', false)
            ->assertDontSee('Strava')
            ->assertDontSee('WHOOP');
        $this->get('/sitemap.xml')->assertSee(route('faq'), false);
    }

    /** Spenden nur im Browser: in den Apps blendet das Layout die Frage aus. */
    public function test_the_donation_answer_is_marked_web_only(): void
    {
        $this->get('/faq')->assertOk()
            ->assertSee('https://ko-fi.com/zone3run', false)
            ->assertSee('data-web-only', false)
            ->assertSee('.native-app [data-web-only]', false);
    }

    public function test_a_waitlisted_account_can_read_the_faq(): void
    {
        $user = \App\Models\User::factory()->create(['waitlisted_at' => now()]);

        $this->actingAs($user)->get('/faq')->assertOk();
    }

    /**
     * In der App öffnet „Mehr“ die FAQ als ganze Seite, ohne Browserleiste.
     * Wer angemeldet ist, bekommt oben den Weg zurück statt „Mitmachen“.
     */
    public function test_a_signed_in_reader_gets_a_way_back_to_the_app(): void
    {
        $this->get('/faq')->assertOk()->assertSee('Mitmachen')->assertDontSee('Zur App');

        $user = \App\Models\User::factory()->create();

        foreach (['/faq', '/ratgeber', '/blog'] as $path) {
            $this->actingAs($user)->get($path)->assertOk()
                ->assertSee('Zur App')
                ->assertSee(route('dashboard'), false)
                ->assertDontSee('>Mitmachen<', false);
        }
    }
}
