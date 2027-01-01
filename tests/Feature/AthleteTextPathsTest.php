<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Seit 05.12.2026 gibt es für den Athleten kein „Profil → Verbindungen“ mehr:
 * Uhren und Apps stehen unter Ich → Geräte & Apps, Telegram und Kalender unter
 * Ich → Einstellungen, das Konto unter Ich → Einstellungen → Konto. FAQ,
 * Coach, Datenschutz, AGB und Bot nannten noch den alten Weg (01.01.2027).
 */
class AthleteTextPathsTest extends TestCase
{
    private const FILES = [
        'app/Services/Content/Faq.php',
        'app/Services/Coach/ZoneFacts.php',
        'app/Http/Controllers/TelegramWebhookController.php',
        'app/Http/Controllers/TrainingSessionController.php',
        'resources/js/Pages/Privacy.vue',
        'resources/js/Pages/Terms.vue',
        'resources/js/Components/UI/GarminSendSheet.vue',
    ];

    private const OLD = ['Profil → Verbindungen', 'Profil → Konto', 'im Profil unter', 'unter „Verbindungen“'];

    public function test_athlete_texts_name_the_current_way(): void
    {
        foreach (self::FILES as $file) {
            $text = file_get_contents(base_path($file));
            foreach (self::OLD as $old) {
                $this->assertStringNotContainsString($old, $text, "{$file} nennt noch „{$old}“");
            }
        }
    }

    public function test_the_faq_names_devices_and_apps(): void
    {
        $text = file_get_contents(base_path('app/Services/Content/Faq.php'));

        $this->assertStringContainsString('Ich → Geräte & Apps', $text);
        $this->assertStringNotContainsString('/profile?section=connections', $text);
    }
}
