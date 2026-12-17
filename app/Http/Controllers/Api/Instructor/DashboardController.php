<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $instructor = $request->user();

        $totalSubjects = DB::table('subjects')
            ->where('instructor_id', $instructor->id)
            ->count();

        $totalTopics = DB::table('syllabus')
            ->join('subjects', 'syllabus.subject_id', '=', 'subjects.id')
            ->where('subjects.instructor_id', $instructor->id)
            ->count();

        $totalMaterials = DB::table('materials')
            ->join('syllabus', 'materials.topic_id', '=', 'syllabus.id')
            ->join('subjects', 'syllabus.subject_id', '=', 'subjects.id')
            ->where('subjects.instructor_id', $instructor->id)
            ->count();

        $upcomingSlots = DB::table('availability')
            ->where('instructor_id', $instructor->id)
            ->where('date', '>=', now()->toDateString())
            ->orderBy('date')
            ->orderBy('start_time')
            ->limit(5)
            ->get();

        $recentActivity = DB::table('student_progress')
            ->join('syllabus', 'student_progress.topic_id', '=', 'syllabus.id')
            ->join('subjects', 'syllabus.subject_id', '=', 'subjects.id')
            ->join('users', 'student_progress.student_id', '=', 'users.id')
            ->where('subjects.instructor_id', $instructor->id)
            ->orderByDesc('student_progress.updated_at')
            ->limit(8)
            ->get([
                'users.first_name',
                'users.last_name',
                'syllabus.topic_title',
                'subjects.subject_name',
                'student_progress.status',
                'student_progress.score',
                'student_progress.updated_at',
            ]);

        return response()->json([
            'data' => [
                'stats' => [
                    'total_subjects' => $totalSubjects,
                    'total_topics' => $totalTopics,
                    'total_materials' => $totalMaterials,
                ],
                'upcoming_availability' => $upcomingSlots,
                'recent_activity' => $recentActivity,
            ],
        ]);
    }
}
