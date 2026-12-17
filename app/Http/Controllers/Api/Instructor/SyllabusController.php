<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Services\PdfTextExtractor;
use App\Services\SyllabusParseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyllabusController extends Controller
{
    public function index(Request $request, Subject $subject): JsonResponse
    {
        $this->ensureOwns($request, $subject);

        $topics = DB::table('syllabus')
            ->leftJoin('qr_codes', 'syllabus.id', '=', 'qr_codes.topic_id')
            ->where('syllabus.subject_id', $subject->id)
            ->orderBy('syllabus.week_number')
            ->orderBy('syllabus.id')
            ->get([
                'syllabus.*',
                'qr_codes.token',
                'qr_codes.qr_path',
            ]);

        return response()->json(['data' => $topics]);
    }

    public function store(Request $request, Subject $subject): JsonResponse
    {
        $this->ensureOwns($request, $subject);

        $validated = $request->validate([
            'week_number' => ['required', 'integer', 'min:1', 'max:18'],
            'week_label' => ['sometimes', 'nullable', 'string', 'max:20'],
            'topic_title' => ['required', 'string', 'max:200'],
            'summary' => ['sometimes', 'nullable', 'string'],
            'instructor_summary' => ['sometimes', 'nullable', 'string'],
            'objectives' => ['sometimes', 'nullable', 'string'],
            'study_instructions' => ['sometimes', 'nullable', 'string'],
            'key_concepts' => ['sometimes', 'nullable', 'string'],
        ]);

        $topic = DB::transaction(function () use ($subject, $validated) {
            $topicId = DB::table('syllabus')->insertGetId([
                'subject_id' => $subject->id,
                'week_number' => $validated['week_number'],
                'week_label' => $validated['week_label'] ?? null,
                'topic_title' => $validated['topic_title'],
                'summary' => $validated['summary'] ?? null,
                'instructor_summary' => $validated['instructor_summary'] ?? null,
                'objectives' => $validated['objectives'] ?? null,
                'study_instructions' => $validated['study_instructions'] ?? null,
                'key_concepts' => $validated['key_concepts'] ?? null,
                'is_locked' => true,
            ]);

            DB::table('qr_codes')->insert([
                'topic_id' => $topicId,
                'token' => Str::random(16),
                'qr_path' => null,
            ]);

            return DB::table('syllabus')
                ->leftJoin('qr_codes', 'syllabus.id', '=', 'qr_codes.topic_id')
                ->where('syllabus.id', $topicId)
                ->first(['syllabus.*', 'qr_codes.token', 'qr_codes.qr_path']);
        });

        return response()->json(['data' => $topic], 201);
    }

    public function update(Request $request, Subject $subject, int $topicId): JsonResponse
    {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        $validated = $request->validate([
            'week_number' => ['sometimes', 'required', 'integer', 'min:1', 'max:18'],
            'week_label' => ['sometimes', 'nullable', 'string', 'max:20'],
            'topic_title' => ['sometimes', 'required', 'string', 'max:200'],
            'summary' => ['sometimes', 'nullable', 'string'],
            'instructor_summary' => ['sometimes', 'nullable', 'string'],
            'objectives' => ['sometimes', 'nullable', 'string'],
            'study_instructions' => ['sometimes', 'nullable', 'string'],
            'key_concepts' => ['sometimes', 'nullable', 'string'],
        ]);

        DB::table('syllabus')->where('id', $topicId)->update($validated);

        $topic = DB::table('syllabus')
            ->leftJoin('qr_codes', 'syllabus.id', '=', 'qr_codes.topic_id')
            ->where('syllabus.id', $topicId)
            ->first(['syllabus.*', 'qr_codes.token', 'qr_codes.qr_path']);

        return response()->json(['data' => $topic]);
    }

    public function destroy(Request $request, Subject $subject, int $topicId): JsonResponse
    {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        DB::table('syllabus')->where('id', $topicId)->delete();

        return response()->json(['message' => 'Topic deleted.']);
    }

    public function toggleLock(Request $request, Subject $subject, int $topicId): JsonResponse
    {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        $validated = $request->validate([
            'is_locked' => ['required', 'boolean'],
        ]);

        DB::table('syllabus')->where('id', $topicId)->update(['is_locked' => $validated['is_locked']]);

        return response()->json([
            'data' => ['id' => $topicId, 'is_locked' => $validated['is_locked']],
        ]);
    }

    public function lockWeek(Request $request, Subject $subject): JsonResponse
    {
        $this->ensureOwns($request, $subject);

        $validated = $request->validate([
            'week_number' => ['required', 'integer', 'min:1', 'max:18'],
            'is_locked' => ['required', 'boolean'],
        ]);

        $count = DB::table('syllabus')
            ->where('subject_id', $subject->id)
            ->where('week_number', $validated['week_number'])
            ->update(['is_locked' => $validated['is_locked']]);

        return response()->json([
            'message' => $validated['is_locked'] ? 'Week locked.' : 'Week unlocked.',
            'updated' => $count,
        ]);
    }

    private function ensureOwns(Request $request, Subject $subject): void
    {
        abort_unless((int) $subject->instructor_id === (int) $request->user()->id, 404);
    }

    private function ensureTopicBelongs(int $topicId, int $subjectId): void
    {
        $exists = DB::table('syllabus')
            ->where('id', $topicId)
            ->where('subject_id', $subjectId)
            ->exists();

        abort_unless($exists, 404);
    }

    public function parse(
        Request $request,
        Subject $subject,
        PdfTextExtractor $extractor,
        SyllabusParseService $parser,
    ): JsonResponse {
        $this->ensureOwns($request, $subject);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
            'save' => ['sometimes', 'boolean'],
        ]);

        $file = $request->file('file');
        $binary = file_get_contents($file->getRealPath());

        if ($binary === false || trim($binary) === '') {
            return response()->json([
                'message' => 'The uploaded file could not be read.',
            ], 422);
        }

        $text = $extractor->extractFromContent($binary);
        if ($text === null) {
            return response()->json([
                'message' => 'Could not extract text from the PDF. Make sure it is a text-based (not scanned) PDF.',
            ], 422);
        }

        $topics = $parser->parse($text, $subject->subject_name);
        if ($topics === null || $topics === []) {
            return response()->json([
                'message' => 'AI could not extract weekly topics from this syllabus. Please try again or add topics manually.',
            ], 502);
        }

        $storedPath = $file->store('syllabi/'.$subject->id, config('filesystems.uploads_disk'));
        $shouldSave = (bool) ($validated['save'] ?? false);
        $savedTopics = [];

        if ($shouldSave) {
            $savedTopics = DB::transaction(function () use ($subject, $topics): array {
                $created = [];
                foreach ($topics as $topic) {
                    $topicId = DB::table('syllabus')->insertGetId([
                        'subject_id' => $subject->id,
                        'week_number' => $topic['week_number'],
                        'week_label' => $topic['week_label'] ?? null,
                        'topic_title' => $topic['topic_title'],
                        'summary' => $topic['summary'] ?? null,
                        'objectives' => $topic['objectives'] ?? null,
                        'study_instructions' => $topic['study_instructions'] ?? null,
                        'key_concepts' => $topic['key_concepts'] ?? null,
                        'is_locked' => true,
                    ]);

                    DB::table('qr_codes')->insert([
                        'topic_id' => $topicId,
                        'token' => Str::random(16),
                        'qr_path' => null,
                    ]);

                    $created[] = DB::table('syllabus')->where('id', $topicId)->first();
                }

                return $created;
            });
        }

        return response()->json([
            'data' => [
                'subject_id' => $subject->id,
                'file_path' => $storedPath,
                'text_length' => mb_strlen($text),
                'topics' => $shouldSave ? $savedTopics : $topics,
                'saved' => $shouldSave,
            ],
        ], $shouldSave ? 201 : 200);
    }
}
