<?php

namespace App\Http\Middleware;

use App\Support\PerfilUsuario;
use Closure;
use Illuminate\Http\Request;

/**
 * Portal estudiantil de la app: solo quien de verdad es estudiante (misma regla que el sistema).
 * El Super Admin nunca, y el Administrador solo si está matriculado, aunque tengan todos los
 * permisos. Se revisa en cada consulta: si alguien deja de cumplirla, pierde el acceso al momento.
 */
class EnsureEsEstudiante
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (! $user || ! PerfilUsuario::esEstudiante($user)) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes acceso al portal estudiantil.',
            ], 403);
        }

        return $next($request);
    }
}
