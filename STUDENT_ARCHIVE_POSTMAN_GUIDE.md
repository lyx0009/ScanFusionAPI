# Student Archive API: Postman Testing

This guide tests the Student Archive API in the Laravel backend. Archiving is
a soft archive: it keeps the student in `users`, sets `is_archived`, and
records the archive reason, date, and super-admin who performed the action.
It does not delete the student.

The Settings API only deactivates students during school-year rollover.
Review inactive students first, then archive them explicitly. Restoring an
archived student clears its archive metadata but leaves its status unchanged
(normally `inactive`).

## 1. Prepare the backend

Run the additive archive migration from the Laravel project folder:

```powershell
php artisan migrate
```

Do not use `php artisan migrate:fresh`; it deletes existing database tables
and data. Check the route registration:

```powershell
php artisan route:list --path=student-archives
php artisan route:list --path=archived-students
```

## 2. Configure Postman authorization

Create a Postman environment with:

| Variable | Example |
|---|---|
| `baseUrl` | `http://127.0.0.1:8000` |
| `token` | The token returned by super-admin login |

Log in with the super-admin account:

`POST {{baseUrl}}/api/login`

```json
{
  "email": "superadmin@example.com",
  "password": "your-superadmin-password"
}
```

Copy the response token into the `token` environment variable. For each
archive request, set:

- **Authorization:** Bearer Token → `{{token}}`
- **Header:** `Content-Type: application/json`

## 3. Find inactive students eligible for archiving

`GET {{baseUrl}}/api/admin/student-archives/inactive`

Optional query parameters:

| Parameter | Example | Purpose |
|---|---|---|
| `department_id` | `1` | Limit results to a department |
| `school_year` | `2025-2026` | Limit results to a school year |
| `year_level` | `2nd Year` | Limit results to a year level |
| `search` | `2026400001` | Match student ID, name, or email |
| `per_page` | `20` | Page size, from 1 to 100 |

Only students with `status = inactive` and `is_archived = false` are returned.
Review the results and copy the student's `id`. The response is paginated; the
student records are in the top-level `data` array.

## 4. Archive one inactive student

`POST {{baseUrl}}/api/admin/students/{studentId}/archive`

Example:

`POST {{baseUrl}}/api/admin/students/12/archive`

```json
{
  "archive_reason": "graduated"
}
```

Valid reasons are `graduated`, `transferred`, `dropped`, `inactive`, and
`other`. If omitted, the reason defaults to `inactive`.

The response includes the archived student and a success message. The student
will no longer appear in the regular Student list. An active student cannot
be archived; the API responds with **409 Conflict**.

## 5. View archived students

`GET {{baseUrl}}/api/admin/student-archives`

Optional query parameters:

| Parameter | Example |
|---|---|
| `department_id` | `1` |
| `school_year` | `2025-2026` |
| `year_level` | `2nd Year` |
| `archive_reason` | `graduated` |
| `search` | `Taylor` |
| `per_page` | `20` |

The top-level `data` array contains archived student records. The record
includes `archived_at`, `archived_by`, and `archived_by_user` archive metadata.

## 6. Check archive statistics

`GET {{baseUrl}}/api/admin/student-archives/stats`

The response reports the number of unarchived inactive students, the total
archived students, and counts grouped by archive reason.

## 7. Bulk archive inactive students

Bulk archiving affects only students who are inactive and not already
archived. Always filter to a school year when testing; omitting it targets all
eligible inactive students.

`POST {{baseUrl}}/api/admin/student-archives/bulk`

```json
{
  "school_year": "2025-2026",
  "archive_reason": "inactive"
}
```

The response reports `data.archived_count`. Check the inactive list and
archived list before and after the request to confirm only the intended
school-year group was affected.

## 8. Restore an archived student

`POST {{baseUrl}}/api/admin/students/{studentId}/restore`

Example:

`POST {{baseUrl}}/api/admin/students/12/restore`

No request body is needed. The API clears `is_archived`, `archived_at`, and
`archived_by`; the student's status stays unchanged. Restoring does not
automatically reactivate an inactive student.

## 9. Verify program-chair read-only access

`GET {{baseUrl}}/api/program-chair/archived-students`

This route is available only to an authenticated program chair with a
department assignment. The API always scopes results to that account's
department; a caller cannot use a query parameter to view another department.
There are no program-chair archive or restore routes.

Program-chair Google SSO is not yet available in this backend. Test this
request once a program-chair bearer token can be obtained through the
configured authentication flow. The automated feature tests cover the
department restriction in the meantime.

## 10. Run automated tests

From the Laravel project directory:

```powershell
php artisan test --filter=StudentArchiveApiTest
```
