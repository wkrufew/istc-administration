<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'permisos' => \App\Http\Middleware\CheckPermission::class,
            'active'   => \App\Http\Middleware\EnsureUserIsActive::class,
            'estudiante' => \App\Http\Middleware\EnsureEsEstudiante::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {

        // =====================================================================
        // CAPA DE FALLBACK — solo actúa cuando las capas anteriores no capturan
        //
        // Flujo de autorización (de más específico a más general):
        //   1. Middleware `permisos`        → portero de rutas (redirige con swal)
        //   2. WithAuthorization trait       → Livewire (dispatch swal + return)
        //   3. Policies vía Gate::authorize()→ controladores (AuthorizationException)
        //   4. Este bloque                  → fallback para cualquier 403 que escape
        // =====================================================================

        // ── Helper: datos del SweetAlert de acceso denegado ────────────────
        $swalDenied = fn(string $detalle = '') => [
            'icon'              => 'error',
            'title'             => 'Acceso denegado',
            'text'              => $detalle ?: 'No tienes permiso para acceder a esta sección.',
            'confirmButtonText' => 'Entendido',
        ];

        // ── Helper: URL de redirección segura (evita bucle) ───────────────
        $safeRedirect = function () {
            $previous = url()->previous('');
            $current  = request()->fullUrl();

            if ($previous && $previous !== $current) {
                return $previous;
            }

            // Redirigir según el portal del usuario autenticado
            $user = auth()->user();
            if (! $user) {
                return route('login');
            }
            if ($user->can('acceso_administrativo')) {
                return route('administracion.administrativa.dashboard');
            }
            if ($user->can('acceso_docencia')) {
                return route('administracion.docencia.dashboard');
            }
            if ($user->can('acceso_estudiantil')) {
                return route('administracion.estudiantil.dashboard');
            }
            return route('login');
        };

        // ── 1. Spatie: middleware `permission:` ────────────────────────────
        $exceptions->render(function (
            \Spatie\Permission\Exceptions\UnauthorizedException $e,
            \Illuminate\Http\Request $request
        ) use ($swalDenied, $safeRedirect) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'No tienes permiso para acceder a esta sección.'], 403);
            }
            return redirect($safeRedirect())->with('swal', $swalDenied());
        });

        // ── 1b. Enlace firmado de un archivo privado vencido o alterado ───
        //    Se abre en otra pestaña o desde la app: un mensaje claro, sin redirigir
        $exceptions->render(function (
            \Illuminate\Routing\Exceptions\InvalidSignatureException $e,
            \Illuminate\Http\Request $request
        ) {
            $mensaje = 'El enlace del documento venció o no es válido. Vuelve a abrirlo desde el sistema.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $mensaje], 403)
                : response($mensaje, 403)->header('Content-Type', 'text/plain; charset=UTF-8');
        });

        // ── 2. abort_unless(…, 403) y abort(403) ─────────────────────────
        $exceptions->render(function (
            \Symfony\Component\HttpKernel\Exception\HttpException $e,
            \Illuminate\Http\Request $request
        ) use ($swalDenied, $safeRedirect) {
            if ($e->getStatusCode() !== 403) {
                return null; // dejar que Laravel maneje otros códigos normalmente
            }
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage() ?: 'Sin permisos.'], 403);
            }
            return redirect($safeRedirect())->with('swal', $swalDenied($e->getMessage()));
        });

        // ── 3. $this->authorize() en controladores / Livewire ────────────
        $exceptions->render(function (
            \Illuminate\Auth\Access\AuthorizationException $e,
            \Illuminate\Http\Request $request
        ) use ($swalDenied, $safeRedirect) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage() ?: 'Sin permisos.'], 403);
            }
            return redirect($safeRedirect())->with('swal', $swalDenied($e->getMessage()));
        });

        // ── API: "no encontrado" sin revelar nombres internos ─────────────
        // Laravel responde "No query results for model [App\Models\…]"; la app recibe un
        // mensaje genérico (tampoco se distingue si el registro existe pero es de otra persona).
        $exceptions->render(function (
            \Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e,
            \Illuminate\Http\Request $request
        ) {
            if (! $request->is('api/*')) {
                return null;
            }
            return response()->json(['success' => false, 'message' => 'No se encontró lo que buscas.'], 404);
        });

        // ── API: sesión de la app vencida o cerrada (la app muestra este mensaje) ──
        $exceptions->render(function (
            \Illuminate\Auth\AuthenticationException $e,
            \Illuminate\Http\Request $request
        ) {
            if (! $request->is('api/*')) {
                return null;
            }
            return response()->json(['success' => false, 'message' => 'Tu sesión expiró. Inicia sesión nuevamente.'], 401);
        });

        // ── 4. Sesión expirada (CSRF token inválido) ──────────────────────
        $exceptions->render(function (
            \Illuminate\Session\TokenMismatchException $e,
            \Illuminate\Http\Request $request
        ) {
            return redirect()->route('login')
                ->with('swal', [
                    'icon'              => 'warning',
                    'title'             => 'Sesión expirada',
                    'text'              => 'Tu sesión ha expirado por inactividad. Por favor, inicia sesión nuevamente.',
                    'confirmButtonText' => 'Iniciar sesión',
                ]);
        });

    })->create();
