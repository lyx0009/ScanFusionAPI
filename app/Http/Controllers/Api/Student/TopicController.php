<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TopicController extends Controller
{
    /**
     * Resolve a scanned QR token to its topic and record the view.
     */
    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:64'],
        ]);

        $qr = DB::table('qr_codes')
            ->where('token', $validated['token'])
            ->first(['topic_id']);

        if ($qr === null) {
            return response()->json([
                'message' => 'Invalid QR code. This code is not registered in the system.',
            ], 404);
        }

        return $this->showTopic($request->user(), (int) $qr->topic_id, 'qr');
    }

    public function show(Request $request, int $topicId): JsonResponse
    {
        return $this->showTopic($request->user(), $topicId, 'view');
    }

    /**
     * Stream a topic material to the student, enforcing the same access
     * rules as viewing the topic (unlocked + enrolled + not blocked).
     */
    public function downloadMaterial(
        Request $request,
        int $topicId,
        int $materialId,
    ) {
        $student = $request->user();

        $topic = $this->resolveAccessibleTopic($student, $topicId);
        if ($topic === null) {
            return response()->json([
                'message' => 'Topic is locked or not available to your account.',
            ], 403);
        }

        $material = DB::table('materials')
            ->where('id', $materialId)
            ->where('topic_id', $topicId)
            ->first();

        if ($material === null) {
            return response()->json(['message' => 'Material not found.'], 404);
        }

        $disk = Storage::disk(config('filesystems.uploads_disk'));
        abort_unless(
            $material->file_path !== null && $disk->exists($material->file_path),
            404,
            'The material file is not available.',
        );

        return $disk->download(
            $material->file_path,
            $material->original_name ?? basename($material->file_path),
        );
    }

    /**
     * @return object|null The topic row when accessible, otherwise null.
     */
    private function resolveAccessibleTopic(User $student, int $topicId): ?object
    {
        $topic = DB::table('syllabus as s')
            ->join('subjects as sub', 's.subject_id', '=', 'sub.id')
            ->where('s.id', $topicId)
            ->first([
                's.id',
                's.subject_id',
                's.is_locked',
                'sub.department_id',
                'sub.year_level',
                'sub.section',
                'sub.school_year',
            ]);

        if ($topic === null || (bool) $topic->is_locked) {
            return null;
        }

        if (! $this->isEnrolled($student, $topic)) {
            return null;
        }

        return $topic;
    }

    private function showTopic(User $student, int $topicId, string $action): JsonResponse
    {
        $topic = DB::table('syllabus as s')
            ->join('subjects as sub', 's.subject_id', '=', 'sub.id')
            ->leftJoin('qr_codes as q', 's.id', '=', 'q.topic_id')
            ->leftJoin('users as instructor', 'sub.instructor_id', '=', 'instructor.id')
            ->where('s.id', $topicId)
            ->first([
                's.*',
                'sub.subject_name',
                'sub.subject_code',
                'sub.id as subject_id',
                'sub.department_id',
                'sub.year_level',
                'sub.section',
                'sub.school_year',
                'q.token',
                'q.qr_path',
                'instructor.first_name as instructor_first_name',
                'instructor.middle_name as instructor_middle_name',
                'instructor.last_name as instructor_last_name',
            ]);

        if ($topic === null) {
            return response()->json(['message' => 'Topic not found.'], 404);
        }

        if ((bool) $topic->is_locked) {
            return response()->json([
                'message' => 'Topic locked. Your instructor has not yet unlocked this topic.',
            ], 403);
        }

        $enrolled = $this->isEnrolled($student, $topic);
        if (! $enrolled) {
            return response()->json([
                'message' => 'Access denied. You are not enrolled in the subject this topic belongs to.',
            ], 403);
        }

        $existing = DB::table('student_progress')
            ->where('student_id', $student->id)
            ->where('topic_id', $topicId)
            ->first();

        if ($existing === null) {
            DB::table('student_progress')->insert([
                'student_id' => $student->id,
                'topic_id' => $topicId,
                'status' => 'viewed',
            ]);
        }

        $label = $action === 'qr' ? 'QR Scan' : 'Viewed';
        DB::table('activity_logs')->insert([
            'student_id' => $student->id,
            'action' => $label.': '.$topic->topic_title,
            'topic_id' => $topicId,
        ]);

        $materials = DB::table('materials')
            ->where('topic_id', $topicId)
            ->orderBy('type')
            ->get();

        $progress = DB::table('student_progress')
            ->where('student_id', $student->id)
            ->where('topic_id', $topicId)
            ->first();

        return response()->json([
            'data' => [
                'id' => $topic->id,
                'subject_id' => $topic->subject_id,
                'subject_code' => $topic->subject_code,
                'subject_name' => $topic->subject_name,
                'week_number' => $topic->week_number,
                'week_label' => $topic->week_label,
                'topic_title' => $topic->topic_title,
                'summary' => $topic->summary,
                'instructor_summary' => $topic->instructor_summary,
                'objectives' => $topic->objectives,
                'study_instructions' => $topic->study_instructions,
                'key_concepts' => $topic->key_concepts,
                'is_locked' => (bool) $topic->is_locked,
                'token' => $topic->token,
                'qr_path' => $topic->qr_path,
                'instructor_name' => trim(implode(' ', array_filter([
                    $topic->instructor_first_name,
                    $topic->instructor_middle_name,
                    $topic->instructor_last_name,
                ]))),
                'materials' => $materials,
                'progress' => $progress === null ? null : [
                    'status' => $progress->status,
                    'score' => $progress->score,
                ],
            ],
        ]);
    }

    private function isEnrolled(User $student, object $topic): bool
    {
        $matches = (int) $topic->department_id === (int) $student->department_id
            && $topic->year_level === $student->year_level
            && $topic->section === $student->section
            && $topic->school_year === $student->school_year;

        if (! $matches) {
            return false;
        }

        $blocked = DB::table('blocked_enrollments')
            ->where('student_id', $student->id)
            ->where('subject_id', $topic->subject_id)
            ->exists();

        return ! $blocked;
    }
}
