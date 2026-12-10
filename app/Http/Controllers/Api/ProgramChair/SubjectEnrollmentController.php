<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\BlockedEnrollment;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubjectEnrollmentController extends Controller
{
    private const DEFAULT_BLOCK_REASON =
        'Irregular student - manually blocked by program chair';

    public function index(Request $request, User $student): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);

        $subjects = Subject::query()
            ->where('department_id', $chair->department_id)
            ->where('year_level', $student->year_level)
            ->where('section', $student->section)
            ->where('school_year', $student->school_year)
            ->with('instructor:id,first_name,middle_name,last_name')
            ->orderBy('subject_code')
            ->get();

        $blockedBySubject = BlockedEnrollment::query()
            ->where('student_id', $student->id)
            ->whereIn('subject_id', $subjects->modelKeys())
            ->get()
            ->keyBy('subject_id');

        $data = $subjects->map(function (Subject $subject) use (
            $blockedBySubject,
        ): array {
            $block = $blockedBySubject->get($subject->id);
            $instructor = $subject->instructor;
            $instructorName = $instructor === null
                ? null
                : trim(implode(' ', array_filter([
                    $instructor->first_name,
                    $instructor->middle_name,
                    $instructor->last_name,
                ])));

            return [
                'subject_id' => $subject->id,
                'subject_code' => $subject->subject_code,
                'subject_name' => $subject->subject_name,
                'semester' => $subject->semester,
                'school_year' => $subject->school_year,
                'instructor_name' => $instructorName,
                'blocked' => $block !== null,
                'block_reason' => $block?->reason,
                'blocked_at' => $block?->blocked_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'data' => $data,
        ]);
    }

    public function updateAccess(
        Request $request,
        User $student,
        Subject $subject,
    ): JsonResponse {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);
        $this->ensureSubjectMatchesStudent($subject, $student, $chair);

        $validated = $request->validate([
            'blocked' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if ($validated['blocked']) {
            $block = BlockedEnrollment::query()->firstOrNew([
                'student_id' => $student->id,
                'subject_id' => $subject->id,
            ]);

            $block->blocked_by = $chair->id;

            if (array_key_exists('reason', $validated)) {
                $block->reason = $validated['reason'];
            } elseif (! $block->exists) {
                $block->reason = self::DEFAULT_BLOCK_REASON;
            }

            $block->save();

            return response()->json([
                'message' => 'Student access blocked successfully.',
                'data' => [
                    'student_id' => $student->id,
                    'subject_id' => $subject->id,
                    'blocked' => true,
                    'reason' => $block->reason,
                ],
            ]);
        }

        BlockedEnrollment::query()
            ->where('student_id', $student->id)
            ->where('subject_id', $subject->id)
            ->delete();

        return response()->json([
            'message' => 'Student access restored successfully.',
            'data' => [
                'student_id' => $student->id,
                'subject_id' => $subject->id,
                'blocked' => false,
                'reason' => null,
            ],
        ]);
    }

    private function programChair(Request $request): User
    {
        $chair = $request->user();

        abort_unless(
            $chair instanceof User
                && $chair->role === 'program_chair'
                && $chair->status === 'active'
                && $chair->department_id !== null,
            403,
        );

        return $chair;
    }

    private function ensureStudentBelongsToChair(
        User $student,
        User $chair,
    ): void {
        abort_unless(
            $student->role === 'student'
                && (int) $student->department_id === (int) $chair->department_id,
            404,
        );
    }

    private function ensureSubjectMatchesStudent(
        Subject $subject,
        User $student,
        User $chair,
    ): void {
        abort_unless(
            (int) $subject->department_id === (int) $chair->department_id
                && $subject->year_level === $student->year_level
                && $subject->section === $student->section
                && $subject->school_year === $student->school_year,
            404,
        );
    }
}