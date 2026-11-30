<?php

namespace App\Livewire\Estudiante;

use App\Models\Pago;
use App\Models\Periodo;
use App\Models\ObligacionesFinanciera;
use App\Services\PagoEstudianteService;
use App\Services\RepartoPagoService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use Livewire\Attributes\Computed;
use App\Traits\WithAuthorization;

class ObligacionesFinancieras extends Component
{
    use WithPagination, WithFileUploads, WithAuthorization;

    public $idUser;
    // -------------------------------------------------------------------------
    // FILTROS
    // -------------------------------------------------------------------------
    public $filtroTipo    = '';
    public $filtroEstado  = '';
    public $filtroPeriodo = '';

    // -------------------------------------------------------------------------
    // MODAL REGISTRAR PAGO
    // -------------------------------------------------------------------------
    public $showModalPago          = false;
    public $obligacionSeleccionada = null;

    public $metodoPago      = 'Transferencia';
    public $referencia      = '';
    public $comprobante     = null;
    public $montoPago       = 0;
    public $descripcionPago = '';

    /** Solo para mostrar en el modal; el tope real lo vuelve a calcular el servicio al guardar. */
    public $disponiblePago  = 0;
    public $enRevisionPago  = 0;
    /** El modal se abrió desde "Pagar matrícula" (un solo comprobante para todos los conceptos). */
    public bool $pagoDeMatricula = false;

    // -------------------------------------------------------------------------
    // MODAL HISTORIAL DE CUOTAS
    // -------------------------------------------------------------------------
    public $showModalHistorial  = false;
    public $obligacionHistorial = null;

    // -------------------------------------------------------------------------
    // MOUNT
    // -------------------------------------------------------------------------
    public function mount()
    {
        $this->idUser = Auth::id();
        // Default: mostrar todos los períodos para que deudas de períodos anteriores
        // sean visibles inmediatamente, especialmente para egresados sin nueva matrícula.
        $this->filtroPeriodo = '';

        // Enlace "Pagar matrícula" desde el inicio del portal
        if (request()->query('pagar') === 'matricula') {
            $this->abrirPagoMatricula();
        }
    }

    // =========================================================================
    // COMPUTED
    // =========================================================================

    /**
     * Pago adelantado que aún no se aplicó (p. ej. la matrícula del próximo semestre pagada en
     * admisión). Siempre del usuario autenticado, no de la propiedad pública.
     */
    #[Computed]
    public function saldoAFavor(): float
    {
        return \App\Services\SaldoAFavorService::disponibleTotal((int) Auth::id());
    }

    /** Dónde transferir o depositar (las que Configuración muestra a los estudiantes). */
    #[Computed]
    public function cuentasBancarias(): array
    {
        return \App\Models\CuentaBancaria::paraEstudiantes();
    }

    /** Lo que falta para habilitar la matrícula (matrícula, arrastres, reintegro, inscripción). */
    #[Computed]
    public function matriculaPorPagar(): ?array
    {
        return RepartoPagoService::pendienteHabilitacion((int) Auth::id());
    }

    /** Cómo se repartiría el monto escrito en el modal (vista previa; el reparto real es al aprobar). */
    #[Computed]
    public function repartoPago(): array
    {
        if (! $this->obligacionSeleccionada || ! is_numeric($this->montoPago) || (float) $this->montoPago <= 0) {
            return ['partes' => [], 'sobrante' => 0];
        }

        return RepartoPagoService::simularEstudiante((int) Auth::id(), (int) $this->obligacionSeleccionada->id, (float) $this->montoPago);
    }

    #[Computed]
    public function periodos()
    {
        // También los períodos donde solo tiene cobros (p. ej. el saldo de validación de conocimientos)
        return Periodo::where(fn($q) => $q
                ->whereHas('matriculas', fn($m) => $m->where('user_id', $this->idUser))
                ->orWhereHas('obligacionesFinancieras', fn($o) => $o->where('user_id', $this->idUser))
            )
            ->orderByDesc('fecha_inicio')
            ->get();
    }

    #[Computed]
    public function obligaciones()
    {
        return ObligacionesFinanciera::with(['periodo', 'matricula.carrera', 'pagos', 'becaAplicada.tipoBeca'])
            ->where('user_id', $this->idUser)
            ->when($this->filtroTipo,     fn($q) => $q->where('tipo', $this->filtroTipo))
            ->when($this->filtroEstado,   fn($q) => $q->where('estado', $this->filtroEstado))
            ->when(! $this->filtroEstado, fn($q) => $q->where('estado', '!=', 'Invalidado'))
            ->when($this->filtroPeriodo,  fn($q) => $q->where(function ($sub) {
                // Muestra obligaciones del período seleccionado + vencidas de cualquier período
                $sub->where('periodo_id', $this->filtroPeriodo)
                    ->orWhere('estado', 'Vencido');
            }))
            ->orderByRaw("FIELD(estado, 'Pendiente', 'Parcial', 'Vencido', 'Pagado')")
            ->orderBy('fecha_vencimiento')
            ->paginate(10);
    }

