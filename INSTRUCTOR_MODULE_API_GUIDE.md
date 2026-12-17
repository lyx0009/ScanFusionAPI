# Instructor Module: Laravel API Setup

This guide adds super-admin endpoints for managing instructors. An instructor
is a `users` row with `role = 'instructor'` and may be assigned to one or more
departments through an `instructor_departments` pivot table.

The existing ScanFusion instructor form has first name, optional middle name,
last name, Google email, optional phone, and one or more departments. In this
Laravel API, `email` is the canonical database field for the Google email.
The API assigns the role and active status; clients cannot choose them.

Instructor accounts are provisioned for Google SSO and do not need a
password. Sign in through `POST /api/instructor/auth/google` with a Google ID
token. The API verifies the token, matches its verified email to an existing
active instructor, and returns a Sanctum bearer token. Do not expose public
instructor registration.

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

## 2. Generate the migrations

The current Laravel `users` table does not have a phone column, so add one.
The Program Chair guide already made `users.password` nullable; this guide
relies on that migration so instructor accounts can have a null password.

Generate both additive migrations:

```powershell
php artisan make:migration add_phone_to_users_table --table=users
php artisan make:migration create_instructor_departments_table
```

In the generated `add_phone_to_users_table` migration, use these `up()` and
`down()` methods:

```php
public function up(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->string('phone', 30)->nullable();
    });
}

public function down(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->dropColumn('phone');
    });
}
```

In the generated `create_instructor_departments_table` migration, use:

```php
public function up(): void
{
    Schema::create('instructor_departments', function (Blueprint $table) {
        $table->foreignId('instructor_id')
            ->constrained('users')
            ->cascadeOnDelete();
        $table->foreignId('department_id')
            ->constrained('departments')
            ->restrictOnDelete();
        $table->primary(['instructor_id', 'department_id']);
    });
}

public function down(): void
{
    Schema::dropIfExists('instructor_departments');
}
```

Keep the generated migrations' existing `use` statements. The unique
composite primary key prevents assigning the same instructor to a department
more than once. Deleting a user removes their pivot rows; a department with
instructors assigned cannot be deleted.

## 3. Add the Eloquent relationships

### `app/Models/User.php`

Add the `BelongsToMany` import:

```php
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
```

Add `phone` to the existing `$fillable` array, then add this method to the
`User` model. Keep its existing traits, fields, and `department()` relationship:

```php
public function departments(): BelongsToMany
{
    return $this->belongsToMany(
        Department::class,
        'instructor_departments',
        'instructor_id',
        'department_id',
    );
}
```

The existing singular `department()` relationship remains for Program Chairs,
which have one `department_id` on `users`.

### `app/Models/Department.php`

Add the `BelongsToMany` import and this method to the existing model. Keep its
current `programChairs()` relationship:

```php
public function instructors(): BelongsToMany
{
    return $this->belongsToMany(
        User::class,
        'instructor_departments',
        'department_id',
        'instructor_id',
    )->where('role', 'instructor');
}
```

The pivot table is named `instructor_departments` to match the existing
ScanFusion data model; the explicit key names tell Eloquent that instructors
are stored as `User` records.

## 4. Run and verify the migrations

These are additive migrations. They do not rebuild existing tables or delete
existing accounts. Do not use `migrate:fresh` on your database.

```powershell
php artisan migrate
php artisan migrate:status
```

Confirm `add_phone_to_users_table` and
`create_instructor_departments_table` show `Ran`.

## 5. Create the controller

Generate the API controller:

```powershell
php artisan make:controller Api/SuperAdmin/InstructorController
```

Replace `app/Http/Controllers/Api/SuperAdmin/InstructorController.php` with:

