# Program Chair Students API: Copy-and-Paste Setup

This guide adds endpoints for Program Chairs to manage students **only in
their assigned department**. Follow the steps in order and copy each complete
file into the path shown.

The API will let a Program Chair:

- List, view, create, and update students from their own department.
- Change a student's status between active and inactive.
- Never archive or restore students. Those actions remain super-admin only.

## Important: Program Chair sign-in prerequisite

The current Laravel `/api/login` endpoint only issues tokens to super admins.
Program Chair Google SSO is not implemented yet. The automated tests below
can verify the Program Chair API without SSO, but you will not be able to
make authenticated Program Chair requests from Postman until the backend
supports Google sign-in and issues Program Chair tokens.

Do not change the super-admin login to accept Program Chair accounts as a
shortcut.

## Step 1: Open the Laravel project terminal

In VS Code, open the Laravel `scanfusion-api` folder and choose
**Terminal → New Terminal**. Run:

```powershell
$env:Path = 'C:\xampp\php;' + $env:Path
php artisan --version
```

Confirm the output shows the Laravel version. Keep using this project
terminal for the commands in this guide.

## Step 2: Check that the required migrations have run

Run:

```powershell
php artisan migrate:status
```

Confirm the migrations for departments, department sections, Settings,
students, and Student Archive show `Ran`. Do not use
`php artisan migrate:fresh`; it drops existing data.

Each Program Chair account must already have:

- `role` set to `program_chair`
- `status` set to `active`
- `department_id` set to its department

## Step 3: Create the middleware

Run this Artisan command:

```powershell
php artisan make:middleware EnsureProgramChair
```

Open `app/Http/Middleware/EnsureProgramChair.php` and replace the **entire
file** with:

```php
<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProgramChair
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            ! $user instanceof User
            || $user->role !== 'program_chair'
            || $user->status !== 'active'
            || $user->department_id === null
        ) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}
```

## Step 4: Register the middleware alias

Open `bootstrap/app.php`.

Add this import with the other imports at the top:

```php
use App\Http\Middleware\EnsureProgramChair;
```

Find the existing `$middleware->alias([...])` block and replace that block
with:

```php
$middleware->alias([
    'superadmin' => EnsureSuperAdmin::class,
    'programchair' => EnsureProgramChair::class,
]);
```

Keep the rest of `bootstrap/app.php` unchanged.

## Step 5: Create the Program Chair Student controller

Run:

```powershell
php artisan make:controller Api/ProgramChair/StudentController
```

Open `app/Http/Controllers/Api/ProgramChair/StudentController.php` and
replace the **entire file** with:

```php
<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class StudentController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    public function index(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'year_level' => [
                'sometimes',
                'nullable',
                Rule::in(self::YEAR_LEVELS),
            ],
            'section' => ['sometimes', 'nullable', 'string', 'max:10'],
            'status' => [
                'sometimes',
                'nullable',
                Rule::in(['active', 'inactive']),
            ],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $students = $this->studentsFor($chair);

        if (isset($validated['year_level'])) {
            $students->where('year_level', $validated['year_level']);
        }

        if (isset($validated['section'])) {
            $students->where(
                'section',
                strtoupper(trim($validated['section'])),
            );
        }

        if (isset($validated['status'])) {
            $students->where('status', $validated['status']);
        }

        if (isset($validated['search'])) {
            $term = '%'.$validated['search'].'%';

            $students->where(function (Builder $query) use ($term): void {
                $query->where('student_id', 'like', $term)
                    ->orWhere('first_name', 'like', $term)
                    ->orWhere('middle_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        }

        return response()->json(
            $students
                ->orderBy('status')
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->paginate($validated['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);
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
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'section' => ['required', 'string', 'max:10', 'regex:/^[A-Z]$/'],
        ]);

        $this->ensureSectionIsConfigured(
            (int) $chair->department_id,
            $validated['year_level'],
            $validated['section'],
        );

        $student = DB::transaction(function () use ($chair, $validated): User {
            $defaultSchoolYear = DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->lockForUpdate()
                ->value('setting_value');

            if (! is_string($defaultSchoolYear)) {
                throw new RuntimeException(
                    'The default_school_year setting is missing. Verify the settings migration.',
                );
            }

            $student = new User;
            $student->student_id = $validated['student_id'];
            $student->first_name = $validated['first_name'];
            $student->middle_name = $validated['middle_name'] ?? null;
            $student->last_name = $validated['last_name'];
            $student->email = $validated['email'];
            $student->password = null;
            $student->role = 'student';
            $student->status = 'active';
            $student->department_id = $chair->department_id;
            $student->year_level = $validated['year_level'];
            $student->section = $validated['section'];
            $student->school_year = $defaultSchoolYear;
            $student->save();

            return $student->load(
                'department:id,department_code,department_name',
            );
        });

        return response()->json(['data' => $student], 201);
    }

    public function show(Request $request, User $student): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);

        return response()->json([
            'data' => $student->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function update(
        Request $request,
        User $student,
    ): JsonResponse {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);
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
            'year_level' => [
                'sometimes',
                'required',
                Rule::in(self::YEAR_LEVELS),
            ],
            'section' => [
                'sometimes',
                'required',
                'string',
                'max:10',
                'regex:/^[A-Z]$/',
            ],
            'status' => [
                'sometimes',
                'required',
                Rule::in(['active', 'inactive']),
            ],
        ]);

        if (
            array_intersect(['year_level', 'section'], array_keys($validated))
        ) {
            $this->ensureSectionIsConfigured(
                (int) $chair->department_id,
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

    private function programChair(Request $request): User
    {
        $chair = $request->user();

        abort_unless(
            $chair instanceof User
                && $chair->role === 'program_chair'
                && $chair->status === 'active'
                && $chair->department_id !== null,
            403,
        );

        return $chair;
    }

    private function studentsFor(User $chair): Builder
    {
        return User::query()
            ->where('role', 'student')
            ->where('department_id', $chair->department_id)
            ->where('is_archived', false)
            ->with('department:id,department_code,department_name');
    }

    private function ensureStudentBelongsToChair(
        User $student,
        User $chair,
    ): void {
        abort_unless(
            $student->role === 'student'
                && (int) $student->department_id === (int) $chair->department_id
                && ! $student->is_archived,
            404,
        );
    }

    private function ensureSectionIsConfigured(
        int $departmentId,
        string $yearLevel,
        string $section,
    ): void {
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
                    'The selected section is not configured for your department and year level.',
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
}
```

