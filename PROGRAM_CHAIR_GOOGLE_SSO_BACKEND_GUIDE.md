# Program Chair Google SSO: Laravel Backend Guide

This guide covers only the Laravel API work for Program Chair Google sign-in.
It does not cover Expo, EAS, Android signing, or frontend code.

The backend receives a Google ID token from the app, verifies it, matches the
verified Google account to an existing active Program Chair, and returns a
Laravel Sanctum token. It must not create Program Chair accounts from Google
logins.

For the Expo implementation that calls this API, see the
[frontend-only guide](./PROGRAM_CHAIR_GOOGLE_SSO_FRONTEND_GUIDE.md).

## Current project notes

- The API already uses Sanctum and has `GET /api/me`.
- `app/Models/User.php` already uses `HasApiTokens`.
- The existing migration already makes `users.password` nullable. Do not add a
  second password-nullability migration.
- `routes/api.php` has no Program Chair Google sign-in route yet.
- Never run `php artisan migrate:fresh` on a database with data.

## 1. Configure the Google Web client ID

The backend needs the **Web application client ID** from the ScanFusion Google
Cloud project. The Android package name, Android SHA-1, JavaScript origins, and
mobile redirect URIs are not backend settings for this API flow.

Add the client ID to the Laravel backend's `.env`:

```dotenv
GOOGLE_WEB_CLIENT_ID=your-web-client-id.apps.googleusercontent.com
```

Do not add a Google client secret to the mobile app or expose it in API
responses. The backend verifies the ID token's audience against this Web
client ID.

In `config/services.php`, add a `google` entry inside the returned array:

```php
'google' => [
    'client_id' => env('GOOGLE_WEB_CLIENT_ID'),
],
```

Then clear cached configuration:

```powershell
php artisan config:clear
```

You can implement and run the automated tests before receiving the real client
ID. The tests below mock token verification. A real ID token and a configured
client ID are needed for end-to-end testing later.

## 2. Install Google's PHP client library

From the Laravel backend project root:

```powershell
composer require google/apiclient
```

## 3. Add a Google identity column

Create a migration:

```powershell
php artisan make:migration add_google_id_to_users_table --table=users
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
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['google_id']);
            $table->dropColumn('google_id');
        });
    }
};
```

The `google_id` column stores Google's stable `sub` claim. It is intentionally
not added to the API's public user response.

## 4. Create the ID-token verifier

Create `app/Services/GoogleIdTokenVerifier.php`:

```php
<?php

namespace App\Services;

use DomainException;
use Google\Client;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

class GoogleIdTokenVerifier
{
    public function verify(string $idToken): ?array
    {
        $clientId = config('services.google.client_id');

        if (! is_string($clientId) || trim($clientId) === '') {
            throw new RuntimeException(
                'GOOGLE_WEB_CLIENT_ID is not configured.',
            );
        }

        $client = new Client(['client_id' => $clientId]);

        try {
            $payload = $client->verifyIdToken($idToken);
        } catch (
            DomainException
            | InvalidArgumentException
            | UnexpectedValueException
        ) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }
}
```

Google's library verifies the token signature, expiry, issuer, and audience.
Invalid tokens return `null`; configuration and network errors are not treated
as successful authentication.

## 5. Create the Program Chair sign-in controller

Create the controller:

```powershell
php artisan make:controller Api/ProgramChair/GoogleAuthController
```

Replace `app/Http/Controllers/Api/ProgramChair/GoogleAuthController.php` with:

```php
<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoogleAuthController extends Controller
{
    public function login(
        Request $request,
        GoogleIdTokenVerifier $verifier,
    ): JsonResponse {
        $validated = $request->validate([
            'id_token' => ['required', 'string', 'max:10000'],
        ]);

        $claims = $verifier->verify($validated['id_token']);

        $googleId = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;
        $emailVerified = $claims['email_verified'] ?? false;

        if (
            ! is_string($googleId)
            || $googleId === ''
            || ! is_string($email)
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $emailVerified !== true
        ) {
            return response()->json([
                'message' => 'The Google sign-in token is invalid.',
            ], 401);
        }

        $user = User::query()
            ->where('google_id', $googleId)
            ->first();

        if ($user === null) {
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
                ->where('role', 'program_chair')
                ->where('status', 'active')
                ->first();

            if ($user !== null && $user->google_id !== null) {
                $user = null;
            }

            if ($user !== null) {
                $user->google_id = $googleId;
                $user->save();
            }
        }

        if (
            ! $user instanceof User
            || $user->role !== 'program_chair'
            || $user->status !== 'active'
            || $user->department_id === null
        ) {
            return response()->json([
                'message' => 'This Google account is not authorized for an active Program Chair account.',
            ], 403);
        }

        $token = $user->createToken('program-chair-api')->plainTextToken;

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $token,
            'user' => $user->only([
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'role',
                'status',
                'department_id',
            ]),
        ]);
    }
}
```

