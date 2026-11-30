<?php

namespace App\Services;

use App\Models\Carrera;
use App\Models\Convalidacion;
use App\Models\Semestre;

/**
 * Fuente única del valor de matrícula. La matrícula de toda la carrera es el 10% de su costo
 * y se reparte entre los semestres que el estudiante realmente cursa.
 */
class CalculoMatriculaService
{
    public const PORCENTAJE_MATRICULA = 0.10;

    public static function semestresCarrera(Carrera $carrera): int
    {
        return $carrera->duracion_semestres > 0 ? (int) $carrera->duracion_semestres : 1;
    }

    public static function matriculaTotalCarrera(Carrera $carrera): float
    {
        return round((float) $carrera->costo_carrera * self::PORCENTAJE_MATRICULA, 2);
    }

    /**
     * @param float $fraccionRestante Parte de la matrícula total que aún falta cobrar
     *                                (1.0 salvo quien cursó semestres regulares antes de validar).
     */
    public static function matriculaPorSemestre(Carrera $carrera, int $semestresACursar, float $fraccionRestante = 1.0): float
    {
        return round(((float) $carrera->costo_carrera * self::PORCENTAJE_MATRICULA * $fraccionRestante) / max(1, $semestresACursar), 2);
    }

    /**
     * Colegiatura de toda la carrera, sin descuentos. Quien entra directo por validación de
     * conocimientos paga el Arancel Convalidación; si la carrera no lo tiene, el costo de la carrera.
     */
    public static function colegiaturaTotalCarrera(Carrera $carrera, bool $esConvalidacion): float
    {
        return self::usaArancelConvalidacion($carrera, $esConvalidacion)
            ? round((float) $carrera->costo_convalidacion, 2)
            : round((float) $carrera->costo_carrera, 2);
    }

    public static function usaArancelConvalidacion(Carrera $carrera, bool $esConvalidacion): bool
    {
        return $esConvalidacion && (float) $carrera->costo_convalidacion > 0;
    }

    /**
     * Valor de matrícula y colegiatura (sin descuentos) del semestre que se matricula: el total
     * de la carrera repartido entre los semestres que cursa. En el último semestre por cobrar se
     * cobra exactamente lo que falta, para que los totales cuadren al centavo ($280 ÷ 3 = 93.33,
     * 93.33 y 93.34).
     *
     * @return array{matricula: float, colegiatura: float, semestres: int, fraccion: float}
     */
    public static function montosSemestre(Carrera $carrera, ?int $userId, bool $esConvalidacion, int $exonerados, int $cursados): array
    {
        $total     = self::semestresCarrera($carrera);
        $fraccion  = ($total - $cursados) / $total;
        $semestres = max(1, $total - $exonerados - $cursados);

        $matricula   = self::matriculaPorSemestre($carrera, $semestres, $fraccion);
        $colegiatura = round(self::colegiaturaTotalCarrera($carrera, $esConvalidacion) * $fraccion / $semestres, 2);

        if ($userId) {
            $matricula = self::ajustarCentavos(
                $matricula,
                self::matriculaTotalCarrera($carrera) - self::matriculaGenerada($userId, $carrera->id)
            );
            $colegiatura = self::ajustarCentavos(
                $colegiatura,
                self::colegiaturaTotalCarrera($carrera, $esConvalidacion) - self::colegiaturaGenerada($userId, $carrera->id)
            );
        }

        return compact('matricula', 'colegiatura', 'semestres', 'fraccion');
    }

    /**
     * Si lo que falta cobrar difiere del valor normal solo por el redondeo, es el último semestre:
     * se cobra lo que falta. Cualquier otra diferencia no se toca (precios antiguos, retiros…).
     */
    public static function ajustarCentavos(float $valor, float $faltante): float
    {
        $faltante = round($faltante, 2);
        $diferencia = abs($faltante - $valor);

        return ($faltante > 0 && $diferencia > 0 && $diferencia <= 0.05) ? $faltante : $valor;
    }

    /** Matrícula ya generada al estudiante en la carrera (sin anuladas ni matrículas retiradas o canceladas). */
    public static function matriculaGenerada(int $userId, int $carreraId): float
    {
        return round((float) self::obligacionesQueCuentan($userId, $carreraId, 'MATRICULA')->sum('monto_original'), 2);
    }

