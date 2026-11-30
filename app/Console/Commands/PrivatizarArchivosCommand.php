<?php

namespace App\Console\Commands;

use App\Models\ExpedienteDocumento;
use App\Support\ArchivoPrivado;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Traslada los archivos personales del disco público (storage/app/public) al privado
 * (storage/app/private), con la misma ruta: nada cambia en la base de datos salvo el disco del
 * expediente que apuntaba a ellos. Se puede repetir sin riesgo: lo ya trasladado se salta y
 * nunca se sobrescribe un archivo. Con --revertir los devuelve al disco público.
 *
 * Corre solo al desplegar (lo llama una migración) y se puede ejecutar a mano.
 */
class PrivatizarArchivosCommand extends Command
{
    protected $signature = 'archivos:privatizar {--revertir : Devuelve los archivos al disco público}';

    protected $description = 'Traslada comprobantes y documentos personales al disco privado';

    public function handle(): int
    {
        [$origen, $destino] = $this->option('revertir') ? [ArchivoPrivado::DISCO, 'public'] : ['public', ArchivoPrivado::DISCO];
        $de = Storage::disk($origen);
        $a  = Storage::disk($destino);

        $movidos = 0;
        $saltados = 0;
        $errores = 0;

        foreach (ArchivoPrivado::CARPETAS as $carpeta) {
            $carpeta = rtrim($carpeta, '/');
            if (! $de->exists($carpeta)) continue;

            foreach ($de->allFiles($carpeta) as $ruta) {
                if (! ArchivoPrivado::esPrivada($ruta)) continue;

                if ($a->exists($ruta)) { // ya trasladado (o repetido): no se pisa
                    $saltados++;
                    continue;
                }

                try {
                    File::ensureDirectoryExists(dirname($a->path($ruta)));
                    // rename en el mismo disco físico: instantáneo y sin copiar el contenido
                    if (! File::move($de->path($ruta), $a->path($ruta))) {
                        throw new \RuntimeException('no se pudo mover');
                    }
                    $movidos++;
                } catch (\Throwable $e) {
                    $errores++;
                    $this->warn("No se trasladó {$ruta}: {$e->getMessage()}");
                }
            }
        }

        // El expediente guarda en qué disco está cada archivo (los traspasados desde admisión
        // quedaron como 'public'): se actualiza solo lo que quedó en el otro disco
        $actualizados = 0;
        ExpedienteDocumento::where('disco', $origen)->get(['id', 'archivo_path', 'disco'])
            ->each(function ($doc) use ($a, $de, $destino, &$actualizados) {
                if (ArchivoPrivado::esPrivada($doc->archivo_path) && $a->exists($doc->archivo_path) && ! $de->exists($doc->archivo_path)) {
                    $doc->update(['disco' => $destino]);
                    $actualizados++;
                }
            });

        $this->info("Archivos trasladados a '{$destino}': {$movidos}. Ya estaban: {$saltados}. Con error: {$errores}. Expediente actualizado: {$actualizados}.");

        // Con errores no se detiene el despliegue: esos archivos siguen abriéndose desde el disco
        // público (ArchivoPrivado los busca en los dos) y el comando se puede volver a correr
        return self::SUCCESS;
    }
}
