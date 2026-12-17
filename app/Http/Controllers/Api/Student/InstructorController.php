<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InstructorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $request->user();

        $subjects = Subject::query()
            ->where('department_id', $student->department_id)
            ->where('year_level', $student->year_level)
            ->where('section', $student->section)
            ->where('school_year', $student->school_year)
            ->whereNotNull('instructor_id')
            ->whereHas('instructor', function ($query) {
                $query->where('role', 'instructor');
            })
            ->whereNotExists(function ($query) use ($student) {
                $query->select(DB::raw(1))
                    ->from('blocked_enrollments')
                    ->whereColumn('blocked_enrollments.subject_id', 'subjects.id')
                    ->where('blocked_enrollments.student_id', $student->id);
            })
            ->with([
                'instructor:id,first_name,middle_name,last_name,email,phone',
                'department:id,department_code,department_name',
            ])
            ->withCount([
                'syllabus as topic_count',
                'syllabus as unlocked_topic_count' => function ($query) {
                    $query->where('is_locked', false);
                },
            ])
            ->orderBy('subject_name')
            ->get();

        $completedBySubject = DB::table('student_progress as sp')
            ->join('syllabus as s', 'sp.topic_id', '=', 's.id')
            ->where('sp.student_id', $student->id)
            ->where('sp.status', 'completed')
            ->whereIn('s.subject_id', $subjects->modelKeys())
            ->groupBy('s.subject_id')
            ->selectRaw('s.subject_id, COUNT(*) as completed_count')
            ->pluck('completed_count', 'subject_id');

        $instructors = [];

        foreach ($subjects as $subject) {
            $instructor = $subject->instructor;
            $id = $instructor->id;

            if (! isset($instructors[$id])) {
                $instructors[$id] = [
                    'id' => $id,
                    'name' => $this->formatName($instructor),
                    'email' => $instructor->email,
                    'phone' => $instructor->phone,
                    'subjects' => [],
                ];
            }

            $instructors[$id]['subjects'][] = [
                'id' => $subject->id,
                'subject_code' => $subject->subject_code,
                'subject_name' => $subject->subject_name,
                'semester' => $subject->semester,
                'school_year' => $subject->school_year,
                'department_name' => $subject->department?->department_name,
                'topic_count' => $subject->topic_count,
                'unlocked_topic_count' => $subject->unlocked_topic_count,
                'completed_count' => (int) ($completedBySubject[$subject->id] ?? 0),
            ];
        }

        return response()->json([
            'data' => array_values($instructors),
        ]);
    }

    private function formatName(object $instructor): string
    {
        return trim(implode(' ', array_filter([
            $instructor->first_name,
            $instructor->middle_name,
            $instructor->last_name,
        ])));
    }
}
