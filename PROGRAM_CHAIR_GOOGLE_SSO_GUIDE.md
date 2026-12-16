# Program Chair Google SSO: Step-by-Step Setup

This guide adds Google sign-in for Program Chair accounts in the Expo mobile
app and issues a Laravel Sanctum API token after the backend verifies the
Google ID token. Use an Expo development build for mobile sign-in; Expo Go
cannot run the native Google Sign-In module or reliably test OAuth redirects.

For the Laravel implementation without Expo/EAS setup, see the
[backend-only guide](./PROGRAM_CHAIR_GOOGLE_SSO_BACKEND_GUIDE.md).
For Expo app integration steps, see the
[frontend guide](./PROGRAM_CHAIR_GOOGLE_SSO_FRONTEND_GUIDE.md).

The flow is:

1. A superadmin creates an active Program Chair account with the chair's
   Google email and department.
2. The Expo app signs in with Google and sends the Google ID token to Laravel.
3. Laravel verifies the token with Google's client library.
4. Laravel matches the verified Google identity to an existing active Program
   Chair account. It does not create accounts from arbitrary Google logins.
5. Laravel returns a Sanctum token for API requests.

Active superadmin, Program Chair, student, and instructor accounts can use the
email/password login endpoint for development. Google sign-in remains a
separate flow.

## Important: use a development build for mobile OAuth

The native Google Sign-In library in this guide requires custom native code.
It will not run in Expo Go. Expo also documents that Expo Go cannot be used to
locally test OAuth or OpenID Connect redirects because its app scheme cannot be
customized. Use an Expo development build for mobile sign-in. You can continue
using Expo Go for screens that do not need authentication.

This guide uses `react-native-nitro-google-signin`, which uses Android
Credential Manager and the Google Sign-In SDK on iOS. Check its current
compatibility requirements against your Expo SDK before installing it.

For development in Expo Go, use email and password; the mobile login screen
does not load the native Google Sign-In module. Restore Google sign-in when
using a configured development build.

The Web application client ID is still required: Laravel uses it to verify the
ID token's audience, and the native sign-in library requests a token for that
client. It does not replace the Android OAuth client used to identify the
Android package and signing certificate.

## Before you begin

- Complete the Program Chair account setup so the superadmin can create an
  account with `first_name`, `last_name`, `email`, and `department_id`.
- The Program Chair's `email` must be the same Google account email they will
  use to sign in.
- Program Chair accounts must have `role = program_chair`, `status = active`,
  and a department assigned.
- The `users.password` column must allow `NULL` if Program Chair accounts are
  created without passwords. Apply the existing password-nullability migration
  if it is still pending.
- Do not run `php artisan migrate:fresh` on a database with data.

## Temporary email/password login with Postman

The superadmin can create or set passwords for accounts through the existing
admin API. First sign in with the superadmin at `POST /api/login`, then use the
returned token as a Bearer token for the protected admin requests.

Include a password of at least 12 characters in a create request, for example:

```http
POST /api/admin/program-chairs
Authorization: Bearer SUPERADMIN_TOKEN
Content-Type: application/json

{
  "first_name": "Taylor",
  "last_name": "Chair",
  "email": "taylor.chair@example.edu",
  "department_id": 1,
  "password": "A-unique-password-2026"
}
```

The same optional `password` field is accepted when creating students and
instructors. Passwords are hashed before they are stored and are never
included in API responses. For accounts already in the database, send only a
new password using `PATCH /api/admin/program-chairs/{id}`,
`PATCH /api/admin/students/{id}`, or
`PATCH /api/admin/instructors/{id}`.

All roles sign in with their email and password at `POST /api/login`. There is
no separate username field; the student ID is not a login identifier.

## Step 1: Create Google OAuth credentials

