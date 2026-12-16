<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class StudentController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    public function index(): JsonResponse
    {
        $students = User::query()
            ->where('role', 'student')
            ->where('is_archived', false)
            ->with('department:id,department_code,department_name')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20);

        return response()->json($students);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeSection($request);

        $validated = $request->validate([
            'student_id' => [
                'required',
                'string',
                'regex:/^\d{10}$/',
                'unique:users,student_id',
            ],
            'first_name' => ['required', 'string', 'max:50'],
            'middle_name' => ['nullable', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'section' => ['required', 'string', 'max:10', 'regex:/^[A-Z]$/'],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        $this->ensureSectionIsConfigured(
            $validated['department_id'],
            $validated['year_level'],
            $validated['section'],
        );

        $student = DB::transaction(function () use ($validated): User {
            $defaultSchoolYear = DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->lockForUpdate()
                ->value('setting_value');

            if (! is_string($defaultSchoolYear)) {
                throw new RuntimeException(
                    'The default_school_year setting is missing. Verify the settings migration.',
                );
            }

            $user = new User;
            $user->student_id = $validated['student_id'];
            $user->first_name = $validated['first_name'];
            $user->middle_name = $validated['middle_name'] ?? null;
            $user->last_name = $validated['last_name'];
            $user->email = $validated['email'];
            $user->password = isset($validated['password'])
                ? Hash::make($validated['password'])
                : null;
            $user->role = 'student';
            $user->status = 'active';
            $user->department_id = $validated['department_id'];
            $user->year_level = $validated['year_level'];
            $user->section = $validated['section'];
            $user->school_year = $defaultSchoolYear;
            $user->save();

            return $user->load('department:id,department_code,department_name');
        });

        return response()->json(['data' => $student], 201);
    }

    public function show(User $student): JsonResponse
    {
        $this->ensureStudent($student);

        return response()->json([
            'data' => $student->load('department:id,department_code,department_name'),
        ]);
    }

    public function update(Request $request, User $student): JsonResponse
    {
        $this->ensureStudent($student);
        $this->normalizeSection($request);

        $validated = $request->validate([
            'student_id' => [
                'sometimes',
                'required',
                'string',
                'regex:/^\d{10}$/',
                Rule::unique('users', 'student_id')->ignore($student->id),
            ],
            'first_name' => ['sometimes', 'required', 'string', 'max:50'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'last_name' => ['sometimes', 'required', 'string', 'max:50'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($student->id),
            ],
            'department_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:departments,id',
            ],
            'year_level' => ['sometimes', 'required', Rule::in(self::YEAR_LEVELS)],
            'section' => [
                'sometimes',
                'required',
                'string',
                'max:10',
                'regex:/^[A-Z]$/',
            ],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        if (array_intersect(
            ['department_id', 'year_level', 'section'],
            array_keys($validated),
        )) {
            $this->ensureSectionIsConfigured(
                $validated['department_id'] ?? $student->department_id,
                $validated['year_level'] ?? $student->year_level,
                $validated['section'] ?? $student->section,
            );
        }

        foreach ([
            'student_id',
            'first_name',
            'middle_name',
            'last_name',
            'email',
            'department_id',
            'year_level',
            'section',
            'status',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $student->{$field} = $validated[$field];
            }
        }

        if (array_key_exists('password', $validated)) {
            $student->password = Hash::make($validated['password']);
        }

        $student->save();

        return response()->json([
            'data' => $student->refresh()->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function destroy(User $student): JsonResponse
    {
        $this->ensureStudent($student);

        $student->status = 'inactive';
        $student->save();

        return response()->json([
            'message' => 'Student account deactivated.',
        ]);
    }

    private function ensureSectionIsConfigured(
        ?int $departmentId,
        ?string $yearLevel,
        ?string $section,
    ): void {
        if ($departmentId === null || $yearLevel === null || $section === null) {
            throw ValidationException::withMessages([
                'section' => [
                    'A department, year level, and section are required to validate the student assignment.',
                ],
            ]);
        }

        $configuredSections = DepartmentSection::query()
            ->where('department_id', $departmentId)
            ->where('year_level', $yearLevel)
            ->value('sections');

        $availableSections = is_string($configuredSections)
            ? explode(',', $configuredSections)
            : [];

        if (! in_array($section, $availableSections, true)) {
            throw ValidationException::withMessages([
                'section' => [
                    'The selected section is not configured for this department and year level.',
                ],
            ]);
        }
    }

    private function normalizeSection(Request $request): void
    {
        $section = $request->input('section');

        if (is_string($section)) {
            $request->merge([
                'section' => strtoupper(trim($section)),
            ]);
        }
    }

    private function ensureStudent(User $user): void
    {
        abort_unless($user->role === 'student' && ! $user->is_archived, 404);
    }
}
