# Settings Module: Laravel API Setup

This guide adds super-admin endpoints for the two academic settings managed
by the existing ScanFusion Settings screen:

- `default_school_year`
- `default_semester`

Changing the default school year keeps the existing system behavior: active
students assigned to a different, non-null school year are recorded in
`student_school_year_history` and deactivated. The update request must
explicitly confirm that rollover before the API applies it.

The Laravel Settings API is restricted to super-admins. It does not expose
arbitrary setting keys. The old database also contains `system_name` and
`institution` values, but the existing Settings screen does not edit those.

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

## 2. Create the settings and student history migrations

Generate both additive migrations in this order:

```powershell
php artisan make:migration create_settings_table
php artisan make:migration create_student_school_year_history_table
```

In the generated `create_settings_table` migration, use:

```php
public function up(): void
{
    Schema::create('settings', function (Blueprint $table) {
        $table->id();
        $table->string('setting_key', 50)->unique();
        $table->string('setting_value', 255);
        $table->text('description')->nullable();
        $table->timestamp('updated_at')
            ->useCurrent()
            ->useCurrentOnUpdate();
    });

    $currentYear = now()->year;
    $schoolYear = $currentYear.'-'.($currentYear + 1);
    $now = now();

    DB::table('settings')->insert([
        [
            'setting_key' => 'default_school_year',
            'setting_value' => $schoolYear,
            'description' => 'Default school year for new students and subjects.',
            'updated_at' => $now,
        ],
        [
            'setting_key' => 'default_semester',
            'setting_value' => '1st Semester',
            'description' => 'Default semester for the current school year.',
            'updated_at' => $now,
        ],
    ]);
}

public function down(): void
{
    Schema::dropIfExists('settings');
}
```

In the generated `create_student_school_year_history_table` migration, use:

```php
public function up(): void
{
    Schema::create('student_school_year_history', function (Blueprint $table) {
        $table->id();
        $table->foreignId('student_id')
            ->constrained('users')
            ->cascadeOnDelete();
        $table->string('school_year', 20);
        $table->string('status', 20);
        $table->timestamp('saved_at')->useCurrent();
        $table->unique(
            ['student_id', 'school_year'],
            'student_school_year_history_student_year_unique',
        );
    });
}

public function down(): void
{
    Schema::dropIfExists('student_school_year_history');
}
```

Keep the generated migrations' existing `use` statements. Add this import to
the settings migration because it seeds the table:

```php
use Illuminate\Support\Facades\DB;
```

The initial school year uses the server's current year and following year,
not the old example value `2024-2025`. The history table stores each student's
status for a school year; its unique key lets a later rollover update an
existing snapshot instead of duplicating it.

## 3. Run and verify the migrations

These are additive migrations. They create new tables and do not rebuild or
delete existing tables. Do not use `migrate:fresh` on your database.

```powershell
php artisan migrate
php artisan migrate:status
```

Confirm `create_settings_table` and
`create_student_school_year_history_table` show `Ran`.

## 4. Create the Settings controller

Generate the API controller:

```powershell
php artisan make:controller Api/SuperAdmin/SettingsController
```

Replace `app/Http/Controllers/Api/SuperAdmin/SettingsController.php` with:

```php
<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SettingsController extends Controller
{
    private const SETTING_KEYS = [
        'default_school_year',
        'default_semester',
    ];

    private const SEMESTERS = [
        '1st Semester',
        '2nd Semester',
        'Summer',
    ];

    public function show(): JsonResponse
    {
        return response()->json([
            'data' => $this->academicSettings(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'default_school_year' => [
                'required',
                'string',
                'max:20',
                'regex:/^\d{4}-\d{4}$/',
            ],
            'default_semester' => [
                'required',
                Rule::in(self::SEMESTERS),
            ],
            'confirm_school_year_change' => ['sometimes', 'boolean'],
        ]);

        [$firstYear, $secondYear] = array_map(
            'intval',
            explode('-', $validated['default_school_year']),
        );

        if ($secondYear !== $firstYear + 1) {
            throw ValidationException::withMessages([
                'default_school_year' => [
                    'The second year must be exactly one year after the first.',
                ],
            ]);
        }

        $result = DB::transaction(function () use ($validated): array {
            $currentSettings = $this->academicSettings(lockForUpdate: true);
            $newSchoolYear = $validated['default_school_year'];
            $schoolYearChanged = $currentSettings['default_school_year'] !== $newSchoolYear;

            if (
                $schoolYearChanged
                && ! ($validated['confirm_school_year_change'] ?? false)
            ) {
                throw ValidationException::withMessages([
                    'confirm_school_year_change' => [
                        'Set this field to true to confirm the school-year rollover.',
                    ],
                ]);
            }

            $now = now();
            $deactivatedCount = 0;

            if ($schoolYearChanged) {
                $students = DB::table('users')
                    ->where('role', 'student')
                    ->where('status', 'active')
                    ->whereNotNull('school_year')
                    ->where('school_year', '!=', $newSchoolYear)
                    ->get(['id', 'school_year']);

                $historyRows = $students->map(fn ($student) => [
                    'student_id' => $student->id,
                    'school_year' => $student->school_year,
                    'status' => 'active',
                    'saved_at' => $now,
                ])->all();

                foreach (array_chunk($historyRows, 500) as $historyBatch) {
                    DB::table('student_school_year_history')->upsert(
                        $historyBatch,
                        ['student_id', 'school_year'],
                        ['status', 'saved_at'],
                    );
                }

                $deactivatedCount = DB::table('users')
                    ->where('role', 'student')
                    ->where('status', 'active')
                    ->whereNotNull('school_year')
                    ->where('school_year', '!=', $newSchoolYear)
                    ->update([
                        'status' => 'inactive',
                        'updated_at' => $now,
                    ]);
            }

            DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->update([
                    'setting_value' => $newSchoolYear,
                    'updated_at' => $now,
                ]);

            DB::table('settings')
                ->where('setting_key', 'default_semester')
                ->update([
                    'setting_value' => $validated['default_semester'],
                    'updated_at' => $now,
                ]);

            return [
                'school_year_changed' => $schoolYearChanged,
                'deactivated_students' => $deactivatedCount,
            ];
        });

        return response()->json([
            'data' => $this->academicSettings(),
            'meta' => $result,
        ]);
    }

    private function academicSettings(bool $lockForUpdate = false): array
    {
        $query = DB::table('settings')
            ->whereIn('setting_key', self::SETTING_KEYS);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $settings = $query->pluck('setting_value', 'setting_key')->all();

        foreach (self::SETTING_KEYS as $key) {
            if (! isset($settings[$key]) || ! is_string($settings[$key])) {
                throw new RuntimeException(
                    "Required setting [{$key}] is missing. Verify the settings migration.",
                );
            }
        }

        return [
            'default_school_year' => $settings['default_school_year'],
            'default_semester' => $settings['default_semester'],
        ];
    }
}
```

