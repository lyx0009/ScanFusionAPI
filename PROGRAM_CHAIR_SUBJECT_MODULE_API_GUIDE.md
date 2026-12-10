# Program Chair Subjects API: Copy-and-Paste Setup

This guide adds Program Chair endpoints for managing subjects assigned to
their own department. Follow the steps in order and copy each complete file
into the path shown.

The API will let an authenticated Program Chair:

- List, view, create, update, and delete subjects in their department.
- Assign a subject to a configured year-level/section combination.
- Assign an active instructor who belongs to their department, or leave the
  subject unassigned.
- Use the Settings API's default school year and semester when creating a
  subject.
- Delete a subject only if it has no student enrollments.

The enrollment table is created here so subject deletion can protect
enrollment records. The API for managing enrollments is a separate upcoming
module. This guide does not implement subject archive or CSV import.

## Important: prerequisites

Complete the Program Chair Student API guide first:

`PROGRAM_CHAIR_STUDENT_MODULE_API_GUIDE.md`

That guide adds the `programchair` middleware alias. The Program Chair
Google SSO flow is not implemented yet, so automated tests can exercise
these endpoints, but Postman requests need a Program Chair bearer token that
the current login endpoint cannot issue.

The Laravel backend should already have department, instructor, section,
Settings, Student, and Student Archive migrations applied. Do not run
`php artisan migrate:fresh` on a database with data.

## Step 1: Open the Laravel project terminal

In VS Code, open the Laravel `scanfusion-api` folder and choose
**Terminal → New Terminal**. Run:

```powershell
$env:Path = 'C:\xampp\php;' + $env:Path
php artisan --version
```

Keep using this terminal for the commands in this guide.

## Step 2: Create the Subject and Enrollment migration

Run:

```powershell
php artisan make:migration create_subjects_and_enrollments_tables
```

Open the generated migration in `database/migrations/` and replace the
**entire file** with:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('subject_code', 20);
            $table->string('subject_name', 150);
            $table->foreignId('department_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->string('year_level', 20);
            $table->string('section', 10);
            $table->string('semester', 20);
            $table->unsignedTinyInteger('units');
            $table->foreignId('instructor_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('description')->nullable();
            $table->string('school_year', 20);
            $table->timestamps();

            $table->unique(
                [
                    'subject_code',
                    'department_id',
                    'year_level',
                    'section',
                    'semester',
                    'school_year',
                ],
                'subjects_assignment_unique',
            );
            $table->index(
                ['department_id', 'school_year', 'semester'],
                'subjects_department_term_index',
            );
        });

        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignId('subject_id')
                ->constrained('subjects')
                ->cascadeOnDelete();
            $table->string('semester', 20);
            $table->string('school_year', 20)->nullable();
            $table->timestamp('enrolled_at')->useCurrent();

            $table->unique(
                ['student_id', 'subject_id'],
                'enrollments_student_subject_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollments');
        Schema::dropIfExists('subjects');
    }
};
```

The unique key permits a subject code to be reused in another year level,
section, semester, or school year, but not duplicated for the same assignment.
The enrollment table is included for data integrity; its API comes later.

Run and verify the migration:

```powershell
php artisan migrate
php artisan migrate:status
```

Confirm the new migration shows `Ran`.

## Step 3: Create the Subject model

Run:

```powershell
php artisan make:model Subject
```

Replace the entire contents of `app/Models/Subject.php` with:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subject extends Model
{
    use HasFactory;

    protected $fillable = [
        'subject_code',
        'subject_name',
        'department_id',
        'year_level',
        'section',
        'semester',
        'units',
        'instructor_id',
        'description',
        'school_year',
    ];

    protected function casts(): array
    {
        return [
            'units' => 'integer',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }
}
```

## Step 4: Create the Program Chair Subject controller

Run:

```powershell
php artisan make:controller Api/ProgramChair/SubjectController
```

Replace the entire contents of
`app/Http/Controllers/Api/ProgramChair/SubjectController.php` with:

