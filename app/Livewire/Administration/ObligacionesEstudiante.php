<?php

namespace App\Livewire\Administration;

use App\Support\ArchivoSeguro;
use Livewire\Attributes\Layout;
use App\Jobs\EnviarNotificacionPago;
use App\Jobs\EnviarNotificacionPagoPrimeraMatricula;
use App\Models\User;
use App\Models\Pago;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Periodo;
use App\Models\SaldoAFavor;
use App\Services\CuadreCarreraService;
use App\Services\RepartoPagoService;
use App\Services\SaldoAFavorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use Livewire\Attributes\Computed;
use App\Traits\WithAuthorization;

class ObligacionesEstudiante extends Component
{
    use WithPagination, WithFileUploads, WithAuthorization;

    // -------------------------------------------------------------------------
    // FILTROS
    // -------------------------------------------------------------------------
    public $filtroEstudiante              = '';
    public $filtroTipo                   = '';
    public $filtroEstado                 = '';
    public $filtroMatricula              = null;
    public bool $filtroPendientesVerif   = false;

    // Buscador predictivo del filtro de estudiante
    public $filtroBusquedaTexto    = '';
    public $filtroEstudianteNombre = '';
    public $showDropdownFiltro     = false;

    // -------------------------------------------------------------------------
    // MODAL CREAR OBLIGACIÓN MANUAL (MULTA / OTROS)
    // -------------------------------------------------------------------------
    public $showModalObligacion    = false;
    public $busquedaEstudiante     = '';
    public $estudianteSeleccionado = null;
    public $nombreEstudiante       = '';
    public $showDropdown           = false;

    public $obligacionTipo        = 'MULTA';
    public $obligacionMonto       = '';
    public $obligacionDescripcion = '';
    public $obligacionVencimiento = '';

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

    // -------------------------------------------------------------------------
    // MODAL PAGO GENERAL
    // -------------------------------------------------------------------------
    public bool  $showModalPagoGeneral = false;
    public       $montoTotalPG         = '';
    public string $metodoPagoPG        = 'Efectivo';
    public       $referenciaPG         = '';
    public       $comprobantePG        = null;
    public       $descripcionPG        = '';
    public array $distribucionPG       = [];

    // -------------------------------------------------------------------------
    // MODAL HISTORIAL DE CUOTAS
    // -------------------------------------------------------------------------
    public $showModalHistorial        = false;
    public $obligacionHistorial       = null; // ObligacionesFinanciera con pagos cargados

    // -------------------------------------------------------------------------
    // MODAL VERIFICAR PAGO (ADMIN)
    // -------------------------------------------------------------------------
    public $showModalVerificacion   = false;
    public $pagoSeleccionado        = null;
    public $observacionVerificacion = '';
    /** Cómo se aplicaría el comprobante si se aprueba ahora (RepartoPagoService::previaAprobacion). */
    public ?array $previaVerificacion = null;

    // -------------------------------------------------------------------------
    // SALDO A FAVOR (anular con motivo)
    // -------------------------------------------------------------------------
    public ?int   $anularSaldoId        = null;
    public string $motivoAnulacionSaldo = '';

    // -------------------------------------------------------------------------
    // MOUNT
    // -------------------------------------------------------------------------
    public function mount($matricula = null, $user = null)
    {
        // Enlaces desde matriculación: ?estudiante={id}&cobrar={obligacion_id}
        $user   = $user ?: (request()->integer('estudiante') ?: null);
        $cobrar = request()->integer('cobrar') ?: null;

        $this->filtroMatricula = $matricula;
        if ($user) {
            $this->filtroEstudiante = $user;
            $estudiante = User::find($user);
            if ($estudiante) {
                $this->filtroEstudianteNombre = $estudiante->name . ' — ' . $estudiante->cedula;
                $this->filtroBusquedaTexto    = $this->filtroEstudianteNombre;
            }

            // Abrir el cobro solo si la obligación pertenece al estudiante filtrado
            if ($cobrar && ObligacionesFinanciera::where('id', $cobrar)->where('user_id', $user)->exists()) {
                $this->abrirModalPago($cobrar);
            }
        }
    }

