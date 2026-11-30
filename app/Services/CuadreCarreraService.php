<?php

namespace App\Services;

use App\Models\Carrera;
use App\Models\DetalleMatricula;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use Illuminate\Support\Collection;

/**
 * Cuadre de carrera: compara lo que el estudiante debe pagar en TODA la carrera con lo que el
 * sistema le ha generado y cobrado, para detectar errores (cobros repetidos, saldos que faltan).
 *
 *   Matrícula   esperada = 10% del costo de la carrera (igual para regular y validación).
 *   Colegiatura esperada = Arancel Convalidación si entró directo por validación; si no, el
 *                          costo de la carrera. Se compara antes de becas y convenios; los
 *                          descuentos se muestran aparte.
 * No cuentan: obligaciones invalidadas, matrículas retiradas o canceladas (se vuelven a cobrar
 * al reintegrarse), arrastres, reintegros, inscripción ni multas (son cargos aparte).
 * Compara con el precio ACTUAL de la carrera: si el precio cambió a mitad de carrera, lo marca.
 */
class CuadreCarreraService
{
    /** Diferencia que se acepta por redondeo. */
    public const TOLERANCIA = 0.10;

    public const ESTADOS = [
        'cobro_de_mas' => 'Cobro de más',
        'falta_cobrar' => 'Falta cobrar',
        'en_curso'     => 'En curso',
        'completo'     => 'Cuadra',
    ];

    /** Del más grave al menos grave. */
    private const PRIORIDAD = ['cobro_de_mas' => 3, 'falta_cobrar' => 2, 'en_curso' => 1, 'completo' => 0];

    /**
     * Cuadre de un estudiante en cada carrera en la que tiene matrículas.
     *
     * @return Collection<int, array>
     */
    public static function deEstudiante(int $userId): Collection
    {
        return Carrera::whereIn('id', Matricula::where('user_id', $userId)->select('carrera_id'))
            ->orderBy('name')
            ->get()
            ->map(fn(Carrera $c) => self::enCarrera($userId, $c));
    }

    /** Cuadre del estudiante en una carrera. */
    public static function enCarrera(int $userId, Carrera $carrera): array
    {
        $estado = SaldoValidacionService::estadoConvalidacion($userId, $carrera->id);

        $obligaciones = ObligacionesFinanciera::where('user_id', $userId)
            ->whereIn('tipo', ['MATRICULA', 'COLEGIATURA'])
            ->where('estado', '!=', 'Invalidado')
            ->whereHas('matricula', fn($q) => $q->where('carrera_id', $carrera->id)->whereNotIn('estado', ['Retirada', 'Cancelada']))
            ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', Pago::ESTADO_APROBADO)], 'monto')
            ->get();

        $retiradas = Matricula::where('user_id', $userId)->where('carrera_id', $carrera->id)
            ->whereIn('estado', ['Retirada', 'Cancelada'])->count();

        return self::calcular(
            $carrera,
            $estado,
            $obligaciones,
            self::arrastresDentroDeMatricula($obligaciones),
            SaldoAFavorService::disponibleTotal($userId),
            $retiradas,
            fn() => EstadoAcademicoService::estadoMalla($userId, $carrera->id)['completa']
        );
    }

