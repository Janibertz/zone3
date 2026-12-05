<?php

namespace Tests\Feature;

use App\Models\MemoryEntry;
use App\Models\RunnerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Die aus dem alten Notizfeld übernommenen Gedächtnis-Einträge des ersten
 * Admin-Kontos gehen (Jan, 05.12.2026) — und nur die.
 */
class ImportedMemoryCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_05_060000_forget_first_admins_imported_memories.php'))->up();
    }

    private function imported(User $user, string $text, string $stamp = '2026-10-01 12:00:00'): int
    {
        return DB::table('coach_memories')->insertGetId([
            'user_id' => $user->id, 'kind' => 'alt', 'text' => $text, 'source' => 'alt',
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
    }

    private function admin(string $notes = ''): User
    {
        $user = User::factory()->create(['id' => 1, 'is_admin' => true]);
        $profile = new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id = $user->id;
        $profile->forceFill(['coach_notes' => $notes ?: null])->save();

        return $user;
    }

    public function test_the_imported_entries_of_the_first_admin_are_gone_with_their_lines(): void
    {
        $user = $this->admin("- [01.10.2026] Alter Satz eins\n- [02.10.2026] Alter Satz zwei\n- [05.12.2026] Neuer Satz");
        $this->imported($user, 'Alter Satz eins');
        $this->imported($user, 'Alter Satz zwei');
        $own = MemoryEntry::create(['user_id' => $user->id, 'kind' => 'vorliebe', 'text' => 'Neuer Satz', 'source' => 'athlet']);

        $this->migrate();

        $this->assertSame([$own->id], MemoryEntry::where('user_id', $user->id)->pluck('id')->all());
        $this->assertSame('- [05.12.2026] Neuer Satz', $user->runnerProfile->fresh()->coach_notes);
    }

    /** Was seit der Übernahme geändert wurde, hat jemand bewusst so hingeschrieben. */
    public function test_an_imported_entry_that_was_edited_stays(): void
    {
        $user = $this->admin();
        $id   = $this->imported($user, 'Bearbeitet');
        DB::table('coach_memories')->where('id', $id)->update(['updated_at' => '2026-12-05 18:00:00']);

        $this->migrate();

        $this->assertNotNull(MemoryEntry::find($id));
    }

    public function test_other_athletes_keep_their_imported_entries(): void
    {
        $this->admin();
        $other = User::factory()->create();
        $id    = $this->imported($other, 'Gehört jemand anderem');

        $this->migrate();

        $this->assertNotNull(MemoryEntry::find($id));
    }

    /** In einer Datenbank, in der Konto 1 kein Admin ist, passiert nichts. */
    public function test_an_account_that_is_no_admin_is_left_alone(): void
    {
        $user = User::factory()->create(['id' => 1, 'is_admin' => false]);
        $id   = $this->imported($user, 'Bleibt');

        $this->migrate();

        $this->assertNotNull(MemoryEntry::find($id));
    }

    public function test_the_diagnose_report_counts_old_answers_without_their_text(): void
    {
        config(['services.diagnose.token' => str_repeat('d', 40)]);
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->imported($a, 'Rückmeldung zu "Wie war es?" (Locker, 01.10.2026): Müde', now()->subDays(60)->toDateTimeString());
        $this->imported($a, 'Rückmeldung zu "Und heute?" (Tempo, 01.12.2026): Geheimwort', now()->subDays(4)->toDateTimeString());
        $this->imported($b, 'Dienstags Laufclub');

        $response = $this->withHeaders(['Authorization' => 'Bearer '.str_repeat('d', 40)])->getJson('/diagnose/system')->assertOk();

        $response->assertJsonPath('memory_old_answers.entries', 2)
            ->assertJsonPath('memory_old_answers.athletes', 1)
            ->assertJsonPath('memory_old_answers.older_than_14_days', 1);
        $this->assertStringNotContainsString('Geheimwort', $response->getContent());
    }
}
