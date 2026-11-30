<?php

namespace App\Http\Controllers\Api\Estudiante;

use App\Http\Controllers\Controller;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Periodo;
use App\Services\CuadreCarreraService;
use App\Services\PagoEstudianteService;
use App\Services\RepartoPagoService;
use App\Services\SaldoAFavorService;
use App\Support\Dinero;
use Illuminate\Http\Request;

class ObligacionesController extends Controller
{
    /** Pendientes primero, luego parciales, vencidas y pagadas (funciona en MySQL y en SQLite). */
    const ORDEN_ESTADO = "CASE estado WHEN 'Pendiente' THEN 1 WHEN 'Parcial' THEN 2 WHEN 'Vencido' THEN 3 WHEN 'Pagado' THEN 4 ELSE 5 END";

    public function resumen(Request $request)
    {
        $userId = $request->user()->id;
        $user   = $request->user();

        // La matrícula actual no es la de validación ni una retirada o cancelada
        $ultimaMatricula  = Matricula::actualDelEstudiante($userId, ['carrera']);
        $periodoDeCarrera = $ultimaMatricula?->carrera?->periodoActual();
        $periodoId        = $periodoDeCarrera?->id;

        // También los períodos donde solo tiene cobros (p. ej. el saldo de validación), como la web
        $periodos = Periodo::where(fn($q) => $q
                ->whereHas('matriculas', fn($m) => $m->where('user_id', $userId))
                ->orWhereHas('obligacionesFinancieras', fn($o) => $o->where('user_id', $userId)))
            ->orderByDesc('fecha_inicio')
            ->get()
            ->map(fn($p) => ['id' => $p->id, 'descripcion' => $p->description]);

        $deudaActual = 0;
        $totalPagado = 0;

        if ($periodoId) {
            $obs = ObligacionesFinanciera::where('user_id', $userId)
                ->where('periodo_id', $periodoId)
                ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', Pago::ESTADO_APROBADO)], 'monto')
                ->get();

            $deudaActual = $obs->whereIn('estado', ['Pendiente', 'Parcial', 'Vencido'])
                ->sum(fn($ob) => max(0, $ob->monto_final - ($ob->pagado ?? 0)));
            $totalPagado = $obs->sum(fn($ob) => $ob->pagado ?? 0);
        }

        // Cuánto le falta de la carrera (matrícula + colegiatura), con el mismo cálculo del cuadre de
        // carrera. Antes era el costo de la carrera menos todo lo pagado (incluía arrastres, multas,
        // reintegros y no veía validación, becas ni saldo a favor).
        $carrera = $ultimaMatricula?->carrera
            ? CuadreCarreraService::resumenParaEstudiante($userId, $ultimaMatricula->carrera)
            : null;

        return response()->json([
            'success' => true,
            'data' => [
                'periodo_actual_id' => $periodoId,
                'periodos'          => $periodos,
                'deuda_actual'      => Dinero::api($deudaActual),
                'total_pagado'      => Dinero::api($totalPagado),
                'saldo_carrera'     => Dinero::api($carrera['falta_total'] ?? 0),
                // Pago adelantado que aún no se aplicó (se aplica solo en la próxima matrícula)
                'saldo_a_favor'     => Dinero::api($carrera['saldo_a_favor'] ?? SaldoAFavorService::disponibleTotal($userId)),
                'carrera'           => $carrera,
            ],
        ]);
    }

