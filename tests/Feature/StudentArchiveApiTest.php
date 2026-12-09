<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentArchiveApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_archive_inactive_students_and_view_archives(): void
    {
        $superAdmin = $this->createUser();
        Sanctum::actingAs($superAdmin);

        $department = $this->createDepartment();
        $inactiveStudent = $this->createStudent(
            $department,
            '2026400001',
            'inactive',
        );
        $activeStudent = $this->createStudent(
            $department,
            '2026400002',
            'active',
        );

        $this->getJson('/api/admin/student-archives/inactive')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inactiveStudent->id);

        $this->postJson(
            "/api/admin/students/{$inactiveStudent->id}/archive",
            ['archive_reason' => 'graduated'],
        )->assertOk()
            ->assertJsonPath('data.is_archived', true)
            ->assertJsonPath('data.archive_reason', 'graduated')
            ->assertJsonPath('data.archived_by', $superAdmin->id)
            ->assertJsonPath('data.archived_by_user.id', $superAdmin->id);

        $this->assertDatabaseHas('users', [
            'id' => $inactiveStudent->id,
            'is_archived' => true,
            'archived_by' => $superAdmin->id,
            'archive_reason' => 'graduated',
        ]);

        $this->getJson('/api/admin/student-archives?archive_reason=graduated')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inactiveStudent->id);

        $this->getJson('/api/admin/students')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeStudent->id);

        $this->getJson('/api/admin/student-archives/stats')
            ->assertOk()
            ->assertJsonPath('data.archived_students', 1)
            ->assertJsonPath('data.by_reason.0.archive_reason', 'graduated');
    }

    public function test_active_student_cannot_be_archived(): void
    {
        Sanctum::actingAs($this->createUser());
        $student = $this->createStudent(
            $this->createDepartment(),
            '2026400003',
            'active',
        );

        $this->postJson("/api/admin/students/{$student->id}/archive", [
            'archive_reason' => 'other',
        ])->assertStatus(409)
            ->assertJsonPath('message', 'Only inactive students can be archived.');

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'is_archived' => false,
        ]);
    }

    public function test_bulk_archive_only_affects_inactive_students_in_requested_year(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        $targetStudent = $this->createStudent(
            $department,
            '2026400004',
            'inactive',
            '2025-2026',
        );
        $otherYearStudent = $this->createStudent(
            $department,
            '2026400005',
            'inactive',
            '2024-2025',
        );
        $activeStudent = $this->createStudent(
            $department,
            '2026400006',
            'active',
            '2025-2026',
        );

        $this->postJson('/api/admin/student-archives/bulk', [
            'school_year' => '2025-2026',
            'archive_reason' => 'inactive',
        ])->assertOk()
            ->assertJsonPath('data.archived_count', 1);

        $this->assertDatabaseHas('users', [
            'id' => $targetStudent->id,
            'is_archived' => true,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $otherYearStudent->id,
            'is_archived' => false,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $activeStudent->id,
            'is_archived' => false,
        ]);
    }

    public function test_restoring_student_clears_archive_metadata_but_preserves_inactive_status(): void
    {
        $superAdmin = $this->createUser();
        Sanctum::actingAs($superAdmin);

        $student = $this->createStudent(
            $this->createDepartment(),
            '2026400007',
            'inactive',
        );
        $student->is_archived = true;
        $student->archived_at = now();
        $student->archived_by = $superAdmin->id;
        $student->archive_reason = 'transferred';
        $student->save();

        $this->postJson("/api/admin/students/{$student->id}/restore")
            ->assertOk()
            ->assertJsonPath('data.is_archived', false)
            ->assertJsonPath('data.status', 'inactive');

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'is_archived' => false,
            'archived_at' => null,
            'archived_by' => null,
            'archive_reason' => 'inactive',
            'status' => 'inactive',
        ]);
    }

    public function test_program_chair_can_only_view_archived_students_from_own_department(): void
    {
        $ownDepartment = $this->createDepartment();
        $otherDepartment = $this->createDepartment();
        $programChair = $this->createUser(
            'program_chair',
            $ownDepartment->id,
        );
        Sanctum::actingAs($programChair);

        $ownStudent = $this->createStudent(
            $ownDepartment,
            '2026400008',
            'inactive',
        );
        $ownStudent->is_archived = true;
        $ownStudent->save();

        $otherStudent = $this->createStudent(
            $otherDepartment,
            '2026400009',
            'inactive',
        );
        $otherStudent->is_archived = true;
        $otherStudent->save();

        $this->getJson('/api/program-chair/archived-students?department_id='.$otherDepartment->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownStudent->id);

        $this->getJson('/api/admin/student-archives')
            ->assertForbidden();
    }

    public function test_archive_routes_require_authentication_and_superadmin_role(): void
    {
        $this->getJson('/api/admin/student-archives')->assertUnauthorized();

        $department = $this->createDepartment();
        Sanctum::actingAs($this->createUser('program_chair', $department->id));

        $this->getJson('/api/admin/student-archives')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createStudent(
        Department $department,
        string $studentId,
        string $status,
        string $schoolYear = '2026-2027',
    ): User {
        $student = new User;
        $student->student_id = $studentId;
        $student->first_name = 'Test';
        $student->last_name = 'Student';
        $student->email = fake()->unique()->safeEmail();
        $student->password = null;
        $student->role = 'student';
        $student->status = $status;
        $student->department_id = $department->id;
        $student->school_year = $schoolYear;
        $student->save();

        return $student;
    }

    private function createUser(
        string $role = 'superadmin',
        ?int $departmentId = null,
    ): User {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        $user->password = $role === 'superadmin'
            ? Hash::make('StrongTestPassword123!')
            : null;
        $user->role = $role;
        $user->status = 'active';
        $user->department_id = $departmentId;
        $user->save();

        return $user;
    }
}
