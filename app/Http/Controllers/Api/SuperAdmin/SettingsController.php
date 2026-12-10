<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SettingsController extends Controller
{
    private const SETTING_KEYS = [
        'default_school_year',
        'default_semester',
    ];

    private const SEMESTERS = [
        '1st Semester',
        '2nd Semester',
        'Summer',
    ];

    public function show(): JsonResponse
    {
        return response()->json([
            'data' => $this->academicSettings(),
        ]);
    }

    public function summary(): JsonResponse
    {
        $studentsBySchoolYear = DB::table('users')
            ->select('school_year')
            ->selectRaw('COUNT(*) as count')
            ->where('role', 'student')
            ->whereNotNull('school_year')
            ->groupBy('school_year')
            ->orderBy('school_year')
            ->get();

        return response()->json([
            'data' => [
                'departments' => DB::table('departments')->count(),
                'program_chairs' => DB::table('users')
                    ->where('role', 'program_chair')
                    ->count(),
                'active_instructors' => DB::table('users')
                    ->where('role', 'instructor')
                    ->where('status', 'active')
                    ->count(),
                'active_students' => DB::table('users')
                    ->where('role', 'student')
                    ->where('status', 'active')
                    ->count(),
                'subjects' => DB::table('subjects')->count(),
                'students_by_school_year' => $studentsBySchoolYear,
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'default_school_year' => [
                'required',
                'string',
                'max:20',
                'regex:/^\d{4}-\d{4}$/',
            ],
            'default_semester' => [
                'required',
                Rule::in(self::SEMESTERS),
            ],
            'confirm_school_year_change' => ['sometimes', 'boolean'],
        ]);

        [$firstYear, $secondYear] = array_map(
            'intval',
            explode('-', $validated['default_school_year']),
        );

        if ($secondYear !== $firstYear + 1) {
            throw ValidationException::withMessages([
                'default_school_year' => [
                    'The second year must be exactly one year after the first.',
                ],
            ]);
        }

        $result = DB::transaction(function () use ($validated): array {
            $currentSettings = $this->academicSettings(lockForUpdate: true);
            $newSchoolYear = $validated['default_school_year'];
            $schoolYearChanged = $currentSettings['default_school_year'] !== $newSchoolYear;

            if (
                $schoolYearChanged
                && ! ($validated['confirm_school_year_change'] ?? false)
            ) {
                throw ValidationException::withMessages([
                    'confirm_school_year_change' => [
                        'Set this field to true to confirm the school-year rollover.',
                    ],
                ]);
            }

            $now = now();
            $deactivatedCount = 0;

            if ($schoolYearChanged) {
                $students = DB::table('users')
                    ->where('role', 'student')
                    ->where('status', 'active')
                    ->whereNotNull('school_year')
                    ->where('school_year', '!=', $newSchoolYear)
                    ->get(['id', 'school_year']);

                $historyRows = $students->map(fn ($student) => [
                    'student_id' => $student->id,
                    'school_year' => $student->school_year,
                    'status' => 'active',
                    'saved_at' => $now,
                ])->all();

                foreach (array_chunk($historyRows, 500) as $historyBatch) {
                    DB::table('student_school_year_history')->upsert(
                        $historyBatch,
                        ['student_id', 'school_year'],
                        ['status', 'saved_at'],
                    );
                }

                $deactivatedCount = DB::table('users')
                    ->where('role', 'student')
                    ->where('status', 'active')
                    ->whereNotNull('school_year')
                    ->where('school_year', '!=', $newSchoolYear)
                    ->update([
                        'status' => 'inactive',
                        'updated_at' => $now,
                    ]);
            }

            DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->update([
                    'setting_value' => $newSchoolYear,
                    'updated_at' => $now,
                ]);

            DB::table('settings')
                ->where('setting_key', 'default_semester')
                ->update([
                    'setting_value' => $validated['default_semester'],
                    'updated_at' => $now,
                ]);

            return [
                'school_year_changed' => $schoolYearChanged,
                'deactivated_students' => $deactivatedCount,
            ];
        });

        return response()->json([
            'data' => $this->academicSettings(),
            'meta' => $result,
        ]);
    }

    private function academicSettings(bool $lockForUpdate = false): array
    {
        $query = DB::table('settings')
            ->whereIn('setting_key', self::SETTING_KEYS);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $settings = $query->pluck('setting_value', 'setting_key')->all();

        foreach (self::SETTING_KEYS as $key) {
            if (! isset($settings[$key]) || ! is_string($settings[$key])) {
                throw new RuntimeException(
                    "Required setting [{$key}] is missing. Verify the settings migration.",
                );
            }
        }

        return [
            'default_school_year' => $settings['default_school_year'],
            'default_semester' => $settings['default_semester'],
        ];
    }
}