```php
<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InstructorController extends Controller
{
    public function index(): JsonResponse
    {
        $instructors = User::query()
            ->where('role', 'instructor')
            ->with('departments:id,department_code,department_name')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20);

        return response()->json($instructors);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'middle_name' => ['nullable', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'department_ids' => ['required', 'array', 'min:1'],
            'department_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:departments,id',
            ],
        ]);

        $instructor = DB::transaction(function () use ($validated): User {
            $user = new User;
            $user->first_name = $validated['first_name'];
            $user->middle_name = $validated['middle_name'] ?? null;
            $user->last_name = $validated['last_name'];
            $user->email = $validated['email'];
            $user->phone = $validated['phone'] ?? null;
            $user->password = null;
            $user->role = 'instructor';
            $user->status = 'active';
            $user->save();
            $user->departments()->sync($validated['department_ids']);

            return $user->load('departments:id,department_code,department_name');
        });

        return response()->json(['data' => $instructor], 201);
    }

    public function show(User $instructor): JsonResponse
    {
        $this->ensureInstructor($instructor);

        return response()->json([
            'data' => $instructor->load(
                'departments:id,department_code,department_name',
            ),
        ]);
    }

    public function update(Request $request, User $instructor): JsonResponse
    {
        $this->ensureInstructor($instructor);

        $validated = $request->validate([
            'first_name' => ['sometimes', 'required', 'string', 'max:50'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'last_name' => ['sometimes', 'required', 'string', 'max:50'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($instructor->id),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'department_ids' => ['sometimes', 'required', 'array', 'min:1'],
            'department_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:departments,id',
            ],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
        ]);

        foreach (['first_name', 'middle_name', 'last_name', 'email', 'phone'] as $field) {
            if (array_key_exists($field, $validated)) {
                $instructor->{$field} = $validated[$field];
            }
        }

        if (array_key_exists('department_ids', $validated)) {
            $instructor->departments()->sync($validated['department_ids']);
        }

        if (array_key_exists('status', $validated)) {
            $instructor->status = $validated['status'];
        }

        $instructor->save();

        return response()->json([
            'data' => $instructor->refresh()->load(
                'departments:id,department_code,department_name',
            ),
        ]);
    }

    public function destroy(User $instructor): JsonResponse
    {
        $this->ensureInstructor($instructor);

        $instructor->status = 'inactive';
        $instructor->save();

        return response()->json([
            'message' => 'Instructor account deactivated.',
        ]);
    }

    private function ensureInstructor(User $user): void
    {
        abort_unless($user->role === 'instructor', 404);
    }
}
```

The `department_ids` list must contain at least one existing department.
Sending it to the update endpoint replaces the instructor's assignments;
omitting it leaves the current assignments unchanged. Accounts are
deactivated rather than permanently deleted.

## 6. Add super-admin-only routes

Open `routes/api.php` and add this import:

```php
use App\Http\Controllers\Api\SuperAdmin\InstructorController;
```

Inside the existing `auth:sanctum` group and nested `admin` group protected
by `superadmin`, add:

```php
Route::apiResource('instructors', InstructorController::class)
    ->parameters(['instructors' => 'instructor']);
```

Keep this route inside both middleware groups. Do not add a public
registration route.

## 7. Check the routes

```powershell
php artisan route:list --path=api/admin/instructors
```

The resource should provide `GET` list/show, `POST` create, `PUT/PATCH`
update, and `DELETE` deactivate routes.

## 8. Add feature tests

Generate the test:

```powershell
php artisan make:test InstructorApiTest
```

Replace `tests/Feature/InstructorApiTest.php` with:

