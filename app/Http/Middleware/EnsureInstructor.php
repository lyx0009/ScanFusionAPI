<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureInstructor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            ! $user instanceof User
            || $user->role !== 'instructor'
            || $user->status !== 'active'
        ) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}
