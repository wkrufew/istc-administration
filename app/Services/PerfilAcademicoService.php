<?php

namespace App\Services;

use App\Models\BecaAplicada;
use App\Models\Carrera;
use App\Models\ConvenioAplicado;

/**
 * Lo que la app muestra del estudiante en su perfil y en el inicio:
 *  - ingreso: regular, validación de conocimientos o validación después de semestres regulares;
 *  - beneficios: beca activa y convenio vigente en el período de su carrera, con el descuento
 *    total en la colegiatura (se suman con tope de 100 %, como en BeneficiosService).
 * No incluye el porcentaje de discapacidad, documentos ni beneficios desactivados.
 */
class PerfilAcademicoService
{
    public static function ingreso(int $userId, Carrera $carrera): array
    {
        $estado = SaldoValidacionService::estadoConvalidacion($userId, $carrera->id);
        $total  = CalculoMatriculaService::semestresCarrera($carrera);

        [$tipo, $descripcion] = match (true) {
            $estado['es_convalidacion'] => ['validacion', 'Validación de conocimientos'],
            $estado['exonerados'] > 0   => ['validacion_parcial', 'Validación después de semestres regulares'],
            default                     => ['regular', 'Regular'],
        };

        return [
            'tipo'                 => $tipo,
            'descripcion'          => $descripcion,
            'semestres_carrera'    => $total,
            'semestres_exonerados' => $estado['exonerados'],
            'semestres_a_cursar'   => max(1, $total - $estado['exonerados']),
        ];
    }

    /** @return array{beca: ?array, convenio: ?array, descuento_total: float, aplica_a: string} */
    public static function beneficios(int $userId, ?int $periodoId): array
    {
        $beca = BecaAplicada::with('tipoBeca:id,nombre')
            ->where('user_id', $userId)->where('is_active', true)
            ->first(['id', 'tipo_beca_id', 'porcentaje_aplicado', 'fecha_asignacion']);

        $convenio = ConvenioAplicado::aplicablesEnPeriodo($userId, $periodoId)
            ->with('tipoConvenio:id,nombre')
            ->first(['id', 'tipo_convenio_id', 'porcentaje_aplicado', 'fecha_inicio', 'fecha_fin', 'periodo_id']);

        $pctBeca     = $beca ? (float) $beca->porcentaje_aplicado : 0.0;
        $pctConvenio = $convenio ? (float) $convenio->porcentaje_aplicado : 0.0;

        return [
            'beca' => $beca ? [
                'nombre'     => $beca->tipoBeca?->nombre ?? 'Beca',
                'porcentaje' => round($pctBeca, 2),
                'desde'      => $beca->fecha_asignacion?->format('d/m/Y'),
            ] : null,
            'convenio' => $convenio ? [
                'nombre'     => $convenio->tipoConvenio?->nombre ?? 'Convenio',
                'porcentaje' => round($pctConvenio, 2),
                'hasta'      => $convenio->fecha_fin?->format('d/m/Y'),
            ] : null,
            'descuento_total' => round(min(100, $pctBeca + $pctConvenio), 2),
            'aplica_a'        => 'colegiatura',
        ];
    }
}
