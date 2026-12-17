<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ArchivedSyllabusController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $instructor = $request->user();

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'subject_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'school_year' => ['sometimes', 'nullable', 'string', 'max:20'],
            'semester' => ['sometimes', 'nullable', 'string', 'max:50'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $archives = DB::table('archived_syllabus')
            ->where('instructor_id', $instructor->id)
            ->when($validated['search'] ?? null, fn ($q, $term) => $q->where(function ($sub) use ($term) {
                $t = '%' . $term . '%';
                $sub->where('subject_code', 'like', $t)
                    ->orWhere('subject_name', 'like', $t);
            }), fn ($q) => $q)
            ->when($validated['subject_code'] ?? null, fn ($q, $code) => $q->where('subject_code', $code), fn ($q) => $q)
            ->when($validated['school_year'] ?? null, fn ($q, $year) => $q->where('archived_from_year', $year), fn ($q) => $q)
            ->when($validated['semester'] ?? null, fn ($q, $sem) => $q->where('archived_from_semester', $sem), fn ($q) => $q)
            ->orderByDesc('archived_at')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        return response()->json(['data' => $archives]);
    }

    public function archive(Request $request, Subject $subject): JsonResponse
    {
        $instructor = $request->user();

        abort_unless((int) $subject->instructor_id === (int) $instructor->id, 404);

        $topics = DB::table('syllabus')
            ->where('subject_id', $subject->id)
            ->orderBy('week_number')
            ->orderBy('id')
            ->get();

        if ($topics->isEmpty()) {
            return response()->json([
                'message' => 'Cannot archive a subject with no syllabus content. Please add topics first.',
            ], 422);
        }

        $materialsByTopic = DB::table('materials')
            ->whereIn('topic_id', $topics->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('topic_id');

        $weeks = [];
        $totalMaterials = 0;

        foreach ($topics as $topic) {
            $materials = ($materialsByTopic[$topic->id] ?? collect())->map(fn ($m): array => [
                'material_id' => $m->id,
                'material_type' => $m->type,
                'material_title' => $m->label,
                'file_path' => $m->file_path,
            ])->all();

            $totalMaterials += count($materials);

            $weeks[] = [
                'syllabus_id' => $topic->id,
                'week_number' => $topic->week_number,
                'week_label' => $topic->week_label,
                'topic_title' => $topic->topic_title,
                'summary' => $topic->summary,
                'instructor_summary' => $topic->instructor_summary,
                'objectives' => $topic->objectives,
                'study_instructions' => $topic->study_instructions,
                'key_concepts' => $topic->key_concepts,
                'is_locked' => (bool) $topic->is_locked,
                'materials' => $materials,
            ];
        }

        $department = DB::table('departments')->where('id', $subject->department_id)->first();

        $syllabusData = [
            'subject_info' => [
                'subject_code' => $subject->subject_code,
                'subject_name' => $subject->subject_name,
                'department_name' => $department?->department_name,
                'department_code' => $department?->department_code,
                'description' => $subject->description,
            ],
            'archived_from' => [
                'year_level' => $subject->year_level,
                'section' => $subject->section,
                'semester' => $subject->semester,
                'school_year' => $subject->school_year,
            ],
            'weeks' => $weeks,
            'archive_metadata' => [
                'total_weeks' => count($weeks),
                'total_materials' => $totalMaterials,
                'archived_at' => now()->toDateTimeString(),
            ],
        ];

        $instructorName = trim(implode(' ', array_filter([
            $instructor->first_name,
            $instructor->middle_name,
            $instructor->last_name,
        ])));

        $archiveId = DB::table('archived_syllabus')->insertGetId([
            'original_subject_id' => $subject->id,
            'subject_code' => $subject->subject_code,
            'subject_name' => $subject->subject_name,
            'instructor_id' => $instructor->id,
            'instructor_name' => $instructorName,
            'archived_from_year' => $subject->school_year,
            'archived_from_semester' => $subject->semester,
            'archived_from_section' => $subject->section,
            'archived_from_year_level' => $subject->year_level,
            'syllabus_data' => json_encode($syllabusData),
            'total_weeks' => count($weeks),
            'total_materials' => $totalMaterials,
        ]);

        return response()->json([
            'message' => 'Syllabus archived successfully.',
            'data' => DB::table('archived_syllabus')->where('id', $archiveId)->first(),
        ], 201);
    }

    public function show(Request $request, int $archiveId): JsonResponse
    {
        $instructor = $request->user();

        $archive = DB::table('archived_syllabus')
            ->where('id', $archiveId)
            ->where('instructor_id', $instructor->id)
            ->first();

        abort_unless($archive !== null, 404);

        return response()->json([
            'data' => $archive,
        ]);
    }

    public function destroy(Request $request, int $archiveId): JsonResponse
    {
        $instructor = $request->user();

        $archive = DB::table('archived_syllabus')
            ->where('id', $archiveId)
            ->where('instructor_id', $instructor->id)
            ->first();

        abort_unless($archive !== null, 404);

        DB::table('archived_syllabus')->where('id', $archiveId)->delete();

        return response()->json([
            'message' => 'Archived syllabus deleted.',
        ]);
    }
}
