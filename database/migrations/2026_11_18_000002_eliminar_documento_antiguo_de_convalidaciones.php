<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * El "documento validante" único se reemplazó por las 3 actas (convalidacion_documentos).
 * Decisión del instituto: esos archivos antiguos no tienen relevancia. Se borran del servidor y
 * se vacía la ruta en la tabla para que no quede apuntando a un archivo que ya no existe.
 * No se puede deshacer: el down() no recupera archivos.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('convalidaciones')
            ->whereNotNull('documento_path')
            ->orderBy('id')
            ->get(['id', 'documento_path'])
            ->each(function ($fila) {
                if ($fila->documento_path !== '') {
                    Storage::disk('public')->delete($fila->documento_path);
                }
                DB::table('convalidaciones')->where('id', $fila->id)->update(['documento_path' => null]);
            });
    }

    public function down(): void
    {
        // Los archivos borrados no se recuperan
    }
};
