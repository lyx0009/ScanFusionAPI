# Student Module: Laravel API Setup

This guide adds super-admin endpoints for managing student accounts. A
student is a `users` row with `role = 'student'`, a unique 10-digit
`student_id`, one department, a year level, a configured section, and a
school year.

The existing ScanFusion form uses Google email for student sign-in. In the
Laravel API, use the existing `users.email` field for that Google email.
Student accounts receive no password; the API assigns the role and active
status. This guide provisions accounts but does not implement Google SSO
login. Do not expose public student registration.

The old PHP application used a `student_departments` pivot table, but each
student belongs to one department and the Laravel API already has a nullable
`users.department_id` column. This guide reuses that column instead of adding
a second relationship table.

The old application gets the school year from Settings. In the initial
Student API setup, `school_year` is sent in requests because the Laravel
Settings API does not exist yet. After completing
`SETTINGS_MODULE_API_GUIDE.md`, follow its integration steps: student creation
will use the saved default. Omit `school_year` from student create/update
requests and test payloads, and update the create test's expected database
value to match `settings.default_school_year`.

## 1. Open the project in VS Code

Open the `scanfusion-api` folder in VS Code and use **Terminal → New
Terminal**. In the integrated PowerShell terminal, ensure XAMPP PHP is first
on this terminal session's path:

```powershell
$env:Path = 'C:\xampp\php;' + $env:Path
(Get-Command php).Source
```

Confirm the output is `C:\xampp\php\php.exe`. Run the remaining commands in
this same terminal. If it is not already in the project folder:

```powershell
Set-Location 'C:\Users\lyx\OneDrive\Desktop\NBProject\ScanFusionAPI\scanfusion-api'
php artisan --version
```

## 2. Add student fields to `users`

The Laravel `users` table already contains the name, email, role, status, and
department fields. Add only the fields needed for student records:

```powershell
php artisan make:migration add_student_fields_to_users_table --table=users
```

Replace the generated migration's `up()` and `down()` methods with:

```php
public function up(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->string('student_id', 20)->nullable();
        $table->string('year_level', 20)->nullable();
        $table->string('section', 10)->nullable();
        $table->string('school_year', 20)->nullable();
        $table->unique('student_id', 'users_student_id_unique');
    });
}

public function down(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->dropUnique('users_student_id_unique');
        $table->dropColumn([
            'student_id',
            'year_level',
            'section',
            'school_year',
        ]);
    });
}
```

Keep the generated migration's existing `use` statements. These fields are
nullable because super-admin and instructor rows share the `users` table.
The unique index allows only one account per student ID while allowing
non-student accounts to leave `student_id` null.

## 3. Update the Eloquent relationships

### `app/Models/User.php`

Add these fields to the existing `$fillable` array:

```php
'student_id',
'year_level',
'section',
'school_year',
```

Keep the existing `department()` relationship. The student controller below
sets role and status directly instead of accepting them from request data.

### `app/Models/Department.php`

The model already imports `HasMany`. Keep its existing relationships and add:

```php
public function students(): HasMany
{
    return $this->hasMany(User::class)->where('role', 'student');
}
```

## 4. Run and verify the migration

This is an additive migration. It does not rebuild tables or delete existing
accounts. Do not use `migrate:fresh` on your database.

```powershell
php artisan migrate
php artisan migrate:status
```

Confirm `add_student_fields_to_users_table` shows `Ran`.

## 5. Create the controller

Generate the API controller:

```powershell
php artisan make:controller Api/SuperAdmin/StudentController
```

Replace `app/Http/Controllers/Api/SuperAdmin/StudentController.php` with:

```php
<?php

namespace App\Http\Controllers\Api\SuperAdmin;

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
            'school_year' => [
                'required',
                'string',
                'max:20',
                'regex:/^\d{4}-\d{4}$/',
            ],
        ]);

        $this->ensureSectionIsConfigured(
            $validated['department_id'],
            $validated['year_level'],
            $validated['section'],
        );

        $student = DB::transaction(function () use ($validated): User {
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
            $user->school_year = $validated['school_year'];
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
            'school_year' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                'regex:/^\d{4}-\d{4}$/',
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
            'school_year',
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

The API checks that a section exists in `department_sections` for the
submitted department and year level. It also normalizes the section to
uppercase. For example, `a` is stored as `A`.

## 6. Add super-admin-only routes

Open `routes/api.php` and add this import:

```php
use App\Http\Controllers\Api\SuperAdmin\StudentController;
```

Inside the existing `auth:sanctum` group and nested `admin` group protected
by `superadmin`, add:

```php
Route::apiResource('students', StudentController::class)
    ->parameters(['students' => 'student']);
```

Keep these routes inside both middleware groups. Do not add a public
registration route.

## 7. Check the routes

```powershell
php artisan route:list --path=api/admin/students
```

The resource should provide list, create, show, update, and deactivate routes.

## 8. Add feature tests

Generate the test:

```powershell
php artisan make:test StudentApiTest
```

Replace `tests/Feature/StudentApiTest.php` with:

```php
<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $created = $this->postJson('/api/admin/students', [
            'student_id' => '2026400001',
            'first_name' => 'Taylor',
            'middle_name' => null,
            'last_name' => 'Student',
            'email' => 'taylor.student@example.test',
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'a',
            'school_year' => '2026-2027',
            'role' => 'superadmin',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'student')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.section', 'A')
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
            'school_year' => '2026-2027',
            'password' => null,
        ]);

        $this->getJson('/api/admin/students')
            ->assertOk()
            ->assertJsonPath('data.0.id', $studentId)
            ->assertJsonPath('data.0.email', 'taylor.student@example.test');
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
            'school_year' => '2026-2027',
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
        $student->school_year = '2026-2027';
        $student->save();

        return $student;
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

Run the focused tests:

```powershell
php artisan test --filter=StudentApiTest
```

## 9. Try it in Postman

Log in with the super-admin account at `POST /api/login`, then copy the
returned token. For each request, select **Authorization → Bearer Token** and
paste the token. Set `Content-Type: application/json`.

### Create a student

`POST http://127.0.0.1:8000/api/admin/students`

```json
{
  "student_id": "2026400001",
  "first_name": "Taylor",
  "middle_name": null,
  "last_name": "Student",
  "email": "taylor.student@example.com",
  "department_id": 1,
  "year_level": "1st Year",
  "section": "A",
  "school_year": "2026-2027"
}
```

Replace the sample email with an unused Google email and use an existing
department ID with a section configured for the selected year level.
`school_year` must use the `YYYY-YYYY` format. Do not send `role`, `status`,
or `password`; the API controls those fields.

### List students

`GET http://127.0.0.1:8000/api/admin/students`

### Show a student

`GET http://127.0.0.1:8000/api/admin/students/1`

Replace `1` with the ID returned by the create request.

### Update a student

`PATCH http://127.0.0.1:8000/api/admin/students/1`

```json
{
  "department_id": 1,
  "year_level": "2nd Year",
  "section": "B",
  "school_year": "2026-2027",
  "status": "active"
}
```

Whenever changing department, year level, or section, send a combination that
exists in `department_sections`.

### Deactivate a student

`DELETE http://127.0.0.1:8000/api/admin/students/1`

The student remains in the database with `status = inactive`. This guide does
not add permanent deletion or bulk deletion.

Deactivation is not the same as archiving. To archive or restore inactive
students, use the separate `STUDENT_ARCHIVE_POSTMAN_GUIDE.md` workflow.

## Next

After these endpoints pass their tests, connect student login to the
server-verified Google SSO flow and then build the next dependent module.