The create and update rules intentionally do not accept `department_id`,
`school_year`, `role`, or archive fields from the request. The controller
uses the logged-in chair's department and the saved school-year setting.

## Step 6: Add the routes

Open `routes/api.php`.

Add this import with the existing controller imports:

```php
use App\Http\Controllers\Api\ProgramChair\StudentController as ProgramChairStudentController;
```

Inside the outer `Route::middleware('auth:sanctum')->group(...)`, add the
following group **outside** the existing super-admin group:

```php
Route::prefix('program-chair')
    ->middleware('programchair')
    ->group(function () {
        Route::apiResource('students', ProgramChairStudentController::class)
            ->only(['index', 'store', 'show', 'update'])
            ->parameters(['students' => 'student']);
    });
```

Do not put this group inside `Route::prefix('admin')->middleware('superadmin')`.
There is deliberately no `DELETE`, archive, or restore route here.

## Step 7: Create the feature test

Run:

```powershell
php artisan make:test ProgramChairStudentApiTest
```

Replace the entire contents of
`tests/Feature/ProgramChairStudentApiTest.php` with:

```php
<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
```

## Step 8: Check the routes and run tests

Check that the Program Chair routes were registered:

```powershell
php artisan route:list --path=api/program-chair/students
```

The list should contain `GET`, `POST`, `GET {student}`, and `PUT/PATCH
{student}`. It must not contain `DELETE`, archive, or restore actions.

Run the new feature test:

```powershell
php artisan test --filter=ProgramChairStudentApiTest
```

If it passes, run the full backend test suite:

```powershell
php artisan test
```

## Step 9: Postman examples (after Program Chair Google SSO exists)

The Program Chair endpoints require a Program Chair bearer token. Once Google
SSO is implemented and provides that token, set Postman's Authorization type
to **Bearer Token**, paste the token, and set `Content-Type` to
`application/json`.

### List this Program Chair's department students

```http
GET http://127.0.0.1:8000/api/program-chair/students
```

Optional query parameters: `search`, `year_level`, `section`, `status`, and
`per_page`. The server always scopes results to the authenticated chair's
department.

### Create a student

```http
POST http://127.0.0.1:8000/api/program-chair/students
```

```json
{
  "student_id": "2026400010",
  "first_name": "Jordan",
  "middle_name": null,
  "last_name": "Student",
  "email": "jordan.student@example.com",
  "year_level": "1st Year",
  "section": "A"
}
```

Do not send `department_id`, `school_year`, `role`, `status`, or `password`.
The API assigns the chair's department, Settings school year, role, active
status, and null password.

### View a student

```http
GET http://127.0.0.1:8000/api/program-chair/students/1
```

Use an ID from the list request. An ID from another department should return
`404`.

### Update a student

```http
PATCH http://127.0.0.1:8000/api/program-chair/students/1
```

```json
{
  "year_level": "2nd Year",
  "section": "B",
  "status": "inactive"
}
```

The section must be configured for the Program Chair's department and the
selected year level. To activate the student, set status to `active`.

## Next module

After this module is implemented and tested, build the Program Chair Subject
API. It should use the same department scoping and Settings defaults for new
subject school year and semester.
