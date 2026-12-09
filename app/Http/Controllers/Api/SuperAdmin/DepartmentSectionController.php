<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DepartmentSectionController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    public function index(): JsonResponse
    {
        $configurations = DepartmentSection::query()
            ->with('department:id,department_code,department_name')
            ->orderBy('department_id')
            ->orderBy('year_level')
            ->paginate(20);

        return response()->json($configurations);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeSections($request);

        $validated = $request->validate([
            'department_id' => [
                'required',
                'integer',
                'exists:departments,id',
                Rule::unique('department_sections', 'department_id')
                    ->where(fn ($query) => $query->where(
                        'year_level',
                        $request->input('year_level'),
                    )),
            ],
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'sections' => [
                'required',
                'string',
                'max:100',
                'regex:/^[A-Z](,[A-Z])*$/',
            ],
        ]);

        $configuration = DepartmentSection::create($validated);

        return response()->json([
            'data' => $configuration->load(
                'department:id,department_code,department_name',
            ),
        ], 201);
    }

    public function show(DepartmentSection $departmentSection): JsonResponse
    {
        return response()->json([
            'data' => $departmentSection->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function update(
        Request $request,
        DepartmentSection $departmentSection,
    ): JsonResponse {
        $this->normalizeSections($request);

        $validated = $request->validate([
            'sections' => [
                'required',
                'string',
                'max:100',
                'regex:/^[A-Z](,[A-Z])*$/',
            ],
        ]);

        $departmentSection->update($validated);

        return response()->json([
            'data' => $departmentSection->refresh()->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function destroy(DepartmentSection $departmentSection): JsonResponse
    {
        $departmentSection->delete();

        return response()->json([
            'message' => 'Section configuration deleted.',
        ]);
    }

    private function normalizeSections(Request $request): void
    {
        $sections = $request->input('sections');

        if (is_string($sections)) {
            $request->merge([
                'sections' => preg_replace(
                    '/\s*,\s*/',
                    ',',
                    strtoupper(trim($sections)),
                ),
            ]);
        }
    }
}