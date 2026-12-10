# Program Chair Subject Enrollment API: Copy-and-Paste Setup

This guide adds the API for the **Manage Subject Enrollments** feature on the
Program Chair student screen.

## Important: how enrollment works in this system

The current legacy screen uses **automatic subject access**, not manual
enrollment:

- A student normally has access to subjects matching the student's
  department, year level, section, and school year.
- A Program Chair can block a matching subject for an irregular student or
  restore access later.
- These exceptions are stored in `blocked_enrollments`.

This API preserves that behavior. It does not create rows in the legacy
`enrollments` table. That table is retained for compatibility and is not the
source of automatic subject access in the existing Manage Subject Enrollments
screen.

The Google SSO flow is a separate step. Laravel feature tests can verify these
protected routes now; Postman and frontend testing require a Program Chair
Sanctum token.

## Before you begin

Complete these guides/modules first:

- `PROGRAM_CHAIR_STUDENT_MODULE_API_GUIDE.md`
- `PROGRAM_CHAIR_SUBJECT_MODULE_API_GUIDE.md`

They provide the Program Chair middleware, student API, `subjects` table,
Subject model, and subject routes. Confirm those changes and migrations are
already applied. Do not run `php artisan migrate:fresh` on a database with
data.

## Endpoints added by this guide

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/program-chair/students/{student}/enrollments` | List subjects that match the student's profile, with blocked/access status |
| `PUT` | `/api/program-chair/students/{student}/subjects/{subject}/access` | Block or restore the student's access to a matching subject |

Both routes require an authenticated, active Program Chair. The API derives
the department from the logged-in chair; it never accepts a department ID
from the request.

## Step 1: Create the blocked-enrollments migration

Run in the Laravel backend terminal:

```powershell
$env:Path = 'C:\xampp\php;' + $env:Path
php artisan make:migration create_blocked_enrollments_table
```

Replace the generated migration contents with:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blocked_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignId('subject_id')
                ->constrained('subjects')
                ->cascadeOnDelete();
            $table->timestamp('blocked_at')->useCurrent();
            $table->foreignId('blocked_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('reason', 255)->nullable();

            $table->unique(
                ['student_id', 'subject_id'],
                'blocked_enrollments_student_subject_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_enrollments');
    }
};
```

The unique key makes blocking idempotent: the same student cannot have
duplicate blocked records for the same subject. `blocked_by` records which
Program Chair applied the exception and becomes `NULL` if that user is later
deleted.

## Step 2: Create the BlockedEnrollment model

Run:

```powershell
php artisan make:model BlockedEnrollment
```