    public function index(Request $request)
    {
        $userId  = $request->user()->id;
        $filtros = $request->validate([
            'tipo'       => 'nullable|string|max:30',
            'estado'     => 'nullable|string|max:30',
            'periodo_id' => 'nullable|integer',
        ]);

        // Lo pagado se suma en la misma consulta (antes: 1 consulta extra por obligación para
        // "pagado" y otra para "saldo"); los pagos ya no se cargan porque la lista no los usa.
        $paginado = ObligacionesFinanciera::with('periodo:id,description')
            ->withSum(['pagos as pagado_aprobado' => fn($q) => $q->where('estado', Pago::ESTADO_APROBADO)], 'monto')
            ->withSum(['pagos as en_revision' => fn($q) => $q->where('estado', Pago::ESTADO_PENDIENTE)], 'monto')
            ->where('user_id', $userId)
            ->when($filtros['tipo'] ?? null,       fn($q, $v) => $q->where('tipo', $v))
            ->when($filtros['estado'] ?? null,     fn($q, $v) => $q->where('estado', $v))
            ->when(! ($filtros['estado'] ?? null), fn($q) => $q->where('estado', '!=', 'Invalidado'))
            ->when($filtros['periodo_id'] ?? null, fn($q, $v) => $q->where('periodo_id', $v))
            ->orderByRaw(self::ORDEN_ESTADO)
            ->orderBy('fecha_vencimiento')
            ->paginate(10);

        // Matrículas de esta página con su matrícula abierta: su inscripción se paga con ella (una consulta)
        $conMatriculaAbierta = ObligacionesFinanciera::whereIn('matricula_id',
                $paginado->getCollection()->where('tipo', 'INSCRIPCION')->pluck('matricula_id')->filter()->unique())
            ->where('tipo', 'MATRICULA')
            ->whereIn('estado', RepartoPagoService::ESTADOS_ABIERTOS)
            ->pluck('matricula_id')
            ->flip();

        return response()->json([
            'success' => true,
            'data'    => $paginado->map(fn($ob) => $this->formatObligacion($ob,
                ! ($ob->tipo === 'INSCRIPCION' && $conMatriculaAbierta->has($ob->matricula_id)))),
            'meta'    => [
                'current_page' => $paginado->currentPage(),
                'last_page'    => $paginado->lastPage(),
                'total'        => $paginado->total(),
            ],
        ]);
    }

    public function pagar(Request $request, int $id)
    {
        $obligacion = ObligacionesFinanciera::where('user_id', $request->user()->id)->findOrFail($id);

        // Reintento del mismo envío (se cortó la conexión después de que el comprobante llegó):
        // se responde con el pago ya registrado en vez de crear otro
        $clave = $request->input('clave_envio');
        if (is_string($clave) && preg_match('/^[A-Za-z0-9\-]{16,64}$/', $clave)
            && ($previo = $this->pagoPorClave($request->user()->id, $clave))) {
            return $this->respuestaPago($previo, [], yaRegistrado: true);
        }

        // Pagada, invalidada o una inscripción cuya matrícula sigue abierta (se cubre con ella)
        if ($motivo = PagoEstudianteService::motivoNoPagable($obligacion)) {
            return response()->json(['success' => false, 'message' => $motivo], 422);
        }

        $datos = $request->validate([
            'monto'       => 'required|numeric|min:0.01',
            'metodo_pago' => 'required|in:' . implode(',', PagoEstudianteService::METODOS_ESTUDIANTE),
            'referencia'  => 'nullable|string|max:100',
            'comprobante' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'descripcion' => 'nullable|string|max:500',
            'clave_envio' => ['nullable', 'string', 'regex:/^[A-Za-z0-9\-]{16,64}$/'],
        ], [
            'comprobante.required' => 'Debe adjuntar el comprobante de pago.',
        ]);

        // Reparto estimado antes de registrar (después, este mismo pago ya contaría como "en revisión")
        $estimado = PagoEstudianteService::limites($obligacion, (float) $datos['monto']);

        // Máximo (lo que debe − lo que ya está en revisión), bloqueo y nombre seguro del archivo: en el servicio
        try {
            $pago = PagoEstudianteService::registrar($request->user(), $obligacion->id, $datos, $request->file('comprobante'));
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Dos envíos con la misma clave al mismo tiempo: el primero ganó
            $previo = isset($datos['clave_envio']) ? $this->pagoPorClave($request->user()->id, $datos['clave_envio']) : null;
            if (! $previo) throw $e;
            return $this->respuestaPago($previo, [], yaRegistrado: true);
        }

        return $this->respuestaPago($pago, $estimado['partes']);
    }

    private function pagoPorClave(int $userId, string $clave): ?Pago
    {
        return Pago::where('clave_envio', $clave)
            ->whereHas('obligacion', fn($q) => $q->where('user_id', $userId))
            ->first();
    }

    private function respuestaPago(Pago $pago, array $reparto, bool $yaRegistrado = false)
    {
        return response()->json([
            'success' => true,
            'message' => $yaRegistrado
                ? 'Este pago ya estaba registrado. La secretaría verificará tu comprobante en breve.'
                : 'Pago registrado. La secretaría verificará tu comprobante en breve.',
            'data'    => [
                'numero_comprobante' => $pago->numero_comprobante,
                'monto'              => Dinero::api($pago->monto),
                'estado'             => $pago->estado,
                'obligacion_id'      => $pago->obligacion_id,
                // Cómo se aplicará al aprobarlo (secretaría lo confirma con los datos de ese momento)
                'reparto_estimado'   => $reparto,
                // Era un reintento del mismo envío: no se registró de nuevo
                'ya_registrado'      => $yaRegistrado,
            ],
        ], $yaRegistrado ? 200 : 201);
    }

