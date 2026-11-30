<?php

namespace App\Services;

use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\SaldoAFavor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regla única para aplicar el dinero de un pago (caja, pago general, portal del estudiante y app):
 * cubre primero la obligación elegida y lo que sobra sigue un orden fijo:
 *   1. lo que bloquea una matrícula que espera pago para habilitarse (Pendiente_Pago): su
 *      matrícula → arrastres → reintegro → inscripción, empezando por la matrícula de la
 *      obligación elegida;
 *   2. todo lo demás (cuotas, saldo de validación, matrículas ya habilitadas), de lo que vence
 *      antes a lo que vence después.
 * Solo se cubren obligaciones que ya existen (las cuotas del próximo semestre se generan al
 * matricularse). Multas, certificados y otros valores se pagan eligiéndolos; el sobrante no va a
 * ellos.
 *
 * Cada parte es un pago normal con el mismo comprobante, enlazada al original con pago_origen_id.
 * El comprobante del estudiante se reparte al aprobarlo, con los datos de ese momento. Si ya no
 * queda a dónde aplicar algo, secretaría decide: es un duplicado (se rechaza) o es dinero nuevo
 * (lo que sobra queda como saldo a favor).
 */
class RepartoPagoService
{
    /** Tipos que reciben el sobrante y su orden dentro de una matrícula. */
    public const ORDEN = ['MATRICULA' => 1, 'ARRASTRE' => 2, 'REINTEGRO' => 3, 'INSCRIPCION' => 4, 'COLEGIATURA' => 5];

    /** Lo que se cobra para habilitar una matrícula (va primero si la matrícula espera pago). */
    public const BLOQUEAN = ['MATRICULA', 'ARRASTRE', 'REINTEGRO', 'INSCRIPCION'];

    public const ESTADOS_ABIERTOS = ['Pendiente', 'Parcial', 'Vencido'];

    public const CONCEPTOS = [
        'MATRICULA'   => 'Matrícula',
        'ARRASTRE'    => 'Arrastres',
        'REINTEGRO'   => 'Reintegro',
        'INSCRIPCION' => 'Inscripción',
        'COLEGIATURA' => 'Cuota',
        'MULTA'       => 'Multa',
        'OTROS'       => 'Otros valores',
    ];

    public const MENSAJE_LIMITE = 'Puedes adelantar solo las cuotas de tu semestre actual. Las del próximo semestre se generan cuando te matricules.';

    /** Diferencias menores a medio centavo cuentan como cero. */
    public const CENTAVO = 0.005;

    // =========================================================================
    // CÁLCULO (sin escribir nada)
    // =========================================================================

    /**
     * Obligaciones abiertas del estudiante con lo que les falta (solo cuentan pagos aprobados).
     *
     * @return Collection<int, array{obligacion: ObligacionesFinanciera, saldo: float}> por id
     */
    public static function saldosAbiertos(int $userId, bool $bloquear = false): Collection
    {
        // Las obligaciones se leen (y al registrar se bloquean) primero; lo pagado se suma en otra
        // consulta. Dentro de la misma consulta bloqueada, MySQL podría sumar con una foto anterior
        // y no ver un pago que otra operación (caja, otra aprobación) acaba de guardar.
        $obligaciones = ObligacionesFinanciera::where('user_id', $userId)
            ->whereIn('estado', self::ESTADOS_ABIERTOS)
            ->orderBy('id')
            ->when($bloquear, fn($q) => $q->lockForUpdate())
            ->get();
        if ($obligaciones->isEmpty()) return collect();

        $obligaciones->load(['periodo:id,code', 'matricula:id,estado']);

        // Con el bloqueo, lectura con bloqueo compartido: siempre ve lo último guardado
        $pagado = Pago::whereIn('obligacion_id', $obligaciones->modelKeys())
            ->where('estado', Pago::ESTADO_APROBADO)
            ->when($bloquear, fn($q) => $q->sharedLock())
            ->groupBy('obligacion_id')
            ->selectRaw('obligacion_id, SUM(monto) AS total')
            ->pluck('total', 'obligacion_id');

        return $obligaciones
            ->mapWithKeys(fn($ob) => [$ob->id => [
                'obligacion' => $ob,
                'saldo'      => round(max(0, (float) $ob->monto_final - (float) ($pagado[$ob->id] ?? 0)), 2),
            ]])
            ->filter(fn($fila) => $fila['saldo'] >= self::CENTAVO);
    }

