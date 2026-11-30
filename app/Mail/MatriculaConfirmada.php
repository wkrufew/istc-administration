<?php

namespace App\Mail;

use App\Models\BecaAplicada;
use App\Models\Convalidacion;
use App\Models\ConvenioAplicado;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Services\CalculoMatriculaService;
use App\Services\SaldoAFavorService;
use App\Services\MoodleService;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MatriculaConfirmada extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Matricula $matricula,
        public readonly bool $esPrimerMatricula,
        public readonly bool $esEdicion = false,
    ) {}

    public function envelope(): Envelope
    {
        $instituto = SettingService::get('instituto.nombre_corto', 'Instituto');
        $periodo   = $this->matricula->periodo?->code ?? '';

        $subject = match (true) {
            $this->esEdicion         => "Actualización de Matrícula — {$periodo}",
            $this->esPrimerMatricula => "Bienvenido al {$instituto} — Matrícula Confirmada",
            default                  => "Detalles de tu Matrícula — {$periodo}",
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        $moodleActivo = MoodleService::activo();
        $moodleUrl    = $moodleActivo ? SettingService::get('moodle.url', '') : null;

        $estudianteId = $this->matricula->user_id;

        $becaActiva = BecaAplicada::where('user_id', $estudianteId)
            ->where('is_active', true)
            ->with('tipoBeca')
            ->first();

        // El convenio que descontó las cuotas de ESTA matrícula; en matrículas anteriores a ese
        // registro, el aplicable en su período
        $convenioUsadoId = $this->matricula->obligacionesFinancieras
            ->where('tipo', 'COLEGIATURA')
            ->pluck('convenio_aplicado_id')
            ->filter()
            ->first();
        $convenioActivo = $convenioUsadoId
            ? ConvenioAplicado::with('tipoConvenio')->find($convenioUsadoId)
            : ConvenioAplicado::aplicablesEnPeriodo($estudianteId, $this->matricula->periodo_id)->with('tipoConvenio')->first();

        $obligMatricula    = $this->matricula->obligacionesFinancieras
            ->firstWhere('tipo', 'MATRICULA');
        $obligColegiaturas    = $this->matricula->obligacionesFinancieras
            ->where('tipo', 'COLEGIATURA')
            ->values();
        $obligColegiatura     = $obligColegiaturas->first();
        $totalArancel         = $obligColegiaturas->sum('monto_final');
        $totalArancelOriginal = $obligColegiaturas->sum('monto_original');
        $numCuotasArancel  = $obligColegiaturas->count();
        $obligInscripcion  = $this->matricula->obligacionesFinancieras
            ->firstWhere('tipo', 'INSCRIPCION');
        $logoPath = SettingService::get('instituto.logo_path');

        $this->matricula->loadMissing('detalles.materia');

        $convalidacion = Convalidacion::where('user_id', $this->matricula->user_id)
            ->where('carrera_id', $this->matricula->carrera_id)
            ->where('estado', 'Confirmada')
            ->with(['detalles' => fn($q) => $q->where('estado', 'Aprobado')->with('materia')])
            ->first();
        $materiasValidadas = $convalidacion?->detalles ?? collect();

        // Proceso: validación de conocimientos y semestres exonerados (siempre visibles en el correo)
        $carrera             = $this->matricula->carrera;
        $esValidacion        = $materiasValidadas->isNotEmpty();
        $semestresExonerados = $esValidacion
            ? CalculoMatriculaService::semestresExonerados($carrera->id, $materiasValidadas->pluck('materia_id')->all())
            : 0;
        $semestresACursar    = max(1, CalculoMatriculaService::semestresCarrera($carrera) - $semestresExonerados);

        // Pago inmediato = matrícula + arrastres + reintegro (los que existan). Las matrículas
        // antiguas no tienen ARRASTRE/REINTEGRO: los arrastres van dentro de la obligación MATRICULA.
        $obligInmediatas = $this->matricula->obligacionesFinancieras
            ->whereIn('tipo', ObligacionesFinanciera::TIPOS_HABILITACION)
            ->where('estado', '!=', 'Invalidado');
        $obligArrastre   = $obligInmediatas->firstWhere('tipo', 'ARRASTRE');
        $obligReintegro  = $obligInmediatas->firstWhere('tipo', 'REINTEGRO');
        $totalInmediato  = (float) $obligInmediatas->sum('monto_final');
        $pagadoInmediato = (float) $obligInmediatas->sum(fn($ob) => (float) $ob->total_pagado);
        $saldoInmediato  = (float) $obligInmediatas->sum(fn($ob) => max(0, (float) $ob->saldo));
        $estadoInmediato = match (true) {
            ! $obligMatricula                                                  => null,
            $saldoInmediato <= 0 && $this->matricula->estado === 'Habilitada' => 'Pagado',
            $pagadoInmediato > 0                                               => 'Parcial',
            default                                                            => 'Pendiente',
        };

        $aspirante       = $this->matricula->estudiante?->aspirante;
        $pagoEnAdmision  = $obligMatricula && $aspirante?->pagoAplicado
            && (int) $aspirante->pagoAplicado->obligacion_id === (int) $obligMatricula->id;

        // Cuotas con lo abonado y lo pendiente (el pago de admisión o un saldo pueden haber abonado)
        $cuotasDetalle = $obligColegiaturas->values()->map(fn($c, $i) => [
            'n'         => $i + 1,
            'fecha'     => $c->fecha_vencimiento ? Carbon::parse($c->fecha_vencimiento)->format('d/m/Y') : '—',
            'valor'     => (float) $c->monto_final,
            'abonado'   => round(min((float) $c->monto_final, (float) $c->total_pagado), 2),
            'pendiente' => max(0, round((float) $c->saldo, 2)),
        ]);

        $resumenSaldo = $this->resumenSaldoAFavor($obligMatricula, $obligColegiaturas, $carrera, $semestresACursar);

        $arrastresDetalle = $this->matricula->detalles
            ->where('tipo', 'Arrastre')
            ->filter(fn($d) => (float) ($d->costo_materia ?? 0) > 0)
            ->map(fn($d) => [
                'nombre'        => $d->materia?->name ?? '—',
                'costo_recargo' => number_format((float) $d->costo_materia, 2),
            ])
            ->values();
        $costoArrastresRaw = $this->matricula->detalles
            ->where('tipo', 'Arrastre')
            ->sum('costo_materia');

        $montoBaseMatricula = null;
        if ($obligMatricula && ($costoArrastresRaw > 0 || $obligReintegro)) {
            $montoBaseMatricula = $obligArrastre
                ? (float) $obligMatricula->monto_final
                : (float) $obligMatricula->monto_final - $costoArrastresRaw;
        }

        return new Content(
            view: 'emails.matricula.confirmacion',
            with: [
                'estudiante'        => $this->matricula->estudiante,
                'matricula'         => $this->matricula,
                'obligacion'        => $obligMatricula,
                'obligColegiatura'  => $obligColegiatura,
                'esPrimerMatricula' => $this->esPrimerMatricula,
                'esEdicion'         => $this->esEdicion,
                'instituto'         => [
                    'nombre_largo' => SettingService::get('instituto.nombre_largo', 'Instituto'),
                    'nombre_corto' => SettingService::get('instituto.nombre_corto', 'ISTC'),
                    'email'        => SettingService::get('instituto.email', ''),
                    'telefono'     => SettingService::get('instituto.telefono', ''),
                    'web'          => SettingService::get('instituto.web', ''),
                    'direccion'    => SettingService::get('instituto.direccion', ''),
                    'logo_url'     => $logoPath ? url('storage/' . $logoPath) : null,
                    'url_portal'   => url('/login'),
                ],
                'moodle_activo'  => $moodleActivo,
                'moodle_url'     => $moodleUrl,
                'becaActiva'     => $becaActiva,
                'convenioActivo' => $convenioActivo,
                'monto'              => $obligMatricula ? number_format($totalInmediato, 2) : null,
                'fechaLimite'        => $obligMatricula?->fecha_vencimiento
                    ? Carbon::parse($obligMatricula->fecha_vencimiento)->format('d/m/Y') : null,
                'obligColegiaturas'   => $obligColegiaturas,
                'montoArancel'         => $totalArancel > 0 ? number_format($totalArancel, 2) : null,
                'montoArancelOriginal' => $totalArancelOriginal > 0 && $totalArancelOriginal != $totalArancel
                    ? number_format($totalArancelOriginal, 2) : null,
                'numCuotasArancel'    => $numCuotasArancel,
                'fechaArancel'        => $obligColegiatura?->fecha_vencimiento
                    ? Carbon::parse($obligColegiatura->fecha_vencimiento)->format('d/m/Y') : null,
                'montoInscripcion'   => $obligInscripcion
                    ? number_format((float) $obligInscripcion->monto_final, 2) : null,
                'fechaInscripcion'   => $obligInscripcion?->fecha_vencimiento
                    ? Carbon::parse($obligInscripcion->fecha_vencimiento)->format('d/m/Y') : null,
                'arrastresDetalle'    => $arrastresDetalle,
                'totalCostoArrastres' => $costoArrastresRaw > 0
                    ? number_format((float) $costoArrastresRaw, 2) : null,
                'montoBaseMatricula'  => $montoBaseMatricula !== null ? number_format($montoBaseMatricula, 2) : null,
                'montoReintegro'      => $obligReintegro ? number_format((float) $obligReintegro->monto_final, 2) : null,
                // La fórmula "total ÷ semestres" solo describe el valor cuando no hay otros conceptos
                'soloMatricula'       => ! $obligArrastre && ! $obligReintegro && $costoArrastresRaw <= 0,
                'materiasValidadas'   => $materiasValidadas,
                'esValidacion'        => $esValidacion,
                'semestresExonerados' => $semestresExonerados,
                'semestresACursar'    => $semestresACursar,
                'matriculaTotalCarrera' => CalculoMatriculaService::matriculaTotalCarrera($carrera),
                'estadoMatricula'     => $estadoInmediato,
                'pagadoMatricula'     => $pagadoInmediato,
                'saldoMatricula'      => $saldoInmediato,
                'pagoEnAdmision'      => $pagoEnAdmision || ($resumenSaldo['matricula'] ?? 0) > 0,
                'inscripcionPagada'   => $obligInscripcion && (float) $obligInscripcion->saldo <= 0,
                'credencialesNuevas'  => self::credencialesNuevas($this->matricula),
                'cuotasDetalle'       => $cuotasDetalle,
                'hayAbonosCuotas'     => $cuotasDetalle->sum('abonado') > 0,
                'resumenSaldo'        => $resumenSaldo,
            ],
        );
    }

    /**
     * En la primera matrícula, ¿se le anuncian credenciales (contraseña = cédula)? Sí a los
     * estudiantes (vienen de admisión o se crearon con la cédula como contraseña). No al personal
     * del instituto que se matricula con su cuenta de siempre (administrativos y docentes): su
     * contraseña no cambia. Lo usan el correo y el WhatsApp de bienvenida.
     */
    public static function credencialesNuevas(Matricula $matricula): bool
    {
        $u = $matricula->estudiante;
        if (! $u) return false;

        return ! ($u->checkPermissionTo('acceso_administrativo') || $u->checkPermissionTo('acceso_docencia'));
    }

    /**
     * Cómo se usó en esta matrícula el dinero que el estudiante ya había pagado (pago de admisión
     * o saldo a favor) y lo que le queda adelantado. null si esta matrícula no usó ninguno.
     */
    private function resumenSaldoAFavor(?ObligacionesFinanciera $obligMatricula, $obligColegiaturas, $carrera, int $semestresACursar): ?array
    {
        $pagos = Pago::whereIn('obligacion_id', $this->matricula->obligacionesFinancieras->pluck('id'))
            ->whereNotNull('saldo_a_favor_id')
            ->where('estado', Pago::ESTADO_APROBADO)
            ->with('saldoAFavor')
            ->get();
        if ($pagos->isEmpty()) return null;

        $numeroCuota = $obligColegiaturas->values()->pluck('id')->flip()->map(fn($i) => $i + 1);
        $cuotas = $pagos->filter(fn($p) => $numeroCuota->has($p->obligacion_id))
            ->groupBy(fn($p) => $numeroCuota[$p->obligacion_id])
            ->map(fn($grupo) => round((float) $grupo->sum('monto'), 2))
            ->sortKeys()
            ->all();

        $origen = $pagos->pluck('saldoAFavor')->filter()
            ->first(fn($s) => (int) $s->matricula_origen_id === (int) $this->matricula->id);
        $saldo  = $origen ?? $pagos->pluck('saldoAFavor')->filter()->first();

        $userId    = $this->matricula->user_id;
        $queda     = SaldoAFavorService::disponibleTotal($userId);
        $obligInsc = $this->matricula->obligacionesFinancieras->firstWhere('tipo', 'INSCRIPCION');
        $reservado = min($queda, CalculoMatriculaService::matriculaPorGenerar($userId, $carrera));
        $total     = CalculoMatriculaService::matriculaTotalCarrera($carrera);
        $cubierta  = min($total, round(CalculoMatriculaService::matriculaPagada($userId, $carrera->id) + $reservado, 2));
        $valor     = (float) ($obligMatricula?->monto_original ?? 0);

        return [
            'es_origen'          => (bool) $origen,
            'origen'             => $saldo?->origenLabel() ?? 'Saldo a favor',
            'pago_total'         => $origen ? (float) $origen->monto : null,
            'fecha'              => $saldo?->fecha_pago?->format('d/m/Y'),
            'matricula'          => round((float) $pagos->where('obligacion_id', $obligMatricula?->id)->sum('monto'), 2),
            'arrastre'           => round((float) $pagos->whereIn('obligacion_id', $this->matricula->obligacionesFinancieras->where('tipo', 'ARRASTRE')->pluck('id'))->sum('monto'), 2),
            'reintegro'          => round((float) $pagos->whereIn('obligacion_id', $this->matricula->obligacionesFinancieras->where('tipo', 'REINTEGRO')->pluck('id'))->sum('monto'), 2),
            'inscripcion'        => $obligInsc ? round((float) $pagos->where('obligacion_id', $obligInsc->id)->sum('monto'), 2) : 0,
            'cuotas'             => $cuotas,
            'reservado'          => $reservado,
            'otro'               => max(0, round($queda - $reservado, 2)),
            'matricula_total'    => $total,
            'matricula_cubierta' => $cubierta,
            'semestres'          => $semestresACursar,
            'matriculas_cubiertas' => $valor > 0 ? min($semestresACursar, (int) floor(($cubierta + 0.05) / $valor)) : null,
        ];
    }
}
