<?php

namespace App\Services;

use App\Models\Aspirante;
use App\Models\Carrera;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\SaldoAFavor;
use Illuminate\Support\Collection;

/**
 * Saldo a favor: dinero ya pagado que todavía no se aplicó. Regla única, en cada matrícula:
 *   1. cubre la matrícula de este semestre, luego sus arrastres y su reintegro (lo que la
 *      habilita, el mismo orden que RepartoPagoService);
 *   2. la inscripción, solo si esta matrícula la tiene (se cobra únicamente cuando su valor en
 *      Ajustes es mayor a cero; con $0 no existe y no se toca nada);
 *   3. queda reservado lo que necesitan las matrículas de los semestres que faltan, hasta
 *      completar la matrícula total de la carrera (pago adelantado);
 *   4. lo que sobre se abona a las cuotas de colegiatura de este semestre, en orden;
 *   5. si aún sobra (beca del 100%, cuotas ya cubiertas), sigue a favor para la próxima matrícula.
 * Sirve en cualquier carrera del estudiante (si se cambia de carrera, se aplica en la nueva). Lo
 * aplicado son pagos normales (con el comprobante, método y fecha del pago original) enlazados
 * con saldo_a_favor_id: anular una matrícula o revertir un saldo de validación devuelve al saldo
 * solo lo que esa matrícula usó.
 *
 * Orígenes: el pago de admisión, el excedente de un comprobante, lo pagado de lo que se anula al
 * retirarse y la diferencia de una beca sobre cuotas ya pagadas (moverASaldo).
 */
class SaldoAFavorService
{
    /**
     * Reparto sin escribir nada: lo usan la vista previa del asistente y la aplicación real.
     *
     * @param array<int|string, float> $saldosCuotas cuota => lo que le falta, en el orden de pago
     * @param float $saldoInscripcion lo que falta de la inscripción de esta matrícula (0 si no tiene)
     * @param float $saldoArrastre lo que falta de sus arrastres (0 si no tiene)
     * @param float $saldoReintegro lo que falta de su reintegro (0 si no tiene)
     * @return array{matricula: float, arrastre: float, reintegro: float, inscripcion: float, reserva: float, cuotas: array<int|string, float>, abonado_cuotas: float, sobrante: float, queda: float}
     */
    public static function distribuir(float $disponible, float $saldoMatricula, float $reservaFutura, array $saldosCuotas,
                                      float $saldoInscripcion = 0, float $saldoArrastre = 0, float $saldoReintegro = 0): array
    {
        $restante   = round(max(0, $disponible), 2);
        $aMatricula = round(min($restante, max(0, $saldoMatricula)), 2);
        $restante   = round($restante - $aMatricula, 2);

        $aArrastre = round(min($restante, max(0, $saldoArrastre)), 2);
        $restante  = round($restante - $aArrastre, 2);

        $aReintegro = round(min($restante, max(0, $saldoReintegro)), 2);
        $restante   = round($restante - $aReintegro, 2);

        $aInscripcion = round(min($restante, max(0, $saldoInscripcion)), 2);
        $restante     = round($restante - $aInscripcion, 2);

        $reserva    = round(min($restante, max(0, $reservaFutura)), 2);
        $paraCuotas = round($restante - $reserva, 2);

        $cuotas = [];
        foreach ($saldosCuotas as $clave => $falta) {
            if ($paraCuotas <= 0) break;
            $abono = round(min($paraCuotas, max(0, (float) $falta)), 2);
            if ($abono <= 0) continue; // cuota ya cubierta o en $0 (beca del 100%)
            $cuotas[$clave] = $abono;
            $paraCuotas     = round($paraCuotas - $abono, 2);
        }

        return [
            'matricula'      => $aMatricula,
            'arrastre'       => $aArrastre,
            'reintegro'      => $aReintegro,
            'inscripcion'    => $aInscripcion,
            'reserva'        => $reserva,
            'cuotas'         => $cuotas,
            'abonado_cuotas' => round(array_sum($cuotas), 2),
            'sobrante'       => $paraCuotas,
            'queda'          => round($reserva + $paraCuotas, 2),
        ];
    }

