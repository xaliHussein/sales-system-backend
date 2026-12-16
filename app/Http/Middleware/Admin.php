<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class Admin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user || (int) $user->type !== 0) {
            return response()->json([
                'code' => 403,
                'message' => 'غير مصرح',
                'errors' => [],
                'result' => [],
            ], 403);
        }

        return $next($request);
    }
}