```php
<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstructorApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_create_and_list_instructors_with_multiple_departments(): void
    {
        Sanctum::actingAs($this->createUser());
        $departmentOne = $this->createDepartment();
        $departmentTwo = $this->createDepartment();

        $created = $this->postJson('/api/admin/instructors', [
            'first_name' => 'Jordan',
            'middle_name' => null,
            'last_name' => 'Instructor',
            'email' => 'jordan.instructor@example.test',
            'phone' => '09123456789',
            'department_ids' => [$departmentOne->id, $departmentTwo->id],
            'role' => 'superadmin',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'instructor')
            ->assertJsonCount(2, 'data.departments')
            ->assertJsonMissingPath('data.password');

        $instructorId = $created->json('data.id');

        $this->assertDatabaseHas('users', [
            'id' => $instructorId,
            'email' => 'jordan.instructor@example.test',
            'role' => 'instructor',
            'status' => 'active',
            'password' => null,
        ]);
        $this->assertDatabaseHas('instructor_departments', [
            'instructor_id' => $instructorId,
            'department_id' => $departmentOne->id,
        ]);
        $this->assertDatabaseHas('instructor_departments', [
            'instructor_id' => $instructorId,
            'department_id' => $departmentTwo->id,
        ]);

        $this->getJson('/api/admin/instructors')
            ->assertOk()
            ->assertJsonPath('data.0.id', $instructorId)
            ->assertJsonCount(2, 'data.0.departments');
    }

    public function test_superadmin_can_replace_departments_and_deactivate_instructor(): void
    {
        Sanctum::actingAs($this->createUser());
        $oldDepartment = $this->createDepartment();
        $newDepartment = $this->createDepartment();
        $instructor = $this->createUser(role: 'instructor');
        $instructor->departments()->sync([$oldDepartment->id]);

        $this->patchJson("/api/admin/instructors/{$instructor->id}", [
            'department_ids' => [$newDepartment->id],
        ])->assertOk()
            ->assertJsonPath('data.departments.0.id', $newDepartment->id);

        $this->assertDatabaseMissing('instructor_departments', [
            'instructor_id' => $instructor->id,
            'department_id' => $oldDepartment->id,
        ]);
        $this->assertDatabaseHas('instructor_departments', [
            'instructor_id' => $instructor->id,
            'department_id' => $newDepartment->id,
        ]);

        $this->deleteJson("/api/admin/instructors/{$instructor->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Instructor account deactivated.');

        $this->assertDatabaseHas('users', [
            'id' => $instructor->id,
            'status' => 'inactive',
        ]);
    }

    public function test_instructor_requires_at_least_one_valid_department(): void
    {
        Sanctum::actingAs($this->createUser());

        $this->postJson('/api/admin/instructors', [
            'first_name' => 'Jordan',
            'last_name' => 'Instructor',
            'email' => 'jordan.instructor@example.test',
            'department_ids' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('department_ids');
    }

    public function test_only_superadmins_can_access_instructor_routes(): void
    {
        $this->getJson('/api/admin/instructors')->assertUnauthorized();

        Sanctum::actingAs($this->createUser(role: 'student'));

        $this->getJson('/api/admin/instructors')->assertForbidden();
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
php artisan test --filter=InstructorApiTest
```

## 9. Try it in Postman

Log in with the super-admin account at `POST /api/login`, then copy the
returned token. For each request, select **Authorization → Bearer Token** and
paste the token. Set `Content-Type: application/json`.

### Create an instructor

`POST http://127.0.0.1:8000/api/admin/instructors`

```json
{
  "first_name": "Jordan",
  "middle_name": null,
  "last_name": "Instructor",
  "email": "jordan.instructor@example.com",
  "phone": "09123456789",
  "department_ids": [1, 2]
}
```

The `email` is the instructor's Google email. Replace it with an unused
address, and replace the department IDs with existing IDs. Include at least
one department. Do not send `role`, `status`, or `password`; the API controls
those fields.

### List instructors

`GET http://127.0.0.1:8000/api/admin/instructors`

### Show an instructor

`GET http://127.0.0.1:8000/api/admin/instructors/1`

Replace `1` with the ID returned by the create request.

### Update an instructor

`PATCH http://127.0.0.1:8000/api/admin/instructors/1`

```json
{
  "phone": "09123456789",
  "department_ids": [2, 3],
  "status": "active"
}
```

Sending `department_ids` replaces the existing assignments. Do not include
that field if the assignments should remain unchanged.

### Deactivate an instructor

`DELETE http://127.0.0.1:8000/api/admin/instructors/1`

The instructor remains in the database with `status = inactive`.

## Next

After these endpoints pass their tests, build the Section module. Sections can
then reference the instructor and department records created here.
