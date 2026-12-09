<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SuperAdminAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_superadmin_can_log_in_and_access_admin_route(): void
    {
        $user = $this->createUser();

        $login = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'StrongTestPassword123!',
        ])->assertOk()
            ->assertJsonPath('user.role', 'superadmin')
            ->assertJsonMissingPath('user.password');

        $this->withToken($login->json('token'))
            ->getJson('/api/admin/me')
            ->assertOk()
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_non_superadmin_cannot_log_in(): void
    {
        $user = $this->createUser(role: 'student');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'StrongTestPassword123!',
        ])->assertUnauthorized();
    }

    public function test_inactive_superadmin_cannot_log_in(): void
    {
        $user = $this->createUser(status: 'inactive');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'StrongTestPassword123!',
        ])->assertUnauthorized();
    }

    public function test_admin_route_requires_authentication_and_superadmin_role(): void
    {
        $this->getJson('/api/admin/me')->assertUnauthorized();

        $student = $this->createUser(role: 'student');

        $this->withToken($student->createToken('test-token')->plainTextToken)
            ->getJson('/api/admin/me')
            ->assertForbidden();
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = $this->createUser();

        $login = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'StrongTestPassword123!',
        ])->assertOk();

        $token = $login->json('token');

        $this->withToken($token)
            ->postJson('/api/logout')
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    private function createUser(
        string $role = 'superadmin',
        string $status = 'active',
    ): User {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        $user->password = Hash::make('StrongTestPassword123!');
        $user->role = $role;
        $user->status = $status;
        $user->save();

        return $user;
    }
}
