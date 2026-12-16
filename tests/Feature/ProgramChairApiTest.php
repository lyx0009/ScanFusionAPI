<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramChairApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_and_list_program_chairs(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        $created = $this->postJson('/api/admin/program-chairs', [
            'first_name' => 'Taylor',
            'last_name' => 'Chair',
            'email' => 'taylor.chair@example.test',
            'department_id' => $department->id,
            'role' => 'superadmin',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'program_chair')
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonMissingPath('data.password');

        $this->assertDatabaseHas('users', [
            'id' => $created->json('data.id'),
            'role' => 'program_chair',
            'department_id' => $department->id,
            'password' => null,
        ]);

        $this->getJson('/api/admin/program-chairs')
            ->assertOk()
            ->assertJsonPath('data.0.email', 'taylor.chair@example.test');
    }

    public function test_program_chair_can_be_updated_and_deactivated(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();
        $programChair = $this->createUser(
            role: 'program_chair',
            departmentId: $department->id,
        );

        $this->patchJson("/api/admin/program-chairs/{$programChair->id}", [
            'status' => 'inactive',
        ])->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->deleteJson("/api/admin/program-chairs/{$programChair->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Program Chair account deactivated.');

        $this->assertDatabaseHas('users', [
            'id' => $programChair->id,
            'status' => 'inactive',
        ]);
    }

    public function test_superadmin_can_assign_a_password_when_creating_or_updating_a_program_chair(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        $created = $this->postJson('/api/admin/program-chairs', [
            'first_name' => 'Taylor',
            'last_name' => 'Chair',
            'email' => 'password.chair@example.test',
            'department_id' => $department->id,
            'password' => 'ChairPassword2026!',
        ])->assertCreated()
            ->assertJsonMissingPath('data.password');

        $chair = User::findOrFail($created->json('data.id'));
        $this->assertTrue(Hash::check('ChairPassword2026!', $chair->password));

        $this->patchJson("/api/admin/program-chairs/{$chair->id}", [
            'password' => 'UpdatedChairPassword2026!',
        ])->assertOk()
            ->assertJsonMissingPath('data.password');

        $this->assertTrue(
            Hash::check(
                'UpdatedChairPassword2026!',
                $chair->fresh()->password,
            ),
        );
    }

    public function test_only_superadmins_can_access_program_chair_routes(): void
    {
        $this->getJson('/api/admin/program-chairs')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/program-chairs')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createUser(
        string $role = 'superadmin',
        ?int $departmentId = null,
    ): User {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        if ($role !== 'program_chair') {
            $user->password = Hash::make('StrongTestPassword123!');
        }
        $user->role = $role;
        $user->status = 'active';
        $user->department_id = $departmentId;
        $user->save();

        return $user;
    }
}
