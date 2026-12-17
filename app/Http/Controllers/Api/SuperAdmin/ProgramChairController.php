<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class ProgramChairController extends Controller
{
    public function index(): JsonResponse
    {
        $programChairs = User::query()
            ->where('role', 'program_chair')
            ->with('department:id,department_code,department_name')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(20);

        return response()->json($programChairs);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        $programChair = DB::transaction(function () use ($validated): User {
            $user = new User;
            $user->first_name = $validated['first_name'];
            $user->last_name = $validated['last_name'];
            $user->email = $validated['email'];
            $user->password = isset($validated['password'])
                ? Hash::make($validated['password'])
                : null;
            $user->role = 'program_chair';
            $user->status = 'active';
            $user->department_id = $validated['department_id'];
            $user->save();

            return $user->load('department:id,department_code,department_name');
        });

        return response()->json(['data' => $programChair], 201);
    }

    public function show(User $programChair): JsonResponse
    {
        $this->ensureProgramChair($programChair);

        return response()->json([
            'data' => $programChair->load('department:id,department_code,department_name'),
        ]);
    }

    public function update(Request $request, User $programChair): JsonResponse
    {
        $this->ensureProgramChair($programChair);

        $validated = $request->validate([
            'first_name' => ['sometimes', 'required', 'string', 'max:50'],
            'last_name' => ['sometimes', 'required', 'string', 'max:50'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($programChair->id),
            ],
            'department_id' => ['sometimes', 'required', 'integer', 'exists:departments,id'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'password' => ['sometimes', 'required', 'string', 'min:12'],
        ]);

        if (array_key_exists('password', $validated)) {
            $programChair->password = Hash::make($validated['password']);
            unset($validated['password']);
        }

        if (array_key_exists('department_id', $validated)) {
            $programChair->department_id = $validated['department_id'];
            unset($validated['department_id']);
        }

        if (array_key_exists('status', $validated)) {
            $programChair->status = $validated['status'];
            unset($validated['status']);
        }

        $programChair->fill($validated);
        $programChair->save();

        return response()->json([
            'data' => $programChair->refresh()->load(
                'department:id,department_code,department_name',
            ),
        ]);
    }

    public function destroy(User $programChair): JsonResponse
    {
        $this->ensureProgramChair($programChair);

        $programChair->status = 'inactive';
        $programChair->save();

        return response()->json([
            'message' => 'Program Chair account deactivated.',
        ]);
    }

    private function ensureProgramChair(User $user): void
    {
        abort_unless($user->role === 'program_chair', 404);
    }
}
