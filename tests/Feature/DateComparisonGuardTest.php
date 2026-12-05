<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Datumsspalten vergleicht man mit `whereDate` (Befund B20, 04.12.2026).
 *
 * MySQL legt in einer `date`-Spalte `2026-08-27` ab, SQLite (die Tests)
 * `2026-08-27 00:00:00`. Ein `where('planned_date', '<=', '2026-08-27')`
 * stimmt deshalb in der Produktion und lässt unter Test genau diesen Tag
 * heraus; bei `>` kommt er fälschlich dazu. Der Review-Job zählte so unter
 * Test die Einheit des Tages nicht mit — ein Test, der das prüfen wollte,
 * hätte etwas anderes gemessen als die Produktion.
 *
 * `>=` und `<` sind in beiden Datenbanken gleich und bleiben erlaubt.
 */
class DateComparisonGuardTest extends TestCase
{
    /** Spalten vom Typ `date`, die mit einem Tag als Text verglichen werden. */
    private const COLUMNS = ['planned_date', 'event_date', 'date', 'week_start', 'plan_start_date'];

    public function test_date_columns_are_not_compared_as_text_where_the_databases_differ(): void
    {
        $columns = implode('|', self::COLUMNS);
        $pattern = "/(?<!Date)\\(\\s*'(?:[a-z_]+\\.)?(?:{$columns})'\\s*,\\s*'(?:<=|>)'\\s*,[^;]*?(?:toDateString\\(\\)|format\\('Y-m-d'\\))/";
        $hits    = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        $paths = array_merge(
            array_map(fn ($f) => $f->getPathname(), iterator_to_array($files, false)),
            glob(base_path('routes/*.php')),
        );

        foreach ($paths as $path) {
            if (! str_ends_with($path, '.php')) {
                continue;
            }
            foreach (file($path) as $number => $line) {
                if (preg_match('/\b(?:where|orWhere|having)\(/', $line) && preg_match($pattern, $line)) {
                    $hits[] = str_replace(base_path() . '/', '', $path) . ':' . ($number + 1);
                }
            }
        }

        $this->assertSame([], $hits, "Datumsspalte als Text verglichen (<= oder >) — whereDate() benutzen:\n" . implode("\n", $hits));
    }

    /**
     * `whereIn('planned_date', ['2026-12-06'])` trifft unter SQLite nichts.
     * `RegeneratePlanJob` löschte so die neu zu schreibenden Tage: in der
     * Produktion richtig, unter Test blieb die alte Einheit neben der neuen
     * stehen (05.12.2026).
     */
    public function test_date_columns_are_not_matched_against_a_list_of_days(): void
    {
        $columns = implode('|', self::COLUMNS);
        $pattern = "/\\bwhere(?:Not)?In\\(\\s*'(?:[a-z_]+\\.)?(?:{$columns})'/";
        $hits    = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match($pattern, $line)) {
                    $hits[] = str_replace(base_path() . '/', '', $file->getPathname()) . ':' . ($number + 1);
                }
            }
        }

        $this->assertSame([], $hits, "Datumsspalte mit whereIn verglichen — DATE(spalte) oder whereDate() benutzen:\n" . implode("\n", $hits));
    }
}
