<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function index(): JsonResponse
    {
        $departments = Department::query()
            ->orderBy('department_name')
            ->paginate(20);

        return response()->json($departments);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeDepartmentCode($request);

        $validated = $request->validate([
            'department_code' => [
                'required',
                'string',
                'max:20',
                'unique:departments,department_code',
            ],
            'department_name' => ['required', 'string', 'max:100'],
        ]);

        $department = Department::create($validated);

        return response()->json(['data' => $department], 201);
    }

    public function show(Department $department): JsonResponse
    {
        return response()->json(['data' => $department]);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $this->normalizeDepartmentCode($request);

        $validated = $request->validate([
            'department_code' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                Rule::unique('departments', 'department_code')->ignore($department->id),
            ],
            'department_name' => ['sometimes', 'required', 'string', 'max:100'],
        ]);

        $department->update($validated);

        return response()->json(['data' => $department->refresh()]);
    }

    private function normalizeDepartmentCode(Request $request): void
    {
        $code = $request->input('department_code');

        if (is_string($code)) {
            $request->merge([
                'department_code' => strtoupper(trim($code)),
            ]);
        }
    }
}
