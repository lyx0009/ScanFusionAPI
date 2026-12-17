# ScanFusion database migrations: easy setup guide

This Laravel API now has 16 additive migrations for tables from the ScanFusion database design that were missing from its existing migration set. The existing migrations for users, departments, subjects, enrollments, settings, and other tables have not been replaced or edited.

## Important: keep the old PHP database separate

The design document describes the existing PHP application's `capstone_db`. The Laravel API already defines its own schema, and some of its core tables differ from that document. For example, the API's `users` table uses Laravel's `email` and `google_id` fields and unsigned BIGINT IDs; the legacy design uses `google_email` and signed INT IDs.

**Do not point this Laravel API at the PHP application's populated `capstone_db` and run its migrations.** The API's original migrations may conflict with those tables and types. These migrations extend the Laravel API's schema; they do not convert the old PHP database or copy its data.

## Tables added

The new migrations add:

- `availability`, `syllabus`, `materials`, `qr_codes`, and `student_progress`
- `activity_logs`, `quizzes`, `quiz_attempts`, and `quiz_answers`
- `student_departments`
- `archived_students`, `archived_instructors`, `archived_subjects`, `archived_departments`, and `archived_syllabus`
- `google_drive_backups`

The API already has migrations for `users`, `departments`, `department_sections`, `instructor_departments`, `student_school_year_history`, `subjects`, `enrollments`, `blocked_enrollments`, and `settings`. These are intentionally not recreated.

Laravel `id()` and `foreignId()` are used for new records and relationships so the types match the API's existing migrations. Snapshot/archive reference fields remain plain columns where the design does not specify a foreign key. `activity_logs.topic_id` also remains without a foreign key, as in the design.

## Fresh local Laravel database

1. Make sure `.env` points to a **new, empty database reserved for the Laravel API**, not the old PHP database. For example:

   ```dotenv
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=scanfusion_api
   DB_USERNAME=root
   DB_PASSWORD=
   ```

2. Create the empty `scanfusion_api` database in your local MySQL tool (such as Laragon/HeidiSQL).
3. From the Laravel API project folder, check which migrations have run:

   ```bash
   php artisan migrate:status
   ```

4. If this is the intended empty API database, run:

   ```bash
   php artisan migrate
   ```

Laravel applies only pending migrations. It does not import rows from the PHP application.

## If the Laravel API database already has data

Do not run `migrate:fresh` or `migrate:refresh`; those commands can drop tables and data. First take a verified database backup and review `php artisan migrate:status`. These files only create new tables, but a manually created table with the same name can still make a migration fail. If any of the new tables already exist, compare their columns, indexes, and foreign keys before running the migration; do not mark a migration as complete just to bypass an error.

Rolling back these migrations drops the tables they create, including any rows added afterward. Do not use rollback on data you need.

## Notes about the legacy design

- The Laravel API's pre-existing migrations remain authoritative for tables they already create. This is an additive integration, not an exact recreation of all 25 legacy tables.
- Existing core tables have some different columns and delete rules from the legacy design; this change deliberately does not alter them.
- The legacy design maps students through `student_departments`, while this API already stores a `department_id` on `users`. The new mapping table preserves the design, but the application should choose one source of truth before writing to both.
- Do not assume the API has the legacy `users.google_email`, Google OAuth token, or refresh-token columns. Those require a separate, reviewed change if the API needs them.
- The new quiz table stores `correct_answer` and `explanation`. API responses must not expose those fields before a student submits an answer.