    /**
     * Lo que el portal y la app muestran al estudiante de su carrera, sin el diagnóstico interno
     * de secretaría (cobro de más, falta cobrar): cuánto corresponde, cuánto pagó, qué tiene
     * pendiente y qué se cobrará en sus próximas matrículas.
     *  - La colegiatura que falta generar se estima al precio actual con su beca activa (la beca
     *    dura hasta que se revoca; el convenio cambia por período y no se proyecta).
     *  - saldo de la carrera (falta_total) = matrícula + colegiatura, menos el saldo a favor.
     *  - Los cargos aparte (arrastres, reintegro, inscripción, multas, certificados) van en
     *    otros_pendientes; total_por_pagar suma los dos.
     */
    public static function resumenParaEstudiante(int $userId, Carrera $carrera): array
    {
        $c   = self::enCarrera($userId, $carrera);
        $mat = $c['matricula'];
        $col = $c['colegiatura'];

        $pctBeca = min(100, (float) (\App\Models\BecaAplicada::where('user_id', $userId)->where('is_active', true)->value('porcentaje_aplicado') ?? 0));

        $matPorGenerar = max(0, round($mat['esperado'] - $mat['generado'], 2));
        $colPorGenerar = max(0, round(($col['esperado'] - $col['generado']) * (1 - $pctBeca / 100), 2));
        $falta         = max(0, round($mat['pendiente'] + $matPorGenerar + $col['pendiente'] + $colPorGenerar - $c['saldo_favor'], 2));

        // Cargos aparte que tiene abiertos (de cualquier período)
        $otros = RepartoPagoService::saldosAbiertos($userId)
            ->reject(fn($f) => in_array($f['obligacion']->tipo, ['MATRICULA', 'COLEGIATURA'], true))
            ->groupBy(fn($f) => $f['obligacion']->tipo)
            ->map(fn($grupo, $tipo) => [
                'tipo'     => $tipo,
                'concepto' => RepartoPagoService::concepto($grupo->first()['obligacion']),
                'monto'    => round((float) $grupo->sum('saldo'), 2),
            ])
            ->values();
        $otrosTotal = round((float) $otros->sum('monto'), 2);

        return [
            'carrera'       => $c['carrera'],
            'proceso'       => $c['proceso'],
            'semestres'     => $c['semestres'],
            'exonerados'    => $c['exonerados'],
            'matricula'     => [
                'total'       => $mat['esperado'],
                'pagado'      => $mat['pagado'],
                'pendiente'   => $mat['pendiente'],
                'por_generar' => $matPorGenerar,
            ],
            'colegiatura'   => [
                'total'          => $col['esperado'],
                'descuentos'     => $col['descuentos'],
                'pagado'         => $col['pagado'],
                'pendiente'      => $col['pendiente'],
                'por_generar'    => $colPorGenerar,
                'beca_porcentaje' => $pctBeca,
            ],
            'saldo_a_favor'   => $c['saldo_favor'],
            // Lo que le falta pagar de la carrera (matrícula + colegiatura, generado o por generar)
            'falta_total'     => $falta,
            'otros_pendientes' => $otrosTotal,
            'otros_detalle'   => $otros->all(),
            'total_por_pagar' => round($falta + $otrosTotal, 2),
        ];
    }

    /**
     * Estudiantes de una carrera con su cuadre (para el reporte). Con $soloProblemas, solo los
     * que tienen cobro de más o falta cobrar.
     */
    public static function deCarrera(Carrera $carrera, bool $soloProblemas = true, string $busqueda = ''): Collection
    {
        $usuarios = \App\Models\User::whereIn('id', Matricula::where('carrera_id', $carrera->id)->select('user_id'))
            ->when($busqueda, fn($q) => $q->where(fn($b) => $b->where('name', 'like', "%{$busqueda}%")->orWhere('cedula', 'like', "%{$busqueda}%")))
            ->orderBy('name')
            ->get(['id', 'name', 'cedula']);

        return $usuarios
            ->map(fn($u) => ['estudiante' => $u] + self::enCarrera($u->id, $carrera))
            ->when($soloProblemas, fn($c) => $c->filter(fn($fila) => in_array($fila['estado'], ['cobro_de_mas', 'falta_cobrar'], true)))
            ->sortByDesc(fn($fila) => self::PRIORIDAD[$fila['estado']])
            ->values();
    }

