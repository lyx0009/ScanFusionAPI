<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DepartmentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_list_show_and_update_departments(): void
    {
        Sanctum::actingAs($this->createUser());

        $created = $this->postJson('/api/admin/departments', [
            'department_code' => ' it ',
            'department_name' => 'Information Technology',
        ])->assertCreated()
            ->assertJsonPath('data.department_code', 'IT');

        $departmentId = $created->json('data.id');

        $this->getJson('/api/admin/departments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $departmentId);

        $this->getJson("/api/admin/departments/{$departmentId}")
            ->assertOk()
            ->assertJsonPath('data.department_name', 'Information Technology');

        $this->patchJson("/api/admin/departments/{$departmentId}", [
            'department_name' => 'School of Information Technology',
        ])->assertOk()
            ->assertJsonPath('data.department_name', 'School of Information Technology');
    }

    public function test_department_code_must_be_unique(): void
    {
        Sanctum::actingAs($this->createUser());

        Department::create([
            'department_code' => 'IT',
            'department_name' => 'Information Technology',
        ]);

        $this->postJson('/api/admin/departments', [
            'department_code' => 'it',
            'department_name' => 'Another Department',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('department_code');
    }

    public function test_only_authenticated_superadmins_can_access_department_routes(): void
    {
        $this->getJson('/api/admin/departments')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/departments')->assertForbidden();
    }

    private function createUser(string $role = 'superadmin'): User
    {
        $user = new User();
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        $user->password = Hash::make('StrongTestPassword123!');
        $user->role = $role;
        $user->status = 'active';
        $user->save();

        return $user;
    }
}