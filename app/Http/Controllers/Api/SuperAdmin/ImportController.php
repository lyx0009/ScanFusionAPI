<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class ImportController extends Controller
{
    private const YEAR_LEVELS = ['1st Year', '2nd Year', '3rd Year', '4th Year'];

    public function importStudents(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        $rows = $this->parseCsv($request->file('file'), [
            'student_id', 'first_name', 'middle_name', 'last_name',
            'email', 'department_code', 'year_level', 'section',
        ]);

        if (isset($rows['error'])) {
            return response()->json(['message' => $rows['error']], 422);
        }

        $defaultSchoolYear = DB::table('settings')
            ->where('setting_key', 'default_school_year')
            ->value('setting_value');

        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $line => $row) {
            $studentId   = trim($row['student_id'] ?? '');
            $firstName   = trim($row['first_name'] ?? '');
            $middleName  = trim($row['middle_name'] ?? '');
            $lastName    = trim($row['last_name'] ?? '');
            $email       = trim($row['email'] ?? '');
            $deptCode    = strtoupper(trim($row['department_code'] ?? ''));
            $yearLevel   = trim($row['year_level'] ?? '');
            $section     = strtoupper(trim($row['section'] ?? ''));

            $v = Validator::make(compact('studentId', 'firstName', 'lastName', 'email', 'yearLevel', 'section'), [
                'studentId' => ['required', 'regex:/^\d{10}$/'],
                'firstName' => ['required', 'string'],
                'lastName'  => ['required', 'string'],
                'email'     => ['required', 'email'],
                'yearLevel' => ['required', 'in:' . implode(',', self::YEAR_LEVELS)],
                'section'   => ['required', 'regex:/^[A-Z]$/'],
            ]);

            if ($v->fails()) {
                $errors[] = "Row {$line}: " . implode(', ', $v->errors()->all());
                continue;
            }

            $dept = DB::table('departments')->where('department_code', $deptCode)->first();
            if (! $dept) {
                $errors[] = "Row {$line}: Department '{$deptCode}' not found.";
                continue;
            }

            $configured = DepartmentSection::query()
                ->where('department_id', $dept->id)
                ->where('year_level', $yearLevel)
                ->value('sections');

            $available = is_string($configured) ? explode(',', $configured) : [];
            if (! in_array($section, $available, true)) {
                $errors[] = "Row {$line}: Section '{$section}' not configured for {$deptCode} {$yearLevel}.";
                continue;
            }

            if (DB::table('users')->where('student_id', $studentId)->exists()) {
                $skipped++;
                continue;
            }

            if (DB::table('users')->where('email', $email)->exists()) {
                $errors[] = "Row {$line}: Email '{$email}' already exists.";
                continue;
            }

            DB::transaction(function () use (
                $studentId, $firstName, $middleName, $lastName,
                $email, $dept, $yearLevel, $section, $defaultSchoolYear
            ) {
                $user = new User;
                $user->student_id   = $studentId;
                $user->first_name   = $firstName;
                $user->middle_name  = $middleName ?: null;
                $user->last_name    = $lastName;
                $user->email        = $email;
                $user->password     = null;
                $user->role         = 'student';
                $user->status       = 'active';
                $user->department_id = $dept->id;
                $user->year_level   = $yearLevel;
                $user->section      = $section;
                $user->school_year  = $defaultSchoolYear;
                $user->save();
            });

            $imported++;
        }

        return response()->json([
            'message' => "Import complete.",
            'data' => [
                'imported' => $imported,
                'skipped'  => $skipped,
                'errors'   => $errors,
            ],
        ], $imported > 0 ? 200 : 422);
    }

    public function importInstructors(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        $rows = $this->parseCsv($request->file('file'), [
            'first_name', 'middle_name', 'last_name', 'email', 'phone', 'department_codes',
        ]);

        if (isset($rows['error'])) {
            return response()->json(['message' => $rows['error']], 422);
        }

        $imported = 0;
        $skipped  = 0;
        $errors   = [];

        foreach ($rows as $line => $row) {
            $firstName   = trim($row['first_name'] ?? '');
            $middleName  = trim($row['middle_name'] ?? '');
            $lastName    = trim($row['last_name'] ?? '');
            $email       = trim($row['email'] ?? '');
            $phone       = trim($row['phone'] ?? '');
            $deptCodes   = trim($row['department_codes'] ?? '');

            $v = Validator::make(compact('firstName', 'lastName', 'email', 'deptCodes'), [
                'firstName' => ['required', 'string'],
                'lastName'  => ['required', 'string'],
                'email'     => ['required', 'email'],
                'deptCodes' => ['required', 'string'],
            ]);

            if ($v->fails()) {
                $errors[] = "Row {$line}: " . implode(', ', $v->errors()->all());
                continue;
            }

            if (DB::table('users')->where('email', $email)->exists()) {
                $skipped++;
                continue;
            }

            $codes = array_filter(array_map('trim', explode(',', str_replace(['"', "'"], '', $deptCodes))));
            $codes = array_map('strtoupper', $codes);

            $deptIds = [];
            $valid = true;
            foreach ($codes as $code) {
                $dept = DB::table('departments')->where('department_code', $code)->first();
                if (! $dept) {
                    $errors[] = "Row {$line}: Department '{$code}' not found.";
                    $valid = false;
                    break;
                }
                $deptIds[] = $dept->id;
            }

            if (! $valid || empty($deptIds)) {
                continue;
            }

            DB::transaction(function () use ($firstName, $middleName, $lastName, $email, $phone, $deptIds) {
                $user = new User;
                $user->first_name  = $firstName;
                $user->middle_name = $middleName ?: null;
                $user->last_name   = $lastName;
                $user->email       = $email;
                $user->phone       = $phone ?: null;
                $user->password    = null;
                $user->role        = 'instructor';
                $user->status      = 'active';
                $user->save();
                $user->departments()->sync($deptIds);
            });

            $imported++;
        }

        return response()->json([
            'message' => "Import complete.",
            'data' => [
                'imported' => $imported,
                'skipped'  => $skipped,
                'errors'   => $errors,
            ],
        ], $imported > 0 ? 200 : 422);
    }

    public function importProgramChairs(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        $rows = $this->parseCsv($request->file('file'), [
            'first_name', 'middle_name', 'last_name', 'email', 'phone', 'department_code',
        ]);

        if (isset($rows['error'])) {
            return response()->json(['message' => $rows['error']], 422);
        }

        $imported = 0;
        $skipped  = 0;
        $errors   = [];

        foreach ($rows as $line => $row) {
            $firstName  = trim($row['first_name'] ?? '');
            $middleName = trim($row['middle_name'] ?? '');
            $lastName   = trim($row['last_name'] ?? '');
            $email      = trim($row['email'] ?? '');
            $phone      = trim($row['phone'] ?? '');
            $deptCode   = strtoupper(trim($row['department_code'] ?? ''));

            $v = Validator::make(compact('firstName', 'lastName', 'email', 'deptCode'), [
                'firstName' => ['required', 'string'],
                'lastName'  => ['required', 'string'],
                'email'     => ['required', 'email'],
                'deptCode'  => ['required', 'string'],
            ]);

            if ($v->fails()) {
                $errors[] = "Row {$line}: " . implode(', ', $v->errors()->all());
                continue;
            }

            if (DB::table('users')->where('email', $email)->exists()) {
                $skipped++;
                continue;
            }

            $dept = DB::table('departments')->where('department_code', $deptCode)->first();
            if (! $dept) {
                $errors[] = "Row {$line}: Department '{$deptCode}' not found.";
                continue;
            }

            DB::transaction(function () use ($firstName, $middleName, $lastName, $email, $phone, $dept) {
                $user = new User;
                $user->first_name   = $firstName;
                $user->middle_name  = $middleName ?: null;
                $user->last_name    = $lastName;
                $user->email        = $email;
                $user->phone        = $phone ?: null;
                $user->password     = null;
                $user->role         = 'program_chair';
                $user->status       = 'active';
                $user->department_id = $dept->id;
                $user->save();
            });

            $imported++;
        }

        return response()->json([
            'message' => "Import complete.",
            'data' => [
                'imported' => $imported,
                'skipped'  => $skipped,
                'errors'   => $errors,
            ],
        ], $imported > 0 ? 200 : 422);
    }

    private function parseCsv($file, array $expectedHeaders): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        if (! $handle) {
            return ['error' => 'Could not open CSV file.'];
        }

        $rawHeader = fgetcsv($handle);
        if (! $rawHeader) {
            fclose($handle);
            return ['error' => 'CSV file is empty.'];
        }

        $header = array_map(fn ($h) => strtolower(trim($h)), $rawHeader);

        foreach ($expectedHeaders as $expected) {
            if (! in_array($expected, $header, true)) {
                fclose($handle);
                return ['error' => "Missing required column: {$expected}. Expected: " . implode(', ', $expectedHeaders)];
            }
        }

        $rows = [];
        $line = 1;

        while (($data = fgetcsv($handle)) !== false) {
            $line++;
            if (empty(array_filter($data))) {
                continue;
            }
            $combined = [];
            foreach ($header as $i => $col) {
                $combined[$col] = $data[$i] ?? '';
            }
            $rows[$line] = $combined;
        }

        fclose($handle);

        return $rows;
    }
}
