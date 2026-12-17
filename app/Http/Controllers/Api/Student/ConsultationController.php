<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConsultationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $request->user();

        $instructors = DB::table('users as u')
            ->join('subjects as s', 's.instructor_id', '=', 'u.id')
            ->where('u.role', 'instructor')
            ->where('s.department_id', $student->department_id)
            ->where('s.year_level', $student->year_level)
            ->where('s.section', $student->section)
            ->where('s.school_year', $student->school_year)
            ->whereNotExists(function ($query) use ($student) {
                $query->select(DB::raw(1))
                    ->from('blocked_enrollments')
                    ->whereColumn('blocked_enrollments.subject_id', 's.id')
                    ->where('blocked_enrollments.student_id', $student->id);
            })
            ->distinct()
            ->orderBy('u.last_name')
            ->orderBy('u.first_name')
            ->get([
                'u.id',
                'u.first_name',
                'u.middle_name',
                'u.last_name',
            ])
            ->map(fn ($row): array => [
                'id' => $row->id,
                'name' => trim(implode(' ', array_filter([
                    $row->first_name,
                    $row->middle_name,
                    $row->last_name,
                ]))),
            ])
            ->values();

        return response()->json(['data' => $instructors]);
    }

    public function slots(Request $request, int $instructorId): JsonResponse
    {
        $student = $request->user();
        $instructor = User::query()
            ->where('id', $instructorId)
            ->where('role', 'instructor')
            ->first();

        abort_unless($instructor !== null, 404);

        $this->ensureInstructorTeachesStudent($student, $instructorId);

        $slots = DB::table('availability as a')
            ->leftJoin('subjects as s', 'a.subject_id', '=', 's.id')
            ->leftJoin('departments as d', 's.department_id', '=', 'd.id')
            ->where('a.instructor_id', $instructorId)
            ->where('a.date', '>=', now()->toDateString())
            ->where(function ($query) use ($student) {
                $query->where('a.is_for_all', true)
                    ->orWhere(function ($q) use ($student) {
                        $q->whereNotNull('a.subject_id')
                            ->where('s.department_id', $student->department_id)
                            ->where('s.year_level', $student->year_level)
                            ->where('s.section', $student->section)
                            ->where('s.school_year', $student->school_year);
                    })
                    ->orWhere(function ($q) use ($student) {
                        $q->whereNull('a.subject_id')
                            ->where('a.department_id', $student->department_id)
                            ->where(function ($target) use ($student): void {
                                $target->whereNull('a.year_level')
                                    ->orWhere('a.year_level', $student->year_level);
                            })
                            ->where(function ($target) use ($student): void {
                                $target->whereNull('a.section')
                                    ->orWhere('a.section', $student->section);
                            });
                    });
            })
            ->orderBy('a.date')
            ->orderBy('a.start_time')
            ->get([
                'a.*',
                's.subject_code',
                's.subject_name',
                's.year_level as subj_year',
                's.section as subj_section',
                'd.department_code',
            ]);

        $validated = $request->validate([
            'month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
        ]);

        $month = $validated['month'] ?? (int) now()->format('n');
        $year = $validated['year'] ?? (int) now()->format('Y');

        $calendar = $slots
            ->filter(function ($slot) use ($month, $year): bool {
                return (int) date('n', strtotime($slot->date)) === $month
                    && (int) date('Y', strtotime($slot->date)) === $year;
            })
            ->groupBy('date')
            ->map(fn ($group, $date): array => [
                'date' => $date,
                'slot_count' => $group->count(),
            ])
            ->values();

        return response()->json([
            'data' => [
                'instructor' => [
                    'id' => $instructor->id,
                    'name' => trim(implode(' ', array_filter([
                        $instructor->first_name,
                        $instructor->middle_name,
                        $instructor->last_name,
                    ]))),
                ],
                'slots' => $slots,
                'calendar' => $calendar,
                'month' => $month,
                'year' => $year,
            ],
        ]);
    }

    private function ensureInstructorTeachesStudent(User $student, int $instructorId): void
    {
        $teaches = Subject::query()
            ->where('instructor_id', $instructorId)
            ->where('department_id', $student->department_id)
            ->where('year_level', $student->year_level)
            ->where('section', $student->section)
            ->where('school_year', $student->school_year)
            ->whereNotExists(function ($query) use ($student) {
                $query->select(DB::raw(1))
                    ->from('blocked_enrollments')
                    ->whereColumn('blocked_enrollments.subject_id', 'subjects.id')
                    ->where('blocked_enrollments.student_id', $student->id);
            })
            ->exists();

        abort_unless($teaches, 404);
    }
}