    /** Ids en el orden en que se aplica el dinero: la elegida (si sigue abierta) y luego el orden fijo. */
    public static function orden(Collection $abiertas, ?int $elegidaId = null): array
    {
        $elegida = $elegidaId && $abiertas->has($elegidaId) ? $abiertas[$elegidaId]['obligacion'] : null;
        $matriculaElegida = $elegida?->matricula_id;

        $fijos = $abiertas
            ->filter(fn($f) => isset(self::ORDEN[$f['obligacion']->tipo]) && (int) $f['obligacion']->id !== (int) $elegidaId)
            ->sort(fn($a, $b) => self::clave($a['obligacion'], $matriculaElegida) <=> self::clave($b['obligacion'], $matriculaElegida))
            ->keys()
            ->all();

        return $elegida ? [(int) $elegidaId, ...$fijos] : $fijos;
    }

    /**
     * Reparte $monto siguiendo $orden y descuenta de $saldos (id => falta) lo que usa, para poder
     * encadenar varios comprobantes.
     *
     * @return array{partes: array<int, float>, sobrante: float}
     */
    public static function consumir(array &$saldos, array $orden, float $monto): array
    {
        $restante = round(max(0, $monto), 2);
        $partes   = [];

        foreach ($orden as $id) {
            if ($restante < self::CENTAVO) break;
            $falta = (float) ($saldos[$id] ?? 0);
            if ($falta < self::CENTAVO) continue;

            $abono       = round(min($restante, $falta), 2);
            $partes[$id] = $abono;
            $saldos[$id] = round($falta - $abono, 2);
            $restante    = round($restante - $abono, 2);
        }

        return ['partes' => $partes, 'sobrante' => $restante < self::CENTAVO ? 0.0 : $restante];
    }

    /**
     * Lo que el estudiante puede enviar eligiendo esta obligación y cómo se repartiría $monto.
     * Primero se descuentan sus comprobantes en revisión, porque se aprueban antes que este.
     *
     * @return array{maximo: float, en_revision: float, saldo_elegida: float, partes: list<array>, sobrante: float}
     */
    public static function simularEstudiante(int $userId, int $elegidaId, ?float $monto = null, bool $bloquear = false): array
    {
        $abiertas = self::saldosAbiertos($userId, $bloquear);
        $saldos   = $abiertas->map(fn($f) => $f['saldo'])->all();

        $pendientes = Pago::where('estado', Pago::ESTADO_PENDIENTE)
            ->whereHas('obligacion', fn($q) => $q->where('user_id', $userId))
            ->orderBy('id')
            ->get(['id', 'obligacion_id', 'monto']);
        foreach ($pendientes as $p) {
            self::consumir($saldos, self::orden($abiertas, (int) $p->obligacion_id), (float) $p->monto);
        }

        $orden  = self::orden($abiertas, $elegidaId);
        $maximo = round(array_sum(array_map(fn($id) => $saldos[$id] ?? 0, $orden)), 2);
        $antes  = $saldos;
        $r      = $monto !== null ? self::consumir($saldos, $orden, $monto) : ['partes' => [], 'sobrante' => 0.0];

        return [
            'maximo'        => $maximo,
            'en_revision'   => round((float) $pendientes->sum('monto'), 2),
            'saldo_elegida' => round((float) ($antes[$elegidaId] ?? 0), 2),
            'partes'        => self::describir($abiertas, $r['partes'], $antes),
            'sobrante'      => $r['sobrante'],
        ];
    }

