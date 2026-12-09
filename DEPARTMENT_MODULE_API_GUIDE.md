# Department Module: Laravel API Setup

This guide adds the first super-admin-managed resource to ScanFusion. It uses
the department fields from the existing system:

- `department_code` — unique, up to 20 characters
- `department_name` — up to 100 characters

The examples assume the Laravel project is
`C:\Users\lyx\OneDrive\Desktop\NBProject\ScanFusionAPI\scanfusion-api`, the
database is `scanfusion_api`, Sanctum is installed, and the super-admin auth
routes and `superadmin` middleware are already working.

The guide adds list, create, show, and update endpoints. It intentionally
does not add department deletion yet: the existing system prevents deleting
departments that still have linked students, instructors, or subjects. Add
deletion only after those related tables and their foreign keys are defined.

## 1. Open the Laravel project in VS Code

Open the `scanfusion-api` folder in VS Code, then open its integrated terminal
with **Terminal → New Terminal**. The terminal should start in the Laravel
project directory.

The current VS Code terminal resolves `php` to `C:\Windows\system32\php`,
which is not the XAMPP PHP executable. In the VS Code integrated PowerShell
terminal, run this once for the current terminal session:

```powershell
$env:Path = 'C:\xampp\php;' + $env:Path
php -v
(Get-Command php).Source
```

Confirm the final command prints `C:\xampp\php\php.exe`. After that, you can
paste the plain `php artisan ...` commands in this guide into the same VS Code
terminal. If you open a new integrated terminal, repeat the `PATH` command.
If the terminal did not start in the project directory, change to it with:

```powershell
Set-Location 'C:\Users\lyx\OneDrive\Desktop\NBProject\ScanFusionAPI\scanfusion-api'
php artisan --version
```

It should print the Laravel version.

## 2. Create the model and migration

Generate both files:

```powershell
php artisan make:model Department -m
```

Open the newly generated `database/migrations/...create_departments_table.php`
and replace its `up()` and `down()` methods with:

```php
public function up(): void
{
    Schema::create('departments', function (Blueprint $table) {
        $table->id();
        $table->string('department_code', 20)->unique();
        $table->string('department_name', 100);
        $table->timestamps();
    });
}

public function down(): void
{
    Schema::dropIfExists('departments');
}
```

Keep the generated migration's existing `use` statements.

## 3. Define the Department model

Open `app/Models/Department.php` and replace its contents with:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    use HasFactory;

    protected $fillable = [
        'department_code',
        'department_name',
    ];
}
```

No Eloquent relationships are needed yet because the Laravel backend does not
have the related student, instructor, chair, or subject models/tables yet.

## 4. Run the new migration

This is an additive migration; it creates the `departments` table without
dropping the existing tables or super-admin account.

```powershell
php artisan migrate
php artisan migrate:status
```

Confirm the new `create_departments_table` migration shows `Ran`. Do not use
`migrate:fresh` on your existing database.

## 5. Create the controller

Generate the API controller:

```powershell
php artisan make:controller Api/SuperAdmin/DepartmentController
```

Open `app/Http/Controllers/Api/SuperAdmin/DepartmentController.php` and
replace its contents with:

```php
<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function index(): JsonResponse
    {
        $departments = Department::query()
            ->orderBy('department_name')
            ->paginate(20);

        return response()->json($departments);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeDepartmentCode($request);

        $validated = $request->validate([
            'department_code' => [
                'required',
                'string',
                'max:20',
                'unique:departments,department_code',
            ],
            'department_name' => ['required', 'string', 'max:100'],
        ]);

        $department = Department::create($validated);

        return response()->json(['data' => $department], 201);
    }

    public function show(Department $department): JsonResponse
    {
        return response()->json(['data' => $department]);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $this->normalizeDepartmentCode($request);

        $validated = $request->validate([
            'department_code' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                Rule::unique('departments', 'department_code')->ignore($department->id),
            ],
            'department_name' => ['sometimes', 'required', 'string', 'max:100'],
        ]);

        $department->update($validated);

        return response()->json(['data' => $department->refresh()]);
    }

    private function normalizeDepartmentCode(Request $request): void
    {
        $code = $request->input('department_code');

        if (is_string($code)) {
            $request->merge([
                'department_code' => strtoupper(trim($code)),
            ]);
        }
    }
}
```

The code is trimmed and uppercased before validation, so `it` is stored as
`IT`. The unique validation rule and database unique index both prevent
duplicate department codes.

## 6. Add super-admin-only routes

Open `routes/api.php`.

Add this import with the other imports at the top:

```php
use App\Http\Controllers\Api\SuperAdmin\DepartmentController;
```

Inside the existing `auth:sanctum` group and nested `admin` group protected by
the `superadmin` middleware, add the resource routes after the existing
`/me` route:

```php
Route::apiResource('departments', DepartmentController::class)
    ->only(['index', 'store', 'show', 'update']);
