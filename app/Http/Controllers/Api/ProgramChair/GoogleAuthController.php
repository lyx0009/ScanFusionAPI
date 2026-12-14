<?php

namespace App\Http\Controllers\Api\ProgramChair;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoogleAuthController extends Controller
{
    public function login(
        Request $request,
        GoogleIdTokenVerifier $verifier,
    ): JsonResponse {
        $validated = $request->validate([
            'id_token' => ['required', 'string', 'max:10000'],
        ]);

        $claims = $verifier->verify($validated['id_token']);

        $googleId = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;
        $emailVerified = $claims['email_verified'] ?? false;

        if (
            ! is_string($googleId)
            || $googleId === ''
            || ! is_string($email)
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $emailVerified !== true
        ) {
            return response()->json([
                'message' => 'The Google sign-in token is invalid.',
            ], 401);
        }

        $user = User::query()
            ->where('google_id', $googleId)
            ->first();

        if ($user === null) {
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
                ->where('role', 'program_chair')
                ->where('status', 'active')
                ->first();

            if ($user !== null && $user->google_id !== null) {
                $user = null;
            }

            if ($user !== null) {
                $user->google_id = $googleId;
                $user->save();
            }
        }

        if (
            ! $user instanceof User
            || $user->role !== 'program_chair'
            || $user->status !== 'active'
            || $user->department_id === null
        ) {
            return response()->json([
                'message' => 'This Google account is not authorized for an active Program Chair account.',
            ], 403);
        }

        $token = $user->createToken('program-chair-api')->plainTextToken;

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $token,
            'user' => $user->only([
                'id',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'role',
                'status',
                'department_id',
            ]),
        ]);
    }
}