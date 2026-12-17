<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CsvImportApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('settings')->upsert(
            [
                ['setting_key' => 'default_school_year', 'setting_value' => '2024-2025', 'updated_at' => now()],
                ['setting_key' => 'default_semester',    'setting_value' => '1st Semester', 'updated_at' => now()],
            ],
            ['setting_key'],
            ['setting_value', 'updated_at']
        );
    }

    // ─── SuperAdmin: Students ────────────────────────────────────────────────

    public function test_superadmin_can_import_students_from_csv(): void
    {
        Sanctum::actingAs($this->createUser('superadmin'));

        $dept = $this->createDepartment('IT');
        DepartmentSection::create([
            'department_id' => $dept->id,
            'year_level'    => '1st Year',
            'sections'      => 'A,B',
        ]);

        $csv = $this->makeCsv(
            "student_id,first_name,middle_name,last_name,email,department_code,year_level,section\n" .
            "2024000001,Juan,Dela,Cruz,juan@example.com,IT,1st Year,A\n" .
            "2024000002,Maria,,Reyes,maria@example.com,IT,1st Year,B\n"
        );

        $this->postJson('/api/admin/import/students', ['file' => $csv])
            ->assertOk()
            ->assertJsonPath('data.imported', 2)
            ->assertJsonPath('data.skipped', 0);

        $this->assertDatabaseHas('users', ['student_id' => '2024000001', 'role' => 'student']);
        $this->assertDatabaseHas('users', ['student_id' => '2024000002', 'role' => 'student']);
    }

    public function test_student_import_skips_duplicate_student_ids(): void
    {
        Sanctum::actingAs($this->createUser('superadmin'));

        $dept = $this->createDepartment('IT');
        DepartmentSection::create([
            'department_id' => $dept->id,
            'year_level'    => '1st Year',
            'sections'      => 'A',
        ]);

        $existing = new User;
        $existing->student_id   = '2024000001';
        $existing->first_name   = 'Existing';
        $existing->last_name    = 'Student';
        $existing->email        = 'existing@example.com';
        $existing->role         = 'student';
        $existing->status       = 'active';
        $existing->department_id = $dept->id;
        $existing->year_level   = '1st Year';
        $existing->section      = 'A';
        $existing->school_year  = '2024-2025';
        $existing->save();

        $csv = $this->makeCsv(
            "student_id,first_name,middle_name,last_name,email,department_code,year_level,section\n" .
            "2024000001,Juan,,Cruz,juan@example.com,IT,1st Year,A\n"
        );

        $this->postJson('/api/admin/import/students', ['file' => $csv])
            ->assertStatus(422)
            ->assertJsonPath('data.skipped', 1)
            ->assertJsonPath('data.imported', 0);
    }

    public function test_student_import_reports_errors_for_invalid_rows(): void
    {
        Sanctum::actingAs($this->createUser('superadmin'));

        $csv = $this->makeCsv(
            "student_id,first_name,middle_name,last_name,email,department_code,year_level,section\n" .
            "BADID,Juan,,Cruz,juan@example.com,IT,1st Year,A\n"
        );

        $this->postJson('/api/admin/import/students', ['file' => $csv])
            ->assertStatus(422)
            ->assertJsonPath('data.imported', 0);
    }

    // ─── SuperAdmin: Instructors ─────────────────────────────────────────────

    public function test_superadmin_can_import_instructors_from_csv(): void
    {
        Sanctum::actingAs($this->createUser('superadmin'));

        $dept1 = $this->createDepartment('IT');
        $dept2 = $this->createDepartment('CS');

        $csv = $this->makeCsv(
            "first_name,middle_name,last_name,email,phone,department_codes\n" .
            "John,,Doe,john@example.com,09123456789,\"IT,CS\"\n" .
            "Maria,,Santos,maria@example.com,09198765432,IT\n"
        );

        $this->postJson('/api/admin/import/instructors', ['file' => $csv])
            ->assertOk()
            ->assertJsonPath('data.imported', 2);

        $this->assertDatabaseHas('users', ['email' => 'john@example.com', 'role' => 'instructor']);

        $john = User::where('email', 'john@example.com')->first();
        $this->assertCount(2, $john->departments);
    }

    public function test_instructor_import_skips_duplicate_emails(): void
    {
        Sanctum::actingAs($this->createUser('superadmin'));
        $this->createDepartment('IT');

        $existing = $this->createUser('instructor', 'existing@example.com');

        $csv = $this->makeCsv(
            "first_name,middle_name,last_name,email,phone,department_codes\n" .
            "John,,Doe,existing@example.com,09123456789,IT\n"
        );

        $this->postJson('/api/admin/import/instructors', ['file' => $csv])
            ->assertStatus(422)
            ->assertJsonPath('data.skipped', 1);
    }

    // ─── SuperAdmin: Program Chairs ──────────────────────────────────────────

    public function test_superadmin_can_import_program_chairs_from_csv(): void
    {
        Sanctum::actingAs($this->createUser('superadmin'));

        $dept = $this->createDepartment('IT');

        $csv = $this->makeCsv(
            "first_name,middle_name,last_name,email,phone,department_code\n" .
            "Ana,,Garcia,ana@example.com,09156781234,IT\n"
        );

        $this->postJson('/api/admin/import/program-chairs', ['file' => $csv])
            ->assertOk()
            ->assertJsonPath('data.imported', 1);

        $this->assertDatabaseHas('users', [
            'email' => 'ana@example.com',
            'role'  => 'program_chair',
            'department_id' => $dept->id,
        ]);
    }

    public function test_program_chair_import_fails_for_unknown_department(): void
    {
        Sanctum::actingAs($this->createUser('superadmin'));

        $csv = $this->makeCsv(
            "first_name,middle_name,last_name,email,phone,department_code\n" .
            "Ana,,Garcia,ana@example.com,09156781234,UNKNOWN\n"
        );

        $this->postJson('/api/admin/import/program-chairs', ['file' => $csv])
            ->assertStatus(422)
            ->assertJsonPath('data.imported', 0);
    }

    // ─── ProgramChair: Subjects ──────────────────────────────────────────────

    public function test_program_chair_can_import_subjects_from_csv(): void
    {
        $dept  = $this->createDepartment('IT');
        $chair = $this->createProgramChair($dept);

        DepartmentSection::create([
            'department_id' => $dept->id,
            'year_level'    => '1st Year',
            'sections'      => 'A,B',
        ]);

        Sanctum::actingAs($chair);

        $csv = $this->makeCsv(
            "subject_code,subject_name,year_level,section,units,semester,school_year,description\n" .
            "CS101,Intro to CS,1st Year,A,3,1st Semester,2024-2025,Basics\n" .
            "CS102,Data Structures,1st Year,B,3,,, \n"
        );

        $this->postJson('/api/program-chair/import/subjects', ['file' => $csv])
            ->assertOk()
            ->assertJsonPath('data.imported', 2);

        $this->assertDatabaseHas('subjects', ['subject_code' => 'CS101', 'department_id' => $dept->id]);
        $this->assertDatabaseHas('subjects', ['subject_code' => 'CS102', 'semester' => '1st Semester']);
    }

    public function test_subject_import_skips_duplicates(): void
    {
        $dept  = $this->createDepartment('IT');
        $chair = $this->createProgramChair($dept);

        DepartmentSection::create([
            'department_id' => $dept->id,
            'year_level'    => '1st Year',
            'sections'      => 'A',
        ]);

        \App\Models\Subject::create([
            'subject_code'  => 'CS101',
            'subject_name'  => 'Existing Subject',
            'department_id' => $dept->id,
            'year_level'    => '1st Year',
            'section'       => 'A',
            'semester'      => '1st Semester',
            'school_year'   => '2024-2025',
            'units'         => 3,
        ]);

        Sanctum::actingAs($chair);

        $csv = $this->makeCsv(
            "subject_code,subject_name,year_level,section,units,semester,school_year,description\n" .
            "CS101,Intro to CS,1st Year,A,3,1st Semester,2024-2025,\n"
        );

        $this->postJson('/api/program-chair/import/subjects', ['file' => $csv])
            ->assertStatus(422)
            ->assertJsonPath('data.skipped', 1);
    }

    public function test_import_endpoints_require_authentication(): void
    {
        $this->postJson('/api/admin/import/students')->assertUnauthorized();
        $this->postJson('/api/admin/import/instructors')->assertUnauthorized();
        $this->postJson('/api/admin/import/program-chairs')->assertUnauthorized();
        $this->postJson('/api/program-chair/import/subjects')->assertUnauthorized();
    }

    public function test_import_endpoints_require_correct_role(): void
    {
        Sanctum::actingAs($this->createUser('student'));

        $this->postJson('/api/admin/import/students')->assertForbidden();
        $this->postJson('/api/admin/import/instructors')->assertForbidden();
        $this->postJson('/api/admin/import/program-chairs')->assertForbidden();
        $this->postJson('/api/program-chair/import/subjects')->assertForbidden();
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function makeCsv(string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_') . '.csv';
        file_put_contents($path, $content);

        return new UploadedFile($path, 'import.csv', 'text/csv', null, true);
    }

    private function createDepartment(string $code): Department
    {
        return Department::create([
            'department_code' => $code,
            'department_name' => "Department of {$code}",
        ]);
    }

    private function createUser(string $role, ?string $email = null): User
    {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name  = 'User';
        $user->email      = $email ?? fake()->unique()->safeEmail();
        $user->password   = Hash::make('Password123!');
        $user->role       = $role;
        $user->status     = 'active';
        $user->save();

        return $user;
    }

    private function createProgramChair(Department $dept): User
    {
        $user = new User;
        $user->first_name   = 'Chair';
        $user->last_name    = 'User';
        $user->email        = fake()->unique()->safeEmail();
        $user->password     = Hash::make('Password123!');
        $user->role         = 'program_chair';
        $user->status       = 'active';
        $user->department_id = $dept->id;
        $user->save();

        return $user;
    }
}
