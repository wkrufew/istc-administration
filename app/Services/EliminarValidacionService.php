<?php

namespace App\Services;

use App\Models\AuditoriaGeneral;
use App\Models\Comunitaria;
use App\Models\Convalidacion;
use App\Models\DetalleMatricula;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\PracticaPreprofesional;
use App\Models\SaldoAFavor;
use Illuminate\Support\Facades\DB;

/**
 * Eliminar una validación de conocimientos registrada por error (materias o notas equivocadas)
 * para volver a registrarla bien. Se borra todo lo que generó: la validación, su matrícula interna
 * (ISTC-VAL-…), las materias con sus notas y las actas.
 *
 * Solo se permite si nada se construyó encima de ella:
 *  - ninguna matrícula regular creada después (el wizard la usa para exonerar semestres y fijar el
 *    precio). Las anteriores no bloquean: no dependen de ella;
 *  - ninguna práctica preprofesional o de vinculación registrada después (pudo contar los
 *    semestres exonerados);
 *  - nada de dinero ni retiros: ni saldo de validación vigente, ni pagos, ni saldo a favor nacido
 *    en ella, ni un retiro (pagos y retiros se borrarían en cascada con la matrícula).
 * El bloqueo dura lo que dure la causa: al anular esa matrícula o eliminar esa práctica, se puede.
 *
 * "Anular matrícula" usa las mismas reglas académicas (dependenciasPosteriores) para la matrícula
 * de validación. El permiso (gestionar_matriculas) lo verifica quien llama.
 */
class EliminarValidacionService
{
    /** Código que se escribe para confirmar: el de su matrícula interna (ISTC-VAL-…). */
    public static function codigo(Convalidacion $convalidacion): string
    {
        return $convalidacion->matricula?->code ?? ('VAL-' . $convalidacion->id);
    }

    /**
     * Lo que impide eliminarla, con la instrucción para resolverlo. Vacío = se puede eliminar.
     *
     * @return list<string>
     */
    public static function bloqueos(Convalidacion $convalidacion): array
    {
        $matricula = $convalidacion->matricula;

        $motivos = self::dependenciasPosteriores(
            $convalidacion->user_id,
            $matricula?->id,
            $convalidacion->created_at
        );

        if ($matricula) {
            $obligaciones = ObligacionesFinanciera::where('matricula_id', $matricula->id);

            if ((clone $obligaciones)->where('estado', '!=', 'Invalidado')->exists()) {
                $motivos[] = 'Tiene generado el saldo de validación (obligaciones de pago). Reviértelo primero en Matriculación.';
            }
            // Los pagos cuelgan de las obligaciones: se borrarían en cascada con ellas
            if (Pago::whereIn('obligacion_id', (clone $obligaciones)->select('id'))->exists()) {
                $motivos[] = 'El saldo de esta validación tiene pagos registrados. Se debe resolver primero con Tesorería.';
            }
            if (SaldoAFavor::where('matricula_origen_id', $matricula->id)->exists()) {
                $motivos[] = 'Tiene un saldo a favor que nació en esta validación. Se debe resolver primero con Tesorería.';
            }
            if (\App\Models\Retiro::where('matricula_id', $matricula->id)->exists()) {
                $motivos[] = 'Tiene un retiro registrado sobre esta validación. Se debe revisar primero en Matriculación.';
            }
        }

        return $motivos;
    }

    /**
     * Lo académico construido después de la validación: matrículas regulares y prácticas.
     * $matriculaValidacionId ordena por id (como el resto del sistema); sin él, por fecha.
     *
     * @return list<string>
     */
    public static function dependenciasPosteriores(int $userId, ?int $matriculaValidacionId, $desde): array
    {
        $motivos = [];

        $posterior = Matricula::where('user_id', $userId)
            ->where('tipo', '!=', Matricula::TIPO_VALIDACION)
            ->when(
                $matriculaValidacionId,
                fn($q) => $q->where('id', '>', $matriculaValidacionId),
                fn($q) => $q->where('created_at', '>=', $desde)
            )
            ->orderBy('id')
            ->first(['id', 'code']);

        if ($posterior) {
            $motivos[] = "Ya tiene la matrícula {$posterior->code}, creada después de esta validación (se calculó con ella). "
                . 'Si también está mal, anúlala primero en Matriculación.';
        }

        if ($desde) {
            if (PracticaPreprofesional::where('user_id', $userId)->where('created_at', '>=', $desde)->exists()) {
                $motivos[] = 'Tiene una práctica preprofesional registrada después de esta validación. Elimínala o corrígela primero en Prácticas preprofesionales.';
            }
            if (Comunitaria::where('user_id', $userId)->where('created_at', '>=', $desde)->exists()) {
                $motivos[] = 'Tiene una práctica de vinculación registrada después de esta validación. Elimínala o corrígela primero en Vinculación con la sociedad.';
            }
        }

        return $motivos;
    }