    // =========================================================================
    // COMPUTED
    // =========================================================================
    #[Computed]
    public function totalPendientesVerificacion(): int
    {
        return Pago::where('estado', Pago::ESTADO_PENDIENTE)
            ->when($this->filtroEstudiante, fn($q) => $q->whereHas('obligacion', fn($ob) => $ob->where('user_id', $this->filtroEstudiante)))
            ->count();
    }

    #[Computed]
    public function obligaciones()
    {
        return ObligacionesFinanciera::with([
            'estudiante',
            'periodo',
            'matricula.carrera',
            'pagos',
            'becaAplicada.tipoBeca',
        ])
            ->when($this->filtroEstudiante,        fn($q) => $q->where('user_id', $this->filtroEstudiante))
            ->when($this->filtroTipo,              fn($q) => $q->where('tipo', $this->filtroTipo))
            ->when($this->filtroEstado,            fn($q) => $q->where('estado', $this->filtroEstado))
            ->when(! $this->filtroEstado,          fn($q) => $q->where('estado', '!=', 'Invalidado'))
            ->when($this->filtroMatricula,         fn($q) => $q->where('matricula_id', $this->filtroMatricula))
            ->when($this->filtroPendientesVerif,  fn($q) => $q->whereHas('pagos', fn($p) => $p->where('estado', Pago::ESTADO_PENDIENTE)))
            ->orderByRaw("FIELD(estado, 'Pendiente', 'Parcial', 'Vencido', 'Pagado')")
            ->orderBy('fecha_vencimiento')
            ->paginate(15);
    }

    /** Saldos a favor del estudiante filtrado (vigentes, usados y anulados), con lo disponible. */
    #[Computed]
    public function saldosAFavor()
    {
        if (! $this->filtroEstudiante) return collect();

        return SaldoAFavor::where('user_id', $this->filtroEstudiante)
            ->with('matriculaOrigen:id,code')
            ->orderByDesc('id')
            ->get()
            ->map(fn(SaldoAFavor $s) => [
                'id'            => $s->id,
                'origen'        => $s->origenLabel(),
                'matricula'     => $s->matriculaOrigen?->code,
                'fecha'         => $s->fecha_pago?->format('d/m/Y'),
                'metodo'        => $s->metodo_pago,
                'monto'         => (float) $s->monto,
                'usado'         => $s->aplicado(),
                'disponible'    => $s->disponible(),
                'estado'        => $s->estado,
                'monto_anulado' => (float) $s->monto_anulado,
                'motivo'        => $s->motivo_anulacion,
            ]);
    }

    /** Cuadre de carrera del estudiante filtrado: lo que corresponde a la carrera vs lo generado y pagado. */
    #[Computed]
    public function cuadres()
    {
        return $this->filtroEstudiante
            ? CuadreCarreraService::deEstudiante((int) $this->filtroEstudiante)
            : collect();
    }

    public function iniciarAnulacionSaldo(int $saldoId): void
    {
        if ($this->sinPermiso('cancelar_matriculas')) return;

        $this->anularSaldoId        = $saldoId;
        $this->motivoAnulacionSaldo = '';
        $this->resetErrorBag('motivoAnulacionSaldo');
    }

    public function cancelarAnulacionSaldo(): void
    {
        $this->anularSaldoId        = null;
        $this->motivoAnulacionSaldo = '';
        $this->resetErrorBag('motivoAnulacionSaldo');
    }

    /** Devolución u otro motivo: el disponible deja de aplicarse. Solo quien puede cancelar matrículas. */
    public function anularSaldo(): void
    {
        if ($this->sinPermiso('cancelar_matriculas')) return;

        $saldo = SaldoAFavor::where('user_id', $this->filtroEstudiante)->find($this->anularSaldoId);
        if (! $saldo) {
            $this->cancelarAnulacionSaldo();
            return;
        }

        try {
            SaldoAFavorService::anular($saldo, $this->motivoAnulacionSaldo);
        } catch (\DomainException $e) {
            $this->addError('motivoAnulacionSaldo', $e->getMessage());
            return;
        }

        $this->cancelarAnulacionSaldo();
        unset($this->saldosAFavor);
        $this->dispatch('swal', ['icon' => 'success', 'title' => 'Saldo a favor anulado.', 'timer' => 2000]);
    }