    /** Cómo se aplicaría ahora un comprobante en revisión si secretaría lo aprueba. */
    public static function previaAprobacion(Pago $pago): array
    {
        $abiertas = self::saldosAbiertos((int) ObligacionesFinanciera::whereKey($pago->obligacion_id)->value('user_id'));
        $saldos   = $abiertas->map(fn($f) => $f['saldo'])->all();
        $antes    = $saldos;
        $r        = self::consumir($saldos, self::orden($abiertas, (int) $pago->obligacion_id), (float) $pago->monto);

        return [
            'monto'    => round((float) $pago->monto, 2),
            'partes'   => self::describir($abiertas, $r['partes'], $antes),
            'sobrante' => $r['sobrante'],
        ];
    }

    /** Reparto de un cobro en caja (sin escribir): la elegida o, con null, el pago general. */
    public static function previaCaja(int $userId, ?int $elegidaId, float $monto): array
    {
        $abiertas = self::saldosAbiertos($userId);
        $orden    = self::orden($abiertas, $elegidaId);
        $saldos   = $abiertas->map(fn($f) => $f['saldo'])->all();
        $antes    = $saldos;
        $r        = self::consumir($saldos, $orden, $monto);

        return [
            'alcance'  => round(array_sum(array_map(fn($id) => $antes[$id], $orden)), 2),
            'cantidad' => count($orden),
            'partes'   => self::describir($abiertas, $r['partes'], $antes),
            'sobrante' => $r['sobrante'],
        ];
    }

    /**
     * Lo que falta para habilitar la última matrícula en Pendiente_Pago (matrícula, arrastres,
     * reintegro) más su inscripción. null si no hay nada pendiente. Sirve para el botón
     * "Pagar matrícula" (un solo comprobante para todos los conceptos) y para el aviso del inicio
     * del portal y de la app. en_revision: lo que sus comprobantes pendientes cubrirían de ella.
     */
    public static function pendienteHabilitacion(int $userId): ?array
    {
        $matricula = Matricula::where('user_id', $userId)
            ->where('tipo', '!=', Matricula::TIPO_VALIDACION)
            ->where('estado', 'Pendiente_Pago')
            ->with('periodo:id,code')
            ->latest('id')
            ->first();
        if (! $matricula) return null;

        $abiertas     = self::saldosAbiertos($userId);
        $obligaciones = $abiertas
            ->filter(fn($f) => (int) $f['obligacion']->matricula_id === (int) $matricula->id
                && in_array($f['obligacion']->tipo, self::BLOQUEAN, true))
            ->sort(fn($a, $b) => self::clave($a['obligacion'], $matricula->id) <=> self::clave($b['obligacion'], $matricula->id))
            ->values();
        if ($obligaciones->isEmpty()) return null;

        $total = round((float) $obligaciones->sum('saldo'), 2);

        // En revisión: lo que sus comprobantes pendientes cubrirían de esta matrícula al aprobarse,
        // aunque se hayan enviado desde otra obligación (p. ej. el sobrante de una cuota)
        $saldos = $abiertas->map(fn($f) => $f['saldo'])->all();
        $ids    = $obligaciones->map(fn($f) => $f['obligacion']->id)->all();
        $enRevision = 0.0;
        $pendientes = Pago::where('estado', Pago::ESTADO_PENDIENTE)
            ->whereHas('obligacion', fn($q) => $q->where('user_id', $userId))
            ->orderBy('id')
            ->get(['id', 'obligacion_id', 'monto']);
        foreach ($pendientes as $p) {
            $partes = self::consumir($saldos, self::orden($abiertas, (int) $p->obligacion_id), (float) $p->monto)['partes'];
            $enRevision += array_sum(array_intersect_key($partes, array_flip($ids)));
        }
        $enRevision = round($enRevision, 2);

        return [
            'matricula'     => $matricula->code,
            'periodo'       => $matricula->periodo?->code,
            'obligacion_id' => $obligaciones->first()['obligacion']->id,
            'conceptos'     => $obligaciones->map(fn($f) => [
                'tipo'     => $f['obligacion']->tipo,
                'concepto' => self::concepto($f['obligacion']),
                'monto'    => $f['saldo'],
            ])->all(),
            'total'         => $total,
            'en_revision'   => $enRevision,
            'por_enviar'    => round(max(0, $total - $enRevision), 2),
        ];
    }

