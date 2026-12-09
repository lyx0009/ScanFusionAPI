# Program Chair Module: Laravel API Setup

This guide adds super-admin endpoints for managing Program Chair accounts.
It follows the existing ScanFusion model: a Program Chair is a `users` row
with `role = 'program_chair'`, linked to one department.

The existing Program Chair screen assigns one department to each chair, so
this guide keeps that behavior. It adds a nullable `department_id` to `users`
because other user roles do not necessarily belong to a department. The
foreign key prevents deleting a department that still has a Program Chair.

The `email` field stores the Google email address the Program Chair will use
for Google sign-in. The Program Chair endpoint sets the role on the server;
clients cannot choose their own role. Program Chair accounts do not receive
a password during creation. Super-admin accounts continue to use their
passwords for the existing manual login.

> The current `/api/login` endpoint is restricted to super admins. This guide
> lets super admins create and manage Program Chair accounts. Google sign-in
> still needs its own endpoint that verifies Google's token and matches the
> verified email to an existing active Program Chair account.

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
```

## 2. Allow passwordless Google SSO accounts

The existing `users.password` column is required for super-admin accounts.
Program Chair accounts use Google sign-in, so allow this column to be null
for those accounts. Existing super-admin password hashes are preserved.

Generate an additive migration:

```powershell
php artisan make:migration make_users_password_nullable --table=users
```

Replace the generated migration's `up()` and `down()` methods with:

```php
public function up(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->string('password')->nullable()->change();
    });
}

public function down(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->string('password')->nullable(false)->change();
    });
}
```

Keep the generated migration's existing `use` statements. Before rolling back
this migration, remove passwordless users or give them a valid password hash;
otherwise the column cannot safely become required again.

The `department_id` column was added by the Department module guide. Do not
create a second `department_id` migration. If that migration has not been
run in this project, finish that step first because Program Chair accounts
must be assigned to an existing department.

## 3. Add the Eloquent relationships

### `app/Models/User.php`

Add this import with the existing imports:

```php
use Illuminate\Database\Eloquent\Relations\BelongsTo;
```

Add this method inside the existing `User` class:

```php
public function department(): BelongsTo
{
    return $this->belongsTo(Department::class);
}
```

`BelongsTo` is only the method's return type, not a trait. Keep the existing
trait line as `use HasApiTokens, HasFactory, Notifiable;` and do not add
`BelongsTo` to it.

Do not add `department_id` to `$fillable`; the controller below assigns it
explicitly after validating the request.

### `app/Models/Department.php`

Add this import:

```php
use Illuminate\Database\Eloquent\Relations\HasMany;
```

Add this method inside the existing `Department` class:

```php
public function programChairs(): HasMany
{
    return $this->hasMany(User::class)->where('role', 'program_chair');
}
```

`User` and `Department` are both in the `App\Models` namespace, so no
additional model imports are needed.

## 4. Run and verify the migration

This changes the password column to nullable; it does not delete or rebuild
existing tables or change existing password hashes.

```powershell
php artisan migrate
php artisan migrate:status
```

Confirm the new `make_users_password_nullable` migration shows `Ran`.
Do not use `migrate:fresh` on your existing database.

## 5. Create the controller

Generate the controller:

```powershell
php artisan make:controller Api/SuperAdmin/ProgramChairController
```

Open `app/Http/Controllers/Api/SuperAdmin/ProgramChairController.php` and
replace its contents with:

```php
<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProgramChairController extends Controller
{
    public function index(): JsonResponse
    {
        $programChairs = User::query()
            ->where('role', 'program_chair')
            ->with('department:id,department_code,department_name')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20);

        return response()->json($programChairs);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
        ]);

        $programChair = DB::transaction(function () use ($validated): User {
            $user = new User();
            $user->first_name = $validated['first_name'];
            $user->last_name = $validated['last_name'];
            $user->email = $validated['email'];
            $user->password = null;
            $user->role = 'program_chair';
            $user->status = 'active';
            $user->department_id = $validated['department_id'];
            $user->save();

            return $user->load('department');
        });

        return response()->json(['data' => $programChair], 201);
    }

    public function show(User $programChair): JsonResponse
    {
        $this->ensureProgramChair($programChair);

        return response()->json([
            'data' => $programChair->load('department'),
        ]);
    }

    public function update(Request $request, User $programChair): JsonResponse
    {
        $this->ensureProgramChair($programChair);

        $validated = $request->validate([
            'first_name' => ['sometimes', 'required', 'string', 'max:50'],
            'last_name' => ['sometimes', 'required', 'string', 'max:50'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($programChair->id),
            ],
            'department_id' => ['sometimes', 'required', 'integer', 'exists:departments,id'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
        ]);

        if (array_key_exists('department_id', $validated)) {
            $programChair->department_id = $validated['department_id'];
            unset($validated['department_id']);
        }

        if (array_key_exists('status', $validated)) {
            $programChair->status = $validated['status'];
            unset($validated['status']);
        }

        $programChair->fill($validated);
        $programChair->save();

        return response()->json([
            'data' => $programChair->refresh()->load('department'),
        ]);
    }

    public function destroy(User $programChair): JsonResponse
    {
        $this->ensureProgramChair($programChair);

        $programChair->status = 'inactive';
        $programChair->save();

        return response()->json([
            'message' => 'Program Chair account deactivated.',
        ]);
    }

    private function ensureProgramChair(User $user): void
    {
        abort_unless($user->role === 'program_chair', 404);
    }
}
```

`DELETE` deactivates the account instead of physically deleting the user, so
future records linked to that user are preserved. The `status` field can be
set back to `active` with `PATCH`.

## 6. Add the protected routes

Open `routes/api.php` and add this import:

```php
use App\Http\Controllers\Api\SuperAdmin\ProgramChairController;
```

Inside the existing `auth:sanctum` group and nested `admin` group protected by
the `superadmin` middleware, add:

```php
Route::apiResource('program-chairs', ProgramChairController::class)
    ->parameters(['program-chairs' => 'programChair']);
