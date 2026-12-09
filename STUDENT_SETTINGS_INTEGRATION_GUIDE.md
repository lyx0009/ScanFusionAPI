# Student Settings Integration: Full File Replacements

Yes—this is an update to the existing Student module. It changes student
creation to use the saved `default_school_year` setting instead of requiring
the client to send `school_year`. It also removes per-student school-year
updates, since school-year rollover is handled by the Settings API.

Use this guide after completing the Settings migrations in
`SETTINGS_MODULE_API_GUIDE.md`. The Settings table must contain the
`default_school_year` row before running the Student tests.

This guide provides complete replacement files so you can copy and paste
them, rather than editing individual lines.

## 1. Replace `StudentController.php`

Replace the entire contents of
`app/Http/Controllers/Api/SuperAdmin/StudentController.php` with:

```php
<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use RuntimeException;
use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    public function index(): JsonResponse
    {
        $students = User::query()
            ->where('role', 'student')
            ->with('department:id,department_code,department_name')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20);

        return response()->json($students);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeSection($request);

        $validated = $request->validate([
            'student_id' => [
                'required',
                'string',
                'regex:/^\d{10}$/',
                'unique:users,student_id',
            ],
            'first_name' => ['required', 'string', 'max:50'],
            'middle_name' => ['nullable', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'section' => ['required', 'string', 'max:10', 'regex:/^[A-Z]$/'],
        ]);

        $this->ensureSectionIsConfigured(
            $validated['department_id'],
            $validated['year_level'],
            $validated['section'],
        );

        $student = DB::transaction(function () use ($validated): User {
            $defaultSchoolYear = DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->lockForUpdate()
                ->value('setting_value');

            if (! is_string($defaultSchoolYear)) {
                throw new RuntimeException(
                    'The default_school_year setting is missing. Verify the settings migration.',
                );
            }

            $user = new User;
            $user->student_id = $validated['student_id'];
            $user->first_name = $validated['first_name'];
            $user->middle_name = $validated['middle_name'] ?? null;
            $user->last_name = $validated['last_name'];
            $user->email = $validated['email'];
            $user->password = null;
            $user->role = 'student';
            $user->status = 'active';
            $user->department_id = $validated['department_id'];
            $user->year_level = $validated['year_level'];
            $user->section = $validated['section'];
            $user->school_year = $defaultSchoolYear;
            $user->save();

            return $user->load('department:id,department_code,department_name');
        });

        return response()->json(['data' => $student], 201);
    }

    public function show(User $student): JsonResponse
    {
        $this->ensureStudent($student);

        return response()->json([
            'data' => $student->load('department:id,department_code,department_name'),
        ]);
    }

    public function update(Request $request, User $student): JsonResponse
    {
        $this->ensureStudent($student);
        $this->normalizeSection($request);

        $validated = $request->validate([
            'student_id' => [
                'sometimes',
                'required',
                'string',
                'regex:/^\d{10}$/',
                Rule::unique('users', 'student_id')->ignore($student->id),
            ],
            'first_name' => ['sometimes', 'required', 'string', 'max:50'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'last_name' => ['sometimes', 'required', 'string', 'max:50'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($student->id),
            ],
            'department_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:departments,id',
            ],
            'year_level' => ['sometimes', 'required', Rule::in(self::YEAR_LEVELS)],
            'section' => [
                'sometimes',
                'required',
                'string',
                'max:10',
                'regex:/^[A-Z]$/',
            ],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
        ]);

        if (array_intersect(
            ['department_id', 'year_level', 'section'],
            array_keys($validated),
        )) {
            $this->ensureSectionIsConfigured(
                $validated['department_id'] ?? $student->department_id,
                $validated['year_level'] ?? $student->year_level,
                $validated['section'] ?? $student->section,
            );
        }

        foreach ([
            'student_id',
            'first_name',
            'middle_name',
            'last_name',
            'email',
            'department_id',
            'year_level',
            'section',
            'status',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $student->{$field} = $validated[$field];
            }
        }

        $student->save();

        return response()->json([
            'data' => $student->refresh()->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function destroy(User $student): JsonResponse
    {
        $this->ensureStudent($student);

        $student->status = 'inactive';
        $student->save();

        return response()->json([
            'message' => 'Student account deactivated.',
        ]);
    }

    private function ensureSectionIsConfigured(
        ?int $departmentId,
        ?string $yearLevel,
        ?string $section,
    ): void {
        if ($departmentId === null || $yearLevel === null || $section === null) {
            throw ValidationException::withMessages([
                'section' => [
                    'A department, year level, and section are required to validate the student assignment.',
                ],
            ]);
        }

        $configuredSections = DepartmentSection::query()
            ->where('department_id', $departmentId)
            ->where('year_level', $yearLevel)
            ->value('sections');

        $availableSections = is_string($configuredSections)
            ? explode(',', $configuredSections)
            : [];

        if (! in_array($section, $availableSections, true)) {
            throw ValidationException::withMessages([
                'section' => [
                    'The selected section is not configured for this department and year level.',
                ],
            ]);
        }
    }

    private function normalizeSection(Request $request): void
    {
        $section = $request->input('section');

        if (is_string($section)) {
            $request->merge([
                'section' => strtoupper(trim($section)),
            ]);
        }
    }

    private function ensureStudent(User $user): void
    {
        abort_unless($user->role === 'student', 404);
    }
}
```

## 2. Replace `StudentApiTest.php`

Replace the entire contents of `tests/Feature/StudentApiTest.php` with:

```php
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
```

The second creation test deliberately includes an old client-supplied
`school_year` and verifies that the server uses the saved setting instead.
Normal API clients should omit that field.

## 3. Run the Student tests

Run this in the Laravel project terminal:

```powershell
php artisan test --filter=StudentApiTest
```

The Settings API tests are separate; run them using the instructions in
`SETTINGS_MODULE_API_GUIDE.md`.

## 4. Use these Postman payloads

Student creation no longer includes `school_year`:

```json
{
  "student_id": "2026400001",
  "first_name": "Taylor",
  "middle_name": null,
  "last_name": "Student",
  "email": "taylor.student@example.com",
  "department_id": 1,
  "year_level": "1st Year",
  "section": "A"
}
```

Student updates should also omit `school_year`; use the Settings endpoint for
school-year changes and rollover:

```json
{
  "department_id": 1,
  "year_level": "2nd Year",
  "section": "B",
  "status": "active"
}
```