In the [Google Cloud Console](https://console.cloud.google.com/):

1. Select or create the Google Cloud project for ScanFusion.
2. Configure the OAuth consent screen with the application name and support
   email. If the app is in testing mode, add the Program Chair's Google email
   under **Test users**.
3. Create these OAuth client IDs for the platforms you will build:
   - **Web application**: Laravel uses this ID to verify the audience of the
     Google ID token. The Expo native sign-in library also uses it to request
     an ID token for Laravel.
   - **Android**: use the Android package name and the SHA-1 fingerprint for
     the signing certificate of the build you are testing. You do not need
     Android Studio to get the fingerprint when building with EAS; see below.
   - **iOS**: use the iOS bundle identifier. Copy the reversed client ID for
     the app's iOS URL scheme.
4. Keep the **Web application client ID** handy. It ends in
   `.apps.googleusercontent.com`.

For Android, add the SHA-1 fingerprint for each signing key you use (for
example, local debug and EAS/Play signing). A missing or mismatched SHA-1 can
make Google sign-in fail even when the client IDs are correct.

For the native sign-in flow in this guide, you do **not** configure an
authorized redirect URI on the Web client. The app uses the Android or iOS
native sign-in flow, while the Web client ID is the ID-token audience. Do not
register an `exp://` or Expo Go URL as a Google redirect URI. A browser-based
OAuth authorization-code flow is a different setup: it needs an HTTPS
server-side callback, and Expo Go is not supported for testing its redirect
back into the app.

### Get the EAS Android SHA-1 without Android Studio

If you build the Android development app with EAS, EAS manages the signing
keystore; Android Studio is not required. In the Expo app folder, open the
credentials menu:

```powershell
npx eas-cli@latest credentials -p android
```

Select the Android build profile, then download its keystore credentials to
your computer. Keep the downloaded keystore and `credentials.json` private;
never commit them. Use the `keyAlias` and keystore path shown in
`credentials.json` to run `keytool` (included with a Java JDK):

```powershell
keytool -list -v -keystore .\path\to\keystore.jks -alias YOUR_KEY_ALIAS
```

Enter the keystore password when prompted and copy the `SHA1` value into the
Android OAuth client. If the app is already published through Google Play, use
the app-signing certificate fingerprint shown in Play Console for the
installed Play build; the upload key and Play app-signing key can differ.

For iOS, the reversed client ID looks like
`com.googleusercontent.apps.123456789-example`. Use the value shown for your
iOS OAuth client; do not make one up.

## Step 2: Install the Laravel Google verification library

In the Laravel backend terminal:

```powershell
$env:Path = 'C:\xampp\php;' + $env:Path
composer require google/apiclient
```

The backend uses this library to verify the Google token signature, expiry,
issuer, and audience. Never trust a Google token just because the app sent
one, and never put a Google client secret in the Expo app.

## Step 3: Add the Google web client ID to Laravel

Add this line to the backend `.env`:

```dotenv
GOOGLE_WEB_CLIENT_ID=your-web-client-id.apps.googleusercontent.com
```

Do not add quotes unless your `.env` values require them. Do not commit `.env`
or secret credentials.

Open `config/services.php`. Add this entry inside the returned array, alongside
the other third-party services:

```php
'google' => [
    'client_id' => env('GOOGLE_WEB_CLIENT_ID'),
],
```

After changing `.env`, clear Laravel's cached configuration:

```powershell
php artisan config:clear
```

## Step 4: Add a Google identity column

Save Google's stable `sub` claim on the user after the first successful
sign-in. That lets later sign-ins match the same Google identity even if the
Google email changes.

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

`google_id` is intentionally not added to the API's public user response.
The controller below sets it directly on the model.

## Step 5: Create the ID-token verifier service

Create the service directory if it does not exist, then create:

`app/Services/GoogleIdTokenVerifier.php`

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

Invalid or expired tokens are treated as failed sign-ins. Configuration
problems and network errors are not silently treated as a successful login.

## Step 6: Create the Program Chair Google sign-in controller

Run:

```powershell
php artisan make:controller Api/ProgramChair/GoogleAuthController
```

Replace the entire contents of
`app/Http/Controllers/Api/ProgramChair/GoogleAuthController.php` with:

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

This endpoint only matches accounts that a superadmin already provisioned.
It does not register a new Program Chair when an unknown Google account signs
in. On the first successful sign-in, the Google `sub` is saved to `google_id`.

## Step 7: Add the public, rate-limited sign-in route

Open `routes/api.php`.

Add this import with the other controller imports:

```php
use App\Http\Controllers\Api\ProgramChair\GoogleAuthController;
```

Add this route **outside** the `auth:sanctum` group, next to the existing
`/login` route:

```php
Route::post(
    'program-chair/auth/google',
    [GoogleAuthController::class, 'login'],
)->middleware('throttle:5,1');
```

The route is public because the user does not have a Laravel token until this
sign-in succeeds. The rate limit helps protect the token-verification
endpoint. Keep your other routes; do not replace the entire file just to add
this route.

The endpoint is:

```text
POST /api/program-chair/auth/google
```

Request JSON:

```json
{
  "id_token": "GOOGLE_ID_TOKEN_FROM_THE_EXPO_APP"
}
```

Successful response:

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

## Step 8: Add focused Laravel feature tests

Create the test file:

```powershell
php artisan make:test ProgramChairGoogleAuthTest
```

Replace `tests/Feature/ProgramChairGoogleAuthTest.php` with:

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

    public function test_active_provisioned_program_chair_can_sign_in_and_get_a_sanctum_token(): void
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
            ->assertJsonMissingPath('user.google_id');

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

    public function test_unprovisioned_google_account_cannot_sign_in(): void
    {
        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('unprovisioned-token')
                    ->andReturn([
                        'sub' => 'unknown-google-subject',
                        'email' => 'not-provisioned@example.edu',
                        'email_verified' => true,
                    ]);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'unprovisioned-token',
        ])->assertForbidden();
    }

    public function test_google_account_with_unverified_email_is_rejected(): void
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

    public function test_google_account_linked_to_another_subject_cannot_be_replaced_by_email_match(): void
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

