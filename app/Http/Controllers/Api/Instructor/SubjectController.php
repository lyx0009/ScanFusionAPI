<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubjectController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $instructor = $request->user();

        $validated = $request->validate([
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'year_level' => ['sometimes', 'nullable', 'string'],
            'section' => ['sometimes', 'nullable', 'string', 'max:10'],
            'semester' => ['sometimes', 'nullable', 'string'],
            'school_year' => ['sometimes', 'nullable', 'string', 'max:20'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $subjects = Subject::query()
            ->where('instructor_id', $instructor->id)
            ->with('department:id,department_code,department_name');

        foreach (['department_id', 'year_level', 'semester', 'school_year'] as $field) {
            if (isset($validated[$field])) {
                $subjects->where($field, $validated[$field]);
            }
        }

        if (isset($validated['section'])) {
            $subjects->where('section', strtoupper(trim($validated['section'])));
        }

        if (isset($validated['search'])) {
            $term = '%'.$validated['search'].'%';
            $subjects->where(function ($q) use ($term) {
                $q->where('subject_code', 'like', $term)
                    ->orWhere('subject_name', 'like', $term);
            });
        }

        return response()->json(
            $subjects->orderBy('subject_name')
                ->paginate($validated['per_page'] ?? 20)
                ->withQueryString()
        );
    }

    public function show(Request $request, Subject $subject): JsonResponse
    {
        $this->ensureOwns($request, $subject);

        $topicCount = DB::table('syllabus')->where('subject_id', $subject->id)->count();
        $materialCount = DB::table('materials')
            ->join('syllabus', 'materials.topic_id', '=', 'syllabus.id')
            ->where('syllabus.subject_id', $subject->id)
            ->count();

        return response()->json([
            'data' => array_merge(
                $subject->load('department:id,department_code,department_name')->toArray(),
                ['topic_count' => $topicCount, 'material_count' => $materialCount]
            ),
        ]);
    }

    private function ensureOwns(Request $request, Subject $subject): void
    {
        abort_unless((int) $subject->instructor_id === (int) $request->user()->id, 404);
    }
}