    /** Colegiatura ya generada en la carrera, antes de becas y convenios (mismo criterio que la matrícula). */
    public static function colegiaturaGenerada(int $userId, int $carreraId): float
    {
        return round((float) self::obligacionesQueCuentan($userId, $carreraId, 'COLEGIATURA')->sum('monto_original'), 2);
    }

    /** Matrícula de la carrera que aún no se ha generado (la de los próximos semestres). */
    public static function matriculaPorGenerar(int $userId, Carrera $carrera): float
    {
        return max(0, round(self::matriculaTotalCarrera($carrera) - self::matriculaGenerada($userId, $carrera->id), 2));
    }

    /** Matrícula de la carrera ya pagada (lo cobrado en semestres anteriores, sin pasarse de cada valor). */
    public static function matriculaPagada(int $userId, int $carreraId): float
    {
        return round((float) self::obligacionesQueCuentan($userId, $carreraId, 'MATRICULA')->get()
            ->sum(fn($ob) => min((float) $ob->monto_final, (float) $ob->total_pagado)), 2);
    }

    /**
     * Obligaciones que cuentan para los totales de la carrera. Una matrícula retirada o cancelada
     * se vuelve a cobrar al reintegrarse, así que lo suyo no cuenta como parte de la carrera.
     */
    public static function obligacionesQueCuentan(int $userId, int $carreraId, string $tipo)
    {
        return \App\Models\ObligacionesFinanciera::where('user_id', $userId)
            ->where('tipo', $tipo)
            ->where('estado', '!=', 'Invalidado')
            ->whereHas('matricula', fn($q) => $q->where('carrera_id', $carreraId)->whereNotIn('estado', ['Retirada', 'Cancelada']));
    }

    /**
     * Valor de cada cuota tal como las genera la matrícula: iguales y la última absorbe el redondeo.
     *
     * @return array<int, float> cuota (1..n) => valor
     */
    public static function dividirEnCuotas(float $total, int $numCuotas = 5): array
    {
        $cuotas   = [];
        $restante = $total;
        for ($i = 1; $i <= $numCuotas; $i++) {
            $valor      = $i === $numCuotas ? round($restante, 2) : round($total / $numCuotas, 2);
            $restante  -= $valor;
            $cuotas[$i] = $valor;
        }
        return $cuotas;
    }

    /**
     * Valor de matrícula según cuántos semestres exonere en la validación de conocimientos,
     * y cuánto le faltaría completar respecto al pago inicial hecho en admisión.
     *
     * @return array<int, array{exonera:int, cursa:int, valor:float, diferencia:float}>
     */
    public static function escenariosValidacion(Carrera $carrera, float $pagoInicial): array
    {
        $total = self::semestresCarrera($carrera);
        $escenarios = [];

        for ($exonera = 0; $exonera < $total; $exonera++) {
            $cursa = $total - $exonera;
            $valor = self::matriculaPorSemestre($carrera, $cursa);
            $escenarios[] = [
                'exonera'    => $exonera,
                'cursa'      => $cursa,
                'valor'      => $valor,
                'diferencia' => max(0, round($valor - $pagoInicial, 2)),
            ];
        }

        return $escenarios;
    }

    /**
     * Semestres completos exonerados: todas sus materias activas aprobadas en la validación.
     *
     * @param array<int> $materiasAprobadas
     */
    public static function semestresExonerados(int $carreraId, array $materiasAprobadas): int
    {
        return Semestre::with(['materias' => fn($q) => $q->where('is_active', true)])
            ->where('carrera_id', $carreraId)
            ->where('is_active', true)
            ->get()
            ->filter(fn($semestre) => $semestre->materias->isNotEmpty()
                && $semestre->materias->every(fn($m) => in_array($m->id, $materiasAprobadas)))
            ->count();
    }

    public static function semestresExoneradosDeEstudiante(int $userId, int $carreraId): int
    {
        $convalidacion = Convalidacion::where('user_id', $userId)
            ->where('carrera_id', $carreraId)
            ->where('estado', 'Confirmada')
            ->with(['detalles' => fn($q) => $q->where('estado', 'Aprobado')])
            ->first();

        if (! $convalidacion) return 0;

        return self::semestresExonerados($carreraId, $convalidacion->detalles->pluck('materia_id')->all());
    }
}