    // =========================================================================
    // REGISTRO
    // =========================================================================

    /**
     * Aprueba un comprobante del estudiante y lo reparte con los datos de este momento.
     *
     * @return array{pago: Pago, pagos: Collection, sobrante: float, saldo_a_favor: ?SaldoAFavor}
     * @throws \DomainException si ya se revisó, o si sobra dinero y no se indicó que es dinero nuevo
     */
    public static function aprobar(Pago $pago, bool $sobranteAFavor = false, ?string $observacion = null): array
    {
        // El estudiante se lee antes de abrir la transacción: dentro, lo primero son los bloqueos,
        // para que todas las lecturas siguientes vean lo último que guardaron caja u otra aprobación
        $userId = (int) ObligacionesFinanciera::whereKey(Pago::whereKey($pago->id)->value('obligacion_id'))->value('user_id');
        // Para la notificación: el monto del comprobante y qué matrículas esperaban este pago
        $montoComprobante = (float) Pago::whereKey($pago->id)->value('monto');
        $porHabilitar     = \App\Services\Push\PushAutomatico::matriculasPorHabilitar($userId);

        $resultado = DB::transaction(function () use ($pago, $userId, $sobranteAFavor, $observacion) {
            $pago = Pago::whereKey($pago->id)->lockForUpdate()->first();
            if (! $pago || $pago->estado !== Pago::ESTADO_PENDIENTE) {
                throw new \DomainException('Este comprobante ya fue revisado.');
            }

            $abiertas = self::saldosAbiertos($userId, bloquear: true);
            $original = ObligacionesFinanciera::where('user_id', $userId)->findOrFail($pago->obligacion_id);
            $saldos   = $abiertas->map(fn($f) => $f['saldo'])->all();
            $r        = self::consumir($saldos, self::orden($abiertas, $original->id), (float) $pago->monto);

            if ($r['sobrante'] > 0 && ! $sobranteAFavor) {
                throw new \DomainException(sprintf(
                    'Este comprobante supera en $%s lo que el estudiante debe hoy. Indica si es un pago duplicado o dinero nuevo.',
                    number_format($r['sobrante'], 2)
                ));
            }

            $descripcion = ($pago->descripcion ?? '') . ($observacion ? ' | Obs: ' . $observacion : '');
            if ($r['partes'] && array_key_first($r['partes']) !== $original->id) {
                $descripcion .= $original->estado === 'Invalidado'
                    ? ' | La obligación elegida ya no estaba vigente: se aplicó en orden a lo pendiente.'
                    : ' | La obligación elegida ya estaba pagada: se aplicó en orden a lo pendiente.';
            }
            if ($r['sobrante'] > 0) {
                $descripcion .= ' | $' . number_format($r['sobrante'], 2) . ' quedaron como saldo a favor.';
            }

            $pagos = self::aplicar($pago, $r['partes'], $abiertas, [
                'estado'      => Pago::ESTADO_APROBADO,
                'descripcion' => ltrim($descripcion, ' |'),
            ]);

            $saldo = $r['sobrante'] > 0 ? self::crearSaldoAFavor($pago, $original, $r['sobrante']) : null;

            // Si el dinero se movió a otras obligaciones, la elegida recalcula su estado
            if ((int) $pago->obligacion_id !== (int) $original->id) {
                $original->fresh()->actualizarEstado();
            }

            self::habilitar($pagos);

            return ['pago' => $pago->fresh(), 'pagos' => $pagos, 'sobrante' => $r['sobrante'], 'saldo_a_favor' => $saldo];
        });

        // Notificación push al estudiante (después de confirmar; nunca impide la aprobación)
        \App\Services\Push\PushAutomatico::pagoAprobado($userId, $resultado['pago'], $montoComprobante, $porHabilitar, enCaja: false);

        return $resultado;
    }