```php
<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SubjectController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    private const SEMESTERS = [
        '1st Semester',
        '2nd Semester',
        'Summer',
    ];

    public function sectionOptions(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);
        $validated = $request->validate([
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
        ]);

        $configuredSections = DepartmentSection::query()
            ->where('department_id', $chair->department_id)
            ->where('year_level', $validated['year_level'])
            ->value('sections');

        $sections = is_string($configuredSections)
            ? array_map('trim', explode(',', $configuredSections))
            : [];

        return response()->json([
            'data' => [
                'year_level' => $validated['year_level'],
                'sections' => $sections,
            ],
        ]);
    }

    public function instructors(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);

        $instructors = User::query()
            ->where('role', 'instructor')
            ->where('status', 'active')
            ->whereHas(
                'departments',
                fn (Builder $query) => $query->where(
                    'departments.id',
                    $chair->department_id,
                ),
            )
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get([
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
            ]);

        return response()->json(['data' => $instructors]);
    }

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
            'semester' => [
                'sometimes',
                'nullable',
                Rule::in(self::SEMESTERS),
            ],
            'school_year' => ['sometimes', 'nullable', 'string', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $subjects = $this->subjectsFor($chair);

        foreach (['year_level', 'semester', 'school_year'] as $field) {
            if (isset($validated[$field])) {
                $subjects->where($field, $validated[$field]);
            }
        }

        if (isset($validated['section'])) {
            $subjects->where(
                'section',
                strtoupper(trim($validated['section'])),
            );
        }

        if (isset($validated['search'])) {
            $term = '%'.$validated['search'].'%';

            $subjects->where(function (Builder $query) use ($term): void {
                $query->where('subject_code', 'like', $term)
                    ->orWhere('subject_name', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        return response()->json(
            $subjects
                ->orderBy('subject_code')
                ->paginate($validated['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->normalizeSubjectCode($request);
        $this->normalizeSection($request);

        $validated = $request->validate([
            'subject_code' => [
                'required',
                'string',
                'max:20',
                'regex:/^[A-Z0-9-]{2,20}$/',
            ],
            'subject_name' => ['required', 'string', 'min:3', 'max:150'],
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'section' => ['required', 'string', 'max:10'],
            'units' => ['required', 'integer', 'min:1', 'max:6'],
            'instructor_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:users,id',
            ],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $departmentId = (int) $chair->department_id;
        $this->ensureSectionIsConfigured(
            $departmentId,
            $validated['year_level'],
            $validated['section'],
        );
        $this->ensureInstructorIsAvailable(
            $validated['instructor_id'] ?? null,
            $departmentId,
        );

        $subject = DB::transaction(function () use (
            $chair,
            $departmentId,
            $validated,
        ): Subject {
            $settings = DB::table('settings')
                ->whereIn('setting_key', [
                    'default_school_year',
                    'default_semester',
                ])
                ->lockForUpdate()
                ->pluck('setting_value', 'setting_key')
                ->all();

            if (
                ! isset($settings['default_school_year'])
                || ! is_string($settings['default_school_year'])
                || ! isset($settings['default_semester'])
                || ! is_string($settings['default_semester'])
            ) {
                throw new RuntimeException(
                    'Academic defaults are missing. Verify the Settings migration.',
                );
            }

            $this->ensureSubjectCodeIsAvailable(
                $validated['subject_code'],
                $departmentId,
                $validated['year_level'],
                $validated['section'],
                $settings['default_semester'],
                $settings['default_school_year'],
            );

            $subject = new Subject;
            $subject->subject_code = $validated['subject_code'];
            $subject->subject_name = $validated['subject_name'];
            $subject->department_id = $chair->department_id;
            $subject->year_level = $validated['year_level'];
            $subject->section = $validated['section'];
            $subject->semester = $settings['default_semester'];
            $subject->units = $validated['units'];
            $subject->instructor_id = $validated['instructor_id'] ?? null;
            $subject->description = $validated['description'] ?? null;
            $subject->school_year = $settings['default_school_year'];
            $subject->save();

            return $subject->load([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]);
        });

        return response()->json(['data' => $subject], 201);
    }

    public function show(Request $request, Subject $subject): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureSubjectBelongsToChair($subject, $chair);

        return response()->json([
            'data' => $subject->load([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]),
        ]);
    }

    public function update(
        Request $request,
        Subject $subject,
    ): JsonResponse {
        $chair = $this->programChair($request);
        $this->ensureSubjectBelongsToChair($subject, $chair);
        $this->normalizeSubjectCode($request);
        $this->normalizeSection($request);

        $validated = $request->validate([
            'subject_code' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                'regex:/^[A-Z0-9-]{2,20}$/',
            ],
            'subject_name' => [
                'sometimes',
                'required',
                'string',
                'min:3',
                'max:150',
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
            ],
            'semester' => [
                'sometimes',
                'required',
                Rule::in(self::SEMESTERS),
            ],
            'school_year' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                'regex:/^\d{4}-\d{4}$/',
            ],
            'units' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:6',
            ],
            'instructor_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:users,id',
            ],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $departmentId = (int) $chair->department_id;
        $yearLevel = $validated['year_level'] ?? $subject->year_level;
        $section = $validated['section'] ?? $subject->section;
        if (array_intersect(['year_level', 'section'], array_keys($validated))) {
            $this->ensureSectionIsConfigured(
                $departmentId,
                $yearLevel,
                $section,
            );
        }

        if (array_key_exists('instructor_id', $validated)) {
            $this->ensureInstructorIsAvailable(
                $validated['instructor_id'],
                $departmentId,
            );
        }

        $subjectCode = $validated['subject_code'] ?? $subject->subject_code;
        $semester = $validated['semester'] ?? $subject->semester;
        $schoolYear = $validated['school_year'] ?? $subject->school_year;

        $this->ensureSubjectCodeIsAvailable(
            $subjectCode,
            $departmentId,
            $yearLevel,
            $section,
            $semester,
            $schoolYear,
            $subject->id,
        );

        foreach ([
            'subject_code',
            'subject_name',
            'year_level',
            'section',
            'semester',
            'school_year',
            'units',
            'instructor_id',
            'description',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $subject->{$field} = $validated[$field];
            }
        }

        $subject->save();

        return response()->json([
            'data' => $subject->refresh()->load([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]),
        ]);
    }

    public function destroy(Request $request, Subject $subject): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureSubjectBelongsToChair($subject, $chair);

        $deleted = DB::transaction(function () use (
            $chair,
            $subject,
        ): bool {
            $subject = Subject::query()
                ->whereKey($subject->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureSubjectBelongsToChair($subject, $chair);

            $hasEnrollments = DB::table('enrollments')
                ->where('subject_id', $subject->id)
                ->exists();

            if ($hasEnrollments) {
                return false;
            }

            $subject->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json([
                'message' => 'Cannot delete a subject while students are enrolled. Remove its enrollments first.',
            ], 409);
        }

        return response()->json([
            'message' => 'Subject deleted successfully.',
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

    private function subjectsFor(User $chair): Builder
    {
        return Subject::query()
            ->where('department_id', $chair->department_id)
            ->with([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]);
    }

    private function ensureSubjectBelongsToChair(
        Subject $subject,
        User $chair,
    ): void {
        abort_unless(
            (int) $subject->department_id === (int) $chair->department_id,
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
            ? array_map('trim', explode(',', $configuredSections))
            : [];

        if (! in_array($section, $availableSections, true)) {
            throw ValidationException::withMessages([
                'section' => [
                    'The selected section is not configured for your department and year level.',
                ],
            ]);
        }
    }

    private function ensureInstructorIsAvailable(
        ?int $instructorId,
        int $departmentId,
    ): void {
        if ($instructorId === null) {
            return;
        }

        $isAvailable = User::query()
            ->whereKey($instructorId)
            ->where('role', 'instructor')
            ->where('status', 'active')
            ->whereHas(
                'departments',
                fn (Builder $query) => $query->where(
                    'departments.id',
                    $departmentId,
                ),
            )
            ->exists();

        if (! $isAvailable) {
            throw ValidationException::withMessages([
                'instructor_id' => [
                    'The selected instructor must be active and assigned to your department.',
                ],
            ]);
        }
    }

    private function ensureSubjectCodeIsAvailable(
        string $subjectCode,
        int $departmentId,
        string $yearLevel,
        string $section,
        string $semester,
        string $schoolYear,
        ?int $ignoreId = null,
    ): void {
        $query = Subject::query()
            ->where('subject_code', $subjectCode)
            ->where('department_id', $departmentId)
            ->where('year_level', $yearLevel)
            ->where('section', $section)
            ->where('semester', $semester)
            ->where('school_year', $schoolYear);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'subject_code' => [
                    'This subject code already exists for the same department, year, section, semester, and school year.',
                ],
            ]);
        }
    }

    private function normalizeSubjectCode(Request $request): void
    {
        $code = $request->input('subject_code');

        if (is_string($code)) {
            $request->merge([
                'subject_code' => strtoupper(trim($code)),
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

The controller derives the department from the logged-in chair. It does not
accept `department_id`, `semester`, or `school_year` on create; Settings
provides the term defaults. On update, semester and school year can be changed
as in the existing edit form.

## Step 5: Add the routes

This full `routes/api.php` replacement assumes you have already completed
the Program Chair Student API guide, including its controller and
`programchair` middleware alias. Replace the entire `routes/api.php` file
with:

```php
<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProgramChair\StudentController as ProgramChairStudentController;
use App\Http\Controllers\Api\ProgramChair\SubjectController as ProgramChairSubjectController;
use App\Http\Controllers\Api\StudentArchiveController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentSectionController;
use App\Http\Controllers\Api\SuperAdmin\InstructorController;
use App\Http\Controllers\Api\SuperAdmin\ProgramChairController;
use App\Http\Controllers\Api\SuperAdmin\SettingsController;
use App\Http\Controllers\Api\SuperAdmin\StudentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    Route::get(
        'program-chair/archived-students',
        [StudentArchiveController::class, 'programChairIndex'],
    );

    Route::prefix('program-chair')
        ->middleware('programchair')
        ->group(function () {
            Route::get(
                'sections',
                [ProgramChairSubjectController::class, 'sectionOptions'],
            );

            Route::apiResource(
                'students',
                ProgramChairStudentController::class,
            )
                ->only(['index', 'store', 'show', 'update'])
                ->parameters(['students' => 'student']);

            Route::get(
                'instructors',
                [ProgramChairSubjectController::class, 'instructors'],
            );

            Route::apiResource('subjects', ProgramChairSubjectController::class)
                ->parameters(['subjects' => 'subject']);
        });

    Route::prefix('admin')
        ->middleware('superadmin')
        ->group(function () {
            Route::get('/me', [AuthController::class, 'me']);

            Route::apiResource('departments', DepartmentController::class)
                ->only(['index', 'store', 'show', 'update']);

            Route::apiResource('program-chairs', ProgramChairController::class)
                ->parameters(['program-chairs' => 'programChair']);

            Route::apiResource('instructors', InstructorController::class)
                ->parameters(['instructors' => 'instructor']);

            Route::apiResource(
                'department-sections',
                DepartmentSectionController::class,
            )
                ->parameters(['department-sections' => 'departmentSection']);

            Route::apiResource('students', StudentController::class)
                ->parameters(['students' => 'student']);

            Route::get('settings', [SettingsController::class, 'show']);
            Route::put('settings', [SettingsController::class, 'update']);

            Route::get(
                'student-archives/inactive',
                [StudentArchiveController::class, 'inactive'],
            );
            Route::get(
                'student-archives/stats',
                [StudentArchiveController::class, 'stats'],
            );
            Route::get(
                'student-archives',
                [StudentArchiveController::class, 'index'],
            );
            Route::post(
                'student-archives/bulk',
                [StudentArchiveController::class, 'bulkArchive'],
            );
            Route::post(
                'students/{student}/archive',
                [StudentArchiveController::class, 'archive'],
            );
            Route::post(
                'students/{student}/restore',
                [StudentArchiveController::class, 'restore'],
            );
        });
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
```

The Program Chair routes are inside `auth:sanctum` and the `programchair`
middleware group, separate from the super-admin-only `admin` group. The
section and instructor lookups supply form options and are limited to the
chair's department.

The endpoints will be:

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/program-chair/sections?year_level=1st%20Year` | Get configured sections for a year level |
| `GET` | `/api/program-chair/instructors` | List active instructors in this department |
| `GET` | `/api/program-chair/subjects` | List this department's subjects |
| `POST` | `/api/program-chair/subjects` | Create a subject |
| `GET` | `/api/program-chair/subjects/{subject}` | View one subject |
| `PUT/PATCH` | `/api/program-chair/subjects/{subject}` | Update a subject |
| `DELETE` | `/api/program-chair/subjects/{subject}` | Delete if there are no enrollments |

