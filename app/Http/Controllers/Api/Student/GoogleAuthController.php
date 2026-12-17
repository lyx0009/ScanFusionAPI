<?php

namespace App\Http\Controllers\Api\Student;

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
                ->where('role', 'student')
                ->where('status', 'active')
                ->where('is_archived', false)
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
            || $user->role !== 'student'
            || $user->status !== 'active'
            || $user->is_archived
        ) {
            return response()->json([
                'message' => 'This Google account is not authorized for an active Student account.',
            ], 403);
        }

        $user->load('department:id,department_code,department_name');
        $token = $user->createToken('student-api')->plainTextToken;

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $token,
            'user' => array_merge(
                $user->only([
                    'id',
                    'student_id',
                    'first_name',
                    'middle_name',
                    'last_name',
                    'email',
                    'role',
                    'status',
                    'year_level',
                    'section',
                    'school_year',
                ]),
                ['department' => $user->department],
            ),
        ]);
    }
}
