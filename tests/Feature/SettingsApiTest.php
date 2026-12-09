<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_read_academic_settings(): void
    {
        Sanctum::actingAs($this->createUser());

        $response = $this->getJson('/api/admin/settings')
            ->assertOk()
            ->assertJsonPath('data.default_semester', '1st Semester');

        self::assertSame(
            $this->defaultSchoolYear(),
            $response->json('data.default_school_year'),
        );
    }

    public function test_school_year_change_requires_confirmation_and_deactivates_previous_year_students(): void
    {
        Sanctum::actingAs($this->createUser());

        $currentSchoolYear = $this->defaultSchoolYear();
        [$firstYear] = array_map('intval', explode('-', $currentSchoolYear));
        $newSchoolYear = ($firstYear + 1).'-'.($firstYear + 2);

        $previousYearStudent = $this->createStudent(
            $currentSchoolYear,
            '2026400001',
        );
        $newYearStudent = $this->createStudent(
            $newSchoolYear,
            '2026400002',
        );

        $payload = [
            'default_school_year' => $newSchoolYear,
            'default_semester' => '1st Semester',
        ];

        $this->putJson('/api/admin/settings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirm_school_year_change');

        $this->assertDatabaseHas('users', [
            'id' => $previousYearStudent->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('settings', [
            'setting_key' => 'default_school_year',
            'setting_value' => $currentSchoolYear,
        ]);

        $this->putJson('/api/admin/settings', [
            ...$payload,
            'confirm_school_year_change' => true,
        ])->assertOk()
            ->assertJsonPath('data.default_school_year', $newSchoolYear)
            ->assertJsonPath('meta.school_year_changed', true)
            ->assertJsonPath('meta.deactivated_students', 1);

        $this->assertDatabaseHas('student_school_year_history', [
            'student_id' => $previousYearStudent->id,
            'school_year' => $currentSchoolYear,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $previousYearStudent->id,
            'status' => 'inactive',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $newYearStudent->id,
            'status' => 'active',
        ]);
    }

    public function test_semester_change_does_not_require_rollover_confirmation(): void
    {
        Sanctum::actingAs($this->createUser());

        $currentSchoolYear = $this->defaultSchoolYear();
        $student = $this->createStudent($currentSchoolYear, '2026400003');

        $this->putJson('/api/admin/settings', [
            'default_school_year' => $currentSchoolYear,
            'default_semester' => '2nd Semester',
        ])->assertOk()
            ->assertJsonPath('data.default_semester', '2nd Semester')
            ->assertJsonPath('meta.school_year_changed', false)
            ->assertJsonPath('meta.deactivated_students', 0);

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'status' => 'active',
        ]);
    }

    public function test_school_year_must_use_consecutive_years(): void
    {
        Sanctum::actingAs($this->createUser());

        $this->putJson('/api/admin/settings', [
            'default_school_year' => '2026-2028',
            'default_semester' => '2nd Semester',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('default_school_year');
    }

    public function test_semester_must_be_supported(): void
    {
        Sanctum::actingAs($this->createUser());

        $this->putJson('/api/admin/settings', [
            'default_school_year' => $this->defaultSchoolYear(),
            'default_semester' => '3rd Semester',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('default_semester');
    }

    public function test_only_superadmins_can_access_settings_routes(): void
    {
        $this->getJson('/api/admin/settings')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/settings')->assertForbidden();
    }

    private function createStudent(string $schoolYear, string $studentId): User
    {
        $student = new User;
        $student->student_id = $studentId;
        $student->first_name = 'Test';
        $student->last_name = 'Student';
        $student->email = fake()->unique()->safeEmail();
        $student->password = null;
        $student->role = 'student';
        $student->status = 'active';
        $student->school_year = $schoolYear;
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
