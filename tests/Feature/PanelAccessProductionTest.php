<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** With APP_ENV=production Filament only lets in users who pass canAccessPanel(). */
class PanelAccessProductionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'production']);
    }

    private function user(string $role, bool $active = true): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => $active]);
    }

    public function test_each_role_reaches_its_own_panel_in_production(): void
    {
        foreach (['admin' => '/admin', 'tutor' => '/tutor', 'facilitator' => '/facilitator', 'tagdev' => '/tagdev'] as $role => $url) {
            $this->actingAs($this->user($role))->get($url)->assertSuccessful();
        }
    }

    public function test_other_roles_and_inactive_users_are_refused(): void
    {
        $this->actingAs($this->user('tutor'))->get('/admin')->assertForbidden();
        $this->actingAs($this->user('student'))->get('/admin')->assertForbidden();
        $this->actingAs($this->user('admin', active: false))->get('/admin')->assertForbidden();
    }
}