    /**
     * Primera matrícula de quien viene de admisión: su pago confirmado pasa a ser un saldo a favor
     * y se aplica a esta matrícula con la regla de arriba. Dentro de la transacción del asistente.
     */
    public static function desdePagoAdmision(Aspirante $aspirante, Matricula $matricula): ?array
    {
        $aspirante = Aspirante::whereKey($aspirante->id)->lockForUpdate()->first();
        if (! $aspirante || ! $aspirante->tienePagoAdmisionPorAplicar()) return null;

        $saldo = SaldoAFavor::create([
            'user_id'             => $matricula->user_id,
            'carrera_id'          => $matricula->carrera_id,
            'aspirante_id'        => $aspirante->id,
            'matricula_origen_id' => $matricula->id,
            'origen'              => SaldoAFavor::ORIGEN_PAGO_ADMISION,
            'monto'               => round((float) $aspirante->pago_monto, 2),
            'metodo_pago'         => $aspirante->pago_metodo ?: Pago::METODO_TRANSFERENCIA,
            'fecha_pago'          => $aspirante->pago_fecha ?? $aspirante->pago_verificado_at,
            'comprobante_path'    => $aspirante->pago_comprobante_path,
            'estado'              => SaldoAFavor::ESTADO_VIGENTE,
            'registrado_por'      => auth()->id(),
        ]);

        $resultado = self::aplicarAMatricula($matricula);
        if (! $resultado) return null;

        // El pago de matrícula hecho con su dinero (o, si no hubo, el primero que se registró)
        $primerPago = Pago::where('saldo_a_favor_id', $saldo->id)
            ->orderByRaw("CASE WHEN obligacion_id = ? THEN 0 ELSE 1 END", [$resultado['obligacion_id'] ?? 0])
            ->orderBy('id')
            ->first();
        $aspirante->update(['pago_aplicado_id' => $primerPago?->id]);

        return $resultado + ['origen' => 'admision', 'pago_admision' => (float) $saldo->monto];
    }

