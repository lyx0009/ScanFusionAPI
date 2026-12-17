<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\QuizAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class QuizController extends Controller
{
    private const MIN_QUESTIONS_FOR_COMPLETION = 10;

    private const PASSING_SCORE = 60;

    public function __construct(private readonly QuizAiService $quizAi) {}

    public function generate(Request $request): JsonResponse
    {
        $student = $request->user();

        $validated = $request->validate([
            'topic_id' => ['required', 'integer', 'exists:syllabus,id'],
            'type' => ['sometimes', Rule::in(['mcq', 'truefalse', 'identification'])],
            'difficulty' => ['sometimes', Rule::in(['easy', 'medium', 'hard'])],
            'count' => ['sometimes', 'integer', 'min:3', 'max:20'],
        ]);

        $topicId = (int) $validated['topic_id'];
        $topic = $this->resolveAccessibleTopic($student, $topicId);
        if ($topic === null) {
            return response()->json([
                'message' => 'Topic is locked or not available to your account.',
            ], 403);
        }

        $type = $validated['type'] ?? 'mcq';
        $difficulty = $validated['difficulty'] ?? 'medium';
        $count = (int) ($validated['count'] ?? 5);

        $materialText = $this->materialText($topicId, $topic);
        if ($materialText === '') {
            return response()->json([
                'message' => 'No learning materials found for this topic. Ask your instructor to upload materials first.',
            ], 422);
        }

        $questions = $this->quizAi->generate(
            $materialText,
            $topic->topic_title,
            $type,
            $difficulty,
            $count,
        );

        if ($questions === null || $questions === []) {
            return response()->json([
                'message' => 'AI quiz generation failed. Please try again in a moment.',
            ], 502);
        }

        $saved = [];
        $questions = array_slice($questions, 0, $count);
        DB::transaction(function () use ($questions, $student, $topicId, $type, $difficulty, &$saved): void {
            foreach ($questions as $question) {
                $id = DB::table('quizzes')->insertGetId([
                    'student_id' => $student->id,
                    'topic_id' => $topicId,
                    'question' => trim((string) $question['question']),
                    'type' => $type,
                    'choice_a' => trim((string) ($question['choice_a'] ?? '')),
                    'choice_b' => trim((string) ($question['choice_b'] ?? '')),
                    'choice_c' => trim((string) ($question['choice_c'] ?? '')),
                    'choice_d' => trim((string) ($question['choice_d'] ?? '')),
                    'correct_answer' => trim((string) ($question['correct_answer'] ?? '')),
                    'explanation' => trim((string) ($question['explanation'] ?? '')),
                    'difficulty' => $difficulty,
                ]);

                $saved[] = [
                    'id' => $id,
                    'question' => trim((string) $question['question']),
                    'type' => $type,
                    'choice_a' => trim((string) ($question['choice_a'] ?? '')),
                    'choice_b' => trim((string) ($question['choice_b'] ?? '')),
                    'choice_c' => trim((string) ($question['choice_c'] ?? '')),
                    'choice_d' => trim((string) ($question['choice_d'] ?? '')),
                ];
            }
        });

        return response()->json([
            'data' => [
                'topic_id' => $topicId,
                'type' => $type,
                'difficulty' => $difficulty,
                'questions' => $saved,
            ],
        ], 201);
    }

    public function submit(Request $request): JsonResponse
    {
        $student = $request->user();

        $validated = $request->validate([
            'topic_id' => ['required', 'integer', 'exists:syllabus,id'],
            'answers' => ['required', 'array', 'min:1'],
            'answers.*' => ['nullable', 'string', 'max:255'],
            'difficulty' => ['sometimes', Rule::in(['easy', 'medium', 'hard'])],
            'type' => ['sometimes', Rule::in(['mcq', 'truefalse', 'identification'])],
        ]);

        $topicId = (int) $validated['topic_id'];
        $topic = $this->resolveAccessibleTopic($student, $topicId);
        if ($topic === null) {
            return response()->json([
                'message' => 'Topic is locked or not available to your account.',
            ], 403);
        }

        $answerMap = $validated['answers'];
        $quizIds = array_map('intval', array_keys($answerMap));
        $quizzes = DB::table('quizzes')
            ->whereIn('id', $quizIds)
            ->where('topic_id', $topicId)
            ->where('student_id', $student->id)
            ->get()
            ->keyBy('id');

        if ($quizzes->isEmpty()) {
            return response()->json([
                'message' => 'No valid quiz questions were submitted.',
            ], 422);
        }

        $correct = 0;
        $feedback = [];
        $answersToStore = [];

        foreach ($quizzes as $quizId => $quiz) {
            $studentAnswer = trim((string) ($answerMap[$quizId] ?? $answerMap[(string) $quizId] ?? ''));
            $isCorrect = mb_strtolower($studentAnswer) === mb_strtolower((string) $quiz->correct_answer);

            if ($isCorrect) {
                $correct++;
            }

            $answersToStore[] = [
                'quiz_id' => $quizId,
                'student_answer' => $studentAnswer,
                'is_correct' => $isCorrect,
            ];

            $feedback[] = [
                'quiz_id' => $quizId,
                'question' => $quiz->question,
                'type' => $quiz->type,
                'student_answer' => $studentAnswer,
                'correct_answer' => $quiz->correct_answer,
                'is_correct' => $isCorrect,
                'explanation' => $quiz->explanation,
                'choice_a' => $quiz->choice_a,
                'choice_b' => $quiz->choice_b,
                'choice_c' => $quiz->choice_c,
                'choice_d' => $quiz->choice_d,
            ];
        }

        $total = $quizzes->count();
        $score = $total > 0 ? (int) round(($correct / $total) * 100) : 0;
        $type = $validated['type'] ?? $quizzes->first()->type;
        $difficulty = $validated['difficulty'] ?? $quizzes->first()->difficulty;

        $shouldMarkComplete = $score >= self::PASSING_SCORE
            && $total >= self::MIN_QUESTIONS_FOR_COMPLETION;

        $attemptId = DB::transaction(function () use (
            $student,
            $topicId,
            $total,
            $difficulty,
            $type,
            $score,
            $answersToStore,
            $shouldMarkComplete,
        ): int {
            $attemptId = DB::table('quiz_attempts')->insertGetId([
                'student_id' => $student->id,
                'topic_id' => $topicId,
                'score' => $score,
                'total' => $total,
                'difficulty' => $difficulty,
                'type' => $type,
            ]);

            foreach ($answersToStore as $answer) {
                DB::table('quiz_answers')->insert([
                    'attempt_id' => $attemptId,
                    'quiz_id' => $answer['quiz_id'],
                    'student_answer' => $answer['student_answer'],
                    'is_correct' => $answer['is_correct'],
                ]);
            }

            $newStatus = $shouldMarkComplete ? 'completed' : 'viewed';
            $existing = DB::table('student_progress')
                ->where('student_id', $student->id)
                ->where('topic_id', $topicId)
                ->first();

            if ($existing === null) {
                DB::table('student_progress')->insert([
                    'student_id' => $student->id,
                    'topic_id' => $topicId,
                    'status' => $newStatus,
                    'score' => $score,
                ]);
            } elseif ($shouldMarkComplete || $existing->status !== 'completed') {
                DB::table('student_progress')
                    ->where('id', $existing->id)
                    ->update([
                        'status' => $newStatus,
                        'score' => $score,
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('student_progress')
                    ->where('id', $existing->id)
                    ->update([
                        'score' => $score,
                        'updated_at' => now(),
                    ]);
            }

            DB::table('activity_logs')->insert([
                'student_id' => $student->id,
                'action' => 'Quiz attempt ('.$type.', '.$difficulty.'): '.$score.'%',
                'topic_id' => $topicId,
            ]);

            return $attemptId;
        });

        return response()->json([
            'data' => [
                'attempt_id' => $attemptId,
                'score' => $score,
                'correct' => $correct,
                'total' => $total,
                'type' => $type,
                'difficulty' => $difficulty,
                'completed' => $shouldMarkComplete,
                'feedback' => $feedback,
            ],
        ]);
    }

    public function attempts(Request $request): JsonResponse
    {
        $student = $request->user();

        $validated = $request->validate([
            'topic_id' => ['required', 'integer', 'exists:syllabus,id'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);

        $topicId = (int) $validated['topic_id'];
        $topic = $this->resolveAccessibleTopic($student, $topicId);
        if ($topic === null) {
            return response()->json([
                'message' => 'Topic is locked or not available to your account.',
            ], 403);
        }

        $attempts = DB::table('quiz_attempts')
            ->where('student_id', $student->id)
            ->where('topic_id', $topicId)
            ->orderByDesc('created_at')
            ->limit((int) ($validated['limit'] ?? 5))
            ->get();

        return response()->json(['data' => $attempts]);
    }

    private function resolveAccessibleTopic(User $student, int $topicId): ?object
    {
        $topic = DB::table('syllabus as s')
            ->join('subjects as sub', 's.subject_id', '=', 'sub.id')
            ->where('s.id', $topicId)
            ->first([
                's.*',
                'sub.department_id',
                'sub.year_level',
                'sub.section',
                'sub.school_year',
            ]);

        if ($topic === null || (bool) $topic->is_locked) {
            return null;
        }

        $matches = (int) $topic->department_id === (int) $student->department_id
            && $topic->year_level === $student->year_level
            && $topic->section === $student->section
            && $topic->school_year === $student->school_year;

        if (! $matches) {
            return null;
        }

        $blocked = DB::table('blocked_enrollments')
            ->where('student_id', $student->id)
            ->where('subject_id', $topic->subject_id)
            ->exists();

        return $blocked ? null : $topic;
    }

    private function materialText(int $topicId, object $topic): string
    {
        $text = '';

        $materials = DB::table('materials')->where('topic_id', $topicId)->get();
        foreach ($materials as $material) {
            if (is_string($material->label) && $material->label !== '') {
                $text .= $material->label."\n";
            }
            if (is_string($material->text_content) && $material->text_content !== '') {
                $text .= $material->text_content."\n";
            }
        }

        if (is_string($topic->summary) && $topic->summary !== '') {
            $text .= $topic->summary."\n";
        }
        if (is_string($topic->objectives) && $topic->objectives !== '') {
            $text .= $topic->objectives."\n";
        }
        if (is_string($topic->key_concepts) && $topic->key_concepts !== '') {
            $text .= $topic->key_concepts."\n";
        }

        return mb_substr(trim($text), 0, 6000);
    }
}
