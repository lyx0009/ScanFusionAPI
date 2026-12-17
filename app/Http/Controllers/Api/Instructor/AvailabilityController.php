<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AvailabilityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $instructor = $request->user();

        $slots = DB::table('availability')
            ->leftJoin('subjects', 'availability.subject_id', '=', 'subjects.id')
            ->leftJoin('departments as availability_departments', 'availability.department_id', '=', 'availability_departments.id')
            ->leftJoin('departments as subject_departments', 'subjects.department_id', '=', 'subject_departments.id')
            ->where('availability.instructor_id', $instructor->id)
            ->orderBy('availability.date')
            ->orderBy('availability.start_time')
            ->get([
                'availability.*',
                'subjects.subject_code',
                'subjects.subject_name',
                'subjects.year_level as subject_year_level',
                'subjects.section as subject_section',
                DB::raw('COALESCE(availability_departments.department_code, subject_departments.department_code) as department_code'),
            ]);

        $today = now()->toDateString();

        return response()->json([
            'data' => [
                'upcoming' => $slots->filter(fn ($s) => $s->date >= $today)->values(),
                'past' => $slots->filter(fn ($s) => $s->date < $today)->sortByDesc('date')->values(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $instructor = $request->user();
        $departmentIdRule = Rule::exists('instructor_departments', 'department_id')
            ->where('instructor_id', $instructor->id);

        $validated = $request->validate([
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_for_all' => ['sometimes', 'boolean'],
            'department_id' => ['sometimes', 'nullable', 'integer', $departmentIdRule],
            'year_level' => ['sometimes', 'nullable', Rule::in(['1st Year', '2nd Year', '3rd Year', '4th Year'])],
            'section' => ['sometimes', 'nullable', 'string', 'max:10'],
            'subject_id' => ['sometimes', 'nullable', 'integer', 'exists:subjects,id'],
        ]);

        if (isset($validated['subject_id'])) {
            $owns = DB::table('subjects')
                ->where('id', $validated['subject_id'])
                ->where('instructor_id', $instructor->id)
                ->exists();
            abort_unless($owns, 422);
        }

        $id = DB::table('availability')->insertGetId([
            'instructor_id' => $instructor->id,
            'date' => $validated['date'],
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'note' => $validated['note'] ?? null,
            'is_for_all' => $validated['is_for_all'] ?? true,
            'department_id' => $validated['department_id'] ?? null,
            'year_level' => $validated['year_level'] ?? null,
            'section' => $validated['section'] ?? null,
            'subject_id' => $validated['subject_id'] ?? null,
        ]);

        $slot = DB::table('availability')->where('id', $id)->first();

        return response()->json(['data' => $slot], 201);
    }

    public function update(Request $request, int $slotId): JsonResponse
    {
        $instructor = $request->user();
        $slot = $this->ensureOwnsSlot($slotId, $instructor->id);
        $departmentIdRule = Rule::exists('instructor_departments', 'department_id')
            ->where('instructor_id', $instructor->id);

        $validated = $request->validate([
            'date' => ['sometimes', 'required', 'date'],
            'start_time' => ['sometimes', 'required', 'date_format:H:i'],
            'end_time' => ['sometimes', 'required', 'date_format:H:i'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_for_all' => ['sometimes', 'boolean'],
            'department_id' => ['sometimes', 'nullable', 'integer', $departmentIdRule],
            'year_level' => ['sometimes', 'nullable', Rule::in(['1st Year', '2nd Year', '3rd Year', '4th Year'])],
            'section' => ['sometimes', 'nullable', 'string', 'max:10'],
            'subject_id' => ['sometimes', 'nullable', 'integer', 'exists:subjects,id'],
        ]);

        $startTime = $validated['start_time'] ?? $slot->start_time;
        $endTime = $validated['end_time'] ?? $slot->end_time;
        $this->validateTimeRange($startTime, $endTime);

        if (isset($validated['subject_id'])) {
            $owns = DB::table('subjects')
                ->where('id', $validated['subject_id'])
                ->where('instructor_id', $instructor->id)
                ->exists();
            abort_unless($owns, 422);
        }

        DB::table('availability')->where('id', $slotId)->update($validated);

        $slot = DB::table('availability')->where('id', $slotId)->first();

        return response()->json(['data' => $slot]);
    }

    public function destroy(Request $request, int $slotId): JsonResponse
    {
        $this->ensureOwnsSlot($slotId, $request->user()->id);

        DB::table('availability')->where('id', $slotId)->delete();

        return response()->json(['message' => 'Availability slot deleted.']);
    }

    private function ensureOwnsSlot(int $slotId, int $instructorId): object
    {
        $slot = DB::table('availability')
            ->where('id', $slotId)
            ->where('instructor_id', $instructorId)
            ->first();

        abort_unless($slot !== null, 404);

        return $slot;
    }

    private function validateTimeRange(string $startTime, string $endTime): void
    {
        if (strcmp(substr($endTime, 0, 5), substr($startTime, 0, 5)) <= 0) {
            throw ValidationException::withMessages([
                'end_time' => ['The end time must be after the start time.'],
            ]);
        }
    }
}
