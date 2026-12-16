<?php

namespace Tests\Feature;

use App\Models\Department;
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

    public function test_active_student_can_log_in(): void
    {
        $user = $this->createUser(role: 'student');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'StrongTestPassword123!',
        ])->assertOk()
            ->assertJsonPath('user.role', 'student')
            ->assertJsonMissingPath('user.password');
    }

    public function test_active_program_chair_and_instructor_can_log_in(): void
    {
        $department = Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);

        foreach ([
            ['role' => 'program_chair', 'department_id' => $department->id],
            ['role' => 'instructor', 'department_id' => null],
        ] as $account) {
            $user = $this->createUser(
                role: $account['role'],
                departmentId: $account['department_id'],
            );

            $this->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'StrongTestPassword123!',
            ])->assertOk()
                ->assertJsonPath('user.role', $account['role'])
                ->assertJsonMissingPath('user.password');
        }
    }

    public function test_user_without_a_password_cannot_log_in(): void
    {
        $user = $this->createUser(role: 'student');
        $user->password = null;
        $user->save();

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
        ?int $departmentId = null,
    ): User {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        $user->password = Hash::make('StrongTestPassword123!');
        $user->role = $role;
        $user->status = $status;
        $user->department_id = $departmentId;
        $user->save();

        return $user;
    }
}