Replace `app/Models/BlockedEnrollment.php` with:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlockedEnrollment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'student_id',
        'subject_id',
        'blocked_by',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'blocked_at' => 'datetime',
        ];
    }
}
```

There are no `created_at` or `updated_at` columns in this table. The database
sets `blocked_at`.

## Step 3: Create the Program Chair enrollment controller

Run:

```powershell
php artisan make:controller Api/ProgramChair/SubjectEnrollmentController
```

Replace the entire contents of
`app/Http/Controllers/Api/ProgramChair/SubjectEnrollmentController.php` with:

```php
<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\BlockedEnrollment;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubjectEnrollmentController extends Controller
{
    private const DEFAULT_BLOCK_REASON =
        'Irregular student - manually blocked by program chair';

    public function index(Request $request, User $student): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);

        $subjects = Subject::query()
            ->where('department_id', $chair->department_id)
            ->where('year_level', $student->year_level)
            ->where('section', $student->section)
            ->where('school_year', $student->school_year)
            ->with('instructor:id,first_name,middle_name,last_name')
            ->orderBy('subject_code')
            ->get();

        $blockedBySubject = BlockedEnrollment::query()
            ->where('student_id', $student->id)
            ->whereIn('subject_id', $subjects->modelKeys())
            ->get()
            ->keyBy('subject_id');

        $data = $subjects->map(function (Subject $subject) use (
            $blockedBySubject,
        ): array {
            $block = $blockedBySubject->get($subject->id);
            $instructor = $subject->instructor;
            $instructorName = $instructor === null
                ? null
                : trim(implode(' ', array_filter([
                    $instructor->first_name,
                    $instructor->middle_name,
                    $instructor->last_name,
                ])));

            return [
                'subject_id' => $subject->id,
                'subject_code' => $subject->subject_code,
                'subject_name' => $subject->subject_name,
                'semester' => $subject->semester,
                'school_year' => $subject->school_year,
                'instructor_name' => $instructorName,
                'blocked' => $block !== null,
                'block_reason' => $block?->reason,
                'blocked_at' => $block?->blocked_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'data' => $data,
        ]);
    }

    public function updateAccess(
        Request $request,
        User $student,
        Subject $subject,
    ): JsonResponse {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);
        $this->ensureSubjectMatchesStudent($subject, $student, $chair);

        $validated = $request->validate([
            'blocked' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if ($validated['blocked']) {
            $block = BlockedEnrollment::query()->firstOrNew([
                'student_id' => $student->id,
                'subject_id' => $subject->id,
            ]);

            $block->blocked_by = $chair->id;

            if (array_key_exists('reason', $validated)) {
                $block->reason = $validated['reason'];
            } elseif (! $block->exists) {
                $block->reason = self::DEFAULT_BLOCK_REASON;
            }

            $block->save();

            return response()->json([
                'message' => 'Student access blocked successfully.',
                'data' => [
                    'student_id' => $student->id,
                    'subject_id' => $subject->id,
                    'blocked' => true,
                    'reason' => $block->reason,
                ],
            ]);
        }

        BlockedEnrollment::query()
            ->where('student_id', $student->id)
            ->where('subject_id', $subject->id)
            ->delete();

        return response()->json([
            'message' => 'Student access restored successfully.',
            'data' => [
                'student_id' => $student->id,
                'subject_id' => $subject->id,
                'blocked' => false,
                'reason' => null,
            ],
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

    private function ensureStudentBelongsToChair(
        User $student,
        User $chair,
    ): void {
        abort_unless(
            $student->role === 'student'
                && (int) $student->department_id === (int) $chair->department_id,
            404,
        );
    }

    private function ensureSubjectMatchesStudent(
        Subject $subject,
        User $student,
        User $chair,
    ): void {
        abort_unless(
            (int) $subject->department_id === (int) $chair->department_id
                && $subject->year_level === $student->year_level
                && $subject->section === $student->section
                && $subject->school_year === $student->school_year,
            404,
        );
    }
}
```

The list matches the legacy screen's automatic-access rules:
department + year level + section + school year. It does not filter by
semester because the legacy `get_student_enrollments.php` endpoint does not.
The response includes each subject's semester for display.

The update endpoint only changes the exception record. `blocked: true` blocks
access; `blocked: false` removes the exception and restores the default
automatic access. Repeating either request is safe.

## Step 4: Add the routes

Open `routes/api.php`.

Add this import with the other controller imports:

```php
use App\Http\Controllers\Api\ProgramChair\SubjectEnrollmentController;
```

Inside the existing `Route::prefix('program-chair')->middleware('programchair')`
group, add:

```php
Route::get(
    'students/{student}/enrollments',
    [SubjectEnrollmentController::class, 'index'],
);

Route::put(
    'students/{student}/subjects/{subject}/access',
    [SubjectEnrollmentController::class, 'updateAccess'],
);
```

Keep these routes inside both the existing `auth:sanctum` group and the
Program Chair middleware group. Do not put them inside the `admin` group.
Keep the other existing routes in `api.php`.

## Step 5: Add feature tests

Run:

```powershell
php artisan make:test ProgramChairSubjectEnrollmentApiTest
```

Replace `tests/Feature/ProgramChairSubjectEnrollmentApiTest.php` with:

```php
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
```

The tests cover the department boundary, automatic matching, block/restore
behavior, and repeat requests.

## Step 6: Run migration, tests, and route check

Check migration status first. Confirm the Subjects and Enrollments migration
has already run, then apply the new blocked-enrollments migration:

```powershell
php artisan migrate:status
php artisan migrate
```

Run the focused tests and check the new routes:

```powershell
php artisan test --filter=ProgramChairSubjectEnrollmentApiTest
php artisan route:list --path=api/program-chair/students
```

The feature tests use Sanctum's test helper, so they do not need Google SSO.
Manual Postman testing still needs an authenticated Program Chair token; a
superadmin token will be rejected by the Program Chair middleware.

## Step 7: Test in Postman

Set the Authorization type to **Bearer Token** and use a Program Chair
Sanctum token.

### Get a student's automatically matched subjects

```http
GET http://127.0.0.1:8000/api/program-chair/students/12/enrollments
```

Example response:

```json
{
  "data": [
    {
      "subject_id": 25,
      "subject_code": "CS-101",
      "subject_name": "Introduction to Programming",
      "semester": "1st Semester",
      "school_year": "2026-2027",
      "instructor_name": "Alex Instructor",
      "blocked": false,
      "block_reason": null,
      "blocked_at": null
    }
  ]
}
```

### Block a subject for an irregular student

```http
PUT http://127.0.0.1:8000/api/program-chair/students/12/subjects/25/access
Content-Type: application/json
```

```json
{
  "blocked": true,
  "reason": "Irregular study plan"
}
```

### Restore the student's automatic access

```http
PUT http://127.0.0.1:8000/api/program-chair/students/12/subjects/25/access
Content-Type: application/json
```

```json
{
  "blocked": false
}
```

## Expected errors

| Status | Meaning |
|---|---|
| `401` | No valid Sanctum token |
| `403` | Authenticated user is not an active Program Chair |
| `404` | Student is outside the chair's department, or the subject does not match that student's department/cohort |
| `422` | Invalid `blocked` value or invalid reason |

## Scope note

The current legacy Manage Subject Enrollments feature is an access exception
manager. It does not manually enroll a student into arbitrary subjects. If
the product later needs manual enrollment, design that as a separate API
behavior with explicit rules; do not silently change the automatic-access
workflow above.
