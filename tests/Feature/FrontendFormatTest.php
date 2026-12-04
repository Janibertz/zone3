<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Zahlen im Frontend kommen aus einer Stelle (04.12.2026, Paket 2 der
 * Plattform-Analyse, B7 und B8).
 *
 * Fünf Seiten hatten je einen eigenen Tempo-Formatierer, der die Minute
 * abschnitt und die Sekunde für sich rundete: 359,6 s/km wurden „5:60“.
 * Was die Formatierer in `useFormat.js` ausgeben, prüft
 * `scripts/check-format.mjs` (läuft in der CI); hier steht, dass niemand
 * wieder einen eigenen baut.
 */
class FrontendFormatTest extends TestCase
{
    public function test_no_page_rounds_minutes_and_seconds_separately(): void
    {
        $patterns = [
            // Math.round(sec % 60) neben Math.floor(sec / 60)
            '/Math\.round\([^;\n]*%\s*60\s*\)/',
            // Math.round((minutes - m) * 60)
            '/Math\.round\(\(\s*\w+\s*-\s*\w+\s*\)\s*\*\s*60\s*\)/',
            // Math.round((h % 1) * 60)
            '/Math\.round\(\([^;\n]*%\s*1\s*\)\s*\*\s*60\s*\)/',
        ];

        $found = [];
        foreach ((new Finder)->files()->in(resource_path('js'))->name(['*.vue', '*.js']) as $file) {
            $path = Str::after($file->getRealPath(), base_path() . '/');
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $file->getContents())) {
                    $found[] = $path;
                }
            }
        }

        $this->assertSame([], array_values(array_unique($found)),
            'Diese Dateien runden Minute und Sekunde getrennt („5:60“) — pace(), paceFromMinutes(), paceFromSpeed() oder hoursFromDecimal() aus useFormat.js benutzen.');
    }

    public function test_the_formatters_are_checked_in_ci(): void
    {
        $this->assertFileExists(base_path('scripts/check-format.mjs'));
        $this->assertStringContainsString('node scripts/check-format.mjs', file_get_contents(base_path('.github/workflows/ci.yml')));
    }

    public function test_the_plan_page_sums_a_week_in_one_place(): void
    {
        // Wochenkopf (Plan.vue) und Wochenbalken (PlanWeeksOverview.vue)
        // zählten je selbst: der Kopf die gelaufene Strecke erledigter
        // Einheiten als „geplant“ und ohne die Einheiten ohne Plan.
        $page = file_get_contents(resource_path('js/Pages/Events/Plan.vue'));
        $bars = file_get_contents(resource_path('js/Components/Plan/PlanWeeksOverview.vue'));

        $this->assertStringContainsString('plannedRunKm(', $page);
        $this->assertStringContainsString('plannedRunKm(', $bars);
        $this->assertStringContainsString('props.week', $page);
        $this->assertStringContainsString('props.week', $bars);
        // Die alte Summe über distance_km als „geplant“.
        $this->assertStringNotContainsString("const planned = all.reduce((t, s) => t + (s.distance_km || 0), 0)", $page);
    }
}
