<?php

namespace App\Services;

use App\Models\AuditoriaGeneral;
use App\Models\Convalidacion;
use App\Models\ConvalidacionDocumento;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Las 3 actas de una validación de conocimientos (ConvalidacionDocumento::TIPOS). Opcionales,
 * se suben cuando se quiera y se pueden reemplazar o eliminar; el archivo anterior se borra del
 * servidor para no dejar archivos sueltos. Todo queda en auditoría (quién, qué acta, qué archivo).
 * El permiso (gestionar_matriculas) lo verifica quien llama. Solo PDF, máximo 5 MB.
 */
class ActaValidacionService
{
    /**
     * Sube el acta o reemplaza la que había.
     *
     * @throws \DomainException tipo no válido, no es PDF o pesa más de 5 MB
     */
    public static function subir(Convalidacion $convalidacion, string $tipo, UploadedFile $archivo): ConvalidacionDocumento
    {
        self::validarTipo($tipo);
        if (strtolower($archivo->getClientOriginalExtension()) !== 'pdf' || $archivo->getMimeType() !== 'application/pdf') {
            throw new \DomainException('El acta debe ser un archivo PDF.');
        }
        if ($archivo->getSize() > ConvalidacionDocumento::MAX_KB * 1024) {
            throw new \DomainException('El acta no puede pesar más de 5 MB.');
        }

        $nuevo = $archivo->store("convalidaciones/{$convalidacion->id}/actas", ConvalidacionDocumento::DISCO);

        try {
            [$documento, $anterior] = DB::transaction(function () use ($convalidacion, $tipo, $archivo, $nuevo) {
                $documento = ConvalidacionDocumento::where('convalidacion_id', $convalidacion->id)
                    ->where('tipo', $tipo)->lockForUpdate()->first();
                $anterior = $documento?->only(['archivo_path', 'nombre_original']);

                $datos = [
                    'archivo_path'    => $nuevo,
                    'nombre_original' => mb_substr($archivo->getClientOriginalName(), 0, 255),
                    'tamano'          => $archivo->getSize(),
                    'subido_por'      => auth()->id(),
                ];
                $documento
                    ? $documento->update($datos)
                    : $documento = ConvalidacionDocumento::create($datos + ['convalidacion_id' => $convalidacion->id, 'tipo' => $tipo]);

                self::auditar($convalidacion, $anterior ? 'updated' : 'created',
                    $anterior ? 'Reemplazó un acta de validación' : 'Subió un acta de validación',
                    $tipo, $anterior['nombre_original'] ?? null, $datos['nombre_original']);

                return [$documento, $anterior];
            });
        } catch (\Throwable $e) {
            Storage::disk(ConvalidacionDocumento::DISCO)->delete($nuevo); // no dejar el archivo nuevo suelto
            throw $e;
        }

        // El anterior se borra solo cuando el cambio ya quedó guardado
        if ($anterior && $anterior['archivo_path'] !== $nuevo) {
            Storage::disk(ConvalidacionDocumento::DISCO)->delete($anterior['archivo_path']);
        }

        return $documento;
    }

    /** @throws \DomainException si el acta no está subida */
    public static function eliminar(Convalidacion $convalidacion, string $tipo): void
    {
        self::validarTipo($tipo);

        $ruta = DB::transaction(function () use ($convalidacion, $tipo) {
            $documento = ConvalidacionDocumento::where('convalidacion_id', $convalidacion->id)
                ->where('tipo', $tipo)->lockForUpdate()->first();
            if (! $documento) {
                throw new \DomainException('Esa acta no está subida.');
            }

            $documento->delete();
            self::auditar($convalidacion, 'deleted', 'Eliminó un acta de validación', $tipo, $documento->nombre_original, null);

            return $documento->archivo_path;
        });

        Storage::disk(ConvalidacionDocumento::DISCO)->delete($ruta);
    }

    /** Al anular la validación (se borra con su matrícula): sus actas se van con ella. */
    public static function eliminarTodas(Convalidacion $convalidacion): void
    {
        $rutas = $convalidacion->documentos()->pluck('archivo_path')->all();
        $convalidacion->documentos()->delete();

        // Los archivos se borran solo si la anulación termina de guardarse
        if ($rutas) {
            DB::afterCommit(fn() => Storage::disk(ConvalidacionDocumento::DISCO)->delete($rutas));
        }
    }

    /**
     * Las 3 actas de una validación, subidas o no, en orden (para las vistas y el PDF).
     *
     * @return array<string, array{nombre: string, documento: ?ConvalidacionDocumento}>
     */
    public static function actas(Convalidacion $convalidacion): array
    {
        $subidas = $convalidacion->relationLoaded('documentos')
            ? $convalidacion->documentos
            : $convalidacion->documentos()->with('subidoPor:id,name')->get();

        return collect(ConvalidacionDocumento::TIPOS)
            ->map(fn($nombre, $tipo) => ['nombre' => $nombre, 'documento' => $subidas->firstWhere('tipo', $tipo)])
            ->all();
    }

    private static function validarTipo(string $tipo): void
    {
        if (! array_key_exists($tipo, ConvalidacionDocumento::TIPOS)) {
            throw new \DomainException('Tipo de acta no válido.');
        }
    }

    private static function auditar(Convalidacion $convalidacion, string $evento, string $accion, string $tipo, ?string $archivoAntes, ?string $archivoDespues): void
    {
        AuditoriaGeneral::create([
            'auditable_type'  => Convalidacion::class,
            'auditable_id'    => $convalidacion->id,
            'evento'          => $evento,
            'valores_antes'   => $archivoAntes ? ['acta' => ConvalidacionDocumento::TIPOS[$tipo], 'archivo' => $archivoAntes] : null,
            'valores_despues' => array_filter([
                'accion'        => $accion,
                'acta'          => ConvalidacionDocumento::TIPOS[$tipo],
                'archivo'       => $archivoDespues,
                'estudiante_id' => $convalidacion->user_id,
            ], fn($v) => $v !== null),
            'user_id'         => auth()->id(),
            'ip_address'      => request()?->ip(),
        ]);
    }
}
