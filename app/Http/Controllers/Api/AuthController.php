<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (
            ! $user
            || ! in_array($user->role, [
                'superadmin',
                'program_chair',
                'student',
                'instructor',
            ], true)
            || $user->status !== 'active'
            || ($user->role === 'student' && $user->is_archived)
            || ($user->role === 'program_chair' && $user->department_id === null)
            || ! is_string($user->password)
            || ! Hash::check($credentials['password'], $user->password)
        ) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        $token = $user->createToken($user->role.'-api')->plainTextToken;

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $token,
            'user' => $this->userData($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $this->userData($request->user()),
        ]);
    }

    private function userData(User $user): array
    {
        return $user->only([
            'id',
            'first_name',
            'middle_name',
            'last_name',
            'email',
            'role',
            'status',
        ]);
    }
}