```

That part of the routes file should look like:

```php
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    Route::prefix('admin')
        ->middleware('superadmin')
        ->group(function () {
            Route::get('/me', [AuthController::class, 'me']);

            Route::apiResource('departments', DepartmentController::class)
                ->only(['index', 'store', 'show', 'update']);
        });
});
```

Keep the existing login and `/api/user` routes. Since these routes are nested
inside both middleware groups, a request needs a valid Sanctum token and an
active super-admin account.

## 7. Check the registered routes

```powershell
php artisan route:list --path=api/admin/departments
```

The routes should include:

| Method | URL | Action |
|---|---|---|
| `GET` | `/api/admin/departments` | List departments |
| `POST` | `/api/admin/departments` | Create department |
| `GET` | `/api/admin/departments/{department}` | Show one department |
| `PUT/PATCH` | `/api/admin/departments/{department}` | Update a department |

There is deliberately no `DELETE` route at this stage.

## 8. Add feature tests

Create a test file:

```powershell
php artisan make:test DepartmentApiTest
```

Replace `tests/Feature/DepartmentApiTest.php` with:

```php
<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DepartmentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_list_show_and_update_departments(): void
    {
        Sanctum::actingAs($this->createUser());

        $created = $this->postJson('/api/admin/departments', [
            'department_code' => ' it ',
            'department_name' => 'Information Technology',
        ])->assertCreated()
            ->assertJsonPath('data.department_code', 'IT');

        $departmentId = $created->json('data.id');

        $this->getJson('/api/admin/departments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $departmentId);

        $this->getJson("/api/admin/departments/{$departmentId}")
            ->assertOk()
            ->assertJsonPath('data.department_name', 'Information Technology');

        $this->patchJson("/api/admin/departments/{$departmentId}", [
            'department_name' => 'School of Information Technology',
        ])->assertOk()
            ->assertJsonPath('data.department_name', 'School of Information Technology');
    }

    public function test_department_code_must_be_unique(): void
    {
        Sanctum::actingAs($this->createUser());

        Department::create([
            'department_code' => 'IT',
            'department_name' => 'Information Technology',
        ]);

        $this->postJson('/api/admin/departments', [
            'department_code' => 'it',
            'department_name' => 'Another Department',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('department_code');
    }

    public function test_only_authenticated_superadmins_can_access_department_routes(): void
    {
        $this->getJson('/api/admin/departments')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/departments')->assertForbidden();
    }

    private function createUser(string $role = 'superadmin'): User
    {
        $user = new User();
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        $user->password = Hash::make('StrongTestPassword123!');
        $user->role = $role;
        $user->status = 'active';
        $user->save();

        return $user;
    }
}
```

Run the test:

```powershell
php artisan test --filter=DepartmentApiTest
```

## 9. Try the endpoints in Postman

Start the local API in a terminal and leave it running:

```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

Log in at `POST http://127.0.0.1:8000/api/login` using your super-admin
credentials. Copy the returned token. For every request below, set
**Authorization → Bearer Token** to that token and use
`Content-Type: application/json`.

### Create a department

`POST http://127.0.0.1:8000/api/admin/departments`

Body → raw → JSON:

```json
{
  "department_code": "IT",
  "department_name": "Information Technology"
}
```

Expected: `201 Created`.

### List departments

`GET http://127.0.0.1:8000/api/admin/departments`

Expected: `200 OK`, with paginated results under `data`.

### Show one department

`GET http://127.0.0.1:8000/api/admin/departments/1`

Replace `1` with the ID returned by the create request. Expected: `200 OK`.

### Update a department

`PATCH http://127.0.0.1:8000/api/admin/departments/1`

Body → raw → JSON:

```json
{
  "department_name": "School of Information Technology"
}
```

Expected: `200 OK`.

Without a token, the protected routes return `401`. With a valid token for a
non-super-admin user, they return `403`. Duplicate department codes return
`422`.

## Next

Once this module passes its tests, add the related Program Chair and Instructor
models and migrations. Then define their department relationships before
building their controllers.
