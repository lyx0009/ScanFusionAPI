<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StudentArchiveController extends Controller
{
    private const ARCHIVE_REASONS = [
        'graduated',
        'transferred',
        'dropped',
        'inactive',
        'other',
    ];

    private const YEAR_LEVELS = [
        '1st Year',
        '2nd Year',
        '3rd Year',
        '4th Year',
    ];

    public function inactive(Request $request): JsonResponse
    {
        $filters = $this->validateFilters(
            $request,
            includeReason: false,
            includeDepartment: true,
        );

        $students = $this->studentQuery()
            ->where('status', 'inactive')
            ->where('is_archived', false);

        $this->applyFilters($students, $filters);

        return response()->json(
            $students
                ->orderByDesc('school_year')
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->paginate($filters['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $this->validateFilters(
            $request,
            includeReason: true,
            includeDepartment: true,
        );

        $students = $this->studentQuery()->where('is_archived', true);
        $this->applyFilters($students, $filters);

        return response()->json(
            $students
                ->orderByDesc('archived_at')
                ->paginate($filters['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    public function stats(): JsonResponse
    {
        $archivedStudents = DB::table('users')
            ->where('role', 'student')
            ->where('is_archived', true);

        $reasonCounts = (clone $archivedStudents)
            ->select('archive_reason', DB::raw('COUNT(*) as count'))
            ->groupBy('archive_reason')
            ->orderByDesc('count')
            ->get();

        return response()->json([
            'data' => [
                'inactive_students' => DB::table('users')
                    ->where('role', 'student')
                    ->where('status', 'inactive')
                    ->where('is_archived', false)
                    ->count(),
                'archived_students' => (clone $archivedStudents)->count(),
                'by_reason' => $reasonCounts,
            ],
        ]);
    }

    public function archive(Request $request, User $student): JsonResponse
    {
        $validated = $request->validate([
            'archive_reason' => [
                'sometimes',
                'required',
                Rule::in(self::ARCHIVE_REASONS),
            ],
        ]);

        $archivedBy = (int) $request->user()->getAuthIdentifier();
        $reason = $validated['archive_reason'] ?? 'inactive';

        $student = DB::transaction(function () use (
            $student,
            $archivedBy,
            $reason,
        ): User {
            $student = User::query()
                ->whereKey($student->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureStudent($student);

            abort_if($student->is_archived, 409, 'Student is already archived.');
            abort_if(
                $student->status !== 'inactive',
                409,
                'Only inactive students can be archived.',
            );

            $student->is_archived = true;
            $student->archived_at = now();
            $student->archived_by = $archivedBy;
            $student->archive_reason = $reason;
            $student->save();

            return $student->load(
                'department:id,department_code,department_name',
                'archivedByUser:id,first_name,last_name',
            );
        });

        return response()->json([
            'message' => 'Student archived successfully.',
            'data' => $student,
        ]);
    }

    public function bulkArchive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'school_year' => ['sometimes', 'nullable', 'string', 'max:20'],
            'archive_reason' => [
                'sometimes',
                'required',
                Rule::in(self::ARCHIVE_REASONS),
            ],
        ]);

        $archivedBy = (int) $request->user()->getAuthIdentifier();
        $reason = $validated['archive_reason'] ?? 'inactive';
        $now = now();

        $query = User::query()
            ->where('role', 'student')
            ->where('status', 'inactive')
            ->where('is_archived', false);

        if (! empty($validated['school_year'])) {
            $query->where('school_year', $validated['school_year']);
        }

        $archivedCount = DB::transaction(fn (): int => $query->update([
            'is_archived' => true,
            'archived_at' => $now,
            'archived_by' => $archivedBy,
            'archive_reason' => $reason,
            'updated_at' => $now,
        ]));

        return response()->json([
            'message' => "Successfully archived {$archivedCount} inactive student(s).",
            'data' => [
                'archived_count' => $archivedCount,
                'school_year' => $validated['school_year'] ?? null,
            ],
        ]);
    }

    public function restore(User $student): JsonResponse
    {
        $student = DB::transaction(function () use ($student): User {
            $student = User::query()
                ->whereKey($student->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureStudent($student);
            abort_unless($student->is_archived, 409, 'Student is not archived.');

            $student->is_archived = false;
            $student->archived_at = null;
            $student->archived_by = null;
            $student->archive_reason = 'inactive';
            $student->status = 'active';
            $student->save();

            return $student->load(
                'department:id,department_code,department_name',
            );
        });

        return response()->json([
            'message' => 'Student restored successfully.',
            'data' => $student,
        ]);
    }

    public function programChairIndex(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            $user instanceof User && $user->role === 'program_chair',
            403,
        );
        abort_unless(
            $user->department_id !== null,
            403,
            'Your account is not assigned to a department.',
        );

        $filters = $this->validateFilters(
            $request,
            includeReason: true,
            includeDepartment: false,
        );

        $students = $this->studentQuery()
            ->where('is_archived', true)
            ->where('department_id', $user->department_id);
        $this->applyFilters($students, $filters);

        return response()->json(
            $students
                ->orderByDesc('archived_at')
                ->paginate($filters['per_page'] ?? 20)
                ->withQueryString(),
        );
    }

    private function validateFilters(
        Request $request,
        bool $includeReason,
        bool $includeDepartment,
    ): array {
        $rules = [
            'school_year' => ['sometimes', 'nullable', 'string', 'max:20'],
            'year_level' => [
                'sometimes',
                'nullable',
                Rule::in(self::YEAR_LEVELS),
            ],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];

        if ($includeDepartment) {
            $rules['department_id'] = [
                'sometimes',
                'nullable',
                'integer',
                'exists:departments,id',
            ];
        }

        if ($includeReason) {
            $rules['archive_reason'] = [
                'sometimes',
                'nullable',
                Rule::in(self::ARCHIVE_REASONS),
            ];
        }

        return $request->validate($rules);
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        foreach (['department_id', 'school_year', 'year_level', 'archive_reason'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        if (isset($filters['search'])) {
            $term = '%'.$filters['search'].'%';

            $query->where(function (Builder $search) use ($term): void {
                $search->where('student_id', 'like', $term)
                    ->orWhere('first_name', 'like', $term)
                    ->orWhere('middle_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        }
    }

    private function studentQuery(): Builder
    {
        return User::query()
            ->where('role', 'student')
            ->with([
                'department:id,department_code,department_name',
                'archivedByUser:id,first_name,last_name',
            ]);
    }

    private function ensureStudent(User $student): void
    {
        abort_unless($student->role === 'student', 404);
    }
}
