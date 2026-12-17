<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ImportController extends Controller
{
    private const YEAR_LEVELS = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
    private const SEMESTERS   = ['1st Semester', '2nd Semester', 'Summer'];

    public function importSubjects(Request $request): JsonResponse
    {
        $chair = $request->user();

        abort_unless(
            $chair instanceof User
                && $chair->role === 'program_chair'
                && $chair->status === 'active'
                && $chair->department_id !== null,
            403
        );

        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        $rows = $this->parseCsv($request->file('file'), [
            'subject_code', 'subject_name', 'year_level', 'section',
            'units', 'semester', 'school_year', 'description',
        ]);

        if (isset($rows['error'])) {
            return response()->json(['message' => $rows['error']], 422);
        }

        $settings = DB::table('settings')
            ->whereIn('setting_key', ['default_school_year', 'default_semester'])
            ->pluck('setting_value', 'setting_key');

        $defaultSchoolYear = $settings['default_school_year'] ?? null;
        $defaultSemester   = $settings['default_semester'] ?? null;

        $imported = 0;
        $skipped  = 0;
        $errors   = [];

        foreach ($rows as $line => $row) {
            $subjectCode = strtoupper(trim($row['subject_code'] ?? ''));
            $subjectName = trim($row['subject_name'] ?? '');
            $yearLevel   = trim($row['year_level'] ?? '');
            $section     = strtoupper(trim($row['section'] ?? ''));
            $units       = (int) trim($row['units'] ?? 0);
            $semester    = trim($row['semester'] ?? '') ?: $defaultSemester;
            $schoolYear  = trim($row['school_year'] ?? '') ?: $defaultSchoolYear;
            $description = trim($row['description'] ?? '');

            $v = Validator::make(compact('subjectCode', 'subjectName', 'yearLevel', 'section', 'units', 'semester', 'schoolYear'), [
                'subjectCode' => ['required', 'regex:/^[A-Z0-9\-]{2,20}$/'],
                'subjectName' => ['required', 'string', 'min:3'],
                'yearLevel'   => ['required', 'in:' . implode(',', self::YEAR_LEVELS)],
                'section'     => ['required', 'regex:/^[A-Z]$/'],
                'units'       => ['required', 'integer', 'min:1', 'max:6'],
                'semester'    => ['required', 'in:' . implode(',', self::SEMESTERS)],
                'schoolYear'  => ['required', 'regex:/^\d{4}-\d{4}$/'],
            ]);

            if ($v->fails()) {
                $errors[] = "Row {$line}: " . implode(', ', $v->errors()->all());
                continue;
            }

            $configured = DepartmentSection::query()
                ->where('department_id', $chair->department_id)
                ->where('year_level', $yearLevel)
                ->value('sections');

            $available = is_string($configured) ? explode(',', $configured) : [];
            if (! in_array($section, $available, true)) {
                $errors[] = "Row {$line}: Section '{$section}' not configured for {$yearLevel}.";
                continue;
            }

            $duplicate = Subject::query()
                ->where('subject_code', $subjectCode)
                ->where('department_id', $chair->department_id)
                ->where('year_level', $yearLevel)
                ->where('section', $section)
                ->where('semester', $semester)
                ->where('school_year', $schoolYear)
                ->exists();

            if ($duplicate) {
                $skipped++;
                continue;
            }

            Subject::create([
                'subject_code'  => $subjectCode,
                'subject_name'  => $subjectName,
                'department_id' => $chair->department_id,
                'year_level'    => $yearLevel,
                'section'       => $section,
                'semester'      => $semester,
                'school_year'   => $schoolYear,
                'units'         => $units,
                'description'   => $description ?: null,
                'instructor_id' => null,
            ]);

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

        $required = ['subject_code', 'subject_name', 'year_level', 'section', 'units'];
        foreach ($required as $col) {
            if (! in_array($col, $header, true)) {
                fclose($handle);
                return ['error' => "Missing required column: {$col}. Expected: " . implode(', ', $expectedHeaders)];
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