The endpoint only updates the two approved settings; clients cannot write
arbitrary keys. A semester-only change does not affect students. When the
school year changes, the API:

1. Requires `confirm_school_year_change: true`.
2. Saves each active student's previous school year and status to
   `student_school_year_history`.
3. Sets active students from other non-null school years to inactive.
4. Updates both settings in the same transaction.

The history snapshot and deactivation are atomic with the settings update.
Students with no `school_year` are left unchanged. This matches the existing
rollover behavior; switching the setting back does not automatically
reactivate students.

## 5. Add super-admin-only routes

Open `routes/api.php` and add this import:

```php
use App\Http\Controllers\Api\SuperAdmin\SettingsController;
```

Inside the existing `auth:sanctum` group and nested `admin` group protected
by `superadmin`, add:

```php
Route::get('settings', [SettingsController::class, 'show']);
Route::put('settings', [SettingsController::class, 'update']);
```

Keep these routes inside both middleware groups.

## 6. Integrate the default school year with Students

This step updates the existing Student module; it is not part of creating
the Settings endpoints. After the Settings migration has run, follow
`STUDENT_SETTINGS_INTEGRATION_GUIDE.md`. That separate guide provides complete
copy-paste replacements for `StudentController.php` and `StudentApiTest.php`.
After applying it, student creation uses `settings.default_school_year`, and
school-year changes are handled through the Settings rollover instead of
individual student edits.

## 7. Check the route registration

Confirm the endpoints appear in the route list:

```powershell
php artisan route:list --path=api/admin/settings
```

## 8. Add feature tests

Generate the test:

```powershell
php artisan make:test SettingsApiTest
```

Replace `tests/Feature/SettingsApiTest.php` with:

```php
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

        $this->assertSame(
            DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->value('setting_value'),
            $response->json('data.default_school_year'),
        );
    }

    public function test_school_year_change_requires_confirmation_and_deactivates_previous_year_students(): void
    {
        Sanctum::actingAs($this->createUser());

        $currentSchoolYear = DB::table('settings')
            ->where('setting_key', 'default_school_year')
            ->value('setting_value');
        [$firstYear] = explode('-', $currentSchoolYear);
        $newSchoolYear = ((int) $firstYear + 1).'-'.((int) $firstYear + 2);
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

        $currentSchoolYear = DB::table('settings')
            ->where('setting_key', 'default_school_year')
            ->value('setting_value');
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
            'default_school_year' => DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->value('setting_value'),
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

The test uses PHP 8.1 array unpacking to add the confirmation field to the
payload. If your PHP version is below 8.1, replace that request with a regular
array containing the three keys.

## 9. Run the tests

Run the Settings tests and the related Student tests:

```powershell
php artisan test --filter=SettingsApiTest
php artisan test --filter=StudentApiTest
```

## 10. Try it in Postman

Log in with the super-admin account at `POST /api/login`, then copy the
returned token. For each request, select **Authorization → Bearer Token** and
paste the token. Set `Content-Type: application/json`.

### Read settings

`GET http://127.0.0.1:8000/api/admin/settings`

The response contains the current default school year and semester.

### Update the semester without changing the school year

`PUT http://127.0.0.1:8000/api/admin/settings`

```json
{
  "default_school_year": "2026-2027",
  "default_semester": "2nd Semester"
}
```

Use the school year returned by `GET`. No rollover confirmation is needed if
the year remains unchanged.

### Change the school year

`PUT http://127.0.0.1:8000/api/admin/settings`

```json
{
  "default_school_year": "2027-2028",
  "default_semester": "1st Semester",
  "confirm_school_year_change": true
}
```

Only send `confirm_school_year_change: true` after reviewing the current
school year and understanding that active students from other non-null school
years will be deactivated. The response reports how many students were
deactivated.

## Next

Once the Settings and Student tests pass, implement the Student Archive API.
Settings rollover deactivates students; archiving should remain a separate,
explicit super-admin action. See `STUDENT_ARCHIVE_POSTMAN_GUIDE.md` for the
Postman workflow. Build Subjects after the student lifecycle is complete.
