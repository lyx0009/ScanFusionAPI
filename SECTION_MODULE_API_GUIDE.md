# Section Configuration Module: Laravel API Setup

This guide adds super-admin endpoints for managing section configurations.
Following the existing ScanFusion system, each record represents one
department/year-level combination and stores its section letters as a
comma-separated string, such as `A,B,C`.

This is configuration data used by student and subject forms. It is not one
database row per section, and it does not assign instructors. The allowed
year levels are `1st Year`, `2nd Year`, `3rd Year`, and `4th Year`.

The examples assume the Laravel API, Sanctum authentication, the
`superadmin` middleware, and the Department module are already working.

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

## 2. Create the model and migration

Generate both files:

```powershell
php artisan make:model DepartmentSection -m
```

Open the generated `database/migrations/...create_department_sections_table.php`
and replace its `up()` and `down()` methods with:

```php
public function up(): void
{
    Schema::create('department_sections', function (Blueprint $table) {
        $table->id();
        $table->foreignId('department_id')
            ->constrained('departments')
            ->restrictOnDelete();
        $table->enum('year_level', [
            '1st Year',
            '2nd Year',
            '3rd Year',
            '4th Year',
        ]);
        $table->string('sections', 100);
        $table->timestamps();
        $table->unique(
            ['department_id', 'year_level'],
            'department_sections_department_year_unique',
        );
    });
}

public function down(): void
{
    Schema::dropIfExists('department_sections');
}
```

Keep the generated migration's existing `use` statements. The unique index
allows only one configuration for each department and year level. The
restricting foreign key prevents deleting a department while it has section
configurations.

## 3. Define the model relationships

### `app/Models/DepartmentSection.php`