    /**
     * Aplica los saldos vigentes del estudiante a una matrícula recién creada. null si no tiene.
     *
     * @return array{origen: string, aplicado: float, inscripcion: float, abonado: float, cuotas: array<int, float>, reservado: float, queda: float, estado: string, faltante: float, obligacion_id: ?int}|null
     */
    public static function aplicarAMatricula(Matricula $matricula): ?array
    {
        $saldos = self::vigentes($matricula->user_id, bloquear: true);
        if ($saldos->isEmpty()) return null;

        $carrera = Carrera::find($matricula->carrera_id);
        $obligMatricula = ObligacionesFinanciera::where('matricula_id', $matricula->id)
            ->where('tipo', 'MATRICULA')
            ->where('estado', '!=', 'Invalidado')
            ->first();
        // Solo existe si el valor de inscripción en Ajustes es mayor a cero
        $obligInscripcion = ObligacionesFinanciera::where('matricula_id', $matricula->id)
            ->where('tipo', 'INSCRIPCION')
            ->whereIn('estado', ['Pendiente', 'Parcial'])
            ->first();
        // Arrastres y reintegro también habilitan la matrícula: el saldo los cubre después de la matrícula
        $obligArrastre = ObligacionesFinanciera::where('matricula_id', $matricula->id)
            ->where('tipo', 'ARRASTRE')
            ->whereIn('estado', ['Pendiente', 'Parcial'])
            ->first();
        $obligReintegro = ObligacionesFinanciera::where('matricula_id', $matricula->id)
            ->where('tipo', 'REINTEGRO')
            ->whereIn('estado', ['Pendiente', 'Parcial'])
            ->first();
        $cuotas = ObligacionesFinanciera::where('matricula_id', $matricula->id)
            ->where('tipo', 'COLEGIATURA')
            ->whereIn('estado', ['Pendiente', 'Parcial'])
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->get();
        // Número de cada cuota dentro de la matrícula (1..5), aunque alguna ya esté pagada
        $numeroCuota = ObligacionesFinanciera::where('matricula_id', $matricula->id)
            ->where('tipo', 'COLEGIATURA')
            ->where('estado', '!=', 'Invalidado')
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->pluck('id')
            ->flip()
            ->map(fn($i) => $i + 1);

        // Las matrículas de los próximos semestres (la de este ya está generada)
        $reserva  = $carrera ? CalculoMatriculaService::matriculaPorGenerar($matricula->user_id, $carrera) : 0;
        $aplicado    = 0.0;
        $arrastre    = 0.0;
        $reintegro   = 0.0;
        $inscripcion = 0.0;
        $porCuota    = [];

        foreach ($saldos as $saldo) {
            $disponible = $saldo->disponible();
            if ($disponible <= 0) { $saldo->recalcularEstado(); continue; }

            $reparto = self::distribuir(
                $disponible,
                $obligMatricula ? (float) $obligMatricula->fresh()->saldo : 0,
                $reserva,
                $cuotas->mapWithKeys(fn($c) => [$c->id => (float) $c->fresh()->saldo])->all(),
                $obligInscripcion ? (float) $obligInscripcion->fresh()->saldo : 0,
                $obligArrastre ? (float) $obligArrastre->fresh()->saldo : 0,
                $obligReintegro ? (float) $obligReintegro->fresh()->saldo : 0
            );

            $esOrigen = (int) $saldo->matricula_origen_id === (int) $matricula->id;

            if ($reparto['matricula'] > 0) {
                self::registrarPago($saldo, $obligMatricula, $reparto['matricula'], $esOrigen
                    ? 'Pago de matrícula realizado en admisión (verificado por secretaría)'
                    : 'Matrícula cubierta con el pago adelantado (' . mb_strtolower($saldo->origenLabel()) . ')');
                $aplicado = round($aplicado + $reparto['matricula'], 2);
            }

            $origenTexto = $esOrigen ? 'pago de admisión' : 'saldo a favor (' . mb_strtolower($saldo->origenLabel()) . ')';
            if ($reparto['arrastre'] > 0) {
                self::registrarPago($saldo, $obligArrastre, $reparto['arrastre'], 'Arrastres cubiertos con el ' . $origenTexto);
                $arrastre = round($arrastre + $reparto['arrastre'], 2);
            }
            if ($reparto['reintegro'] > 0) {
                self::registrarPago($saldo, $obligReintegro, $reparto['reintegro'], 'Reintegro cubierto con el ' . $origenTexto);
                $reintegro = round($reintegro + $reparto['reintegro'], 2);
            }

            if ($reparto['inscripcion'] > 0) {
                self::registrarPago($saldo, $obligInscripcion, $reparto['inscripcion'], 'Inscripción cubierta con el '
                    . ($esOrigen ? 'pago de admisión' : 'saldo a favor (' . mb_strtolower($saldo->origenLabel()) . ')'));
                $inscripcion = round($inscripcion + $reparto['inscripcion'], 2);
            }

            foreach ($reparto['cuotas'] as $cuotaId => $abono) {
                self::registrarPago($saldo, $cuotas->firstWhere('id', $cuotaId), $abono, $esOrigen
                    ? 'Excedente del pago de admisión abonado a la colegiatura'
                    : 'Saldo a favor (' . mb_strtolower($saldo->origenLabel()) . ') abonado a la colegiatura');
                $n = $numeroCuota[$cuotaId];
                $porCuota[$n] = round(($porCuota[$n] ?? 0) + $abono, 2);
            }

            $reserva = max(0, round($reserva - $reparto['reserva'], 2));
            $saldo->recalcularEstado();
        }

        $habilitada = HabilitacionMatriculaService::verificar($matricula->fresh());
        $queda      = self::disponibleTotal($matricula->user_id);
        ksort($porCuota);

        return [
            'origen'        => 'saldo',
            'aplicado'      => $aplicado,
            'arrastre'      => $arrastre,
            'reintegro'     => $reintegro,
            'inscripcion'   => $inscripcion,
            'abonado'       => round(array_sum($porCuota), 2),
            'cuotas'        => $porCuota,
            // Lo que queda a favor: primero cubre las matrículas por venir
            'reservado'     => $carrera ? min($queda, CalculoMatriculaService::matriculaPorGenerar($matricula->user_id, $carrera)) : 0,
            'queda'         => $queda,
            'estado'        => $habilitada ? 'Pagado' : 'Parcial',
            'faltante'      => HabilitacionMatriculaService::saldoPendiente($matricula->id),
            'obligacion_id' => $obligMatricula?->id,
        ];
    }

    /**
     * Saldos vigentes del estudiante, del más antiguo al más nuevo. Sirven en cualquier carrera:
     * carrera_id solo indica dónde se originó (si cambia de carrera, el dinero lo sigue).
     */
    public static function vigentes(int $userId, bool $bloquear = false): Collection
    {
        return SaldoAFavor::vigentes()
            ->where('user_id', $userId)
            ->orderBy('id')
            ->when($bloquear, fn($q) => $q->lockForUpdate())
            ->get();
    }

    public static function disponibleTotal(int $userId): float
    {
        return round(self::vigentes($userId)->sum(fn(SaldoAFavor $s) => $s->disponible()), 2);
    }