The test mocks the verifier service, so automated tests do not depend on
Google's network or a real Google account.

## Step 9: Run the migration and tests

First check that the password-nullability migration and the new Google ID
migration are applied:

```powershell
php artisan migrate:status
```

Then run pending migrations and focused tests:

```powershell
php artisan migrate
php artisan test --filter=ProgramChairGoogleAuthTest
php artisan test --filter=SuperAdminAuthTest
php artisan test
```

The existing superadmin auth tests should continue to pass. Google sign-in is
an additional endpoint; it should not change `/api/login`.

## Step 10: Set up Google sign-in in the Expo app

From the Expo app folder, install the development client, secure storage, and
the native Google sign-in packages:

```powershell
npx expo install expo-dev-client expo-secure-store
npm install react-native-nitro-google-signin react-native-nitro-modules
```

In your Expo app configuration (`app.json` or `app.config.js`), merge this
plugin into the existing `expo.plugins` array:

```json
[
  "react-native-nitro-google-signin",
  {
    "iosUrlScheme": "com.googleusercontent.apps.YOUR_REVERSED_IOS_CLIENT_ID"
  }
]
```

Use the reversed client ID from your Google Cloud iOS OAuth client. Keep your
existing app name, icon, package name, bundle identifier, and plugins. Do not
replace your whole app configuration with this small plugin snippet.

For this setup, you do not need Firebase Authentication. Configure Google
Cloud OAuth clients directly. Android still needs the app package name and
matching SHA-1 registered. The web client ID is public and is used by the
native library to obtain an ID token for Laravel.

After adding a native module or changing the plugin, rebuild the development
app. Metro reload alone is not enough. If you have Android Studio and the
Android SDK installed, you can build locally:

```powershell
npx expo prebuild
npx expo run:android
```

Use `npx expo run:ios` on macOS for an iOS development build. If you use EAS,
create a development profile and build a development client instead. This
does not require Android Studio:

```powershell
npx eas-cli@latest build:configure
npx eas-cli@latest build --profile development --platform android
```

Install the resulting development build on your phone and open the project
with `npx expo start --dev-client`. Avoid `npx expo prebuild --clean` if you
have native changes that you have not backed up.

In a frontend environment file, add the web client ID:

```dotenv
EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID=your-web-client-id.apps.googleusercontent.com
```

An OAuth client ID is not a secret. Never put a client secret, service-account
key, or Laravel credential in the Expo app.

Configure Google sign-in once when the app starts:

```tsx
import { GoogleOneTapSignIn } from 'react-native-nitro-google-signin';

GoogleOneTapSignIn.configure({
  webClientId: process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID,
});
```

Example sign-in handler:

