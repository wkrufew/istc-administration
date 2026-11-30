<?php

namespace App\Http\Controllers\Administration;

use App\Http\Controllers\Controller;
use App\Models\ConvalidacionDocumento;
use Illuminate\Support\Facades\Storage;

/**
 * Abre un acta de validación de conocimientos. Están en el disco privado: solo se ven aquí,
 * y solo el personal que gestiona matrículas (las sube) o estudiantes (las consulta en la ficha).
 * El estudiante no tiene acceso.
 */
class ActaValidacionController extends Controller
{
    public function ver(ConvalidacionDocumento $documento)
    {
        $user = auth()->user();
        abort_unless($user && ($user->can('gestionar_matriculas') || $user->can('gestionar_estudiantes')), 403,
            'No tienes permiso para ver las actas de validación.');

        $disco = Storage::disk(ConvalidacionDocumento::DISCO);
        abort_unless($disco->exists($documento->archivo_path), 404, 'El archivo del acta no se encuentra.');

        return $disco->response($documento->archivo_path, $documento->nombre_original ?: $documento->nombreTipo() . '.pdf', [], 'inline');
    }
}