    // -------------------------------------------------------------------------
    // MÉTRICAS DEL TABLERO
    // -------------------------------------------------------------------------

    /**
     * Deuda pendiente según el filtro activo.
     * Si no hay filtro de período, calcula sobre TODOS los períodos (global).
     */
    #[Computed]
    public function deudaPeriodoActual()
    {
        return ObligacionesFinanciera::where('user_id', $this->idUser)
            ->when($this->filtroPeriodo, fn($q) => $q->where(function ($sub) {
                $sub->where('periodo_id', $this->filtroPeriodo)
                    ->orWhere('estado', 'Vencido');
            }))
            ->whereIn('estado', ['Pendiente', 'Parcial', 'Vencido'])
            ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', \App\Models\Pago::ESTADO_APROBADO)], 'monto')
            ->get()
            ->sum(fn($ob) => max(0, $ob->monto_final - ($ob->pagado ?? 0)));
    }

    #[Computed]
    public function totalPagadoPeriodo()
    {
        return ObligacionesFinanciera::where('user_id', $this->idUser)
            ->when($this->filtroPeriodo, fn($q) => $q->where(function ($sub) {
                $sub->where('periodo_id', $this->filtroPeriodo)
                    ->orWhere('estado', 'Vencido');
            }))
            ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', \App\Models\Pago::ESTADO_APROBADO)], 'monto')
            ->get()
            ->sum(fn($ob) => $ob->pagado ?? 0);
    }

    /**
     * Obligaciones vencidas en todos los períodos, independientemente del filtro.
     * Usado para mostrar alerta crítica cuando hay deuda vencida en otros períodos.
     */
    #[Computed]
    public function deudaVencidaGlobal()
    {
        return ObligacionesFinanciera::where('user_id', $this->idUser)
            ->where('estado', 'Vencido')
            ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', \App\Models\Pago::ESTADO_APROBADO)], 'monto')
            ->get()
            ->sum(fn($ob) => max(0, $ob->monto_final - ($ob->pagado ?? 0)));
    }

    /**
     * Lo pendiente de pago separado por concepto (matrícula, arancel, arrastres, reintegro…),
     * en lugar de mezclarlo todo contra el costo de la carrera.
     */
    #[Computed]
    public function saldoPorConcepto(): array
    {
        $conceptos = [
            'MATRICULA'   => 'Matrícula',
            'COLEGIATURA' => 'Arancel (colegiatura)',
            'ARRASTRE'    => 'Arrastres',
            'REINTEGRO'   => 'Reintegro',
            'OTROS'       => 'Otros valores',
        ];

        $saldos = ObligacionesFinanciera::where('user_id', $this->idUser)
            ->whereIn('estado', ['Pendiente', 'Parcial', 'Vencido'])
            ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', Pago::ESTADO_APROBADO)], 'monto')
            ->get()
            ->groupBy(fn($ob) => array_key_exists($ob->tipo, $conceptos) ? $ob->tipo : 'OTROS')
            ->map(fn($grupo) => round($grupo->sum(fn($ob) => max(0, $ob->monto_final - ($ob->pagado ?? 0))), 2));

        return collect($conceptos)
            ->map(fn($label, $tipo) => ['label' => $label, 'monto' => $saldos[$tipo] ?? 0])
            ->filter(fn($fila) => $fila['monto'] > 0)
            ->values()
            ->all();
    }

    // =========================================================================
    // MODAL REGISTRAR PAGO
    // =========================================================================
    /** "Pagar matrícula": un solo comprobante para matrícula, arrastres, reintegro e inscripción. */
    public function abrirPagoMatricula(): void
    {
        $pendiente = RepartoPagoService::pendienteHabilitacion((int) Auth::id());
        if (! $pendiente) {
            $this->dispatch('toast', ['tipo' => 'warning', 'mensaje' => 'Tu matrícula no tiene valores pendientes.']);
            return;
        }

        $this->abrirModalPago($pendiente['obligacion_id'], $pendiente['por_enviar']);
        if ($this->obligacionSeleccionada) {
            $this->pagoDeMatricula = true;
        }
    }