    /**
     * Pago registrado por secretaría (caja o pago general): queda aprobado y repartido al instante.
     *
     * @param  ?int  $elegidaId  null = pago general (solo el orden fijo)
     * @param  array{monto: float|string, metodo_pago: string, referencia?: ?string, descripcion?: ?string, comprobante_path?: ?string, serie?: string}  $datos
     * @return array{pago: Pago, pagos: Collection}
     * @throws ValidationException si no hay nada pendiente o el monto supera lo que se puede cubrir
     */
    public static function registrarEnCaja(int $userId, ?int $elegidaId, array $datos): array
    {
        $porHabilitar = \App\Services\Push\PushAutomatico::matriculasPorHabilitar($userId);

        $resultado = DB::transaction(function () use ($userId, $elegidaId, $datos) {
            $abiertas = self::saldosAbiertos($userId, bloquear: true);
            $orden    = self::orden($abiertas, $elegidaId);
            $saldos   = $abiertas->map(fn($f) => $f['saldo'])->all();
            $alcance  = round(array_sum(array_map(fn($id) => $saldos[$id], $orden)), 2);
            $monto    = round((float) $datos['monto'], 2);

            if (! $orden) {
                throw ValidationException::withMessages(['monto' => 'El estudiante no tiene valores pendientes.']);
            }
            if ($monto > $alcance + self::CENTAVO) {
                throw ValidationException::withMessages([
                    'monto' => sprintf('El monto supera lo que el estudiante debe ($%s).', number_format($alcance, 2)),
                ]);
            }

            $r       = self::consumir($saldos, $orden, $monto);
            $primera = array_key_first($r['partes']);
            $ob      = $abiertas[$primera]['obligacion'];
            $general = ($datos['serie'] ?? 'CP') === 'PG';

            $pago = Pago::create([
                'numero_comprobante' => Pago::numeroProvisional(),
                'codigo_referencia'  => ($datos['referencia'] ?? null) ?: null,
                'obligacion_id'      => $primera,
                'monto'              => $r['partes'][$primera],
                'metodo_pago'        => $datos['metodo_pago'],
                'estado'             => Pago::ESTADO_APROBADO,
                'numero_cuota'       => self::siguienteCuota($primera),
                'fecha_pago'         => now(),
                'descripcion'        => 'TEMP',
                'comprobante_path'   => $datos['comprobante_path'] ?? null,
            ]);

            $numero = $general
                ? 'ISTC-PG-' . now()->year . '-' . str_pad($pago->id, 5, '0', STR_PAD_LEFT)
                : 'ISTC-CP-' . $ob->tipo . '-' . now()->year . '-' . str_pad($pago->id, 5, '0', STR_PAD_LEFT);
            $pago->update([
                'numero_comprobante' => $numero,
                'descripcion'        => ($datos['descripcion'] ?? null) ?: ($general
                    ? 'Pago general — lote ' . $numero
                    : 'Cuota ' . $pago->numero_cuota . ' — ' . $ob->tipo),
            ]);

            $pagos = collect([$pago])->merge(self::crearPartes($pago, array_slice($r['partes'], 1, null, true), $abiertas, $general));
            self::habilitar($pagos);

            return ['pago' => $pago, 'pagos' => $pagos];
        });

        // Notificación push: "Registramos tu pago de $X en secretaría" (y matrícula habilitada)
        \App\Services\Push\PushAutomatico::pagoAprobado($userId, $resultado['pago'], round((float) $datos['monto'], 2), $porHabilitar, enCaja: true);

        return $resultado;
    }

    // =========================================================================
    // LECTURA DE UN COMPROBANTE YA REPARTIDO
    // =========================================================================