On the first successful login, the controller links the verified Google
`sub` to a matching, already-provisioned Program Chair account. It rejects
unknown accounts, inactive accounts, accounts without a department, and a
Google identity already linked to a different account.

## 6. Add the public, rate-limited route

In `routes/api.php`, add this import with the other controller imports:

```php
use App\Http\Controllers\Api\ProgramChair\GoogleAuthController;
```

Add the route outside the `auth:sanctum` group, next to the existing `/login`
route:

```php
Route::post(
    'program-chair/auth/google',
    [GoogleAuthController::class, 'login'],
)->middleware('throttle:5,1');
```

The route is public because the app has not received a Laravel token yet. The
route is still rate-limited. Laravel's API route prefix makes the full endpoint:

```text
POST /api/program-chair/auth/google
```

Do not put the route inside the existing `programchair` middleware group; that
group requires a token the user does not have until sign-in succeeds.

## 7. Add focused feature tests

Create the test:

```powershell
php artisan make:test ProgramChairGoogleAuthTest
```

Create `tests/Feature/ProgramChairGoogleAuthTest.php` with:

```php
<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class ProgramChairGoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_program_chair_can_sign_in_and_receive_a_sanctum_token(): void
    {
        $chair = $this->createProgramChair();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($chair): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('test-google-id-token')
                    ->andReturn([
                        'sub' => 'google-subject-123',
                        'email' => $chair->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $response = $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'test-google-id-token',
        ])->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $chair->id)
            ->assertJsonPath('user.role', 'program_chair')
            ->assertJsonMissingPath('user.google_id')
            ->assertJsonMissingPath('user.password');

        $this->assertDatabaseHas('users', [
            'id' => $chair->id,
            'google_id' => 'google-subject-123',
        ]);

        $this->withToken($response->json('token'))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.email', $chair->email);
    }

    public function test_invalid_google_token_is_rejected(): void
    {
        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('invalid-token')
                    ->andReturn(null);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'invalid-token',
        ])->assertUnauthorized();
    }

    public function test_unprovisioned_google_account_is_rejected(): void
    {
        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('unknown-account-token')
                    ->andReturn([
                        'sub' => 'unknown-google-subject',
                        'email' => 'unknown@example.edu',
                        'email_verified' => true,
                    ]);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'unknown-account-token',
        ])->assertForbidden();
    }

    public function test_unverified_google_email_is_rejected(): void
    {
        $chair = $this->createProgramChair();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($chair): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('unverified-token')
                    ->andReturn([
                        'sub' => 'unverified-google-subject',
                        'email' => $chair->email,
                        'email_verified' => false,
                    ]);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'unverified-token',
        ])->assertUnauthorized();
    }

    public function test_google_identity_linked_to_another_subject_cannot_be_replaced_by_email_match(): void
    {
        $chair = $this->createProgramChair();
        $chair->google_id = 'original-google-subject';
        $chair->save();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($chair): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('different-google-token')
                    ->andReturn([
                        'sub' => 'different-google-subject',
                        'email' => $chair->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'different-google-token',
        ])->assertForbidden();
    }

    private function createProgramChair(): User
    {
        $department = Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);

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
}
```

These tests mock Google verification; they do not call Google or use a real
account or token.

## 8. Run migrations and tests

Review migration status first:

```powershell
php artisan migrate:status
```

Then run the new migration and focused tests:

```powershell
php artisan migrate
php artisan test --filter=ProgramChairGoogleAuthTest
php artisan test --filter=SuperAdminAuthTest
```

The existing superadmin login remains at `POST /api/login` and should not be
changed by this feature. Run the full suite if the focused tests pass:

```powershell
php artisan test
```

Do not use `php artisan migrate:fresh` on a database containing data. Review
and back up the target database before running migrations outside a local test
environment.

## API contract for the frontend

The frontend sends the verified Google ID token (not a Google access token):

```http
POST /api/program-chair/auth/google
Content-Type: application/json

{
  "id_token": "GOOGLE_ID_TOKEN"
}
```

On success, Laravel returns a Sanctum API token:

```json
{
  "token_type": "Bearer",
  "token": "SANCTUM_API_TOKEN",
  "user": {
    "id": 1,
    "first_name": "Program",
    "middle_name": null,
    "last_name": "Chair",
    "email": "chair@example.edu",
    "role": "program_chair",
    "status": "active",
    "department_id": 1
  }
}
```

The frontend stores the Sanctum token securely and sends it on protected API
requests:

```http
Authorization: Bearer SANCTUM_API_TOKEN
```

## Security checklist

- Google token verification must happen on the server. Never trust an email
  or role sent separately by the app.
- Only match a Google account to an existing active `program_chair` user with
  a department. Do not auto-provision accounts from Google sign-in.
- Require Google's `email_verified` claim and match the verified `sub` on
  subsequent sign-ins.
- Keep the Google client ID in Laravel configuration and never put a client
  secret in the app.
- Use HTTPS outside local development. Do not log or share real Google ID
  tokens or Sanctum tokens.
