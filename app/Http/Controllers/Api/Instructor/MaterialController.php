<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Services\PdfTextExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class MaterialController extends Controller
{
    public function index(Request $request, Subject $subject, int $topicId): JsonResponse
    {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        $materials = DB::table('materials')
            ->where('topic_id', $topicId)
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $materials]);
    }

    public function store(Request $request, Subject $subject, int $topicId): JsonResponse
    {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        $validated = $request->validate([
            'type' => ['required', Rule::in(['pdf', 'ppt', 'video'])],
            'label' => ['required', 'string', 'max:100'],
            'file_path' => ['required', 'string', 'max:255'],
        ]);

        $id = DB::table('materials')->insertGetId([
            'topic_id' => $topicId,
            'type' => $validated['type'],
            'label' => $validated['label'],
            'file_path' => $validated['file_path'],
        ]);

        $material = DB::table('materials')->where('id', $id)->first();

        return response()->json(['data' => $material], 201);
    }

    public function upload(
        Request $request,
        Subject $subject,
        int $topicId,
        PdfTextExtractor $extractor,
    ): JsonResponse {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        $validated = $request->validate([
            'type' => ['required', Rule::in(['pdf', 'ppt', 'video'])],
            'label' => ['required', 'string', 'max:100'],
            'file' => ['required', 'file', 'max:51200'],
        ]);

        $file = $request->file('file');
        $storedPath = $file->store('materials/'.$topicId, config('filesystems.uploads_disk'));

        $textContent = null;
        if ($validated['type'] === 'pdf') {
            $binary = file_get_contents($file->getRealPath());
            if ($binary !== false) {
                $textContent = $extractor->extractFromContent($binary);
            }
        }

        $id = DB::table('materials')->insertGetId([
            'topic_id' => $topicId,
            'type' => $validated['type'],
            'label' => $validated['label'],
            'file_path' => $storedPath,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'size_bytes' => $file->getSize(),
            'text_content' => $textContent,
        ]);

        $material = DB::table('materials')->where('id', $id)->first();

        return response()->json(['data' => $material], 201);
    }

    public function download(
        Request $request,
        Subject $subject,
        int $topicId,
        int $materialId,
    ) {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        $material = DB::table('materials')
            ->where('id', $materialId)
            ->where('topic_id', $topicId)
            ->first();

        abort_unless($material !== null, 404);

        $disk = Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($material->file_path !== null && $disk->exists($material->file_path), 404);

        return $disk->download(
            $material->file_path,
            $material->original_name ?? basename($material->file_path),
        );
    }

    public function destroy(Request $request, Subject $subject, int $topicId, int $materialId): JsonResponse
    {
        $this->ensureOwns($request, $subject);
        $this->ensureTopicBelongs($topicId, $subject->id);

        $material = DB::table('materials')
            ->where('id', $materialId)
            ->where('topic_id', $topicId)
            ->first();

        abort_unless($material !== null, 404);

        if ($material->file_path !== null) {
            Storage::disk(config('filesystems.uploads_disk'))->delete($material->file_path);
        }

        DB::table('materials')->where('id', $materialId)->delete();

        return response()->json(['message' => 'Material deleted.']);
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
}