    /**
     * Antes de pagar: hasta cuánto puede enviar con esta obligación y cómo se repartiría el monto.
     * La misma regla que el portal web (RepartoPagoService).
     */
    public function reparto(Request $request, int $id)
    {
        $obligacion = ObligacionesFinanciera::where('user_id', $request->user()->id)->findOrFail($id);

        // Pagada, invalidada o una inscripción cuya matrícula sigue abierta (se cubre con ella)
        if ($motivo = PagoEstudianteService::motivoNoPagable($obligacion)) {
            return response()->json(['success' => false, 'message' => $motivo], 422);
        }

        $monto  = $request->validate(['monto' => 'nullable|numeric|min:0.01'])['monto'] ?? null;
        $limite = PagoEstudianteService::limites($obligacion, $monto !== null ? (float) $monto : null);
        $excede = $monto !== null && (float) $monto > $limite['maximo'] + RepartoPagoService::CENTAVO;

        return response()->json([
            'success' => true,
            'data'    => [
                'maximo'          => Dinero::api($limite['maximo']),
                'en_revision'     => Dinero::api($limite['en_revision']),
                'saldo_obligacion' => Dinero::api($limite['saldo_elegida']),
                'monto_sugerido'  => Dinero::api(min($limite['maximo'], $limite['saldo_elegida'] > 0 ? $limite['saldo_elegida'] : $limite['maximo'])),
                'excede'          => $excede,
                'mensaje'         => $excede ? PagoEstudianteService::mensajeTope($limite) : null,
                'mensaje_limite'  => RepartoPagoService::MENSAJE_LIMITE,
                'partes'          => $excede ? [] : $limite['partes'],
                // Dónde transferir o depositar (las que Configuración muestra a los estudiantes)
                'cuentas_bancarias' => \App\Models\CuentaBancaria::paraEstudiantes(),
                'metodos_pago'    => PagoEstudianteService::METODOS_ESTUDIANTE,
            ],
        ]);
    }

    public function historial(Request $request, int $id)
    {
        $obligacion = ObligacionesFinanciera::with([
            'periodo:id,description',
            'pagos' => fn($q) => $q->withSum('saldosGenerados as a_favor', 'monto')
                ->withCount('partes')
                ->with(['pagoOrigen:id,numero_comprobante', 'saldoAFavor:id,origen'])
                ->orderByDesc('numero_cuota')->orderByDesc('fecha_pago'),
        ])
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        // Los pagos ya están cargados: lo pagado se suma de ahí, sin otra consulta
        $obligacion->pagado_aprobado = $obligacion->pagos->where('estado', Pago::ESTADO_APROBADO)->sum(fn($p) => (float) $p->monto);
        $obligacion->en_revision     = $obligacion->pagos->where('estado', Pago::ESTADO_PENDIENTE)->sum(fn($p) => (float) $p->monto);

        return response()->json([
            'success' => true,
            'data' => [
                'obligacion' => $this->formatObligacion($obligacion,
                    ! ($obligacion->tipo === 'INSCRIPCION' && PagoEstudianteService::motivoNoPagable($obligacion))),
                'pagos'      => $obligacion->pagos->map(fn($p) => [
                    'id'                 => $p->id,
                    'numero_comprobante' => $p->numero_comprobante,
                    // Número (la app lo lee como número; antes llegaba como texto "100.00")
                    'monto'              => Dinero::api($p->monto),
                    'metodo_pago'        => $p->metodo_pago,
                    'estado'             => $p->estado,
                    'numero_cuota'       => $p->numero_cuota,
                    'fecha_pago'         => $p->fecha_pago?->format('d/m/Y H:i'),
                    'descripcion'        => $p->descripcion,
                    // Parte de este pago que quedó como saldo a favor (excedente, retiro, beca)
                    'a_saldo_a_favor'    => Dinero::api($p->a_favor ?? 0),
                    'origen'             => $this->origenPago($p),
                    // Enlace firmado para abrir el comprobante (vence en 1 hora; null si no tiene)
                    'comprobante_url'    => \App\Support\ArchivoPrivado::url($p->comprobante_path),
                    // Por qué secretaría lo rechazó (la app ofrece "Volver a enviar")
                    'motivo_rechazo'     => $p->estado === Pago::ESTADO_RECHAZADO ? $this->motivoRechazo($p) : null,
                ]),
            ],
        ]);
    }