    /**
     * Cómo se aplicó un comprobante: el pago original, sus partes y lo que quedó a favor.
     *
     * @return array{total: float, lineas: list<array{concepto: string, monto: float}>}
     */
    public static function detalleComprobante(Pago $pago): array
    {
        $pagos = $pago->newCollection([$pago])
            ->merge($pago->partes()->where('estado', Pago::ESTADO_APROBADO)->orderBy('id')->get())
            ->filter(fn($p) => (float) $p->monto > 0);
        $pagos->load('obligacion');
        $numeros = self::numerosDeCuota($pagos->pluck('obligacion')->filter());

        $lineas = $pagos->map(fn($p) => [
            'concepto' => $p->obligacion ? self::concepto($p->obligacion, $numeros[$p->obligacion_id] ?? null) : 'Pago',
            'monto'    => round((float) $p->monto, 2),
        ])->values();

        $aFavor = round((float) SaldoAFavor::where('pago_id', $pago->id)->sum('monto'), 2);
        if ($aFavor > 0) {
            $lineas->push(['concepto' => 'Saldo a favor', 'monto' => $aFavor]);
        }

        return ['total' => round((float) $lineas->sum('monto'), 2), 'lineas' => $lineas->all()];
    }

    public static function concepto(ObligacionesFinanciera $ob, ?int $numeroCuota = null): string
    {
        if ($ob->tipo === 'COLEGIATURA') {
            return $numeroCuota ? 'Cuota ' . $numeroCuota : 'Cuota de colegiatura';
        }

        return self::CONCEPTOS[$ob->tipo] ?? ucfirst(mb_strtolower((string) $ob->tipo));
    }

    /**
     * Número de cada cuota dentro de su matrícula (1..5), contando también las ya pagadas.
     *
     * @param  Collection<int, ObligacionesFinanciera>  $obligaciones
     * @return array<int, int> id => número
     */
    public static function numerosDeCuota(Collection $obligaciones): array
    {
        $matriculas = $obligaciones->where('tipo', 'COLEGIATURA')->pluck('matricula_id')->filter()->unique()->values();
        if ($matriculas->isEmpty()) return [];

        $numeros = [];
        $cuotas  = ObligacionesFinanciera::whereIn('matricula_id', $matriculas)
            ->where('tipo', 'COLEGIATURA')
            ->where('estado', '!=', 'Invalidado')
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->get(['id', 'matricula_id']);
        foreach ($cuotas->groupBy('matricula_id') as $grupo) {
            foreach ($grupo->values() as $i => $cuota) {
                $numeros[$cuota->id] = $i + 1;
            }
        }

        return $numeros;
    }

    // =========================================================================
    // INTERNOS
    // =========================================================================

    /**
     * Posición en el orden. Primero lo que bloquea una matrícula que espera pago (la de la
     * obligación elegida antes que otras; dentro de cada una, matrícula → arrastres → reintegro →
     * inscripción); después todo lo demás por fecha de vencimiento.
     */
    private static function clave(ObligacionesFinanciera $ob, ?int $matriculaElegida = null): array
    {
        $fecha   = $ob->fecha_vencimiento?->format('Y-m-d') ?? '9999-12-31';
        $bloquea = in_array($ob->tipo, self::BLOQUEAN, true) && $ob->matricula?->estado === 'Pendiente_Pago';

        return $bloquea
            ? [0, (int) $ob->matricula_id === (int) $matriculaElegida ? 0 : 1, (int) $ob->matricula_id, self::ORDEN[$ob->tipo], $fecha, (int) $ob->id]
            : [1, 0, 0, $fecha, self::ORDEN[$ob->tipo] ?? 9, (int) $ob->id];
    }

    /** Partes del reparto listas para mostrar. */
    private static function describir(Collection $abiertas, array $partes, array $antes): array
    {
        if (! $partes) return [];

        $obligaciones = $abiertas->only(array_keys($partes))->map(fn($f) => $f['obligacion']);
        $numeros      = self::numerosDeCuota($obligaciones);

        return collect($partes)->map(function ($monto, $id) use ($obligaciones, $antes, $numeros) {
            $ob = $obligaciones[$id];

            return [
                'obligacion_id' => (int) $id,
                'tipo'          => $ob->tipo,
                'concepto'      => self::concepto($ob, $numeros[$id] ?? null),
                'periodo'       => $ob->periodo?->code,
                'vence'         => $ob->fecha_vencimiento?->format('d/m/Y'),
                'saldo'         => round((float) $antes[$id], 2),
                'monto'         => round((float) $monto, 2),
                'queda_pagado'  => $monto >= $antes[$id] - self::CENTAVO,
            ];
        })->values()->all();
    }

