<?php

namespace App\Livewire\Estudiante;

use Livewire\Component;
use App\Models\Carrera;
use App\Models\Periodo;
use App\Models\Matricula;
use App\Models\DetalleMatricula;
use App\Models\MateriasArrastrada;
use App\Models\BecaAplicada;
use App\Models\ConvenioAplicado;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\AsignacionDocente;
use App\Models\NotaTitulacion;
use App\Services\EstadoAcademicoService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;

class DashboardEstudiante extends Component
{
    public $periodoSeleccionado = '';

    public $idUser;

    public function mount()
    {
        $this->idUser = Auth::id();
        // Período activo para la carrera del estudiante
        // La misma matrícula "actual" que la app: no la de validación ni una retirada o cancelada
        $ultimaMatricula  = Matricula::actualDelEstudiante((int) Auth::id(), ['carrera']);
        $periodoDeCarrera = $ultimaMatricula?->carrera?->periodoActual();
        $this->periodoSeleccionado = $periodoDeCarrera?->id ?? Periodo::periodoActivoGlobal()?->id ?? '';
    }

    // =========================================================================
    // COMPUTED
    // =========================================================================

    /**
     * Matrícula registrada pero aún no habilitada por falta de pago: sin esto el estudiante
     * entra y ve su portal vacío sin saber por qué.
     */
    #[Computed]
    public function matriculaPendientePago(): ?array
    {
        // El mismo cálculo que "Pagar matrícula" y la app: cuenta los comprobantes en revisión que
        // cubrirían esta matrícula, aunque se hayan enviado desde una cuota
        $pendiente = \App\Services\RepartoPagoService::pendienteHabilitacion((int) $this->idUser);
        if (! $pendiente) return null;

        return [
            // Lo que falta enviar; si los comprobantes en revisión ya lo cubren todo, se espera a secretaría
            'saldo'       => $pendiente['por_enviar'] > 0 ? $pendiente['por_enviar'] : $pendiente['total'],
            'en_revision' => $pendiente['por_enviar'] <= 0,
            'periodo'     => $pendiente['periodo'],
        ];
    }

    /**
     * Camino a la titulación: solo aparece cuando aprobó toda la malla. Le dice si aún tiene saldo
     * por pagar (requisito para titularse) o si ya puede iniciar el proceso. Usa la misma regla
     * que el módulo de titulación de secretaría.
     */
    #[Computed]
    public function estadoEgreso(): ?array
    {
        if (Auth::user()->estado_academico === 'Titulado') return null;

        $carreraId = Matricula::where('user_id', $this->idUser)->latest('id')->value('carrera_id');
        if (! $carreraId) return null;

        if (! EstadoAcademicoService::estadoMalla($this->idUser, (int) $carreraId)['completa']) return null;

        $saldo = EstadoAcademicoService::saldoPendiente($this->idUser);

        return [
            'saldo'         => $saldo,
            'en_revision'   => $saldo > 0 && EstadoAcademicoService::pagosEnRevision($this->idUser),
            'en_titulacion' => NotaTitulacion::where('user_id', $this->idUser)->where('carrera_id', $carreraId)->exists(),
            'exige_pago'    => EstadoAcademicoService::exigeSinSaldoParaTitulacion(),
        ];
    }

    #[Computed]
    public function periodos()
    {
        return Periodo::whereHas(
            'matriculas',
            fn($q) =>
            $q->where('user_id', $this->idUser)
        )
            ->orderByDesc('fecha_inicio')
            ->get();
    }

    #[Computed]
    public function matricula()
    {
        if (! $this->periodoSeleccionado) return null;

        return Matricula::with([
            'carrera',
            'periodo',
            'detalles.materia.semestre',
            'detalles.paralelo',
            // Solo notas publicadas por el docente (los borradores no cuentan para el estudiante)
            'detalles.calificaciones' => fn($q) => $q->where('es_borrador', false),
        ])
            ->where('user_id', $this->idUser)
            ->where('periodo_id', $this->periodoSeleccionado)
            ->where('estado', 'Habilitada')
            // Con matrícula regular y de validación en el mismo período, la regular (como la app)
            ->orderByRaw('CASE WHEN tipo = ? THEN 1 ELSE 0 END', [Matricula::TIPO_VALIDACION])
            ->latest('id')
            ->first();
    }

