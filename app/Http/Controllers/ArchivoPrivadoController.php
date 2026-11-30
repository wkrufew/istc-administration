<?php

namespace App\Http\Controllers;

use App\Support\ArchivoPrivado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Abre un archivo privado con un enlace firmado (ver ArchivoPrivado). La firma (middleware
 * "signed") garantiza que el enlace lo generó el sistema para esa ruta y que no venció.
 */
class ArchivoPrivadoController extends Controller
{
    public function ver(Request $request)
    {
        $ruta = (string) $request->query('ruta', '');

        // Solo carpetas privadas conocidas (nunca rutas con "..")
        abort_unless(ArchivoPrivado::esPrivada($ruta), 404, 'El archivo no se encuentra.');

        $disco = ArchivoPrivado::discoDe($ruta);
        abort_unless($disco, 404, 'El archivo no se encuentra.');

        // inline: el navegador lo abre (PDF/imagen) en lugar de descargarlo
        return Storage::disk($disco)->response($ruta, basename($ruta), [
            'Cache-Control'          => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
