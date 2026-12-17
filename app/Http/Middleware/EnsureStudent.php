<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStudent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            ! $user instanceof User
            || $user->role !== 'student'
            || $user->status !== 'active'
            || $user->is_archived
            || $user->department_id === null
        ) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}