Replace the generated model with:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DepartmentSection extends Model
{
    protected $fillable = [
        'department_id',
        'year_level',
        'sections',
    ];

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
```

### `app/Models/Department.php`

Add the `HasMany` import if it is not already present:

```php
use Illuminate\Database\Eloquent\Relations\HasMany;
```

Keep the existing relationships and add:

```php
public function sectionConfigurations(): HasMany
{
    return $this->hasMany(DepartmentSection::class);
}
```

## 4. Run and verify the migration

This is an additive migration. It creates a new table and does not rebuild or
delete existing tables. Do not use `migrate:fresh` on your database.

```powershell
php artisan migrate
php artisan migrate:status
```

Confirm `create_department_sections_table` shows `Ran`.

## 5. Create the controller

Generate the API controller:

```powershell
php artisan make:controller Api/SuperAdmin/DepartmentSectionController
```

Replace `app/Http/Controllers/Api/SuperAdmin/DepartmentSectionController.php`
with:

```php
<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DepartmentSectionController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    public function index(): JsonResponse
    {
        $configurations = DepartmentSection::query()
            ->with('department:id,department_code,department_name')
            ->orderBy('department_id')
            ->orderBy('year_level')
            ->paginate(20);

        return response()->json($configurations);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeSections($request);

        $validated = $request->validate([
            'department_id' => [
                'required',
                'integer',
                'exists:departments,id',
                Rule::unique('department_sections', 'department_id')
                    ->where(fn ($query) => $query->where(
                        'year_level',
                        $request->input('year_level'),
                    )),
            ],
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'sections' => [
                'required',
                'string',
                'max:100',
                'regex:/^[A-Z](,[A-Z])*$/',
            ],
        ]);

        $configuration = DepartmentSection::create($validated);

        return response()->json([
            'data' => $configuration->load(
                'department:id,department_code,department_name',
            ),
        ], 201);
    }

    public function show(DepartmentSection $departmentSection): JsonResponse
    {
        return response()->json([
            'data' => $departmentSection->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function update(
        Request $request,
        DepartmentSection $departmentSection,
    ): JsonResponse {
        $this->normalizeSections($request);

        $validated = $request->validate([
            'sections' => [
                'required',
                'string',
                'max:100',
                'regex:/^[A-Z](,[A-Z])*$/',
            ],
        ]);

        $departmentSection->update($validated);

        return response()->json([
            'data' => $departmentSection->refresh()->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function destroy(DepartmentSection $departmentSection): JsonResponse
    {
        $departmentSection->delete();

        return response()->json([
            'message' => 'Section configuration deleted.',
        ]);
    }

    private function normalizeSections(Request $request): void
    {
        $sections = $request->input('sections');

        if (is_string($sections)) {
            $request->merge([
                'sections' => preg_replace(
                    '/\s*,\s*/',
                    ',',
                    strtoupper(trim($sections)),
                ),
            ]);
        }
    }
}
```

The API trims and uppercases section letters and removes spaces around commas.
For example, `a, b` is stored as `A,B`. The accepted format is one or more
single letters separated by commas, with no empty entries.

Deleting a configuration removes only that configuration. It does not delete
students or subjects that may contain the same department, year level, and
section values. Delete only after checking whether those values are still in
use.

## 6. Add super-admin-only routes

Open `routes/api.php` and add this import:

```php
use App\Http\Controllers\Api\SuperAdmin\DepartmentSectionController;
```

Inside the existing `auth:sanctum` group and nested `admin` group protected
by `superadmin`, add:

```php
Route::apiResource('department-sections', DepartmentSectionController::class)
    ->parameters(['department-sections' => 'departmentSection']);
```

Keep these routes inside both middleware groups.

## 7. Check the routes

```powershell
php artisan route:list --path=api/admin/department-sections
```

The resource should provide list, create, show, update, and delete routes.

## 8. Add feature tests

Generate the test:

```powershell
php artisan make:test DepartmentSectionApiTest
```

Replace `tests/Feature/DepartmentSectionApiTest.php` with:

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

class DepartmentSectionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_and_list_section_configurations(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        $created = $this->postJson('/api/admin/department-sections', [
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'a, b, c',
        ])->assertCreated()
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonPath('data.year_level', '1st Year')
            ->assertJsonPath('data.sections', 'A,B,C');

        $this->assertDatabaseHas('department_sections', [
            'id' => $created->json('data.id'),
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'A,B,C',
        ]);

        $this->getJson('/api/admin/department-sections')
            ->assertOk()
            ->assertJsonPath('data.0.id', $created->json('data.id'))
            ->assertJsonPath('data.0.department.department_code', $department->department_code);
    }

    public function test_superadmin_can_update_and_delete_a_configuration(): void
    {
        Sanctum::actingAs($this->createUser());
        $configuration = DepartmentSection::create([
            'department_id' => $this->createDepartment()->id,
            'year_level' => '2nd Year',
            'sections' => 'A,B',
        ]);

        $this->patchJson(
            "/api/admin/department-sections/{$configuration->id}",
            ['sections' => 'b, c'],
        )->assertOk()
            ->assertJsonPath('data.sections', 'B,C');

        $this->assertDatabaseHas('department_sections', [
            'id' => $configuration->id,
            'sections' => 'B,C',
        ]);

        $this->deleteJson(
            "/api/admin/department-sections/{$configuration->id}",
        )->assertOk()
            ->assertJsonPath('message', 'Section configuration deleted.');

        $this->assertDatabaseMissing('department_sections', [
            'id' => $configuration->id,
        ]);
    }

    public function test_department_and_year_level_combination_must_be_unique(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        DepartmentSection::create([
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'A',
        ]);

        $this->postJson('/api/admin/department-sections', [
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'sections' => 'B',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_invalid_year_level_or_section_format_is_rejected(): void
    {
        Sanctum::actingAs($this->createUser());

        $this->postJson('/api/admin/department-sections', [
            'department_id' => $this->createDepartment()->id,
            'year_level' => 'Graduate Year',
            'sections' => 'A, B,',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['year_level', 'sections']);
    }

    public function test_only_superadmins_can_access_section_configuration_routes(): void
    {
        $this->getJson('/api/admin/department-sections')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/department-sections')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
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
php artisan test --filter=DepartmentSectionApiTest
```

## 9. Try it in Postman

Log in with the super-admin account at `POST /api/login`, then copy the
returned token. For each request, select **Authorization → Bearer Token** and
paste the token. Set `Content-Type: application/json`.

### Create a configuration

`POST http://127.0.0.1:8000/api/admin/department-sections`

```json
{
  "department_id": 1,
  "year_level": "1st Year",
  "sections": "A,B,C"
}
```

Use an existing department ID. The same department and year-level
combination can be configured only once.

### List configurations

`GET http://127.0.0.1:8000/api/admin/department-sections`

### Show a configuration

`GET http://127.0.0.1:8000/api/admin/department-sections/1`

Replace `1` with the ID returned by the create request.

### Update its section letters

`PATCH http://127.0.0.1:8000/api/admin/department-sections/1`

```json
{
  "sections": "A,B,D"
}
```

The department and year level are fixed when the configuration is created;
the existing Sections screen edits only the section letters.

### Delete a configuration

`DELETE http://127.0.0.1:8000/api/admin/department-sections/1`

This removes the configuration only. Check first whether students or subjects
still use its section values.

## Next

After these endpoints pass their tests, build the Student module. Student
records can then be checked against the configured department, year level,
and section values.
