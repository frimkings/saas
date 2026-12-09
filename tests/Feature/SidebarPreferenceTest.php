<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// The side menu shrunk to icons: kept per person, and a one-time hint only for people who know their way round.
class SidebarPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private function owner(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($user);

        return $user;
    }

    public function test_the_menu_opens_full_and_stays_the_way_the_person_leaves_it(): void
    {
        $user = $this->owner();
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('appSidebar(false', false)->assertSee('data-tour="nav-toggle"', false);

        $this->postJson(route('sidebar.preference'), ['collapsed' => true])->assertNoContent();
        $this->assertTrue($user->fresh()->sidebar_collapsed);
        $this->assertNotNull($user->fresh()->sidebar_hint_seen_at);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('appSidebar(true', false)->assertSee('nav-mini', false);

        $this->postJson(route('sidebar.preference'), ['collapsed' => false])->assertNoContent();
        $this->assertFalse($user->fresh()->sidebar_collapsed);
        $this->postJson(route('sidebar.preference'), ['collapsed' => 'sideways'])->assertStatus(422);
    }

    public function test_new_staff_get_no_hint_people_who_know_their_way_round_get_it_once(): void
    {
        $new = $this->owner();
        $this->assertFalse($new->sidebarHintDue());

        // 50 sign-ins is enough, however new the account.
        foreach (range(1, 50) as $i) LoginLog::withoutGlobalScopes()->forceCreate(['user_id' => $new->id, 'login_at' => now()]);
        $this->assertTrue($new->fresh()->sidebarHintDue());

        $settled = $this->owner(['created_at' => now()->subDays(15)]);
        $this->assertTrue($settled->sidebarHintDue());
        $this->get(route('admin.dashboard'))->assertSee('appSidebar(false, true)', false);

        // "Keep full menu": the hint never comes back, and the menu stays full.
        $this->postJson(route('sidebar.preference'), ['hint' => 'seen'])->assertNoContent();
        $this->assertFalse($settled->fresh()->sidebarHintDue());
        $this->assertFalse($settled->fresh()->sidebar_collapsed);
        $this->get(route('admin.dashboard'))->assertSee('appSidebar(false, false)', false);
    }
}
