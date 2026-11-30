<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Push\PushService;
use App\Services\SitioInformativoService;

/**
 * Inicio público de la app (sin sesión). Es información pública; solo lectura y con límite de
 * consultas por IP:
 *  - novedades: carrusel de las novedades del instituto publicadas desde Ohana (máximo 3, 7 días
 *    cada una; la app las guarda para verlas sin internet y quita cada una al vencer
 *    "mostrar_hasta");
 *  - noticias y carreras: copia del sitio informativo.
 */
class PublicoController extends Controller
{
    public function portada()
    {
        return response()->json([
            'success' => true,
            'data'    => ['novedades' => PushService::carrusel()] + SitioInformativoService::portada(),
        ])->header('Cache-Control', 'public, max-age=60');
    }

    /** Una novedad (al tocar su notificación, aunque ya no esté en el carrusel). */
    public function novedad(int $id)
    {
        $novedad = PushService::novedadPublica($id);

        return $novedad
            ? response()->json(['success' => true, 'data' => $novedad])->header('Cache-Control', 'public, max-age=300')
            : response()->json(['success' => false, 'message' => 'La novedad no existe.'], 404);
    }
}
