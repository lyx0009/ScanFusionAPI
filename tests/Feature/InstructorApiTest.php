<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstructorApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_and_list_instructors_with_multiple_departments(): void
    {
        Sanctum::actingAs($this->createUser());
        $departmentOne = $this->createDepartment();
        $departmentTwo = $this->createDepartment();

        $created = $this->postJson('/api/admin/instructors', [
            'first_name' => 'Jordan',
            'middle_name' => null,
            'last_name' => 'Instructor',
            'email' => 'jordan.instructor@example.test',
            'phone' => '09123456789',
            'department_ids' => [$departmentOne->id, $departmentTwo->id],
            'role' => 'superadmin',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'instructor')
            ->assertJsonCount(2, 'data.departments')
            ->assertJsonMissingPath('data.password');

        $instructorId = $created->json('data.id');

        $this->assertDatabaseHas('users', [
            'id' => $instructorId,
            'email' => 'jordan.instructor@example.test',
            'role' => 'instructor',
            'status' => 'active',
            'password' => null,
        ]);
        $this->assertDatabaseHas('instructor_departments', [
            'instructor_id' => $instructorId,
            'department_id' => $departmentOne->id,
        ]);
        $this->assertDatabaseHas('instructor_departments', [
            'instructor_id' => $instructorId,
            'department_id' => $departmentTwo->id,
        ]);

        $this->getJson('/api/admin/instructors')
            ->assertOk()
            ->assertJsonPath('data.0.id', $instructorId)
            ->assertJsonCount(2, 'data.0.departments');
    }

    public function test_superadmin_can_replace_departments_and_deactivate_instructor(): void
    {
        Sanctum::actingAs($this->createUser());
        $oldDepartment = $this->createDepartment();
        $newDepartment = $this->createDepartment();
        $instructor = $this->createUser(role: 'instructor');
        $instructor->departments()->sync([$oldDepartment->id]);

        $this->patchJson("/api/admin/instructors/{$instructor->id}", [
            'department_ids' => [$newDepartment->id],
        ])->assertOk()
            ->assertJsonPath('data.departments.0.id', $newDepartment->id);

        $this->assertDatabaseMissing('instructor_departments', [
            'instructor_id' => $instructor->id,
            'department_id' => $oldDepartment->id,
        ]);
        $this->assertDatabaseHas('instructor_departments', [
            'instructor_id' => $instructor->id,
            'department_id' => $newDepartment->id,
        ]);

        $this->deleteJson("/api/admin/instructors/{$instructor->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Instructor account deactivated.');

        $this->assertDatabaseHas('users', [
            'id' => $instructor->id,
            'status' => 'inactive',
        ]);
    }

    public function test_superadmin_can_assign_an_instructor_password(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        $created = $this->postJson('/api/admin/instructors', [
            'first_name' => 'Jordan',
            'last_name' => 'Instructor',
            'email' => 'password.instructor@example.test',
            'department_ids' => [$department->id],
            'password' => 'InstructorPassword2026!',
        ])->assertCreated()
            ->assertJsonMissingPath('data.password');

        $instructor = User::findOrFail($created->json('data.id'));
        $this->assertTrue(
            Hash::check('InstructorPassword2026!', $instructor->password),
        );

        $this->patchJson("/api/admin/instructors/{$instructor->id}", [
            'password' => 'UpdatedInstructorPassword2026!',
        ])->assertOk()
            ->assertJsonMissingPath('data.password');

        $this->assertTrue(
            Hash::check(
                'UpdatedInstructorPassword2026!',
                $instructor->fresh()->password,
            ),
        );
    }

    public function test_instructor_requires_at_least_one_valid_department(): void
    {
        Sanctum::actingAs($this->createUser());

        $this->postJson('/api/admin/instructors', [
            'first_name' => 'Jordan',
            'last_name' => 'Instructor',
            'email' => 'jordan.instructor@example.test',
            'department_ids' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('department_ids');
    }

    public function test_only_superadmins_can_access_instructor_routes(): void
    {
        $this->getJson('/api/admin/instructors')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/instructors')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createUser(string $role = 'superadmin'): User
    {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        $user->password = $role === 'superadmin'
            ? Hash::make('StrongTestPassword123!')
            : null;
        $user->role = $role;
        $user->status = 'active';
        $user->save();

        return $user;
    }
}
