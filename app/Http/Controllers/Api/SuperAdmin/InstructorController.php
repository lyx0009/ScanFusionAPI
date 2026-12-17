<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class InstructorController extends Controller
{
    public function index(): JsonResponse
    {
        $instructors = User::query()
            ->where('role', 'instructor')
            ->with('departments:id,department_code,department_name')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20);

        return response()->json($instructors);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'middle_name' => ['nullable', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'department_ids' => ['required', 'array', 'min:1'],
            'department_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:departments,id',
            ],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        $instructor = DB::transaction(function () use ($validated): User {
            $user = new User;
            $user->first_name = $validated['first_name'];
            $user->middle_name = $validated['middle_name'] ?? null;
            $user->last_name = $validated['last_name'];
            $user->email = $validated['email'];
            $user->phone = $validated['phone'] ?? null;
            $user->password = isset($validated['password'])
                ? Hash::make($validated['password'])
                : null;
            $user->role = 'instructor';
            $user->status = 'active';
            $user->save();
            $user->departments()->sync($validated['department_ids']);

            return $user->load('departments:id,department_code,department_name');
        });

        return response()->json(['data' => $instructor], 201);
    }

    public function show(User $instructor): JsonResponse
    {
        $this->ensureInstructor($instructor);

        return response()->json([
            'data' => $instructor->load(
                'departments:id,department_code,department_name',
            ),
        ]);
    }

    public function update(Request $request, User $instructor): JsonResponse
    {
        $this->ensureInstructor($instructor);

        $validated = $request->validate([
            'first_name' => ['sometimes', 'required', 'string', 'max:50'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'last_name' => ['sometimes', 'required', 'string', 'max:50'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($instructor->id),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'department_ids' => ['sometimes', 'required', 'array', 'min:1'],
            'department_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:departments,id',
            ],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        DB::transaction(function () use ($instructor, $validated): void {
            if (array_key_exists('password', $validated)) {
                $instructor->password = Hash::make($validated['password']);
            }

            foreach (['first_name', 'middle_name', 'last_name', 'email', 'phone'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $instructor->{$field} = $validated[$field];
                }
            }

            if (array_key_exists('status', $validated)) {
                $instructor->status = $validated['status'];
            }

            $instructor->save();

            if (array_key_exists('department_ids', $validated)) {
                $instructor->departments()->sync($validated['department_ids']);
            }
        });

        return response()->json([
            'data' => $instructor->refresh()->load(
                'departments:id,department_code,department_name',
            ),
        ]);
    }

    public function destroy(User $instructor): JsonResponse
    {
        $this->ensureInstructor($instructor);

        $instructor->status = 'inactive';
        $instructor->save();

        return response()->json([
            'message' => 'Instructor account deactivated.',
        ]);
    }

    private function ensureInstructor(User $user): void
    {
        abort_unless($user->role === 'instructor', 404);
    }
}