Enrollment management routes are not part of this module.

## Step 6: Create the feature test

Run:

```powershell
php artisan make:test ProgramChairSubjectApiTest
```

Replace the entire contents of
`tests/Feature/ProgramChairSubjectApiTest.php` with:

```php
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
```

## Step 7: Check routes and run tests

Confirm the routes:

```powershell
php artisan route:list --path=api/program-chair
```

Run the new feature test:

```powershell
php artisan test --filter=ProgramChairSubjectApiTest
```

Then run the full suite:

```powershell
php artisan test
```

Do not continue to Postman until the tests pass.

## Step 8: Postman examples (after Program Chair Google SSO exists)

Use a bearer token issued to an active Program Chair. The current backend
login only issues super-admin tokens; do not use a super-admin token to test
these role-protected routes.

### Get configured sections for a year level

```http
GET http://127.0.0.1:8000/api/program-chair/sections?year_level=1st%20Year
```

The API returns only the section configuration for the authenticated chair's
department.

### List active instructors for subject assignment

```http
GET http://127.0.0.1:8000/api/program-chair/instructors
```

Only active instructors assigned to the Program Chair's department are
returned.

### List subjects

```http
GET http://127.0.0.1:8000/api/program-chair/subjects
```

Optional query parameters are `search`, `year_level`, `section`, `semester`,
`school_year`, and `per_page`. The API always scopes results to the signed-in
chair's department.

