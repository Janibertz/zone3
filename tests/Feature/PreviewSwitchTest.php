<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Vorschau je Konto (Jan, 23.12.2026): sichtbare Umbauten stehen zuerst nur
 * für Konten, die ein Admin dafür einschaltet.
 */
class PreviewSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_nobody_sees_the_preview_by_default(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->assertFalse($user->fresh()->seesPreview());

        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.preview', false));
    }

    public function test_an_admin_switches_the_preview_on_and_off(): void
    {
        $admin  = User::factory()->onboarded()->create(['is_admin' => true]);
        $target = User::factory()->onboarded()->create();

        $this->actingAs($admin)->patch(route('admin.users.toggle-preview', $target->id))->assertRedirect();
        $this->assertTrue($target->fresh()->seesPreview());

        $this->actingAs($target->fresh())->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.preview', true));

        $this->actingAs($admin)->patch(route('admin.users.toggle-preview', $target->id))->assertRedirect();
        $this->assertFalse($target->fresh()->seesPreview());
    }

    public function test_an_athlete_cannot_switch_it_on_for_themselves(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->actingAs($user)->patch(route('admin.users.toggle-preview', $user->id))->assertForbidden();

        $this->assertFalse($user->fresh()->seesPreview());
    }

    public function test_a_waitlisted_or_deactivated_account_sees_no_preview(): void
    {
        $waiting = User::factory()->onboarded()->create(['preview_enabled' => true, 'waitlisted_at' => now()]);
        $off     = User::factory()->onboarded()->create(['preview_enabled' => true, 'is_active' => false]);

        $this->assertFalse($waiting->seesPreview());
        $this->assertFalse($off->seesPreview());
    }
}
