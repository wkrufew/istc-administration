<?php

namespace App\Http\Controllers\Api\Estudiante;

use App\Http\Controllers\Controller;
use App\Models\NotificacionDestinatario;
use App\Services\Push\PushService;
use Illuminate\Http\Request;

/**
 * Notificaciones push en la app: registrar el celular y la bandeja (últimos 30 días).
 * Cada estudiante solo ve y marca sus propias notificaciones.
 */
class NotificacionesController extends Controller
{
    /** Al iniciar sesión (y cuando Firebase cambia el token): este celular recibe sus avisos. */
    public function registrarDispositivo(Request $request)
    {
        $datos = $request->validate([
            'token'       => ['required', 'string', 'min:20', 'max:512', 'regex:/^[A-Za-z0-9_:\-\.]+$/'],
            'plataforma'  => ['nullable', 'string', 'in:android,ios'],
            'app_version' => ['nullable', 'string', 'max:30'],
        ]);

        PushService::registrarDispositivo($request->user(), $datos['token'], $datos['plataforma'] ?? null, $datos['app_version'] ?? null);

        return response()->json(['success' => true, 'message' => 'Celular registrado para notificaciones.']);
    }

    /** Antes de cerrar sesión: este celular deja de recibir los avisos del estudiante. */
    public function quitarDispositivo(Request $request)
    {
        $datos = $request->validate(['token' => ['required', 'string', 'max:512']]);
        PushService::quitarDispositivo($request->user(), $datos['token']);

        return response()->json(['success' => true, 'message' => 'Celular quitado.']);
    }

    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $limite = min(50, max(1, (int) $request->get('limite', 30)));

        $pagina = NotificacionDestinatario::with('notificacion:id,tipo,titulo,cuerpo,detalle,imagen_path,destino,enviada_at,created_at')
            ->where('user_id', $userId)
            ->where('created_at', '>=', now()->subDays(PushService::DIAS_BANDEJA))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($limite);

        return response()->json([
            'success' => true,
            'data'    => [
                // id, tipo, titulo, cuerpo, detalle, imagen_url, pantalla, destino_id, url, fecha y leida
                'notificaciones' => $pagina->getCollection()->filter(fn($d) => $d->notificacion)->map(fn($d) =>
                    PushService::paraApp($d->notificacion) + ['leida' => $d->leida_at !== null]
                )->values(),
                'sin_leer'       => PushService::sinLeer($userId),
                'pagina'         => $pagina->currentPage(),
                'ultima_pagina'  => $pagina->lastPage(),
                'dias_guardadas' => PushService::DIAS_BANDEJA,
            ],
        ]);
    }

    public function leer(Request $request, int $id)
    {
        if (! PushService::marcarLeida($request->user(), $id)) {
            return response()->json(['success' => false, 'message' => 'Notificación no encontrada.'], 404);
        }

        return response()->json(['success' => true, 'sin_leer' => PushService::sinLeer($request->user()->id)]);
    }

    /** La tocó en la barra del celular (abre la app): cuenta como tocada y leída. */
    public function tocar(Request $request, int $id)
    {
        if (! PushService::marcarTocada($request->user(), $id)) {
            return response()->json(['success' => false, 'message' => 'Notificación no encontrada.'], 404);
        }

        return response()->json(['success' => true, 'sin_leer' => PushService::sinLeer($request->user()->id)]);
    }

    public function leerTodas(Request $request)
    {
        PushService::leerTodas($request->user());

        return response()->json(['success' => true, 'sin_leer' => 0]);
    }
}
