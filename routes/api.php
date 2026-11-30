<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Estudiante\ActaController;
use App\Http\Controllers\Api\Estudiante\AvisosController;
use App\Http\Controllers\Api\Estudiante\CalificacionesController;
use App\Http\Controllers\Api\Estudiante\DashboardController;
use App\Http\Controllers\Api\Estudiante\HorariosController;
use App\Http\Controllers\Api\Estudiante\NotificacionesController;
use App\Http\Controllers\Api\Estudiante\ObligacionesController;
use App\Http\Controllers\Api\Estudiante\PerfilController;
use App\Http\Controllers\Api\Estudiante\SolicitudesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — ISTC Administración (app móvil del estudiante)
|--------------------------------------------------------------------------
|
| Seguridad en capas:
|   1. throttle:api-login      → 5 intentos por minuto por correo + IP (30 por IP)
|   2. auth:sanctum            → token válido; vence a los 30 días
|   3. active                  → usuario con is_active = true
|   4. estudiante              → es estudiante de verdad (Super Admin nunca; Administrador
|                                solo si está matriculado)
|   5. throttle:api-estudiante → 60 consultas por minuto por estudiante
|   6. throttle:api-envios     → 10 envíos por minuto (pagos y solicitudes)
|
| Los límites están en AppServiceProvider::limitesApi().
|
*/

// ── Público (sin sesión) ──────────────────────────────────────────────────────
// Inicio de la app: novedades del instituto (Ohana), noticias y carreras del sitio (información pública)
Route::get('publico/portada', [\App\Http\Controllers\Api\PublicoController::class, 'portada'])
    ->middleware('throttle:api-publico');
Route::get('publico/novedades/{id}', [\App\Http\Controllers\Api\PublicoController::class, 'novedad'])
    ->whereNumber('id')
    ->middleware('throttle:api-publico');

// ── Autenticación ─────────────────────────────────────────────────────────────
Route::prefix('auth')->group(function () {

    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:api-login');

    Route::middleware(['auth:sanctum', 'throttle:api-estudiante', 'active'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me',     [AuthController::class, 'me']);
    });
});

// ── Portal estudiantil ────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'throttle:api-estudiante', 'active', 'estudiante'])
    ->prefix('estudiante')
    ->group(function () {

        // Dashboard
        Route::get('dashboard', [DashboardController::class, 'index']);

        // Perfil
        Route::get('perfil', [PerfilController::class, 'index']);

        // Calificaciones
        Route::get('calificaciones',             [CalificacionesController::class, 'periodos']);
        Route::get('calificaciones/{periodo_id}', [CalificacionesController::class, 'notas'])->whereNumber('periodo_id');

        // Acta oficial de calificaciones (malla curricular completa)
        Route::get('acta', [ActaController::class, 'index']);

        // Horarios
        Route::get('horarios',             [HorariosController::class, 'periodos']);
        Route::get('horarios/{periodo_id}', [HorariosController::class, 'horario'])->whereNumber('periodo_id');

        // Obligaciones financieras — resumen debe ir antes de {id}
        Route::get('obligaciones/resumen',         [ObligacionesController::class, 'resumen']);
        Route::get('obligaciones',                  [ObligacionesController::class, 'index']);
        Route::post('obligaciones/{id}/pagar',      [ObligacionesController::class, 'pagar'])
            ->whereNumber('id')
            ->middleware(['permission:ver_obligaciones_financieras', 'throttle:api-envios']);
        Route::get('obligaciones/{id}/historial',   [ObligacionesController::class, 'historial'])->whereNumber('id');
        // Antes de pagar: máximo y cómo se repartiría el monto (misma regla que la web)
        Route::get('obligaciones/{id}/reparto',     [ObligacionesController::class, 'reparto'])->whereNumber('id');

        // Avisos — leer-todos debe ir antes de {id}
        Route::get('avisos',                   [AvisosController::class, 'index']);
        Route::post('avisos/leer-todos',        [AvisosController::class, 'marcarTodosLeidos']);
        Route::post('avisos/{id}/leer',         [AvisosController::class, 'marcarLeido'])->whereNumber('id');

        // Solicitudes — tipos debe ir antes de {id}
        Route::get('solicitudes/tipos',  [SolicitudesController::class, 'tipos']);
        Route::get('solicitudes',        [SolicitudesController::class, 'index']);
        Route::post('solicitudes',       [SolicitudesController::class, 'store'])->middleware('throttle:api-envios');

        // Notificaciones push — celular y bandeja (30 días); leer-todas debe ir antes de {id}
        Route::post('dispositivo',               [NotificacionesController::class, 'registrarDispositivo'])->middleware('throttle:api-envios');
        Route::delete('dispositivo',             [NotificacionesController::class, 'quitarDispositivo']);
        Route::get('notificaciones',             [NotificacionesController::class, 'index']);
        Route::post('notificaciones/leer-todas', [NotificacionesController::class, 'leerTodas']);
        Route::post('notificaciones/{id}/leer',  [NotificacionesController::class, 'leer'])->whereNumber('id');
        Route::post('notificaciones/{id}/tocar', [NotificacionesController::class, 'tocar'])->whereNumber('id');
    });
