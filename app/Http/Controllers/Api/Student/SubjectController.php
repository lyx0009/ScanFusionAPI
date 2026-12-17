<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubjectController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $request->user();

        $subjects = Subject::query()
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
            ->with([
                'department:id,department_code,department_name',
                'instructor:id,first_name,middle_name,last_name,email',
            ])
            ->withCount([
                'syllabus as topic_count',
                'syllabus as unlocked_topic_count' => function ($query) {
                    $query->where('is_locked', false);
                },
            ])
            ->orderBy('subject_name')
            ->get();

        $subjectIds = $subjects->modelKeys();
        $completedBySubject = DB::table('student_progress as sp')
            ->join('syllabus as s', 'sp.topic_id', '=', 's.id')
            ->where('sp.student_id', $student->id)
            ->where('sp.status', 'completed')
            ->whereIn('s.subject_id', $subjectIds)
            ->groupBy('s.subject_id')
            ->selectRaw('s.subject_id, COUNT(*) as completed_count')
            ->pluck('completed_count', 'subject_id');

        $data = $subjects->map(function (Subject $subject) use ($completedBySubject): array {
            $instructor = $subject->instructor;
            $completed = (int) ($completedBySubject[$subject->id] ?? 0);

            return [
                'id' => $subject->id,
                'subject_code' => $subject->subject_code,
                'subject_name' => $subject->subject_name,
                'semester' => $subject->semester,
                'units' => $subject->units,
                'school_year' => $subject->school_year,
                'department' => $subject->department,
                'instructor' => $instructor === null ? null : [
                    'id' => $instructor->id,
                    'name' => $this->formatName($instructor),
                    'email' => $instructor->email,
                ],
                'topic_count' => $subject->topic_count,
                'unlocked_topic_count' => $subject->unlocked_topic_count,
                'completed_count' => $completed,
            ];
        });

        return response()->json(['data' => $data]);
    }

    public function show(Request $request, Subject $subject): JsonResponse
    {
        $student = $request->user();
        $this->ensureEnrolled($student, $subject);

        $topics = DB::table('syllabus as s')
            ->leftJoin('qr_codes as q', 's.id', '=', 'q.topic_id')
            ->leftJoin('student_progress as sp', function ($join) use ($student) {
                $join->on('s.id', '=', 'sp.topic_id')
                    ->where('sp.student_id', '=', $student->id);
            })
            ->where('s.subject_id', $subject->id)
            ->where('s.is_locked', false)
            ->orderBy('s.week_number')
            ->orderBy('s.id')
            ->get([
                's.id',
                's.week_number',
                's.week_label',
                's.topic_title',
                's.is_locked',
                'q.token',
                'sp.status as progress_status',
                'sp.score',
                DB::raw('(SELECT COUNT(*) FROM materials WHERE topic_id = s.id) as material_count'),
            ]);

        $grouped = [];
        foreach ($topics as $topic) {
            $grouped[$topic->week_number][] = $topic;
        }

        $totalTopics = $topics->count();
        $completedCount = $topics
            ->where('progress_status', 'completed')
            ->count();

        return response()->json([
            'data' => array_merge(
                $subject->load([
                    'department:id,department_code,department_name',
                    'instructor:id,first_name,middle_name,last_name,email',
                ])->toArray(),
                [
                    'topics_by_week' => $grouped,
                    'total_topics' => $totalTopics,
                    'completed_count' => $completedCount,
                    'progress' => $totalTopics > 0
                        ? (int) round(($completedCount / $totalTopics) * 100)
                        : 0,
                ],
            ),
        ]);
    }

    private function ensureEnrolled(User $student, Subject $subject): void
    {
        $blocked = DB::table('blocked_enrollments')
            ->where('student_id', $student->id)
            ->where('subject_id', $subject->id)
            ->exists();

        $matches = (int) $subject->department_id === (int) $student->department_id
            && $subject->year_level === $student->year_level
            && $subject->section === $student->section
            && $subject->school_year === $student->school_year;

        abort_unless($matches && ! $blocked, 404);
    }

    private function formatName(User $user): string
    {
        return trim(implode(' ', array_filter([
            $user->first_name,
            $user->middle_name,
            $user->last_name,
        ])));
    }
}