    public function abrirModalPago($obligacionId, ?float $montoSugerido = null)
    {
        $obligacion = ObligacionesFinanciera::with('pagos', 'periodo')
            ->where('user_id', $this->idUser)
            ->find($obligacionId);

        // Pagada, invalidada o una inscripción cuya matrícula sigue abierta (se cubre con ella)
        if (! $obligacion || ($motivo = PagoEstudianteService::motivoNoPagable($obligacion))) {
            $this->dispatch('toast', ['tipo' => 'error', 'mensaje' => $motivo ?? 'Esta obligación no está disponible para pago.']);
            return;
        }

        // Máximo = lo que debe (esta obligación y lo que sigue en orden) menos lo que ya está en revisión
        $limite = PagoEstudianteService::limites($obligacion);
        if ($limite['maximo'] <= 0) {
            $this->dispatch('toast', ['tipo' => 'warning', 'mensaje' => 'Ya enviaste comprobantes por todo lo que debes. Secretaría los está revisando.']);
            return;
        }

        $this->obligacionSeleccionada = $obligacion;
        $this->pagoDeMatricula        = false;
        $this->disponiblePago         = $limite['maximo'];
        $this->enRevisionPago         = $limite['en_revision'];
        // Por defecto lo que le falta a esta obligación; puede escribir más para adelantar cuotas
        $sugerido                     = $montoSugerido ?? ($limite['saldo_elegida'] > 0 ? $limite['saldo_elegida'] : $limite['maximo']);
        $this->montoPago              = round(min($limite['maximo'], $sugerido), 2);
        $this->metodoPago             = 'Transferencia';
        $this->referencia             = '';
        $this->comprobante            = null;
        $this->descripcionPago        = '';
        $this->showModalPago          = true;

        //dd($this->obligacionSeleccionada->tipo);
    }

    public function cerrarModalPago()
    {
        $this->showModalPago = false;
        $this->reset([
            'obligacionSeleccionada',
            'metodoPago',
            'referencia',
            'comprobante',
            'montoPago',
            'descripcionPago',
            'disponiblePago',
            'enRevisionPago',
            'pagoDeMatricula',
        ]);
        unset($this->repartoPago);
    }

    public function guardarPago()
    {
        if ($this->sinPermiso('ver_obligaciones_financieras')) return;

        if (! $this->obligacionSeleccionada) return;

        $this->validate([
            'montoPago'       => 'required|numeric|min:0.01',
            'metodoPago'      => 'required|in:' . implode(',', PagoEstudianteService::METODOS_ESTUDIANTE),
            'referencia'      => 'nullable|string|max:100',
            'comprobante'     => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'descripcionPago' => 'nullable|string|max:500',
        ], [
            'comprobante.required' => 'Debe adjuntar el comprobante de pago.',
        ]);

        try {
            // El tope (saldo − lo que ya está en revisión) y el bloqueo los aplica el servicio
            PagoEstudianteService::registrar(Auth::user(), (int) $this->obligacionSeleccionada->id, [
                'monto'       => $this->montoPago,
                'metodo_pago' => $this->metodoPago,
                'referencia'  => $this->referencia,
                'descripcion' => $this->descripcionPago,
            ], $this->comprobante);

            $this->cerrarModalPago();
            unset($this->obligaciones, $this->totalPagadoPeriodo, $this->deudaPeriodoActual, $this->matriculaPorPagar);

            $this->dispatch('toast', [
                'tipo'    => 'success',
                'mensaje' => 'Pago enviado. La secretaría verificará tu comprobante en breve.',
            ]);
        } catch (ValidationException $e) {
            // monto excedido, archivo rechazado u obligación ya no pagable: cada mensaje en su campo
            $campos = ['monto' => 'montoPago', 'comprobante' => 'comprobante'];
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError($campos[$campo] ?? 'pago_general', $mensajes[0]);
            }
        } catch (\Throwable $e) {
            report($e);
            $this->addError('pago_general', 'No se pudo registrar el pago. Inténtalo de nuevo.');
        }
    }

    // =========================================================================
    // MODAL HISTORIAL DE CUOTAS
    // =========================================================================
    public function abrirHistorial($obligacionId)
    {
        $this->obligacionHistorial = ObligacionesFinanciera::with([
            'periodo',
            'matricula',
            'pagos' => fn($q) => $q->orderByDesc('numero_cuota')->orderByDesc('fecha_pago'),
        ])
            ->where('user_id', $this->idUser)
            ->find($obligacionId);

        $this->showModalHistorial = true;
    }

    public function cerrarHistorial()
    {
        $this->showModalHistorial  = false;
        $this->obligacionHistorial = null;
    }

    // =========================================================================
    // RENDER
    // =========================================================================
    public function render()
    {
        return view('livewire.estudiante.obligaciones-financieras', [
            'obligaciones'       => $this->obligaciones,
            'periodos'           => $this->periodos,
            'deudaPeriodoActual' => $this->deudaPeriodoActual,
            'totalPagadoPeriodo' => $this->totalPagadoPeriodo,
            'saldoPorConcepto'   => $this->saldoPorConcepto,
            'deudaVencidaGlobal' => $this->deudaVencidaGlobal,
        ]);
    }
}
