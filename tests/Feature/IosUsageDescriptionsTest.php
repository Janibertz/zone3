<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Ein Dateifeld für Bilder bietet in der iOS-App „Foto aufnehmen“ an.
 * Fehlt NSCameraUsageDescription, beendet iOS die App beim ersten Tipp
 * darauf (TestFlight 1.0.2 Build 42, 19.12.2026).
 */
class IosUsageDescriptionsTest extends TestCase
{
    public function test_image_pickers_have_camera_and_photo_texts(): void
    {
        $pages = collect(\Illuminate\Support\Facades\File::allFiles(resource_path('js')))
            ->filter(fn ($f) => preg_match('/type="file"[^>]*accept="[^"]*image/', $f->getContents()));
        $this->assertNotEmpty($pages, 'Kein Bild-Dateifeld gefunden — Test prüft nichts mehr.');

        $plist = file_get_contents(base_path('ios/App/App/Info.plist'));
        foreach (['NSCameraUsageDescription', 'NSPhotoLibraryUsageDescription'] as $key) {
            $this->assertMatchesRegularExpression("#<key>{$key}</key>\s*<string>[^<]{20,}</string>#", $plist, "{$key} fehlt in Info.plist");
        }
    }
}