    /** Motivo del rechazo: el campo propio o, en rechazos de antes, lo pegado a la descripción. */
    private function motivoRechazo(Pago $p): ?string
    {
        if ($p->motivo_rechazo) return $p->motivo_rechazo;
        $pos = strrpos((string) $p->descripcion, '| Rechazado:');

        return $pos === false ? null : trim(substr((string) $p->descripcion, $pos + strlen('| Rechazado:')));
    }

    /**
     * De dónde salió un pago, en palabras del estudiante:
     *  - saldo_a_favor: se cubrió con un pago adelantado (admisión, excedente, retiro, beca);
     *  - reparto: es la parte de un comprobante que se aplicó a esta obligación;
     *  - pago_general: registrado en secretaría con el pago general;
     *  - repartido: es el comprobante original y otra parte se aplicó a otras obligaciones;
     *  - pago: un pago directo (comprobante del estudiante o cobro en caja).
     * "partes": a cuántas obligaciones más se aplicó este mismo comprobante (solo el original).
     */
    private function origenPago(Pago $p): array
    {
        return ['partes' => (int) ($p->partes_count ?? 0)] + match (true) {
            (bool) $p->saldo_a_favor_id => [
                'tipo'               => 'saldo_a_favor',
                'texto'              => 'Cubierto con tu saldo a favor (' . mb_strtolower($p->saldoAFavor?->origenLabel() ?? 'pago adelantado') . ')',
                'comprobante_origen' => null,
            ],
            (bool) $p->pago_origen_id => [
                'tipo'               => 'reparto',
                'texto'              => 'Parte del comprobante ' . ($p->pagoOrigen?->numero_comprobante ?? '') . ' aplicada a esta obligación',
                'comprobante_origen' => $p->pagoOrigen?->numero_comprobante,
            ],
            str_starts_with((string) $p->numero_comprobante, 'ISTC-PG-') => [
                'tipo'               => 'pago_general',
                'texto'              => 'Pago general registrado en secretaría',
                'comprobante_origen' => null,
            ],
            ($p->partes_count ?? 0) > 0 => [
                'tipo'               => 'repartido',
                'texto'              => 'Este comprobante también se aplicó a ' . $p->partes_count
                    . ($p->partes_count === 1 ? ' obligación más' : ' obligaciones más'),
                'comprobante_origen' => null,
            ],
            default => ['tipo' => 'pago', 'texto' => 'Pago', 'comprobante_origen' => null],
        };
    }

    /**
     * Requiere $ob->pagado_aprobado y $ob->en_revision (withSum o calculados); así no se consulta
     * fila por fila. $inscripcionPagable: false si es una inscripción cuya matrícula sigue abierta.
     */
    private function formatObligacion(ObligacionesFinanciera $ob, bool $inscripcionPagable = true): array
    {
        $pagado     = round((float) ($ob->pagado_aprobado ?? 0), 2);
        $enRevision = round((float) ($ob->en_revision ?? 0), 2);

        return [
            'id'                => $ob->id,
            'tipo'              => $ob->tipo,
            'descripcion'       => $ob->descripcion,
            'monto_original'    => Dinero::api($ob->monto_original),
            'descuento'         => Dinero::api($ob->descuento),
            'monto_final'       => Dinero::api($ob->monto_final),
            'saldo'             => Dinero::api((float) $ob->monto_final - $pagado),
            'total_pagado'      => Dinero::api($pagado),
            'estado'            => $ob->estado,
            'fecha_vencimiento' => $ob->fecha_vencimiento?->format('d/m/Y'),
            'periodo'           => $ob->periodo
                ? ['id' => $ob->periodo->id, 'descripcion' => $ob->periodo->description]
                : null,
            // Comprobantes del estudiante que secretaría aún no revisa
            'en_revision'       => Dinero::api($enRevision),
            // Si tiene sentido mostrar "Pagar": no está pagada ni anulada, lo que está en revisión
            // no la cubre ya, y si es inscripción, su matrícula ya se pagó (si no, se cubre con ella).
            // El máximo exacto lo da obligaciones/{id}/reparto.
            'puede_pagar'       => ! in_array($ob->estado, PagoEstudianteService::ESTADOS_NO_PAGABLES, true)
                && round((float) $ob->monto_final - $pagado - $enRevision, 2) > 0
                && $inscripcionPagable,
        ];
    }
}
