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

class ProgramChairStudentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_program_chair_can_list_only_own_department_students(): void
    {
        $ownDepartment = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($ownDepartment);
        $ownStudent = $this->createStudent($ownDepartment, '2026400001');
        $this->createStudent($otherDepartment, '2026400002');

        Sanctum::actingAs($chair);

        $this->getJson('/api/program-chair/students')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownStudent->id);
    }

    public function test_program_chair_can_create_student_in_own_department_using_default_school_year(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A');
        $defaultSchoolYear = $this->defaultSchoolYear();

        Sanctum::actingAs($chair);

        $created = $this->postJson('/api/program-chair/students', [
            'student_id' => '2026400003',
            'first_name' => 'Taylor',
            'last_name' => 'Student',
            'email' => 'taylor.student@example.test',
            'year_level' => '1st Year',
            'section' => 'a',
            'department_id' => 99999,
            'school_year' => '2099-2100',
        ])->assertCreated()
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonPath('data.school_year', $defaultSchoolYear)
            ->assertJsonPath('data.role', 'student')
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('users', [
            'id' => $created->json('data.id'),
            'department_id' => $department->id,
            'school_year' => $defaultSchoolYear,
            'password' => null,
        ]);
    }

    public function test_program_chair_cannot_assign_unconfigured_section(): void
    {
        $department = $this->createDepartment();
        Sanctum::actingAs($this->createProgramChair($department));
        $this->createSectionConfiguration($department, '1st Year', 'A');

        $this->postJson('/api/program-chair/students', [
            'student_id' => '2026400004',
            'first_name' => 'Taylor',
            'last_name' => 'Student',
            'email' => 'section.student@example.test',
            'year_level' => '1st Year',
            'section' => 'B',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('section');
    }

    public function test_program_chair_can_update_own_student_but_cannot_change_department_or_school_year(): void
    {
        $department = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $student = $this->createStudent($department, '2026400005');
        $this->createSectionConfiguration($department, '2nd Year', 'B');

        Sanctum::actingAs($chair);

        $this->patchJson("/api/program-chair/students/{$student->id}", [
            'year_level' => '2nd Year',
            'section' => 'b',
            'status' => 'inactive',
            'department_id' => $otherDepartment->id,
            'school_year' => '2099-2100',
            'role' => 'superadmin',
            'is_archived' => true,
        ])->assertOk()
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonPath('data.section', 'B')
            ->assertJsonPath('data.status', 'inactive');

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'department_id' => $department->id,
            'school_year' => $this->defaultSchoolYear(),
            'role' => 'student',
            'is_archived' => false,
        ]);
    }

    public function test_program_chair_cannot_view_or_update_another_departments_student(): void
    {
        $chairDepartment = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($chairDepartment);
        $otherStudent = $this->createStudent($otherDepartment, '2026400006');

        Sanctum::actingAs($chair);

        $this->getJson("/api/program-chair/students/{$otherStudent->id}")
            ->assertNotFound();

        $this->patchJson("/api/program-chair/students/{$otherStudent->id}", [
            'first_name' => 'Changed',
        ])->assertNotFound();
    }

    public function test_archived_students_are_not_available_in_program_chair_student_routes(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $student = $this->createStudent($department, '2026400007');
        $student->is_archived = true;
        $student->save();

        Sanctum::actingAs($chair);

        $this->getJson('/api/program-chair/students')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/program-chair/students/{$student->id}")
            ->assertNotFound();
    }

    public function test_program_chair_created_student_with_password_can_log_in(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A');

        Sanctum::actingAs($chair);

        $created = $this->postJson('/api/program-chair/students', [
            'student_id' => '2026400008',
            'first_name' => 'Taylor',
            'last_name' => 'Student',
            'email' => 'password.student@example.test',
            'year_level' => '1st Year',
            'section' => 'A',
            'password' => 'StrongPassword123!',
        ])->assertCreated();

        $student = User::findOrFail($created->json('data.id'));
        $this->assertTrue(Hash::check('StrongPassword123!', $student->password));

        $this->postJson('/api/login', [
            'email' => 'password.student@example.test',
            'password' => 'StrongPassword123!',
        ])->assertOk()
            ->assertJsonPath('user.role', 'student');
    }

    public function test_program_chair_can_set_a_new_student_password_on_update(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $student = $this->createStudent($department, '2026400009');

        Sanctum::actingAs($chair);

        $this->patchJson("/api/program-chair/students/{$student->id}", [
            'password' => 'NewStrongPassword123!',
        ])->assertOk();

        $student->refresh();
        $this->assertTrue(Hash::check('NewStrongPassword123!', $student->password));
    }

    public function test_section_configuration_with_spaces_is_normalized_consistently(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A, B');

        Sanctum::actingAs($chair);

        $this->postJson('/api/program-chair/students', [
            'student_id' => '2026400010',
            'first_name' => 'Taylor',
            'last_name' => 'Student',
            'email' => 'spaced.section@example.test',
            'year_level' => '1st Year',
            'section' => 'b',
        ])->assertCreated()
            ->assertJsonPath('data.section', 'B');
    }

    public function test_only_authenticated_active_program_chairs_can_access_routes(): void
    {
        $this->getJson('/api/program-chair/students')->assertUnauthorized();

        $department = $this->createDepartment();
        $student = new User;
        $student->first_name = 'Test';
        $student->last_name = 'Student';
        $student->email = fake()->unique()->safeEmail();
        $student->password = null;
        $student->role = 'student';
        $student->status = 'active';
        $student->department_id = $department->id;
        $student->save();

        Sanctum::actingAs($student);
        $this->getJson('/api/program-chair/students')->assertForbidden();

        $inactiveChair = $this->createProgramChair($department, 'inactive');
        Sanctum::actingAs($inactiveChair);
        $this->getJson('/api/program-chair/students')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createProgramChair(
        Department $department,
        string $status = 'active',
    ): User {
        $chair = new User;
        $chair->first_name = 'Program';
        $chair->last_name = 'Chair';
        $chair->email = fake()->unique()->safeEmail();
        $chair->password = null;
        $chair->role = 'program_chair';
        $chair->status = $status;
        $chair->department_id = $department->id;
        $chair->save();

        return $chair;
    }

    private function createStudent(
        Department $department,
        string $studentId,
    ): User {
        $student = new User;
        $student->student_id = $studentId;
        $student->first_name = 'Test';
        $student->last_name = 'Student';
        $student->email = fake()->unique()->safeEmail();
        $student->password = null;
        $student->role = 'student';
        $student->status = 'active';
        $student->department_id = $department->id;
        $student->year_level = '1st Year';
        $student->section = 'A';
        $student->school_year = $this->defaultSchoolYear();
        $student->save();

        return $student;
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

    private function defaultSchoolYear(): string
    {
        $schoolYear = DB::table('settings')
            ->where('setting_key', 'default_school_year')
            ->value('setting_value');

        self::assertIsString($schoolYear);

        return $schoolYear;
    }
}