```

The route group should include both resources:

```php
Route::prefix('admin')
    ->middleware('superadmin')
    ->group(function () {
        Route::get('/me', [AuthController::class, 'me']);

        Route::apiResource('departments', DepartmentController::class)
            ->only(['index', 'store', 'show', 'update']);

        Route::apiResource('program-chairs', ProgramChairController::class)
            ->parameters(['program-chairs' => 'programChair']);
    });
```

The surrounding `auth:sanctum` group must remain in place. The routes will
then be available at `/api/admin/program-chairs` and will require an active
super-admin token.

## 7. Check the routes

```powershell
php artisan route:list --path=api/admin/program-chairs
```

The API resource provides:

| Method | URL | Action |
|---|---|---|
| `GET` | `/api/admin/program-chairs` | List Program Chairs |
| `POST` | `/api/admin/program-chairs` | Create a Program Chair |
| `GET` | `/api/admin/program-chairs/{programChair}` | Show one |
| `PUT/PATCH` | `/api/admin/program-chairs/{programChair}` | Update one |
| `DELETE` | `/api/admin/program-chairs/{programChair}` | Deactivate one |

## 8. Add feature tests

Create the test:

```powershell
php artisan make:test ProgramChairApiTest
```

Replace `tests/Feature/ProgramChairApiTest.php` with:

```php
<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramChairApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_and_list_program_chairs(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();

        $created = $this->postJson('/api/admin/program-chairs', [
            'first_name' => 'Taylor',
            'last_name' => 'Chair',
            'email' => 'taylor.chair@example.test',
            'department_id' => $department->id,
            'role' => 'superadmin',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'program_chair')
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonMissingPath('data.password');

        $this->assertDatabaseHas('users', [
            'id' => $created->json('data.id'),
            'role' => 'program_chair',
            'department_id' => $department->id,
            'password' => null,
        ]);

        $this->getJson('/api/admin/program-chairs')
            ->assertOk()
            ->assertJsonPath('data.0.email', 'taylor.chair@example.test');
    }

    public function test_program_chair_can_be_updated_and_deactivated(): void
    {
        Sanctum::actingAs($this->createUser());
        $department = $this->createDepartment();
        $programChair = $this->createUser(
            role: 'program_chair',
            departmentId: $department->id,
        );

        $this->patchJson("/api/admin/program-chairs/{$programChair->id}", [
            'status' => 'inactive',
        ])->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->deleteJson("/api/admin/program-chairs/{$programChair->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Program Chair account deactivated.');

        $this->assertDatabaseHas('users', [
            'id' => $programChair->id,
            'status' => 'inactive',
        ]);
    }

    public function test_only_superadmins_can_access_program_chair_routes(): void
    {
        $this->getJson('/api/admin/program-chairs')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/program-chairs')->assertForbidden();
    }

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createUser(
        string $role = 'superadmin',
        ?int $departmentId = null,
    ): User {
        $user = new User();
        $user->first_name = 'Test';
        $user->last_name = 'Account';
        $user->email = fake()->unique()->safeEmail();
        if ($role !== 'program_chair') {
            $user->password = Hash::make('StrongTestPassword123!');
        }
        $user->role = $role;
        $user->status = 'active';
        $user->department_id = $departmentId;
        $user->save();

        return $user;
    }
}
```

Run the test after completing the previous steps:

```powershell
php artisan test --filter=ProgramChairApiTest
```

## 9. Try it in Postman

Log in with the super-admin account at `POST /api/login`, then copy the
returned token. For the requests below, use **Authorization → Bearer Token**
and set `Content-Type: application/json`.

### Create a Program Chair

`POST http://127.0.0.1:8000/api/admin/program-chairs`

```json
{
  "first_name": "Taylor",
  "last_name": "Chair",
  "email": "taylor.chair@example.com",
  "department_id": 1
}
```

The `email` value is the Program Chair's Google email; the future Google
sign-in flow will match the verified Google email to this pre-created
account. Use an email not already in `users`, and replace `department_id`
with an existing department ID. Do not include a password.

### List Program Chairs

`GET http://127.0.0.1:8000/api/admin/program-chairs`

### Show a Program Chair

`GET http://127.0.0.1:8000/api/admin/program-chairs/2`

Replace `2` with the ID returned by the create request.

### Update a Program Chair

`PATCH http://127.0.0.1:8000/api/admin/program-chairs/2`

```json
{
  "department_id": 1,
  "status": "active"
}
```

### Deactivate a Program Chair

`DELETE http://127.0.0.1:8000/api/admin/program-chairs/2`

The account remains in the database with `status = inactive`; it is not
physically deleted.

## Next

After these endpoints pass their tests, build the Instructor module. Instructors
can be assigned to multiple departments in the existing system, so design that
relationship separately rather than reusing the Program Chair's single
`department_id` column.