```tsx
import * as SecureStore from 'expo-secure-store';
import {
  GoogleOneTapSignIn,
  isNoSavedCredentialFoundResponse,
  isSuccessResponse,
} from 'react-native-nitro-google-signin';
import { axiosInstance } from './axiosInstance';

export async function signInProgramChair() {
  await GoogleOneTapSignIn.checkPlayServices();

  let googleResponse = await GoogleOneTapSignIn.signIn();

  if (isNoSavedCredentialFoundResponse(googleResponse)) {
    googleResponse = await GoogleOneTapSignIn.createAccount();
  }

  if (isNoSavedCredentialFoundResponse(googleResponse)) {
    googleResponse = await GoogleOneTapSignIn.presentExplicitSignIn();
  }

  if (!isSuccessResponse(googleResponse)) {
    return null;
  }

  const idToken = googleResponse.data.idToken;

  if (!idToken) {
    throw new Error('Google did not return an ID token.');
  }

  const response = await axiosInstance.post(
    '/program-chair/auth/google'   ,
    { id_token: idToken },
  );

  await SecureStore.setItemAsync('api_token', response.data.token);

  return response.data.user;
}
```

Adapt the import path and token key to your actual Axios instance and auth
context. Your Axios request interceptor must read the Sanctum token from the
same secure storage location and send it as:

```http
Authorization: Bearer YOUR_SANCTUM_TOKEN
```

Store the returned **Sanctum token** for API requests. Do not persist the
Google ID token; it is only sent to Laravel to exchange for the app's API
token.

## Step 11: Test from the phone and Postman

1. Start the Laravel API so your phone can reach it over the local network.
   `localhost` on a phone means the phone itself, not your computer. Use your
   computer's LAN IP in the Expo Axios `baseURL`, for example
   `http://192.168.1.25:8000/api`, and ensure both devices are on the same
   network.

   Start Laravel bound to the network interface:

   ```powershell
   php artisan serve --host=0.0.0.0 --port=8000
   ```

2. Launch the installed **development build**, not Expo Go, and sign in using
   the Google email assigned to an active Program Chair account. Expo Go does
   not support testing this native sign-in or the app's OAuth redirect.
3. Confirm the app receives a Sanctum token and user data.
4. In Postman, use the returned Sanctum token as a Bearer token and request
   `GET /api/me` or an existing protected Program Chair endpoint.
5. Confirm that an unknown Google account, an inactive chair, and a user with
   a non-Program-Chair role are denied.

Use HTTPS outside local development. Do not share real Google ID tokens or
Sanctum tokens in screenshots, chat, source control, or Postman collections.

## Troubleshooting

| Symptom | Check |
|---|---|
| Module not found / Nitro module unavailable | Install a development build; Expo Go does not contain this native module. Rebuild after installing it. |
| OAuth redirect does not return to Expo Go | Expo Go cannot customize the app scheme needed for OAuth redirects. Test sign-in in a development build instead. |
| Android `DEVELOPER_ERROR` | Verify package name and the SHA-1 for the exact build signing key in Google Cloud. |
| iOS sign-in returns to browser but not the app | Check the reversed iOS client ID in the plugin's `iosUrlScheme`, then rebuild. |
| Laravel says token invalid | Verify the app and Laravel use the same Google Cloud project and the configured **Web** client ID is the ID-token audience. |
| Google sign-in works but API returns 403 | Confirm the Google email matches a pre-created `program_chair` user with `status = active` and a department. Check whether that user is already linked to a different Google `sub`. |
| Phone cannot reach Laravel | Use the computer's LAN IP, not `localhost`; check the Laravel server host binding and firewall. |

## Official references

- [Expo: Google authentication](https://docs.expo.dev/guides/google-authentication/)
- [Expo: Authentication with OAuth or OpenID providers](https://docs.expo.dev/guides/authentication/)
- [Expo: App credentials](https://docs.expo.dev/app-signing/app-credentials/)
- [Nitro Google Sign-In: Expo setup](https://react-native-nitro-google-sign-in.github.io/docs/setup/expo)
- [Nitro Google Sign-In: Google Cloud setup](https://react-native-nitro-google-sign-in.github.io/docs/setup/google-cloud)
- [Google: Verify Google ID tokens on your server](https://developers.google.com/identity/gsi/web/guides/verify-google-id-token)
- [Google API Client Library for PHP](https://github.com/googleapis/google-api-php-client)
