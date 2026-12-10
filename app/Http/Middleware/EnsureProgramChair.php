<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProgramChair
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            ! $user instanceof User
            || $user->role !== 'program_chair'
            || $user->status !== 'active'
            || $user->department_id === null
        ) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}