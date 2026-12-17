# Instructor backend module

The API provides instructor-only dashboard, subject, syllabus, material, and
availability endpoints. Instructor accounts must be created by an administrator;
there is no public instructor registration.

## Sign in with Google

Send a Google ID token to:

```http
POST /api/instructor/auth/google
Content-Type: application/json
```

```json
{
  "id_token": "GOOGLE_ID_TOKEN_FROM_THE_APP"
}
```

The API verifies the token with the configured Google web client ID, requires
a verified email, and matches it to an existing active instructor. On the first
successful sign-in it links the Google subject to that instructor. Unknown,
inactive, or non-instructor accounts are rejected.

The response contains a Sanctum bearer token and the instructor's basic account
and department information. Send that token on protected API requests:

```http
Authorization: Bearer YOUR_SANCTUM_TOKEN
Accept: application/json
```

Configure `GOOGLE_WEB_CLIENT_ID` in the API environment before testing Google
sign-in. Never accept a role or user ID from the app to choose the account.

## Instructor endpoints

All endpoints below require the bearer token for an active instructor:

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/instructor/dashboard` | Dashboard statistics and recent activity |
| `GET` | `/api/instructor/subjects` | List the signed-in instructor's subjects |
| `GET` | `/api/instructor/subjects/{subject}` | Show one of their subjects |
| `GET`, `POST` | `/api/instructor/subjects/{subject}/topics` | List or create syllabus topics |
| `PATCH`, `DELETE` | `/api/instructor/subjects/{subject}/topics/{topicId}` | Update or remove a topic |
| `PATCH` | `/api/instructor/subjects/{subject}/topics/{topicId}/lock` | Lock or unlock a topic |
| `PATCH` | `/api/instructor/subjects/{subject}/topics/week/lock` | Lock or unlock a week |
| `GET`, `POST` | `/api/instructor/subjects/{subject}/topics/{topicId}/materials` | List or add material records |
| `DELETE` | `/api/instructor/subjects/{subject}/topics/{topicId}/materials/{materialId}` | Remove a material record |
| `GET`, `POST` | `/api/instructor/availability` | List or create availability |
| `PATCH`, `DELETE` | `/api/instructor/availability/{slotId}` | Update or remove availability |

Availability can optionally target a department assigned to the instructor,
year level, and section. Its end time must be later than its start time.
Material endpoints save a `file_path` reference; they do not upload file bytes.

## Run focused tests

From the Laravel API project folder:

```powershell
php artisan test --filter=InstructorModuleApiTest
php artisan test --filter=InstructorGoogleAuthTest
```
