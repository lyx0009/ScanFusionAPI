<?php

namespace Tests\Feature;

use App\Models\BlockedEnrollment;
use App\Models\Department;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramChairSubjectEnrollmentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_chair_lists_only_auto_matched_subjects_and_their_access_status(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createUser($department, 'program_chair');
        $student = $this->createStudent($department);
        $matchingSubject = $this->createSubject($department, 'CS-101');
        $this->createSubject($department, 'CS-201', yearLevel: '2nd Year');
        $this->createSubject($this->createDepartment(), 'IT-101');

        BlockedEnrollment::create([
            'student_id' => $student->id,
            'subject_id' => $matchingSubject->id,
            'blocked_by' => $chair->id,
            'reason' => 'Irregular study plan',
        ]);

        Sanctum::actingAs($chair);

        $this->getJson(
            "/api/program-chair/students/{$student->id}/enrollments",
        )
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject_id', $matchingSubject->id)
            ->assertJsonPath('data.0.blocked', true)
            ->assertJsonPath('data.0.block_reason', 'Irregular study plan');
    }

    public function test_chair_can_block_and_restore_a_matching_subject_idempotently(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createUser($department, 'program_chair');
        $student = $this->createStudent($department);
        $subject = $this->createSubject($department, 'CS-102');
        $url = "/api/program-chair/students/{$student->id}/subjects/{$subject->id}/access";

        Sanctum::actingAs($chair);

        $this->putJson($url, [
            'blocked' => true,
            'reason' => 'Not taking this course this term',
        ])
            ->assertOk()
            ->assertJsonPath('data.blocked', true)
            ->assertJsonPath('data.reason', 'Not taking this course this term');

        $this->putJson($url, ['blocked' => true])
            ->assertOk()
            ->assertJsonPath('data.blocked', true);

        $this->assertDatabaseCount('blocked_enrollments', 1);
        $this->assertDatabaseHas('blocked_enrollments', [
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'blocked_by' => $chair->id,
        ]);

        $this->putJson($url, ['blocked' => false])
            ->assertOk()
            ->assertJsonPath('data.blocked', false);

        $this->putJson($url, ['blocked' => false])
            ->assertOk()
            ->assertJsonPath('data.blocked', false);

        $this->assertDatabaseMissing('blocked_enrollments', [
            'student_id' => $student->id,
            'subject_id' => $subject->id,
        ]);
    }

    public function test_chair_cannot_view_another_department_student_or_block_a_nonmatching_subject(): void
    {
        $department = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $chair = $this->createUser($department, 'program_chair');
        $student = $this->createStudent($department);
        $otherStudent = $this->createStudent($otherDepartment);
        $otherDepartmentSubject = $this->createSubject(
            $otherDepartment,
            'IT-102',
        );
        $differentCohortSubject = $this->createSubject(
            $department,
            'CS-202',
            yearLevel: '2nd Year',
        );

        Sanctum::actingAs($chair);

        $this->getJson(
            "/api/program-chair/students/{$otherStudent->id}/enrollments",
        )->assertNotFound();

        $this->putJson(
            "/api/program-chair/students/{$student->id}/subjects/{$otherDepartmentSubject->id}/access",
            ['blocked' => true],
        )->assertNotFound();

        $this->putJson(
            "/api/program-chair/students/{$student->id}/subjects/{$differentCohortSubject->id}/access",
            ['blocked' => true],
        )->assertNotFound();
    }

    public function test_access_update_requires_a_boolean_blocked_value(): void
    {
        $department = $this->createDepartment();
        $chair = $this->createUser($department, 'program_chair');
        $student = $this->createStudent($department);
        $subject = $this->createSubject($department, 'CS-103');

        Sanctum::actingAs($chair);

        $this->putJson(
            "/api/program-chair/students/{$student->id}/subjects/{$subject->id}/access",
            ['blocked' => 'sometimes'],
        )->assertUnprocessable()
            ->assertJsonValidationErrors('blocked');
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createUser(
        Department $department,
        string $role,
    ): User {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = ucfirst($role);
        $user->email = fake()->unique()->safeEmail();
        $user->password = null;
        $user->role = $role;
        $user->status = 'active';
        $user->department_id = $department->id;
        $user->save();

        return $user;
    }

    private function createStudent(Department $department): User
    {
        $student = $this->createUser($department, 'student');
        $student->student_id = fake()->unique()->numerify('##########');
        $student->year_level = '1st Year';
        $student->section = 'A';
        $student->school_year = '2026-2027';
        $student->save();

        return $student;
    }

    private function createSubject(
        Department $department,
        string $code,
        string $yearLevel = '1st Year',
    ): Subject {
        return Subject::create([
            'subject_code' => $code,
            'subject_name' => "Subject {$code}",
            'department_id' => $department->id,
            'year_level' => $yearLevel,
            'section' => 'A',
            'semester' => '1st Semester',
            'units' => 3,
            'school_year' => '2026-2027',
        ]);
    }
}