    /**
     * Borra la validación con todo lo que generó y deja el registro en auditoría.
     *
     * @throws \DomainException si el código no coincide, falta el motivo o algo la bloquea
     */
    public static function eliminar(Convalidacion $convalidacion, string $codigoIngresado, string $motivo): void
    {
        $motivo = mb_substr(trim($motivo), 0, 500);
        if (mb_strlen($motivo) < 5) {
            throw new \DomainException('Escribe el motivo (al menos 5 caracteres).');
        }

        DB::transaction(function () use ($convalidacion, $codigoIngresado, $motivo) {
            // Bloquear la fila: dos personas no pueden eliminarla a la vez
            $convalidacion = Convalidacion::with([
                'carrera:id,name', 'periodo:id,code', 'estudiante:id,name,cedula', 'registradoPor:id,name',
                'matricula', 'detalles.materia:id,name,code', 'documentos',
            ])->lockForUpdate()->find($convalidacion->id);

            if (! $convalidacion) {
                throw new \DomainException('La validación ya no existe.');
            }

            $codigo = self::codigo($convalidacion);
            if (mb_strtoupper(trim($codigoIngresado)) !== mb_strtoupper($codigo)) {
                throw new \DomainException('El código ingresado no coincide.');
            }

            if ($bloqueos = self::bloqueos($convalidacion)) {
                throw new \DomainException(implode(' ', $bloqueos));
            }

            $resumen = self::resumen($convalidacion, $codigo);
            $matricula = $convalidacion->matricula;

            ActaValidacionService::eliminarTodas($convalidacion); // los archivos, solo si esto se guarda
            $convalidacion->detalles()->delete();
            $convalidacion->delete();

            if ($matricula) {
                // Las notas se borran con sus detalles (llave foránea en cascada)
                DetalleMatricula::withTrashed()->where('matricula_id', $matricula->id)->forceDelete();
                // Solo pueden quedar obligaciones invalidadas sin pagos (lo demás bloquea)
                $matricula->obligacionesFinancieras()->delete();
                $matricula->forceDelete();
            }

            AuditoriaGeneral::create([
                'auditable_type'  => Convalidacion::class,
                'auditable_id'    => $convalidacion->id,
                'evento'          => 'deleted',
                'valores_antes'   => $resumen,
                'valores_despues' => [
                    'accion'        => 'Eliminó la validación de conocimientos',
                    'motivo'        => $motivo,
                    'estudiante_id' => $convalidacion->user_id,
                ],
                'user_id'         => auth()->id(),
                'ip_address'      => request()?->ip(),
            ]);
        });
    }

    /** Lo que se borra, en texto legible para la auditoría. */
    private static function resumen(Convalidacion $convalidacion, string $codigo): array
    {
        $materias = $convalidacion->detalles
            ->map(fn($d) => ($d->materia?->name ?? "Materia {$d->materia_id}") . ' ' . number_format((float) $d->nota, 2) . ' (' . $d->estado . ')')
            ->implode('; ');

        $actas = $convalidacion->documentos
            ->map(fn($doc) => \App\Models\ConvalidacionDocumento::TIPOS[$doc->tipo] ?? $doc->tipo)
            ->implode(', ');

        return [
            'codigo'        => $codigo,
            'estudiante'    => trim(($convalidacion->estudiante?->name ?? '') . ' ' . ($convalidacion->estudiante?->cedula ?? '')),
            'carrera'       => $convalidacion->carrera?->name,
            'periodo'       => $convalidacion->periodo?->code,
            'materias'      => $materias ?: 'Ninguna',
            'actas'         => $actas ?: 'Ninguna',
            'registrada_por' => trim(($convalidacion->registradoPor?->name ?? '—') . ' el ' . $convalidacion->created_at?->format('d/m/Y H:i')),
        ];
    }
}
