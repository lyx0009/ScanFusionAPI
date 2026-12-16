<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_and_list_students(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();
        $this->createSectionConfiguration($department, '1st Year', 'A,B');
        $defaultSchoolYear = $this->defaultSchoolYear();

        $created = $this->postJson('/api/admin/students', [
            'student_id' => '2026400001',
            'first_name' => 'Taylor',
            'middle_name' => null,
            'last_name' => 'Student',
            'email' => 'taylor.student@example.test',
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'a',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'student')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.section', 'A')
            ->assertJsonPath('data.school_year', $defaultSchoolYear)
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonMissingPath('data.password');

        $studentId = $created->json('data.id');

        $this->assertDatabaseHas('users', [
            'id' => $studentId,
            'student_id' => '2026400001',
            'role' => 'student',
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'A',
            'school_year' => $defaultSchoolYear,
            'password' => null,
        ]);

        $this->getJson('/api/admin/students')
            ->assertOk()
            ->assertJsonPath('data.0.id', $studentId)
            ->assertJsonPath('data.0.email', 'taylor.student@example.test');
    }

    public function test_student_creation_uses_settings_school_year_not_client_value(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();
        $this->createSectionConfiguration($department, '1st Year', 'A');
        $defaultSchoolYear = $this->defaultSchoolYear();

        $created = $this->postJson('/api/admin/students', [
            'student_id' => '2026400004',
            'first_name' => 'Jordan',
            'last_name' => 'Student',
            'email' => 'jordan.student@example.test',
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'A',
            'school_year' => '2099-2100',
        ])->assertCreated();

        $this->assertDatabaseHas('users', [
            'id' => $created->json('data.id'),
            'school_year' => $defaultSchoolYear,
        ]);
    }

    public function test_superadmin_can_assign_a_student_password(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();
        $this->createSectionConfiguration($department, '1st Year', 'A');

        $created = $this->postJson('/api/admin/students', [
            'student_id' => '2026400011',
            'first_name' => 'Taylor',
            'last_name' => 'Student',
            'email' => 'password.student@example.test',
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'A',
            'password' => 'StudentPassword2026!',
        ])->assertCreated()
            ->assertJsonMissingPath('data.password');

        $student = User::findOrFail($created->json('data.id'));
        $this->assertTrue(
            Hash::check('StudentPassword2026!', $student->password),
        );

        $this->patchJson("/api/admin/students/{$student->id}", [
            'password' => 'UpdatedStudentPassword2026!',
        ])->assertOk()
            ->assertJsonMissingPath('data.password');

        $this->assertTrue(
            Hash::check(
                'UpdatedStudentPassword2026!',
                $student->fresh()->password,
            ),
        );
    }

    public function test_student_section_must_match_department_and_year_configuration(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();
        $this->createSectionConfiguration($department, '1st Year', 'A');

        $this->postJson('/api/admin/students', [
            'student_id' => '2026400002',
            'first_name' => 'Taylor',
            'last_name' => 'Student',
            'email' => 'another.student@example.test',
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'B',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('section');
    }

    public function test_superadmin_can_update_and_deactivate_a_student(): void
    {
        Sanctum::actingAs($this->createUser());
        $oldDepartment = $this->createDepartment();
        $newDepartment = $this->createDepartment();
        $this->createSectionConfiguration($oldDepartment, '1st Year', 'A');
        $this->createSectionConfiguration($newDepartment, '2nd Year', 'B');
        $student = $this->createStudent($oldDepartment, '1st Year', 'A');

        $this->patchJson("/api/admin/students/{$student->id}", [
            'department_id' => $newDepartment->id,
            'year_level' => '2nd Year',
            'section' => 'b',
            'status' => 'inactive',
        ])->assertOk()
            ->assertJsonPath('data.department.id', $newDepartment->id)
            ->assertJsonPath('data.year_level', '2nd Year')
            ->assertJsonPath('data.section', 'B')
            ->assertJsonPath('data.status', 'inactive');

        $this->deleteJson("/api/admin/students/{$student->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Student account deactivated.');

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'status' => 'inactive',
            'school_year' => $this->defaultSchoolYear(),
        ]);
    }

    public function test_only_superadmins_can_access_student_routes(): void
    {
        $this->getJson('/api/admin/students')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'instructor'));

        $this->getJson('/api/admin/students')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createSectionConfiguration(
        Department $department,
        string $yearLevel,
        string $sections,
    ): DepartmentSection {
        return DepartmentSection::create([
            'department_id' => $department->id,
            'year_level' => $yearLevel,
            'sections' => $sections,
        ]);
    }

    private function createStudent(
        Department $department,
        string $yearLevel,
        string $section,
    ): User {
        $student = new User;
        $student->student_id = '2026400003';
        $student->first_name = 'Test';
        $student->last_name = 'Student';
        $student->email = fake()->unique()->safeEmail();
        $student->password = null;
        $student->role = 'student';
        $student->status = 'active';
        $student->department_id = $department->id;
        $student->year_level = $yearLevel;
        $student->section = $section;
        $student->school_year = $this->defaultSchoolYear();
        $student->save();

        return $student;
    }

    private function defaultSchoolYear(): string
    {
        $schoolYear = DB::table('settings')
            ->where('setting_key', 'default_school_year')
            ->value('setting_value');

        self::assertIsString($schoolYear);

        return $schoolYear;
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
