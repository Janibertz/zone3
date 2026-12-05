<?php

namespace Tests\Feature;

use App\Models\MemoryEntry;
use App\Models\User;
use App\Services\Coach\CoachMemory;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Übernommene Antworten auf Rückfragen nach einem Lauf laufen nach zwei
 * Wochen aus, wie neue (Jan, 05.12.2026). Feste Gegenwart: die Frist zählt
 * ab dem Tag der Antwort.
 */
class ImportedReviewAnswersExpireTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-05 19:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        CarbonImmutable::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_05_070000_expire_imported_review_answers.php'))->up();
    }

    private function entry(User $user, string $text, string $stamp, array $extra = []): int
    {
        return DB::table('coach_memories')->insertGetId($extra + [
            'user_id' => $user->id, 'kind' => 'alt', 'text' => $text, 'source' => 'alt',
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
    }

    private function answer(User $user, string $stamp): int
    {
        return $this->entry($user, 'Rückmeldung zu "Wie fühlten sich die Beine an?" (Lockerer Lauf, 21.08.2026): Müde', $stamp);
    }

    public function test_an_old_answer_no_longer_counts(): void
    {
        $user = User::factory()->create();
        $id   = $this->answer($user, '2026-08-21 12:00:00');

        $this->migrate();

        $this->assertSame('2026-09-04', MemoryEntry::find($id)->valid_until->toDateString());
        $this->assertSame([], CoachMemory::active($user)->pluck('id')->all());
        $this->assertSame('', trim(CoachMemory::forPrompts($user)));
    }

    /** Eine Antwort von vor zehn Tagen gilt noch vier Tage, wie eine neue. */
    public function test_a_recent_answer_keeps_its_two_weeks(): void
    {
        $user = User::factory()->create();
        $id   = $this->answer($user, '2026-11-25 12:00:00');

        $this->migrate();

        $this->assertSame('2026-12-09', MemoryEntry::find($id)->valid_until->toDateString());
        $this->assertSame([$id], CoachMemory::active($user)->pluck('id')->all());
    }

    public function test_other_imported_entries_stay_for_good(): void
    {
        $user = User::factory()->create();
        $id   = $this->entry($user, 'Dienstags Laufclub', '2026-08-21 12:00:00');
        $mid  = $this->entry($user, 'Meine Rückmeldung zu "Tempo" war gut', '2026-08-21 12:00:00');

        $this->migrate();

        $this->assertNull(MemoryEntry::find($id)->valid_until);
        $this->assertNull(MemoryEntry::find($mid)->valid_until);
        $this->assertCount(2, CoachMemory::active($user)->get());
    }

    /** Neue Antworten (seit 01.12.2026) tragen ihre Frist schon; sie bleibt. */
    public function test_answers_with_their_own_date_are_untouched(): void
    {
        $user = User::factory()->create();
        $id   = $this->entry($user, 'Rückmeldung zu "Wie war es?" (Tempo, 03.12.2026): Gut', '2026-12-03 12:00:00', [
            'kind' => 'voruebergehend', 'source' => 'review', 'valid_until' => '2026-12-17',
        ]);

        $this->migrate();

        $this->assertSame('2026-12-17', MemoryEntry::find($id)->valid_until->toDateString());
    }

    /** Das nächtliche Aufräumen löscht die ausgelaufenen nach 30 Tagen. */
    public function test_pruning_removes_the_expired_ones_later(): void
    {
        $user = User::factory()->create();
        $old  = $this->answer($user, '2026-08-21 12:00:00');
        $new  = $this->answer($user, '2026-11-20 12:00:00');

        $this->migrate();
        CoachMemory::prune();

        $this->assertNull(MemoryEntry::find($old), 'Seit September abgelaufen, also länger als 30 Tage');
        $this->assertNotNull(MemoryEntry::find($new), 'Am 04.12. abgelaufen, bleibt noch 30 Tage zum Nachsehen');
    }
}
