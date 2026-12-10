<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DepartmentSection;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramChairSubjectApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_program_chair_can_create_subject_using_settings_defaults(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A');

        Sanctum::actingAs($chair);

        $response = $this->postJson('/api/program-chair/subjects', [
            'subject_code' => 'cs-101',
            'subject_name' => 'Introduction to Programming',
            'year_level' => '1st Year',
            'section' => 'a',
            'units' => 3,
            'department_id' => 99999,
            'semester' => 'Summer',
            'school_year' => '2099-2100',
        ])->assertCreated()
            ->assertJsonPath('data.subject_code', 'CS-101')
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonPath('data.semester', $this->setting('default_semester'))
            ->assertJsonPath('data.school_year', $this->setting('default_school_year'))
            ->assertJsonPath('data.instructor_id', null);

        $this->assertDatabaseHas('subjects', [
            'id' => $response->json('data.id'),
            'department_id' => $department->id,
            'semester' => $this->setting('default_semester'),
            'school_year' => $this->setting('default_school_year'),
        ]);
    }

    public function test_program_chair_can_assign_an_active_instructor_from_own_department(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A');
        $instructor = $this->createInstructor($department);

        Sanctum::actingAs($chair);

        $response = $this->postJson('/api/program-chair/subjects', [
            'subject_code' => 'CS-102',
            'subject_name' => 'Programming Fundamentals',
            'year_level' => '1st Year',
            'section' => 'A',
            'units' => 3,
            'instructor_id' => $instructor->id,
        ])->assertCreated()
            ->assertJsonPath('data.instructor.id', $instructor->id);

        $this->assertDatabaseHas('subjects', [
            'id' => $response->json('data.id'),
            'instructor_id' => $instructor->id,
        ]);
    }

    public function test_program_chair_can_list_only_active_instructors_from_own_department(): void
    {
        $department = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $ownInstructor = $this->createInstructor($department);
        $this->createInstructor($otherDepartment);
        $this->createInstructor($department, 'inactive');

        Sanctum::actingAs($chair);

        $this->getJson('/api/program-chair/instructors')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownInstructor->id);
    }

    public function test_program_chair_can_get_sections_configured_for_own_department(): void
    {
        $department = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A, B');
        $this->createSectionConfiguration($otherDepartment, '2nd Year', 'C,D');

        Sanctum::actingAs($chair);

        $this->getJson('/api/program-chair/sections?year_level=1st%20Year')
            ->assertOk()
            ->assertJsonPath('data.year_level', '1st Year')
            ->assertJsonPath('data.sections.0', 'A')
            ->assertJsonPath('data.sections.1', 'B');
    }

    public function test_program_chair_cannot_assign_unconfigured_section_or_other_department_instructor(): void
    {
        $department = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A');
        $otherInstructor = $this->createInstructor($otherDepartment);

        Sanctum::actingAs($chair);

        $this->postJson('/api/program-chair/subjects', [
            'subject_code' => 'CS-103',
            'subject_name' => 'Programming Fundamentals',
            'year_level' => '1st Year',
            'section' => 'B',
            'units' => 3,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('section');

        $this->postJson('/api/program-chair/subjects', [
            'subject_code' => 'CS-104',
            'subject_name' => 'Programming Fundamentals',
            'year_level' => '1st Year',
            'section' => 'A',
            'units' => 3,
            'instructor_id' => $otherInstructor->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('instructor_id');
    }

    public function test_program_chair_lists_only_subjects_from_own_department(): void
    {
        $department = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $ownSubject = $this->createSubject($department, 'CS-105');
        $this->createSubject($otherDepartment, 'IT-105');

        Sanctum::actingAs($chair);

        $this->getJson('/api/program-chair/subjects')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownSubject->id);
    }

    public function test_program_chair_cannot_view_or_update_another_departments_subject(): void
    {
        $department = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $otherSubject = $this->createSubject($otherDepartment, 'IT-106');

        Sanctum::actingAs($chair);

        $this->getJson("/api/program-chair/subjects/{$otherSubject->id}")
            ->assertNotFound();

        $this->patchJson("/api/program-chair/subjects/{$otherSubject->id}", [
            'subject_name' => 'Changed Name',
        ])->assertNotFound();
    }

    public function test_program_chair_can_update_subject_details(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $subject = $this->createSubject($department, 'CS-107');
        $this->createSectionConfiguration($department, '2nd Year', 'B');

        Sanctum::actingAs($chair);

        $this->patchJson("/api/program-chair/subjects/{$subject->id}", [
            'subject_name' => 'Updated Subject Name',
            'year_level' => '2nd Year',
            'section' => 'b',
            'semester' => '2nd Semester',
            'school_year' => '2027-2028',
            'units' => 4,
        ])->assertOk()
            ->assertJsonPath('data.subject_name', 'Updated Subject Name')
            ->assertJsonPath('data.year_level', '2nd Year')
            ->assertJsonPath('data.section', 'B')
            ->assertJsonPath('data.semester', '2nd Semester')
            ->assertJsonPath('data.school_year', '2027-2028')
            ->assertJsonPath('data.units', 4);
    }

    public function test_subject_code_must_be_unique_for_the_same_assignment(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $this->createSectionConfiguration($department, '1st Year', 'A');
        $this->createSubject($department, 'CS-108');

        Sanctum::actingAs($chair);

        $this->postJson('/api/program-chair/subjects', [
            'subject_code' => 'CS-108',
            'subject_name' => 'Duplicate Assignment',
            'year_level' => '1st Year',
            'section' => 'A',
            'units' => 3,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('subject_code');
    }

    public function test_subject_cannot_be_deleted_while_students_are_enrolled(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $subject = $this->createSubject($department, 'CS-109');
        $student = new User;
        $student->first_name = 'Enrolled';
        $student->last_name = 'Student';
        $student->email = fake()->unique()->safeEmail();
        $student->password = null;
        $student->role = 'student';
        $student->status = 'active';
        $student->department_id = $department->id;
        $student->student_id = '2026400019';
        $student->school_year = $this->setting('default_school_year');
        $student->save();
        DB::table('enrollments')->insert([
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'semester' => $subject->semester,
            'school_year' => $subject->school_year,
            'enrolled_at' => now(),
        ]);

        Sanctum::actingAs($chair);

        $this->deleteJson("/api/program-chair/subjects/{$subject->id}")
            ->assertStatus(409);

        $this->assertDatabaseHas('subjects', ['id' => $subject->id]);
    }

    public function test_program_chair_can_delete_subject_without_enrollments(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createProgramChair($department);
        $subject = $this->createSubject($department, 'CS-110');

        Sanctum::actingAs($chair);

        $this->deleteJson("/api/program-chair/subjects/{$subject->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Subject deleted successfully.');

        $this->assertDatabaseMissing('subjects', ['id' => $subject->id]);
    }

    public function test_only_authenticated_active_program_chairs_can_access_subject_routes(): void
    {
        $this->getJson('/api/program-chair/subjects')->assertUnauthorized();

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
        $this->getJson('/api/program-chair/subjects')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createProgramChair(Department $department): User
    {
        $chair = new User;
        $chair->first_name = 'Program';
        $chair->last_name = 'Chair';
        $chair->email = fake()->unique()->safeEmail();
        $chair->password = null;
        $chair->role = 'program_chair';
        $chair->status = 'active';
        $chair->department_id = $department->id;
        $chair->save();

        return $chair;
    }

    private function createInstructor(
        Department $department,
        string $status = 'active',
    ): User
    {
        $instructor = new User;
        $instructor->first_name = 'Test';
        $instructor->last_name = 'Instructor';
        $instructor->email = fake()->unique()->safeEmail();
        $instructor->password = null;
        $instructor->role = 'instructor';
        $instructor->status = $status;
        $instructor->save();
        $instructor->departments()->sync([$department->id]);

        return $instructor;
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

    private function createSubject(
        Department $department,
        string $subjectCode,
    ): Subject {
        return Subject::create([
            'subject_code' => $subjectCode,
            'subject_name' => 'Test Subject',
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'A',
            'semester' => $this->setting('default_semester'),
            'units' => 3,
            'school_year' => $this->setting('default_school_year'),
        ]);
    }

    private function setting(string $key): string
    {
        $value = DB::table('settings')
            ->where('setting_key', $key)
            ->value('setting_value');

        self::assertIsString($value);

        return $value;
    }
}