### Create a subject

```http
POST http://127.0.0.1:8000/api/program-chair/subjects
```

```json
{
  "subject_code": "CS-101",
  "subject_name": "Introduction to Programming",
  "year_level": "1st Year",
  "section": "A",
  "units": 3,
  "instructor_id": null,
  "description": "Programming fundamentals"
}
```

The API sets `department_id`, `semester`, and `school_year` from the
authenticated Program Chair and Settings. To assign an instructor, provide
the ID of an active instructor assigned to the chair's department.

### View a subject

```http
GET http://127.0.0.1:8000/api/program-chair/subjects/1
```

### Update a subject

```http
PATCH http://127.0.0.1:8000/api/program-chair/subjects/1
```

```json
{
  "subject_name": "Introduction to Programming",
  "year_level": "2nd Year",
  "section": "B",
  "semester": "2nd Semester",
  "school_year": "2027-2028",
  "units": 4,
  "instructor_id": null
}
```

Changing the year level or section requires a matching section configuration
for the Program Chair's department.

### Delete a subject

```http
DELETE http://127.0.0.1:8000/api/program-chair/subjects/1
```

Deletion is rejected with **409 Conflict** while the subject has enrollments.
Use the future Enrollment API to remove enrollments before deleting a subject.

## Next module

After the Program Chair Subject API passes its tests, implement the Program
Chair Subject Enrollment API. That module should let chairs manage enrollments
only for students and subjects in their assigned department.