    #[Computed]
    public function estudiantes()
    {
        return User::role('estudiante')->orderBy('name')->get(['id', 'name', 'cedula']);
    }

    // Buscador predictivo del filtro de estudiante
    #[Computed]
    public function resultadosFiltro()
    {
        if (strlen($this->filtroBusquedaTexto) < 3) {
            return collect();
        }

        return User::role('estudiante')
            ->whereHas('matriculas')
            ->where(function ($q) {
                $q->where('name',    'like', '%' . $this->filtroBusquedaTexto . '%')
                  ->orWhere('cedula', 'like', '%' . $this->filtroBusquedaTexto . '%');
            })
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'cedula']);
    }

    // Buscador predictivo del modal — activo con 3+ caracteres
    #[Computed]
    public function resultadosBusqueda()
    {
        if (strlen($this->busquedaEstudiante) < 3) {
            return collect();
        }

        return User::role('estudiante')
            ->whereHas('matriculas')
            ->where(function ($q) {
                $q->where('name',    'like', '%' . $this->busquedaEstudiante . '%')
                    ->orWhere('cedula', 'like', '%' . $this->busquedaEstudiante . '%');
            })
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'cedula']);
    }

    /** Pago general: cuántas obligaciones cubre el orden fijo y cuánto suman (RepartoPagoService). */
    #[Computed]
    public function resumenPG(): array
    {
        if (! $this->filtroEstudiante) return ['cantidad' => 0, 'alcance' => 0];

        return RepartoPagoService::previaCaja((int) $this->filtroEstudiante, null, 0);
    }

    /** Cobro en caja: cómo se repartiría el monto escrito y hasta cuánto se puede cobrar. */
    #[Computed]
    public function repartoCaja(): array
    {
        if (! $this->obligacionSeleccionada) return ['alcance' => 0, 'cantidad' => 0, 'partes' => [], 'sobrante' => 0];

        return RepartoPagoService::previaCaja(
            (int) $this->obligacionSeleccionada->user_id,
            (int) $this->obligacionSeleccionada->id,
            is_numeric($this->montoPago) ? (float) $this->montoPago : 0
        );
    }

    /**
     * Comprobantes del estudiante esperando revisión. Se avisa antes de cobrar en caja para no
     * registrar dos veces el mismo dinero.
     */
    #[Computed]
    public function enRevisionCaja(): array
    {
        $userId = $this->obligacionSeleccionada?->user_id ?? ($this->showModalPagoGeneral ? $this->filtroEstudiante : null);
        if (! $userId) return ['cantidad' => 0, 'monto' => 0];

        $pendientes = Pago::where('estado', Pago::ESTADO_PENDIENTE)
            ->whereHas('obligacion', fn($q) => $q->where('user_id', $userId))
            ->get(['id', 'monto']);

        return ['cantidad' => $pendientes->count(), 'monto' => round((float) $pendientes->sum('monto'), 2)];
    }

    // =========================================================================
    // MODAL CREAR OBLIGACIÓN MANUAL
    // =========================================================================
    public function abrirModalObligacion()
    {
        $this->resetObligacionForm();
        $this->obligacionVencimiento = now()->addDays(15)->format('Y-m-d');
        $this->showModalObligacion   = true;
        $this->dispatch('modal-opened');
    }

    public function cerrarModalObligacion()
    {
        $this->dispatch('modal-closed');
        $this->showModalObligacion = false;
        $this->resetObligacionForm();
    }

    public function seleccionarEstudiante($id, $nombre, $cedula)
    {
        $this->estudianteSeleccionado = $id;
        $this->nombreEstudiante       = $nombre . ' — ' . $cedula;
        $this->busquedaEstudiante     = $nombre . ' — ' . $cedula;
        $this->showDropdown           = false;
        unset($this->resultadosBusqueda);
    }

    public function updatedBusquedaEstudiante()
    {
        if ($this->busquedaEstudiante !== $this->nombreEstudiante) {
            $this->estudianteSeleccionado = null;
        }
        $this->showDropdown = strlen($this->busquedaEstudiante) >= 3;
        unset($this->resultadosBusqueda);
    }

    public function guardarObligacion()
    {
        if ($this->sinPermiso('crear_obligaciones_manuales')) return;

        $this->validate([
            'estudianteSeleccionado' => 'required|exists:users,id',
            'obligacionTipo'         => 'required|in:MULTA,OTROS',
            'obligacionMonto'        => 'required|numeric|min:0.01',
            'obligacionDescripcion'  => 'required|string|max:500',
            'obligacionVencimiento'  => 'required|date|after_or_equal:today',
        ], [
            'estudianteSeleccionado.required'      => 'Debe seleccionar un estudiante.',
            'obligacionMonto.required'             => 'El monto es requerido.',
            'obligacionMonto.min'                  => 'El monto debe ser mayor a 0.',
            'obligacionDescripcion.required'       => 'La descripción es requerida.',
            'obligacionVencimiento.required'       => 'La fecha de vencimiento es requerida.',
            'obligacionVencimiento.after_or_equal' => 'La fecha de vencimiento no puede ser en el pasado.',
        ]);

        try {
            DB::beginTransaction();

            $periodo = Periodo::periodoActivoGlobal()
                ?? throw new \RuntimeException('No hay un período activo configurado.');

            ObligacionesFinanciera::create([
                'user_id'          => $this->estudianteSeleccionado,
                'periodo_id'       => $periodo->id,
                'matricula_id'     => null,
                'tipo'             => $this->obligacionTipo,
                'monto_original'   => $this->obligacionMonto,
                'descuento'        => 0,
                'monto_final'      => $this->obligacionMonto,
                'estado'           => 'Pendiente',
                'fecha_vencimiento' => $this->obligacionVencimiento,
                'descripcion'      => $this->obligacionDescripcion,
            ]);

            DB::commit();

            $this->cerrarModalObligacion();
            unset($this->obligaciones);
            $this->dispatch('swal', ['icon' => 'success', 'title' => 'Obligación registrada correctamente.', 'timer' => 2000]);
        } catch (\Exception $e) {
            DB::rollBack();
            $this->addError('obligacion_general', 'Error al crear la obligación: ' . $e->getMessage());
        }
    }

    private function resetObligacionForm()
    {
        $this->reset([
            'busquedaEstudiante',
            'estudianteSeleccionado',
            'nombreEstudiante',
            'showDropdown',
            'obligacionTipo',
            'obligacionMonto',
            'obligacionDescripcion',
            'obligacionVencimiento',
        ]);
        unset($this->resultadosBusqueda);
    }

    // =========================================================================
    // MODAL REGISTRAR PAGO
    // =========================================================================
    public function abrirModalPago($obligacionId)
    {
        $obligacion = ObligacionesFinanciera::with('pagos', 'estudiante')->find($obligacionId);

        if (! $obligacion || in_array($obligacion->estado, ['Pagado', 'Invalidado'])) {
            $this->dispatch('swal', ['icon' => 'error', 'title' => 'Esta obligación no está disponible para pago.']);
            return;
        }

        $this->obligacionSeleccionada = $obligacion;
        $this->metodoPago             = 'Transferencia';
        $this->referencia             = '';
        $this->comprobante            = null;
        $this->descripcionPago        = '';

        // Monto precargado: lo que le falta a la obligación. En una matrícula, todo lo que se cobra
        // para habilitarla (matrícula, arrastres, reintegro e inscripción), como en "Pago de matrícula"
        $monto = (float) $obligacion->saldo;
        if ($obligacion->tipo === 'MATRICULA' && $obligacion->matricula_id) {
            $monto = (float) ObligacionesFinanciera::where('matricula_id', $obligacion->matricula_id)
                ->whereIn('tipo', [...ObligacionesFinanciera::TIPOS_HABILITACION, 'INSCRIPCION'])
                ->whereIn('estado', RepartoPagoService::ESTADOS_ABIERTOS)
                ->get()
                ->sum(fn($ob) => max(0, (float) $ob->saldo));
        }
        $this->montoPago = round($monto, 2);
        unset($this->repartoCaja, $this->enRevisionCaja);

        $this->showModalPago = true;
        $this->dispatch('modal-opened');
    }

    public function cerrarModalPago()
    {
        $this->dispatch('modal-closed');
        $this->showModalPago = false;
        $this->reset([
            'obligacionSeleccionada',
            'metodoPago',
            'referencia',
            'comprobante',
            'montoPago',
            'descripcionPago',
        ]);
        unset($this->repartoCaja, $this->enRevisionCaja);
    }

    /**
     * Cobro en caja. El monto cubre la obligación elegida y lo que sobra sigue el orden fijo
     * (matrícula, arrastres, reintegro, inscripción, cuotas): RepartoPagoService.
     */
    public function guardarPago()
    {
        if ($this->sinPermiso('registrar_pagos')) return;
        if (! $this->obligacionSeleccionada) return;

        // Una obligación ya saldada no se cobra otra vez (el modal pudo quedar abierto)
        if ((float) ($this->obligacionSeleccionada->fresh()?->saldo ?? 0) <= 0) {
            $this->addError('montoPago', 'Esta obligación ya está pagada.');
            return;
        }

        $this->validate([
            'montoPago'       => 'required|numeric|min:0.01',
            'metodoPago'      => 'required|in:Efectivo,Tarjeta,Transferencia,Deposito,Payphone',
            'referencia'      => 'nullable|string|max:100',
            'comprobante'     => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'descripcionPago' => 'nullable|string|max:500',
        ]);

        $ruta = null;
        try {
            if ($this->comprobante) {
                // Extensión según el contenido y nombre no adivinable (ver ArchivoSeguro)
                $ruta = ArchivoSeguro::guardar($this->comprobante, 'pagos/comprobantes', \App\Support\ArchivoPrivado::DISCO, 'comprobante', 'comprobante');
            }

            $resultado = RepartoPagoService::registrarEnCaja((int) $this->obligacionSeleccionada->user_id, (int) $this->obligacionSeleccionada->id, [
                'monto'            => $this->montoPago,
                'metodo_pago'      => $this->metodoPago,
                'referencia'       => $this->referencia,
                'descripcion'      => $this->descripcionPago,
                'comprobante_path' => $ruta,
            ]);
        } catch (ValidationException $e) {
            if ($ruta) \App\Support\ArchivoPrivado::borrar($ruta);
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError(['monto' => 'montoPago', 'comprobante' => 'comprobante'][$campo] ?? 'pago_general', $mensajes[0]);
            }
            return;
        } catch (\Throwable $e) {
            if ($ruta) \App\Support\ArchivoPrivado::borrar($ruta);
            report($e);
            $this->addError('pago_general', 'Error al registrar el pago: ' . $e->getMessage());
            return;
        }

        $this->cerrarModalPago();
        unset($this->obligaciones);
        $this->dispatch('swal', ['icon' => 'success', 'title' => 'Pago registrado correctamente.', 'timer' => 2000]);
        $this->notificarPago($resultado['pagos']);
    }

    // =========================================================================
    // MODAL PAGO GENERAL
    // =========================================================================
    public function abrirModalPagoGeneral(): void
    {
        if (! $this->filtroEstudiante) {
            $this->dispatch('swal', ['icon' => 'warning', 'title' => 'Seleccione un estudiante primero.']);
            return;
        }

        unset($this->resumenPG);
        if ($this->resumenPG['cantidad'] === 0) {
            $this->dispatch('swal', ['icon' => 'info', 'title' => 'El estudiante no tiene obligaciones pendientes.']);
            return;
        }

        $this->montoTotalPG   = '';
        $this->metodoPagoPG   = 'Efectivo';
        $this->referenciaPG   = '';
        $this->comprobantePG  = null;
        $this->descripcionPG  = '';
        $this->distribucionPG = [];
        $this->showModalPagoGeneral = true;
        unset($this->enRevisionCaja);
        $this->dispatch('modal-opened');
    }

    public function cerrarModalPagoGeneral(): void
    {
        $this->dispatch('modal-closed');
        $this->showModalPagoGeneral = false;
        $this->reset(['montoTotalPG', 'metodoPagoPG', 'referenciaPG', 'comprobantePG', 'descripcionPG', 'distribucionPG']);
        unset($this->resumenPG, $this->enRevisionCaja);
    }

    public function updatedMontoTotalPG(): void
    {
        $this->recalcularDistribucionPG();
    }

    /** Vista previa con la misma regla que se usará al guardar (RepartoPagoService). */
    public function recalcularDistribucionPG(): void
    {
        $monto = (float) $this->montoTotalPG;
        if ($monto <= 0 || ! $this->filtroEstudiante) {
            $this->distribucionPG = [];
            return;
        }

        $this->distribucionPG = collect(RepartoPagoService::previaCaja((int) $this->filtroEstudiante, null, $monto)['partes'])
            ->map(fn($p) => [
                'id'           => $p['obligacion_id'],
                'descripcion'  => $p['concepto'] . ($p['periodo'] ? ' · ' . $p['periodo'] : ''),
                'vencimiento'  => $p['vence'],
                'saldo'        => $p['saldo'],
                'pago'         => $p['monto'],
                'queda_pagado' => $p['queda_pagado'],
            ])
            ->all();
    }

    public function guardarPagoGeneral(): void
    {
        if ($this->sinPermiso('registrar_pagos')) return;

        $this->validate([
            'montoTotalPG'  => ['required', 'numeric', 'min:0.01'],
            'metodoPagoPG'  => 'required|in:Efectivo,Tarjeta,Transferencia,Deposito,Payphone',
            'referenciaPG'  => 'nullable|string|max:100',
            'comprobantePG' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'descripcionPG' => 'nullable|string|max:500',
        ]);

        $ruta = null;
        try {
            if ($this->comprobantePG) {
                $ruta = ArchivoSeguro::guardar($this->comprobantePG, 'pagos/comprobantes', \App\Support\ArchivoPrivado::DISCO, 'comprobante_pg', 'comprobantePG');
            }

            // El reparto se recalcula con datos frescos dentro del servicio (no se usan montos del cliente)
            $resultado = RepartoPagoService::registrarEnCaja((int) $this->filtroEstudiante, null, [
                'monto'            => $this->montoTotalPG,
                'metodo_pago'      => $this->metodoPagoPG,
                'referencia'       => $this->referenciaPG,
                'descripcion'      => $this->descripcionPG,
                'comprobante_path' => $ruta,
                'serie'            => 'PG',
            ]);
        } catch (ValidationException $e) {
            if ($ruta) \App\Support\ArchivoPrivado::borrar($ruta);
            foreach ($e->errors() as $campo => $mensajes) {
                $this->addError(['monto' => 'montoTotalPG', 'comprobantePG' => 'comprobantePG'][$campo] ?? 'pg_error', $mensajes[0]);
            }
            return;
        } catch (\Throwable $e) {
            if ($ruta) \App\Support\ArchivoPrivado::borrar($ruta);
            report($e);
            $this->addError('pg_error', 'Error al registrar el pago: ' . $e->getMessage());
            return;
        }

        $numProcesadas = $resultado['pagos']->count();
        $this->cerrarModalPagoGeneral();
        unset($this->obligaciones);
        $this->dispatch('swal', [
            'icon'  => 'success',
            'title' => "Pago general registrado. {$numProcesadas} obligación(es) procesada(s).",
            'timer' => 3000,
        ]);
        $this->notificarPago($resultado['pagos']);
    }

    /** Aviso al estudiante: con inscripción incluida en una matrícula, el correo de primera matrícula. */
    private function notificarPago(\Illuminate\Support\Collection $pagos): void
    {
        $principal   = $pagos->first();
        $inscripcion = $pagos->first(fn($p) => $p->obligacion?->tipo === 'INSCRIPCION');

        try {
            if ($principal->obligacion?->tipo === 'MATRICULA' && $inscripcion) {
                EnviarNotificacionPagoPrimeraMatricula::dispatch($principal->id, $inscripcion->id);
            } else {
                EnviarNotificacionPago::dispatch($principal->id);
            }
        } catch (\Throwable $e) {
            Log::warning('ObligacionesEstudiante: no se pudo despachar notificación de pago', [
                'pago_id' => $principal->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    // =========================================================================
    // MODAL HISTORIAL DE CUOTAS
    // =========================================================================
    public function abrirHistorial($obligacionId)
    {
        $this->obligacionHistorial = ObligacionesFinanciera::with([
            'estudiante',
            'periodo',
            'matricula',
            'pagos' => fn($q) => $q->orderByDesc('numero_cuota')->orderByDesc('fecha_pago'),
        ])->find($obligacionId);

        $this->showModalHistorial = true;
        $this->dispatch('modal-opened');
    }

    public function cerrarHistorial()
    {
        $this->dispatch('modal-closed');
        $this->showModalHistorial  = false;
        $this->obligacionHistorial = null;
    }

    // =========================================================================
    // MODAL VERIFICAR PAGO (pagos subidos por estudiante desde su portal)
    // =========================================================================
    public function abrirVerificacion($pagoId)
    {
        // Cerrar historial si estaba abierto — evita que su backdrop intercepte clics del modal de verificación
        $this->showModalHistorial  = false;
        $this->obligacionHistorial = null;

        $this->pagoSeleccionado        = Pago::with('obligacion.estudiante')->find($pagoId);
        $this->observacionVerificacion = '';
        // Cómo se aplicará si se aprueba ahora; si sobra, secretaría decide (duplicado o dinero nuevo)
        $this->previaVerificacion = $this->pagoSeleccionado?->estado === Pago::ESTADO_PENDIENTE
            ? RepartoPagoService::previaAprobacion($this->pagoSeleccionado)
            : null;
        $this->showModalVerificacion   = true;
        $this->dispatch('modal-opened');
    }

    public function cerrarVerificacion()
    {
        $this->dispatch('modal-closed');
        $this->showModalVerificacion = false;
        $this->reset(['pagoSeleccionado', 'observacionVerificacion', 'previaVerificacion']);
    }

    /**
     * Aprueba el comprobante y lo reparte con los datos de este momento (RepartoPagoService).
     * $dineroNuevo: si el comprobante supera lo que el estudiante debe, secretaría confirmó que
     * es dinero nuevo y lo que sobra queda como saldo a favor. Si es un duplicado, se rechaza.
     */
    public function aprobarPago(bool $dineroNuevo = false)
    {
        if ($this->sinPermiso('verificar_pagos')) return;
        if (! $this->pagoSeleccionado) return;

        try {
            $resultado = RepartoPagoService::aprobar($this->pagoSeleccionado, $dineroNuevo, $this->observacionVerificacion ?: null);
        } catch (\DomainException $e) {
            // Algo cambió desde que se abrió (otro pago, otra revisión): se muestra el reparto actual
            $fresco = $this->pagoSeleccionado->fresh();
            $this->previaVerificacion = $fresco?->estado === Pago::ESTADO_PENDIENTE ? RepartoPagoService::previaAprobacion($fresco) : null;
            $this->dispatch('swal', ['icon' => 'warning', 'title' => 'Revisa el comprobante', 'text' => $e->getMessage()]);
            return;
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('swal', ['icon' => 'error', 'title' => 'Error al aprobar el pago', 'text' => $e->getMessage()]);
            return;
        }

        $this->cerrarVerificacion();
        unset($this->obligaciones, $this->saldosAFavor);
        $this->dispatch('swal', [
            'icon'  => 'success',
            'title' => 'Pago aprobado correctamente.',
            'text'  => $resultado['sobrante'] > 0
                ? '$' . number_format($resultado['sobrante'], 2) . ' quedaron como saldo a favor del estudiante.'
                : null,
            'timer' => 2500,
        ]);

        try {
            EnviarNotificacionPago::dispatch($resultado['pago']->id);
        } catch (\Throwable $e) {
            Log::warning('ObligacionesEstudiante: no se pudo despachar notificación de aprobación', [
                'pago_id' => $resultado['pago']->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /** "Es el mismo pago que ya se registró": se rechaza con ese motivo. */
    public function rechazarDuplicado(): void
    {
        if (trim((string) $this->observacionVerificacion) === '') {
            $this->observacionVerificacion = 'Pago duplicado: este dinero ya se registró en otro pago.';
        }

        $this->rechazarPago();
    }

    public function rechazarPago()
    {
        if ($this->sinPermiso('verificar_pagos')) return;

        $this->validate([
            'observacionVerificacion' => 'required|min:10',
        ], [
            'observacionVerificacion.required' => 'Debe ingresar el motivo del rechazo.',
            'observacionVerificacion.min'      => 'El motivo debe tener al menos 10 caracteres.',
        ]);

        if (! $this->pagoSeleccionado) return;

        // Solo se rechaza lo que sigue en revisión (un pago ya aprobado y repartido no se toca aquí)
        if ($this->pagoSeleccionado->fresh()?->estado !== Pago::ESTADO_PENDIENTE) {
            $this->cerrarVerificacion();
            $this->dispatch('swal', ['icon' => 'warning', 'title' => 'Este comprobante ya fue revisado.']);
            return;
        }

        try {
            DB::beginTransaction();

            $this->pagoSeleccionado->update([
                'estado'         => Pago::ESTADO_RECHAZADO,
                'descripcion'    => ($this->pagoSeleccionado->descripcion ?? '')
                    . ' | Rechazado: ' . $this->observacionVerificacion,
                // En su propio campo: la app lo muestra con "Volver a enviar"
                'motivo_rechazo' => \Illuminate\Support\Str::limit(trim($this->observacionVerificacion), 497),
            ]);
            // PagoObserver::updated() detecta wasChanged('estado') y llama actualizarEstado() — no duplicar

            DB::commit();

            // Notificación push al estudiante con el motivo (nunca impide el rechazo)
            \App\Services\Push\PushAutomatico::pagoRechazado($this->pagoSeleccionado->fresh(), $this->observacionVerificacion);

            $this->cerrarVerificacion();
            unset($this->obligaciones);
            $this->dispatch('swal', ['icon' => 'warning', 'title' => 'Pago rechazado.', 'timer' => 2000]);
        } catch (\Exception $e) {
            DB::rollBack();
            $this->dispatch('swal', ['icon' => 'error', 'title' => 'Error al rechazar el pago', 'text' => $e->getMessage()]);
        }
    }

    // =========================================================================
    // HELPERS
    // =========================================================================
    public function seleccionarFiltroEstudiante($id, $nombre, $cedula)
    {
        $this->filtroEstudiante       = $id;
        $this->filtroEstudianteNombre = $nombre . ' — ' . $cedula;
        $this->filtroBusquedaTexto    = $nombre . ' — ' . $cedula;
        $this->showDropdownFiltro     = false;
        unset($this->resultadosFiltro);
        $this->resetPage();
    }

    public function updatedFiltroBusquedaTexto()
    {
        if ($this->filtroBusquedaTexto !== $this->filtroEstudianteNombre) {
            $this->filtroEstudiante = '';
        }
        $this->showDropdownFiltro = strlen($this->filtroBusquedaTexto) >= 3;
        unset($this->resultadosFiltro);
    }

    public function limpiarFiltroEstudiante()
    {
        $this->filtroEstudiante       = '';
        $this->filtroEstudianteNombre = '';
        $this->filtroBusquedaTexto    = '';
        $this->showDropdownFiltro     = false;
        unset($this->resultadosFiltro);
        $this->resetPage();
    }

    public function toggleFiltroPendientes()
    {
        $this->filtroPendientesVerif = ! $this->filtroPendientesVerif;
        unset($this->obligaciones);
        $this->resetPage();
    }

    public function limpiarFiltroMatricula()
    {
        $this->filtroMatricula = null;
    }

    // =========================================================================
    // RENDER
    // =========================================================================

    #[Layout('layouts.admin')]
    public function render()
    {
        return view('livewire.administration.obligaciones-estudiante', [
            'obligaciones'      => $this->obligaciones,
            'estudiantes'       => $this->estudiantes,
            'resultadosBusqueda' => $this->resultadosBusqueda,
            'resultadosFiltro'  => $this->resultadosFiltro,
        ]);
    }
}
