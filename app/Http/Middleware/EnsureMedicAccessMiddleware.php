<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMedicAccessMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => __('messages.unauthenticated'),
            ], 401);
        }

        if ($user->hasRole('farmacia') && ! $user->hasAnyRole(['medic', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso denegado: este recurso es exclusivo para personal médico autorizado.',
            ], 403);
        }

        if (! $user->hasAnyRole(['medic', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso denegado: no posee permisos clínicos para esta operación.',
            ], 403);
        }

        return $next($request);
    }
}
