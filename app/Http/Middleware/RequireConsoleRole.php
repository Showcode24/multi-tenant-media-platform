<?php

namespace App\Http\Middleware;

use App\Support\ConsoleActor;
use Closure;
use Illuminate\Http\Request;

/**
 * Route-level role check for /api/v1: `console.role:master` or `console.role:master,reseller`.
 * 401 when nobody is logged in, 403 when the role is not allowed. Binds the ConsoleActor for the request.
 */
class RequireConsoleRole
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $actor = ConsoleActor::fromRequest($request);
        app()->instance(ConsoleActor::class, $actor);

        if (! $actor->isAuthenticated()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        if (! in_array($actor->role, $roles ?: [ConsoleActor::MASTER], true)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }
}
