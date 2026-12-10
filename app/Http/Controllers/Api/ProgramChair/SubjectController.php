<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\DepartmentSection;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SubjectController extends Controller
{
    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    private const SEMESTERS = [
        '1st Semester',
        '2nd Semester',
        'Summer',
    ];

    public function sectionOptions(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);
        $validated = $request->validate([
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
        ]);

        $configuredSections = DepartmentSection::query()
            ->where('department_id', $chair->department_id)
            ->where('year_level', $validated['year_level'])
            ->value('sections');

        $sections = is_string($configuredSections)
            ? array_map('trim', explode(',', $configuredSections))
            : [];

        return response()->json([
            'data' => [
                'year_level' => $validated['year_level'],
                'sections' => $sections,
            ],
        ]);
    }

    public function instructors(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);

        $instructors = User::query()
            ->where('role', 'instructor')
            ->where('status', 'active')
            ->whereHas(
                'departments',
                fn (Builder $query) => $query->where(
                    'departments.id',
                    $chair->department_id,
                ),
            )
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get([
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
            ]);

        return response()->json(['data' => $instructors]);
    }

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
            'semester' => [
                'sometimes',
                'nullable',
                Rule::in(self::SEMESTERS),
            ],
            'school_year' => ['sometimes', 'nullable', 'string', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $subjects = $this->subjectsFor($chair);

        foreach (['year_level', 'semester', 'school_year'] as $field) {
            if (isset($validated[$field])) {
                $subjects->where($field, $validated[$field]);
            }
        }

        if (isset($validated['section'])) {
            $subjects->where(
                'section',
                strtoupper(trim($validated['section'])),
            );
        }

        if (isset($validated['search'])) {
            $term = '%'.$validated['search'].'%';

            $subjects->where(function (Builder $query) use ($term): void {
                $query->where('subject_code', 'like', $term)
                    ->orWhere('subject_name', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        return response()->json(
            $subjects
                ->orderBy('subject_code')
                ->paginate($validated['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->normalizeSubjectCode($request);
        $this->normalizeSection($request);

        $validated = $request->validate([
            'subject_code' => [
                'required',
                'string',
                'max:20',
                'regex:/^[A-Z0-9-]{2,20}$/',
            ],
            'subject_name' => ['required', 'string', 'min:3', 'max:150'],
            'year_level' => ['required', Rule::in(self::YEAR_LEVELS)],
            'section' => ['required', 'string', 'max:10'],
            'units' => ['required', 'integer', 'min:1', 'max:6'],
            'instructor_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:users,id',
            ],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $departmentId = (int) $chair->department_id;
        $this->ensureSectionIsConfigured(
            $departmentId,
            $validated['year_level'],
            $validated['section'],
        );
        $this->ensureInstructorIsAvailable(
            $validated['instructor_id'] ?? null,
            $departmentId,
        );

        $subject = DB::transaction(function () use (
            $chair,
            $departmentId,
            $validated,
        ): Subject {
            $settings = DB::table('settings')
                ->whereIn('setting_key', [
                    'default_school_year',
                    'default_semester',
                ])
                ->lockForUpdate()
                ->pluck('setting_value', 'setting_key')
                ->all();

            if (
                ! isset($settings['default_school_year'])
                || ! is_string($settings['default_school_year'])
                || ! isset($settings['default_semester'])
                || ! is_string($settings['default_semester'])
            ) {
                throw new RuntimeException(
                    'Academic defaults are missing. Verify the Settings migration.',
                );
            }

            $this->ensureSubjectCodeIsAvailable(
                $validated['subject_code'],
                $departmentId,
                $validated['year_level'],
                $validated['section'],
                $settings['default_semester'],
                $settings['default_school_year'],
            );

            $subject = new Subject;
            $subject->subject_code = $validated['subject_code'];
            $subject->subject_name = $validated['subject_name'];
            $subject->department_id = $chair->department_id;
            $subject->year_level = $validated['year_level'];
            $subject->section = $validated['section'];
            $subject->semester = $settings['default_semester'];
            $subject->units = $validated['units'];
            $subject->instructor_id = $validated['instructor_id'] ?? null;
            $subject->description = $validated['description'] ?? null;
            $subject->school_year = $settings['default_school_year'];
            $subject->save();

            return $subject->load([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]);
        });

        return response()->json(['data' => $subject], 201);
    }

    public function show(Request $request, Subject $subject): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureSubjectBelongsToChair($subject, $chair);

        return response()->json([
            'data' => $subject->load([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]),
        ]);
    }

    public function update(
        Request $request,
        Subject $subject,
    ): JsonResponse {
        $chair = $this->programChair($request);
        $this->ensureSubjectBelongsToChair($subject, $chair);
        $this->normalizeSubjectCode($request);
        $this->normalizeSection($request);

        $validated = $request->validate([
            'subject_code' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                'regex:/^[A-Z0-9-]{2,20}$/',
            ],
            'subject_name' => [
                'sometimes',
                'required',
                'string',
                'min:3',
                'max:150',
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
            ],
            'semester' => [
                'sometimes',
                'required',
                Rule::in(self::SEMESTERS),
            ],
            'school_year' => [
                'sometimes',
                'required',
                'string',
                'max:20',
                'regex:/^\d{4}-\d{4}$/',
            ],
            'units' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:6',
            ],
            'instructor_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:users,id',
            ],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $departmentId = (int) $chair->department_id;
        $yearLevel = $validated['year_level'] ?? $subject->year_level;
        $section = $validated['section'] ?? $subject->section;
        if (array_intersect(['year_level', 'section'], array_keys($validated))) {
            $this->ensureSectionIsConfigured(
                $departmentId,
                $yearLevel,
                $section,
            );
        }

        if (array_key_exists('instructor_id', $validated)) {
            $this->ensureInstructorIsAvailable(
                $validated['instructor_id'],
                $departmentId,
            );
        }

        $subjectCode = $validated['subject_code'] ?? $subject->subject_code;
        $semester = $validated['semester'] ?? $subject->semester;
        $schoolYear = $validated['school_year'] ?? $subject->school_year;

        $this->ensureSubjectCodeIsAvailable(
            $subjectCode,
            $departmentId,
            $yearLevel,
            $section,
            $semester,
            $schoolYear,
            $subject->id,
        );

        foreach ([
            'subject_code',
            'subject_name',
            'year_level',
            'section',
            'semester',
            'school_year',
            'units',
            'instructor_id',
            'description',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $subject->{$field} = $validated[$field];
            }
        }

        $subject->save();

        return response()->json([
            'data' => $subject->refresh()->load([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]),
        ]);
    }

    public function destroy(Request $request, Subject $subject): JsonResponse
    {
        $chair = $this->programChair($request);
        $this->ensureSubjectBelongsToChair($subject, $chair);

        $deleted = DB::transaction(function () use (
            $chair,
            $subject,
        ): bool {
            $subject = Subject::query()
                ->whereKey($subject->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureSubjectBelongsToChair($subject, $chair);

            $hasEnrollments = DB::table('enrollments')
                ->where('subject_id', $subject->id)
                ->exists();

            if ($hasEnrollments) {
                return false;
            }

            $subject->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json([
                'message' => 'Cannot delete a subject while students are enrolled. Remove its enrollments first.',
            ], 409);
        }

        return response()->json([
            'message' => 'Subject deleted successfully.',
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

    private function subjectsFor(User $chair): Builder
    {
        return Subject::query()
            ->where('department_id', $chair->department_id)
            ->with([
                'department:id,department_code,department_name',
                'instructor:id,first_name,last_name,email',
            ]);
    }

    private function ensureSubjectBelongsToChair(
        Subject $subject,
        User $chair,
    ): void {
        abort_unless(
            (int) $subject->department_id === (int) $chair->department_id,
            404,
        );
    }

    private function ensureSectionIsConfigured(
        int $departmentId,
        string $yearLevel,
        string $section,
    ): void {
        $configuredSections = DepartmentSection::query()
            ->where('department_id', $departmentId)
            ->where('year_level', $yearLevel)
            ->value('sections');

        $availableSections = is_string($configuredSections)
            ? array_map('trim', explode(',', $configuredSections))
            : [];

        if (! in_array($section, $availableSections, true)) {
            throw ValidationException::withMessages([
                'section' => [
                    'The selected section is not configured for your department and year level.',
                ],
            ]);
        }
    }

    private function ensureInstructorIsAvailable(
        ?int $instructorId,
        int $departmentId,
    ): void {
        if ($instructorId === null) {
            return;
        }

        $isAvailable = User::query()
            ->whereKey($instructorId)
            ->where('role', 'instructor')
            ->where('status', 'active')
            ->whereHas(
                'departments',
                fn (Builder $query) => $query->where(
                    'departments.id',
                    $departmentId,
                ),
            )
            ->exists();

        if (! $isAvailable) {
            throw ValidationException::withMessages([
                'instructor_id' => [
                    'The selected instructor must be active and assigned to your department.',
                ],
            ]);
        }
    }

    private function ensureSubjectCodeIsAvailable(
        string $subjectCode,
        int $departmentId,
        string $yearLevel,
        string $section,
        string $semester,
        string $schoolYear,
        ?int $ignoreId = null,
    ): void {
        $query = Subject::query()
            ->where('subject_code', $subjectCode)
            ->where('department_id', $departmentId)
            ->where('year_level', $yearLevel)
            ->where('section', $section)
            ->where('semester', $semester)
            ->where('school_year', $schoolYear);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'subject_code' => [
                    'This subject code already exists for the same department, year, section, semester, and school year.',
                ],
            ]);
        }
    }

    private function normalizeSubjectCode(Request $request): void
    {
        $code = $request->input('subject_code');

        if (is_string($code)) {
            $request->merge([
                'subject_code' => strtoupper(trim($code)),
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
}