    // Materias con docente del periodo seleccionado
    #[Computed]
    public function materiasConDocente()
    {
        if (! $this->matricula) return collect();

        return $this->matricula->detalles->map(function ($detalle) {
            $asignacion = AsignacionDocente::with('docente')
                ->where('materia_id', $detalle->materia_id)
                ->where('paralelo_id', $detalle->paralelo_id)
                ->where('periodo_id', $this->periodoSeleccionado)
                ->first();

            return [
                'detalle'       => $detalle,
                'materia'       => $detalle->materia,
                'paralelo'      => $detalle->paralelo,
                'docente'       => $asignacion?->docente,
                'calificacion'  => $detalle->calificaciones->first(),
                'tipo'          => $detalle->tipo,
                'estado'        => $detalle->estado,
            ];
        });
    }

    // Materias arrastradas pendientes (estado Arrastrada)
    #[Computed]
    public function materiasArrastradas()
    {
        return MateriasArrastrada::with(['materia', 'periodoReprobado'])
            ->where('user_id', $this->idUser)
            ->where('estado', 'Arrastrada')
            ->get();
    }

    // Resumen financiero del periodo seleccionado
    #[Computed]
    public function resumenFinanciero()
    {
        if (! $this->periodoSeleccionado) return null;

        $obligaciones = ObligacionesFinanciera::where('user_id', $this->idUser)
            ->where('periodo_id', $this->periodoSeleccionado)
            ->where('estado', '!=', 'Invalidado')
            ->get();

        return [
            'deuda_total'    => $obligaciones->whereIn('estado', ['Pendiente', 'Parcial', 'Vencido'])->sum(fn($o) => max(0, $o->saldo)),
            'total_pagado'   => $obligaciones->sum(fn($o) => $o->total_pagado),
            'tiene_vencidas' => $obligaciones->where('estado', 'Vencido')->count() > 0,
            'obligaciones'   => $obligaciones,
        ];
    }

    // Deuda global cross-período: visible aunque el período seleccionado no tenga deuda
    #[Computed]
    public function deudaGlobal(): array
    {
        $todas = ObligacionesFinanciera::where('user_id', $this->idUser)
            ->whereIn('estado', ['Pendiente', 'Parcial', 'Vencido'])
            ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', \App\Models\Pago::ESTADO_APROBADO)], 'monto')
            ->get();

        $vencidas = $todas->where('estado', 'Vencido');
        $total    = $todas->sum(fn($o) => max(0, $o->monto_final - ($o->pagado ?? 0)));
        $vencido  = $vencidas->sum(fn($o) => max(0, $o->monto_final - ($o->pagado ?? 0)));

        return [
            'total'          => $total,
            'vencido'        => $vencido,
            'tiene_vencidas' => $vencidas->count() > 0,
        ];
    }

    // Promedio general del periodo (solo notas finales aprobadas/reprobadas)
    #[Computed]
    public function promedioGeneral()
    {
        if (! $this->matricula) return null;

        $notas = $this->matricula->detalles
            ->flatMap(fn($d) => $d->calificaciones)
            ->whereNotNull('nota_final')
            ->pluck('nota_final');

        if ($notas->isEmpty()) return null;

        return round($notas->average(), 2);
    }

