<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $request->user();

        $totalViewed = DB::table('student_progress')
            ->where('student_id', $student->id)
            ->count();

        $totalCompleted = DB::table('student_progress')
            ->where('student_id', $student->id)
            ->where('status', 'completed')
            ->count();

        $avgScore = DB::table('student_progress')
            ->where('student_id', $student->id)
            ->whereNotNull('score')
            ->avg('score');

        $enrolledSubjects = $this->enrolledSubjectsQuery($student)->count();

        $lastTopic = DB::table('student_progress as sp')
            ->join('syllabus as s', 'sp.topic_id', '=', 's.id')
            ->join('subjects as sub', 's.subject_id', '=', 'sub.id')
            ->leftJoin('qr_codes as q', 's.id', '=', 'q.topic_id')
            ->leftJoin('blocked_enrollments as be', function ($join) use ($student) {
                $join->on('be.subject_id', '=', 'sub.id')
                    ->where('be.student_id', '=', $student->id);
            })
            ->where('sp.student_id', $student->id)
            ->whereNull('be.id')
            ->orderByDesc('sp.updated_at')
            ->first([
                'sp.*',
                's.topic_title',
                's.week_number',
                'sub.id as subject_id',
                'sub.subject_name as subject_title',
                'q.token',
            ]);

        $nextTopic = null;
        if ($lastTopic !== null) {
            $nextTopic = DB::table('syllabus as s')
                ->leftJoin('qr_codes as q', 's.id', '=', 'q.topic_id')
                ->leftJoin('student_progress as sp', function ($join) use ($student) {
                    $join->on('s.id', '=', 'sp.topic_id')
                        ->where('sp.student_id', '=', $student->id);
                })
                ->where('s.subject_id', $lastTopic->subject_id ?? 0)
                ->where('s.week_number', '>=', $lastTopic->week_number ?? 0)
                ->whereNull('sp.id')
                ->orderBy('s.week_number')
                ->orderBy('s.id')
                ->first([
                    's.*',
                    'q.token',
                ]);
        }

        $reviewSuggestion = DB::table('student_progress as sp')
            ->join('syllabus as s', 'sp.topic_id', '=', 's.id')
            ->leftJoin('qr_codes as q', 's.id', '=', 'q.topic_id')
            ->leftJoin('blocked_enrollments as be', function ($join) use ($student) {
                $join->on('be.subject_id', '=', 's.subject_id')
                    ->where('be.student_id', '=', $student->id);
            })
            ->where('sp.student_id', $student->id)
            ->whereNotNull('sp.score')
            ->where('sp.score', '<', 60)
            ->whereNull('be.id')
            ->orderBy('sp.score')
            ->first(['sp.*', 's.topic_title', 's.subject_id', 'q.token']);

        $recentActivity = DB::table('student_progress as sp')
            ->join('syllabus as s', 'sp.topic_id', '=', 's.id')
            ->join('subjects as sub', 's.subject_id', '=', 'sub.id')
            ->leftJoin('blocked_enrollments as be', function ($join) use ($student) {
                $join->on('be.subject_id', '=', 'sub.id')
                    ->where('be.student_id', '=', $student->id);
            })
            ->where('sp.student_id', $student->id)
            ->whereNull('be.id')
            ->orderByDesc('sp.updated_at')
            ->limit(5)
            ->get([
                'sp.*',
                's.topic_title',
                'sub.subject_name',
                'sp.updated_at',
            ]);

        return response()->json([
            'data' => [
                'stats' => [
                    'total_viewed' => $totalViewed,
                    'total_completed' => $totalCompleted,
                    'avg_score' => round((float) ($avgScore ?? 0)),
                    'enrolled_subjects' => $enrolledSubjects,
                ],
                'last_topic' => $lastTopic,
                'next_topic' => $nextTopic,
                'review_suggestion' => $reviewSuggestion,
                'recent_activity' => $recentActivity,
            ],
        ]);
    }

    /**
     * Subjects the student is auto-enrolled in based on matching profile and
     * excluding any subject the program chair has blocked.
     */
    private function enrolledSubjectsQuery(User $student): Builder
    {
        return Subject::query()
            ->where('department_id', $student->department_id)
            ->where('year_level', $student->year_level)
            ->where('section', $student->section)
            ->where('school_year', $student->school_year)
            ->whereNotExists(function ($query) use ($student) {
                $query->select(DB::raw(1))
                    ->from('blocked_enrollments')
                    ->whereColumn('blocked_enrollments.subject_id', 'subjects.id')
                    ->where('blocked_enrollments.student_id', $student->id);
            });
    }
}
