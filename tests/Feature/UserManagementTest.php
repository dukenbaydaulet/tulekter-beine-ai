<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_users_and_changes_their_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin']);
        $client = User::factory()->create(['role' => 'user', 'name' => 'Client']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Class'])->assertRedirect();
        DB::table('project_user')->insert(['project_id' => 1, 'user_id' => $client->id]);

        $this->get('/users')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Users')
            ->where('me', $admin->id)
            ->where('users.0.name', 'Admin')
            ->where('users.1.role', 'user')
            ->where('users.1.projects.0.name', 'Class'));

        $this->post('/users/'.$client->id.'/role', ['role' => 'admin'])->assertSessionHasNoErrors();
        $this->assertSame('admin', $client->fresh()->role);
        $this->post('/users/'.$client->id.'/role', ['role' => 'user'])->assertSessionHasNoErrors();
        $this->assertSame('user', $client->fresh()->role);

        $this->post('/users/'.$client->id.'/role', ['role' => 'owner'])->assertSessionHasErrors('role');
        $this->post('/users/'.$admin->id.'/role', ['role' => 'user'])->assertSessionHasErrors('role');
        $this->assertSame('admin', $admin->fresh()->role);
    }

    public function test_only_admins_manage_users(): void
    {
        $client = User::factory()->create(['role' => 'user']);
        $this->actingAs($client)->get('/users')->assertForbidden();
        $this->post('/users/'.$client->id.'/role', ['role' => 'admin'])->assertForbidden();
        $this->assertSame('user', $client->fresh()->role);
    }
}