    /**
     * Devuelve a sus saldos lo que estos pagos tomaron (los borra) y recalcula esos saldos.
     * Para deshacer una obligación que se cubrió con saldo a favor (p. ej. revertir un saldo de
     * validación). Los pagos que no salieron de un saldo no se tocan.
     */
    public static function devolverPagos(Collection $pagos): float
    {
        $deSaldo = $pagos->filter(fn(Pago $p) => $p->saldo_a_favor_id);
        $monto   = round((float) $deSaldo->where('estado', Pago::ESTADO_APROBADO)->sum('monto'), 2);
        $saldos  = $deSaldo->pluck('saldo_a_favor_id')->unique();

        $deSaldo->each->delete(); // PagoObserver recalcula cada obligación; queda en auditoría
        SaldoAFavor::whereIn('id', $saldos)->get()->each->recalcularEstado();

        return $monto;
    }

    /**
     * Devolución u otro motivo: lo disponible deja de aplicarse. Lo ya usado no cambia.
     * El permiso (cancelar_matriculas) lo verifica quien llama.
     */
    public static function anular(SaldoAFavor $saldo, string $motivo): SaldoAFavor
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw new \DomainException('Indica el motivo de la anulación (mínimo 5 caracteres).');
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($saldo, $motivo) {
            $saldo = SaldoAFavor::whereKey($saldo->id)->lockForUpdate()->firstOrFail();
            if ($saldo->estado === SaldoAFavor::ESTADO_ANULADO) {
                throw new \DomainException('Este saldo a favor ya está anulado.');
            }

            $disponible = $saldo->disponible();
            if ($disponible <= 0) {
                throw new \DomainException('Este saldo a favor ya se usó por completo: no queda nada que anular.');
            }

            $saldo->update([
                'estado'           => SaldoAFavor::ESTADO_ANULADO,
                'monto_anulado'    => $disponible,
                'motivo_anulacion' => $motivo,
                'anulado_por'      => auth()->id(),
                'anulado_at'       => now(),
            ]);

            return $saldo;
        });
    }

    /**
     * Por qué no se puede anular una matrícula por los saldos que nacieron en ella (null = se puede).
     * Al anularla, ese saldo se borra y el pago de admisión vuelve a quedar por aplicar completo,
     * así que no se permite si el saldo ya se usó en otra matrícula o si se anuló (devolución):
     * se volvería a aplicar dinero que ya se usó o que ya se devolvió.
     */
    public static function bloqueoAnulacion(Matricula $matricula): ?string
    {
        $saldos = SaldoAFavor::where('matricula_origen_id', $matricula->id)->get();
        if ($saldos->isEmpty()) return null;

        if ($anulado = $saldos->firstWhere('estado', SaldoAFavor::ESTADO_ANULADO)) {
            return 'El saldo a favor que nació en esta matrícula se anuló ($' . number_format((float) $anulado->monto_anulado, 2)
                . ': ' . $anulado->motivo_anulacion . '). Si se anula la matrícula, el pago de admisión volvería a aplicarse completo, '
                . 'incluido lo que ya se devolvió.';
        }

        $usadoEn = Pago::whereIn('saldo_a_favor_id', $saldos->pluck('id'))
            ->whereHas('obligacion', fn($q) => $q->where('matricula_id', '!=', $matricula->id))
            ->with('obligacion.matricula:id,code')
            ->first();

        return $usadoEn
            ? 'El pago de admisión aplicado en esta matrícula ya cubrió la matrícula ' . ($usadoEn->obligacion?->matricula?->code ?? 'de otro período')
                . '. Anula primero esa matrícula.'
            : null;
    }

    /**
     * Saca de una obligación $monto ya pagado y lo deja a favor del estudiante (retiro, beca sobre
     * cuotas ya pagadas). Se toma de los pagos más recientes:
     *  - lo que vino de un saldo a favor vuelve a ese saldo (el pago baja o se borra);
     *  - lo pagado con dinero nuevo crea un saldo con la fecha, el método y el comprobante de ese
     *    pago, y el pago baja ese monto (así el dinero no se cuenta dos veces).
     * Quien llama recalcula o invalida la obligación. Devuelve lo que se movió.
     */
    public static function moverASaldo(ObligacionesFinanciera $obligacion, float $monto, string $origen, string $nota): float
    {
        $restante = round($monto, 2);
        if ($restante <= 0) return 0.0;

        $carreraId = Matricula::whereKey($obligacion->matricula_id)->value('carrera_id')
            ?? Matricula::where('user_id', $obligacion->user_id)->latest('id')->value('carrera_id');

        $pagos = Pago::where('obligacion_id', $obligacion->id)
            ->where('estado', Pago::ESTADO_APROBADO)
            ->where('monto', '>', 0)
            ->orderByDesc('fecha_pago')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get();

        foreach ($pagos as $pago) {
            if ($restante <= 0) break;

            $tomado = round(min($restante, (float) $pago->monto), 2);
            $queda  = round((float) $pago->monto - $tomado, 2);
            $texto  = ' | $' . number_format($tomado, 2) . ' pasaron a saldo a favor (' . $nota . ').';

            if ($pago->saldo_a_favor_id) {
                $saldoId = $pago->saldo_a_favor_id;
                $queda > 0
                    ? $pago->update(['monto' => $queda, 'descripcion' => $pago->descripcion . $texto])
                    : $pago->delete(); // vuelve completo a su saldo; queda en la auditoría
                SaldoAFavor::find($saldoId)?->recalcularEstado();
            } else {
                $pago->update(['monto' => $queda, 'descripcion' => $pago->descripcion . $texto]);
                SaldoAFavor::create([
                    'user_id'          => $obligacion->user_id,
                    'carrera_id'       => $carreraId,
                    'pago_id'          => $pago->id,
                    'origen'           => $origen,
                    'monto'            => $tomado,
                    'metodo_pago'      => $pago->metodo_pago,
                    'fecha_pago'       => $pago->fecha_pago,
                    'comprobante_path' => $pago->comprobante_path,
                    'estado'           => SaldoAFavor::ESTADO_VIGENTE,
                    'registrado_por'   => auth()->id(),
                ]);
            }

            $restante = round($restante - $tomado, 2);
        }

        return round($monto - max(0, $restante), 2);
    }

    /**
     * Al retirarse: se anulan las obligaciones abiertas de la matrícula y las cuotas de colegiatura
     * que vencen después del retiro aunque ya estén pagadas (pagadas por adelantado). Lo que el
     * estudiante pagó de todas ellas queda a su favor. Devuelve el total que quedó a favor.
     */
    public static function liberarPorRetiro(Matricula $matricula, \DateTimeInterface $fechaRetiro): float
    {
        $obligaciones = ObligacionesFinanciera::where('matricula_id', $matricula->id)
            ->where(fn($q) => $q
                ->whereIn('estado', ['Pendiente', 'Parcial', 'Vencido'])
                ->orWhere(fn($q2) => $q2->where('tipo', 'COLEGIATURA')
                    ->where('estado', 'Pagado')
                    ->whereDate('fecha_vencimiento', '>', $fechaRetiro->format('Y-m-d'))))
            ->lockForUpdate()
            ->get();

        $total = 0.0;
        foreach ($obligaciones as $obligacion) {
            $pagado = round((float) Pago::where('obligacion_id', $obligacion->id)
                ->where('estado', Pago::ESTADO_APROBADO)
                ->sum('monto'), 2);
            $total += self::moverASaldo($obligacion, $pagado, SaldoAFavor::ORIGEN_RETIRO, 'retiro de la matrícula ' . $matricula->code);

            // Uno por uno para que cada cambio quede en la auditoría
            $obligacion->update(['estado' => 'Invalidado']);
        }

        return round($total, 2);
    }

    private static function registrarPago(SaldoAFavor $saldo, ObligacionesFinanciera $obligacion, float $monto, string $descripcion): Pago
    {
        $pago = Pago::create([
            'numero_comprobante' => Pago::numeroProvisional(),
            'obligacion_id'      => $obligacion->id,
            'monto'              => $monto,
            'metodo_pago'        => $saldo->metodo_pago ?: Pago::METODO_TRANSFERENCIA,
            'estado'             => Pago::ESTADO_APROBADO,
            'numero_cuota'       => Pago::where('obligacion_id', $obligacion->id)
                ->whereIn('estado', [Pago::ESTADO_APROBADO, Pago::ESTADO_PENDIENTE])
                ->count() + 1,
            // El dinero entró el día del pago original, no hoy
            'fecha_pago'         => $saldo->fecha_pago ?? $saldo->created_at,
            'descripcion'        => $descripcion,
            'comprobante_path'   => $saldo->comprobante_path,
            'saldo_a_favor_id'   => $saldo->id,
        ]);
        // PagoObserver::created() ya recalculó el estado de la obligación
        $pago->update([
            'numero_comprobante' => 'ISTC-CP-' . $obligacion->tipo . '-' . now()->year . '-' . str_pad($pago->id, 5, '0', STR_PAD_LEFT),
        ]);

        return $pago;
    }
}