    /**
     * El pago original queda con la primera parte; el resto se crea como pagos enlazados.
     * Sin partes (no quedaba nada que cubrir) el original queda en $0 y todo pasa a saldo a favor.
     */
    private static function aplicar(Pago $pago, array $partes, Collection $abiertas, array $cambios): Collection
    {
        $primera = array_key_first($partes);
        $mueve   = $primera !== null && (int) $primera !== (int) $pago->obligacion_id;

        // La relación cargada apuntaría a la obligación anterior: el observer debe leer la nueva
        $pago->unsetRelation('obligacion');
        $pago->update($cambios + [
            'obligacion_id' => $primera ?? $pago->obligacion_id,
            'monto'         => $primera !== null ? $partes[$primera] : 0,
        ] + ($mueve ? ['numero_cuota' => self::siguienteCuota($primera)] : []));

        return collect([$pago])->merge(self::crearPartes($pago, array_slice($partes, 1, null, true), $abiertas, false));
    }

    private static function crearPartes(Pago $original, array $partes, Collection $abiertas, bool $general): Collection
    {
        $creadas = collect();
        $n       = 1;

        foreach ($partes as $id => $monto) {
            $n++;
            $ob = $abiertas[$id]['obligacion'];
            $concepto = mb_strtolower(self::concepto($ob, self::numerosDeCuota(collect([$ob]))[$id] ?? null));

            $creadas->push(Pago::create([
                'numero_comprobante' => $original->numero_comprobante . '-' . $n,
                'codigo_referencia'  => $original->codigo_referencia,
                'obligacion_id'      => $id,
                'monto'              => $monto,
                'metodo_pago'        => $original->metodo_pago,
                'estado'             => Pago::ESTADO_APROBADO,
                'numero_cuota'       => self::siguienteCuota($id),
                'fecha_pago'         => $original->fecha_pago,
                'descripcion'        => $general
                    ? 'Pago general — lote ' . $original->numero_comprobante . ' (' . $concepto . ')'
                    : 'Excedente del comprobante ' . $original->numero_comprobante . ' aplicado a ' . $concepto,
                'comprobante_path'   => $original->comprobante_path,
                'pago_origen_id'     => $original->id,
            ]));
        }

        return $creadas;
    }

    private static function siguienteCuota(int $obligacionId): int
    {
        return Pago::where('obligacion_id', $obligacionId)
            ->whereIn('estado', [Pago::ESTADO_APROBADO, Pago::ESTADO_PENDIENTE])
            ->count() + 1;
    }

    private static function crearSaldoAFavor(Pago $pago, ObligacionesFinanciera $obligacion, float $monto): SaldoAFavor
    {
        $carreraId = Matricula::whereKey($obligacion->matricula_id)->value('carrera_id')
            ?? Matricula::where('user_id', $obligacion->user_id)->latest('id')->value('carrera_id');

        return SaldoAFavor::create([
            'user_id'          => $obligacion->user_id,
            'carrera_id'       => $carreraId,
            'pago_id'          => $pago->id,
            'origen'           => SaldoAFavor::ORIGEN_EXCEDENTE_PAGO,
            'monto'            => $monto,
            'metodo_pago'      => $pago->metodo_pago,
            'fecha_pago'       => $pago->fecha_pago,
            'comprobante_path' => $pago->comprobante_path,
            'estado'           => SaldoAFavor::ESTADO_VIGENTE,
            'registrado_por'   => auth()->id(),
        ]);
    }

    /** Habilita las matrículas cuyos conceptos requeridos quedaron pagados con estos pagos. */
    private static function habilitar(Collection $pagos): void
    {
        ObligacionesFinanciera::whereIn('id', $pagos->pluck('obligacion_id')->unique())
            ->whereIn('tipo', ObligacionesFinanciera::TIPOS_HABILITACION)
            ->whereNotNull('matricula_id')
            ->pluck('matricula_id')
            ->unique()
            ->each(fn($id) => HabilitacionMatriculaService::verificar(Matricula::find($id)));
    }
}