    /**
     * @param callable $mallaCompleta se consulta solo si hace falta (es la parte costosa)
     */
    private static function calcular(Carrera $carrera, array $estado, Collection $obligaciones, array $arrastresDentro,
                                     float $saldoFavor, int $retiradas, callable $mallaCompleta): array
    {
        $matriculas   = $obligaciones->where('tipo', 'MATRICULA');
        $colegiaturas = $obligaciones->where('tipo', 'COLEGIATURA');
        $pagado       = fn($o) => min((float) $o->monto_final, (float) $o->pagado);
        $pendiente    = fn($o) => max(0, round((float) $o->monto_final - (float) $o->pagado, 2));

        // Matrícula: en matrículas antiguas los arrastres iban dentro de la obligación MATRICULA
        $matEsperado  = CalculoMatriculaService::matriculaTotalCarrera($carrera);
        $matGenerado  = round($matriculas->sum(fn($o) => (float) $o->monto_original - ($arrastresDentro[$o->matricula_id] ?? 0)), 2);
        $matReservado = min($saldoFavor, max(0, round($matEsperado - $matGenerado, 2)));

        $colEsperado = CalculoMatriculaService::colegiaturaTotalCarrera($carrera, $estado['es_convalidacion']);
        $colGenerado = round($colegiaturas->sum(fn($o) => (float) $o->monto_original), 2);

        $malla = null; // se calcula una sola vez y solo si algo quedó corto
        $estadoDe = function (float $esperado, float $cubierto, float $generado) use (&$malla, $mallaCompleta): string {
            if ($generado - $esperado > self::TOLERANCIA) return 'cobro_de_mas';
            if ($esperado - $cubierto <= self::TOLERANCIA) return 'completo';
            $malla ??= (bool) $mallaCompleta();
            return $malla ? 'falta_cobrar' : 'en_curso';
        };

        $matEstado = $estadoDe($matEsperado, $matGenerado + $matReservado, $matGenerado);
        $colEstado = $estadoDe($colEsperado, $colGenerado, $colGenerado);
        $general   = self::PRIORIDAD[$matEstado] >= self::PRIORIDAD[$colEstado] ? $matEstado : $colEstado;

        $total = CalculoMatriculaService::semestresCarrera($carrera);

        return [
            'carrera_id'   => $carrera->id,
            'carrera'      => $carrera->name,
            'proceso'      => match (true) {
                $estado['es_convalidacion']  => 'Validación de conocimientos',
                $estado['exonerados'] > 0    => 'Validación después de semestres regulares',
                default                      => 'Regular',
            },
            'exonerados'   => $estado['exonerados'],
            'semestres'    => max(1, $total - $estado['exonerados']),
            'matriculas'   => $matriculas->pluck('matricula_id')->unique()->count(),
            'retiradas'    => $retiradas,
            'usa_arancel_convalidacion' => CalculoMatriculaService::usaArancelConvalidacion($carrera, $estado['es_convalidacion']),
            'matricula'    => [
                'esperado'   => $matEsperado,
                'generado'   => $matGenerado,
                'reservado'  => $matReservado,
                'pagado'     => round($matriculas->sum($pagado), 2),
                'pendiente'  => round($matriculas->sum($pendiente), 2),
                'diferencia' => round($matGenerado + $matReservado - $matEsperado, 2),
                'estado'     => $matEstado,
            ],
            'colegiatura'  => [
                'esperado'   => $colEsperado,
                'generado'   => $colGenerado,
                'descuentos' => round($colegiaturas->sum(fn($o) => (float) $o->descuento), 2),
                'pagado'     => round($colegiaturas->sum($pagado), 2),
                'pendiente'  => round($colegiaturas->sum($pendiente), 2),
                'diferencia' => round($colGenerado - $colEsperado, 2),
                'estado'     => $colEstado,
            ],
            'saldo_favor'  => $saldoFavor,
            'estado'       => $general,
            'estado_texto' => self::ESTADOS[$general],
            'explicacion'  => self::explicar($general, $matEstado, $colEstado),
        ];
    }

    /** Qué significa el estado, en palabras de secretaría. */
    private static function explicar(string $general, string $mat, string $col): string
    {
        $que = fn(string $estado) => collect(['matrícula' => $mat, 'colegiatura' => $col])
            ->filter(fn($e) => $e === $estado)->keys()->implode(' y ');

        return match ($general) {
            'cobro_de_mas' => 'Se generó más ' . $que('cobro_de_mas') . ' de lo que corresponde a la carrera. Revisa si hay una matrícula repetida o si cambió el precio de la carrera.',
            'falta_cobrar' => 'Ya no le quedan materias por cursar, pero falta generar parte de la ' . $que('falta_cobrar') . '. Revisa si falta su saldo de validación.',
            'en_curso'     => 'Le quedan semestres por matricular: lo que falta se cobrará en sus próximas matrículas.',
            default        => 'Lo generado coincide con lo que corresponde a la carrera.',
        };
    }

    /**
     * Matrículas antiguas sin obligación ARRASTRE: el costo de sus arrastres está dentro de la
     * obligación MATRICULA y hay que descontarlo para comparar solo la matrícula.
     *
     * @return array<int, float> matricula_id => costo de arrastres incluido
     */
    private static function arrastresDentroDeMatricula(Collection $obligaciones): array
    {
        $ids = $obligaciones->where('tipo', 'MATRICULA')->pluck('matricula_id')->unique();
        if ($ids->isEmpty()) return [];

        $conObligacionArrastre = ObligacionesFinanciera::whereIn('matricula_id', $ids)->where('tipo', 'ARRASTRE')
            ->pluck('matricula_id')->unique();

        return DetalleMatricula::whereIn('matricula_id', $ids->diff($conObligacionArrastre))
            ->where('tipo', 'Arrastre')
            ->selectRaw('matricula_id, SUM(costo_materia) as total')
            ->groupBy('matricula_id')
            ->pluck('total', 'matricula_id')
            ->map(fn($v) => round((float) $v, 2))
            ->all();
    }
}
