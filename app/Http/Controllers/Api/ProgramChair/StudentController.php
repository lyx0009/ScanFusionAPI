<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SectionConfigurationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use RuntimeException;

class StudentController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    public function index(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'year_level' => [
                'sometimes',
                'nullable',
                Rule::in(self::YEAR_LEVELS),
            ],
            'section' => ['sometimes', 'nullable', 'string', 'max:10'],
            'status' => [
                'sometimes',
                'nullable',
                Rule::in(['active', 'inactive']),
            ],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $students = $this->studentsFor($chair);

        if (isset($validated['year_level'])) {
            $students->where('year_level', $validated['year_level']);
        }

        if (isset($validated['section'])) {
            $students->where(
                'section',
                strtoupper(trim($validated['section'])),
            );
        }

        if (isset($validated['status'])) {
            $students->where('status', $validated['status']);
        }

        if (isset($validated['search'])) {
            $term = '%'.$validated['search'].'%';

            $students->where(function (Builder $query) use ($term): void {
                $query->where('student_id', 'like', $term)
                    ->orWhere('first_name', 'like', $term)
                    ->orWhere('middle_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        }

        return response()->json(
            $students
                ->orderBy('status')
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->paginate($validated['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);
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
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'section' => ['required', 'string', 'max:10', 'regex:/^[A-Z]$/'],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        $this->ensureSectionIsConfigured(
            (int) $chair->department_id,
            $validated['year_level'],
            $validated['section'],
        );

        $student = DB::transaction(function () use ($chair, $validated): User {
            $defaultSchoolYear = DB::table('settings')
                ->where('setting_key', 'default_school_year')
                ->lockForUpdate()
                ->value('setting_value');

            if (! is_string($defaultSchoolYear)) {
                throw new RuntimeException(
                    'The default_school_year setting is missing. Verify the settings migration.',
                );
            }

            $student = new User;
            $student->student_id = $validated['student_id'];
            $student->first_name = $validated['first_name'];
            $student->middle_name = $validated['middle_name'] ?? null;
            $student->last_name = $validated['last_name'];
            $student->email = $validated['email'];
            $student->password = isset($validated['password'])
                ? Hash::make($validated['password'])
                : null;
            $student->role = 'student';
            $student->status = 'active';
            $student->department_id = $chair->department_id;
            $student->year_level = $validated['year_level'];
            $student->section = $validated['section'];
            $student->school_year = $defaultSchoolYear;
            $student->save();

            return $student->load(
                'department:id,department_code,department_name',
            );
        });

        return response()->json(['data' => $student], 201);
    }

    public function show(Request $request, User $student): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);

        return response()->json([
            'data' => $student->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function update(
        Request $request,
        User $student,
    ): JsonResponse {
        $chair = $this->programChair($request);
        $this->ensureStudentBelongsToChair($student, $chair);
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
            'year_level' => [
                'sometimes',
                'required',
                Rule::in(self::YEAR_LEVELS),
            ],
            'section' => [
                'sometimes',
                'required',
                'string',
                'max:10',
                'regex:/^[A-Z]$/',
            ],
            'status' => [
                'sometimes',
                'required',
                Rule::in(['active', 'inactive']),
            ],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        if (
            array_intersect(['year_level', 'section'], array_keys($validated))
        ) {
            $this->ensureSectionIsConfigured(
                (int) $chair->department_id,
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

    private function studentsFor(User $chair): Builder
    {
        return User::query()
            ->where('role', 'student')
            ->where('department_id', $chair->department_id)
            ->where('is_archived', false)
            ->with('department:id,department_code,department_name');
    }

    private function ensureStudentBelongsToChair(
        User $student,
        User $chair,
    ): void {
        abort_unless(
            $student->role === 'student'
                && (int) $student->department_id === (int) $chair->department_id
                && ! $student->is_archived,
            404,
        );
    }

    private function ensureSectionIsConfigured(
        int $departmentId,
        string $yearLevel,
        string $section,
    ): void {
        app(SectionConfigurationService::class)->ensureConfigured(
            $departmentId,
            $yearLevel,
            $section,
            'The selected section is not configured for your department and year level.',
        );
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
}
