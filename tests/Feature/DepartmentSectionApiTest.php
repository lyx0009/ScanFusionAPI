<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DepartmentSectionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_and_list_section_configurations(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        $created = $this->postJson('/api/admin/department-sections', [
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'a, b, c',
        ])->assertCreated()
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonPath('data.year_level', '1st Year')
            ->assertJsonPath('data.sections', 'A,B,C');

        $this->assertDatabaseHas('department_sections', [
            'id' => $created->json('data.id'),
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'A,B,C',
        ]);

        $this->getJson('/api/admin/department-sections')
            ->assertOk()
            ->assertJsonPath('data.0.id', $created->json('data.id'))
            ->assertJsonPath('data.0.department.department_code', $department->department_code);
    }

    public function test_superadmin_can_update_and_delete_a_configuration(): void
    {
        Sanctum::actingAs($this->createUser());
        $configuration = DepartmentSection::create([
            'department_id' => $this->createDepartment()->id,
            'year_level' => '2nd Year',
            'sections' => 'A,B',
        ]);

        $this->patchJson(
            "/api/admin/department-sections/{$configuration->id}",
            ['sections' => 'b, c'],
        )->assertOk()
            ->assertJsonPath('data.sections', 'B,C');

        $this->assertDatabaseHas('department_sections', [
            'id' => $configuration->id,
            'sections' => 'B,C',
        ]);

        $this->deleteJson(
            "/api/admin/department-sections/{$configuration->id}",
        )->assertOk()
            ->assertJsonPath('message', 'Section configuration deleted.');

        $this->assertDatabaseMissing('department_sections', [
            'id' => $configuration->id,
        ]);
    }

    public function test_department_and_year_level_combination_must_be_unique(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        DepartmentSection::create([
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'A',
        ]);

        $this->postJson('/api/admin/department-sections', [
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'B',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_invalid_year_level_or_section_format_is_rejected(): void
    {
        Sanctum::actingAs($this->createUser());

        $this->postJson('/api/admin/department-sections', [
            'department_id' => $this->createDepartment()->id,
            'year_level' => 'Graduate Year',
            'sections' => 'A, B,',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['year_level', 'sections']);
    }

    public function test_only_superadmins_can_access_section_configuration_routes(): void
    {
        $this->getJson('/api/admin/department-sections')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/department-sections')->assertForbidden();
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