    // Beca y convenio activos del estudiante
    #[Computed]
    public function becaYConvenio(): array
    {
        $beca = BecaAplicada::where('user_id', $this->idUser)
            ->where('is_active', true)
            ->with('tipoBeca')
            ->first();

        $convenio = ConvenioAplicado::where('user_id', $this->idUser)
            ->where('is_active', true)
            ->where(fn($q) => $q->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', now()->toDateString()))
            ->with('tipoConvenio')
            ->first();

        $pctBeca     = $beca     ? (float) $beca->porcentaje_aplicado     : 0;
        $pctConvenio = $convenio ? (float) $convenio->porcentaje_aplicado : 0;
        $pctTotal    = min(100, $pctBeca + $pctConvenio);

        // Colegiatura del período seleccionado con beca aplicada (para el desglose financiero)
        $colegiaturaBeca = null;
        if ($beca && $this->periodoSeleccionado) {
            $colegiaturaBeca = ObligacionesFinanciera::where('user_id', $this->idUser)
                ->where('periodo_id', $this->periodoSeleccionado)
                ->where('tipo', 'COLEGIATURA')
                ->whereNotNull('beca_aplicada_id')
                ->first();
        }

        return [
            'beca'             => $beca,
            'convenio'         => $convenio,
            'pct_total'        => $pctTotal,
            'gratuidad'        => $pctTotal >= 100,
            'tiene_algo'       => $beca || $convenio,
            'colegiatura_beca' => $colegiaturaBeca,
        ];
    }

    // Progreso semestral a lo largo de toda la carrera (solo lectura)
    #[Computed]
    public function progresoPorSemestre(): array
    {
        $carreraId = $this->matricula?->carrera_id;
        if (! $carreraId) return [];

        $carrera = Carrera::with([
            'semestres' => fn($q) => $q->orderBy('order'),
            'semestres.materias',
        ])->find($carreraId);
        if (! $carrera) return [];

        $materiasAprobadas = DB::table('calificacions')
            ->join('detalle_matriculas', 'calificacions.detalle_matricula_id', '=', 'detalle_matriculas.id')
            ->join('matriculas', 'detalle_matriculas.matricula_id', '=', 'matriculas.id')
            ->where('matriculas.user_id', $this->idUser)
            ->where('calificacions.estado_final', 'Aprobado')
            ->where('calificacions.es_borrador', false)
            ->pluck('detalle_matriculas.materia_id')
            ->unique()
            ->all();

        $semestres         = [];
        $encontradoEnCurso = false;

        foreach ($carrera->semestres as $semestre) {
            $ids = $semestre->materias->pluck('id')->all();
            if (empty($ids)) continue;

            $aprobadas  = count(array_intersect($ids, $materiasAprobadas));
            $completado = $aprobadas === count($ids);

            if ($completado) {
                $estado = 'completado';
            } elseif (! $encontradoEnCurso) {
                $estado            = 'en_curso';
                $encontradoEnCurso = true;
            } else {
                $estado = 'bloqueado';
            }

            $semestres[] = [
                'nombre'    => $semestre->name,
                'order'     => $semestre->order,
                'total'     => count($ids),
                'aprobadas' => $aprobadas,
                'estado'    => $estado,
            ];
        }

        return $semestres;
    }

    // Stats rápidas
    #[Computed]
    public function stats()
    {
        $detalles = $this->matricula?->detalles ?? collect();
        $cals     = $detalles->flatMap(fn($d) => $d->calificaciones);

        return [
            'total_materias'     => $detalles->where('tipo', 'Normal')->count(),
            'materias_arrastre'  => $detalles->where('tipo', 'Arrastre')->count(),
            'aprobadas'          => $cals->where('estado_final', 'Aprobado')->count(),
            'reprobadas'         => $cals->where('estado_final', 'Reprobado')->count(),
            'pendientes_arrastre' => $this->materiasArrastradas->count(),
            'total_creditos'     => $detalles->sum(fn($d) => $d->materia?->credits ?? 0),
        ];
    }

    public function render()
    {
        return view('livewire.estudiante.dashboard-estudiante', [
            'periodos'            => $this->periodos,
            'matricula'           => $this->matricula,
            'materiasConDocente'  => $this->materiasConDocente,
            'materiasArrastradas' => $this->materiasArrastradas,
            'resumenFinanciero'   => $this->resumenFinanciero,
            'promedioGeneral'     => $this->promedioGeneral,
            'stats'               => $this->stats,
            'estudiante'          => Auth::user(),
            'becaYConvenio'       => $this->becaYConvenio,
            'deudaGlobal'         => $this->deudaGlobal,
            'progresoPorSemestre' => $this->progresoPorSemestre,
            'matriculaPendientePago' => $this->matriculaPendientePago,
            'estadoEgreso'           => $this->estadoEgreso,
        ]);
    }
}
