<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminImpersonationController;
use App\Models\AccountDeletion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jede Löschung hinterlässt eine Zeile ohne Namen und Mail (Jan, 04.12.2026).
 */
class AccountDeletionLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_yourself_records_who_and_why_without_name(): void
    {
        $user = User::factory()->onboarded()->create(['name' => 'Clas Beispiel', 'signup_source' => 'instagram']);
        $id = $user->id;

        $this->actingAs($user)
            ->delete('/profile', ['password' => 'password', 'reason' => 'Zu wenig Zeit gerade.'])
            ->assertRedirect('/');

        $row = AccountDeletion::sole();
        $this->assertSame($id, $row->user_id);
        $this->assertSame(AccountDeletion::BY_SELF, $row->deleted_by);
        $this->assertNull($row->admin_id);
        $this->assertFalse($row->while_impersonating);
        $this->assertSame('instagram', $row->signup_source);
        $this->assertSame('Zu wenig Zeit gerade.', $row->reason);
        $this->assertSame($user->created_at->toDateString(), $row->registered_on->toDateString());

        $stored = json_encode($row->getAttributes());
        $this->assertStringNotContainsString('Clas', $stored);
        $this->assertStringNotContainsString($user->email, $stored);
    }

    public function test_the_reason_is_optional(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->actingAs($user)->delete('/profile', ['password' => 'password'])->assertRedirect('/');

        $this->assertNull(AccountDeletion::sole()->reason);
    }

    public function test_a_failed_attempt_records_nothing(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->actingAs($user)->delete('/profile', ['password' => 'falsch']);

        $this->assertSame(0, AccountDeletion::count());
        $this->assertNotNull($user->fresh());
    }

    public function test_an_admin_deletion_names_the_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->onboarded()->create();

        $this->actingAs($admin)->delete(route('admin.users.destroy', $user))->assertRedirect();

        $row = AccountDeletion::sole();
        $this->assertSame(AccountDeletion::BY_ADMIN, $row->deleted_by);
        $this->assertSame($admin->id, $row->admin_id);
    }

    public function test_deleting_during_impersonation_is_marked(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->onboarded()->create();

        $this->actingAs($user)
            ->withSession([AdminImpersonationController::SESSION_KEY => $admin->id])
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/');

        $row = AccountDeletion::sole();
        $this->assertSame(AccountDeletion::BY_SELF, $row->deleted_by);
        $this->assertTrue($row->while_impersonating);
        $this->assertSame($admin->id, $row->admin_id);
    }

    public function test_rejecting_from_the_waitlist_is_recorded(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create(['waitlisted_at' => now()]);

        $this->actingAs($admin)->delete(route('admin.waitlist.reject', $user));

        $row = AccountDeletion::sole();
        $this->assertSame(AccountDeletion::BY_WAITLIST, $row->deleted_by);
        $this->assertTrue($row->was_waitlisted);
    }

    public function test_any_other_path_is_still_recorded(): void
    {
        User::factory()->create()->delete();

        $this->assertSame(AccountDeletion::BY_OTHER, AccountDeletion::sole()->deleted_by);
    }

    public function test_the_admin_list_shows_deletions(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create()->delete();

        $this->actingAs($admin)->get(route('admin.users.index'))
            ->assertInertia(fn ($page) => $page->has('deletions', 1));
    }
}
