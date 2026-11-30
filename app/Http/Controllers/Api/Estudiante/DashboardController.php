<?php

namespace App\Http\Controllers\Api\Estudiante;

use App\Http\Controllers\Controller;
use App\Models\AsignacionDocente;
use App\Models\Aviso;
use App\Models\DetalleMatricula;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Periodo;
use App\Services\DiasNoLectivosEstudianteService;
use App\Services\RepartoPagoService;
use App\Services\SaldoAFavorService;
use App\Support\Dinero;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user   = $request->user();
        $userId = $user->id;

        // La matrícula actual no es la de validación ni una retirada o cancelada
        $ultimaMatricula  = Matricula::actualDelEstudiante($userId, ['carrera', 'periodo']);

        $periodoActual = $ultimaMatricula?->carrera?->periodoActual();
        $periodoId     = $periodoActual?->id;

        // ── Deuda período actual ──────────────────────────────────────────
        $deudaActual = 0;
        if ($periodoId) {
            $deudaActual = ObligacionesFinanciera::where('user_id', $userId)
                ->where('periodo_id', $periodoId)
                ->whereIn('estado', ['Pendiente', 'Parcial', 'Vencido'])
                ->withSum(['pagos as pagado' => fn($q) => $q->where('estado', Pago::ESTADO_APROBADO)], 'monto')
                ->get()
                ->sum(fn($ob) => max(0, $ob->monto_final - ($ob->pagado ?? 0)));
        }

        // ── Materias inscritas ────────────────────────────────────────────
        $materiasInscritas = 0;
        // Solo si su matrícula es del período en curso (no las de un semestre anterior)
        if ($periodoId && $ultimaMatricula && (int) $ultimaMatricula->periodo_id === (int) $periodoId) {
            $materiasInscritas = DetalleMatricula::where('matricula_id', $ultimaMatricula->id)
                ->where('estado', 'Inscrito')
                ->count();
        }

        // ── Días no lectivos (período en curso de su carrera, como "Tus clases de hoy") ──
        $noLectivos = $periodoId ? DiasNoLectivosEstudianteService::proximos($userId, $periodoId) : collect();
        $hoy        = DiasNoLectivosEstudianteService::hoy($noLectivos);

        // ── Avisos no leídos ──────────────────────────────────────────────
        $avisosSinLeer  = 0;
        $avisosRecientes = [];
        $periodoActivo  = Periodo::periodoActivoGlobal();

        if ($periodoActivo) {
            $asignacionIds = AsignacionDocente::idsDelEstudiante($userId, $periodoActivo->id);

            if ($asignacionIds->isNotEmpty()) {
                $avisosSinLeer = Aviso::whereIn('asignacion_docente_id', $asignacionIds)
                    ->where('fecha_aviso', '>=', now()->startOfDay())
                    ->whereDoesntHave('lecturas', fn($q) => $q->where('user_id', $userId))
                    ->count();

                $avisosRecientes = Aviso::with(['asignacionDocente.materia'])
                    ->whereIn('asignacion_docente_id', $asignacionIds)
                    ->withExists(['lecturas as leido' => fn($q) => $q->where('user_id', $userId)])
                    ->where('fecha_aviso', '>=', now()->startOfDay())
                    ->orderBy('fecha_aviso')
                    ->limit(3)
                    ->get()
                    ->map(fn($a) => [
                        'id'          => $a->id,
                        'titulo'      => $a->titulo,
                        'tipo'        => $a->tipo,
                        'tipo_label'  => Aviso::tipoLabel($a->tipo),
                        'materia'     => $a->asignacionDocente?->materia?->name,
                        'fecha_aviso' => $a->fecha_aviso->format('d/m/Y'),
                        'tiempo'      => $a->tiempo_faltante,
                        'estado'      => $a->estado,
                        'leido'       => (bool) $a->leido,
                    ])
                    ->values();
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'estudiante' => [
                    'nombre'     => $user->name,
                    'first_name' => $user->first_name,
                    'last_name'  => $user->last_name,
                    'cedula'     => $user->cedula,
                    'email'      => $user->email,
                ],
                'periodo_actual' => $periodoActual ? [
                    'id'          => $periodoActual->id,
                    'descripcion' => $periodoActual->description,
                    'fecha_inicio'=> $periodoActual->fecha_inicio?->format('d/m/Y'),
                    'fecha_fin'   => $periodoActual->fecha_fin?->format('d/m/Y'),
                ] : null,
                'carrera' => $ultimaMatricula?->carrera ? [
                    'id'     => $ultimaMatricula->carrera->id,
                    'nombre' => $ultimaMatricula->carrera->name,
                    'codigo' => $ultimaMatricula->carrera->code,
                ] : null,
                // Aviso amarillo de "Tus clases de hoy": feriado o clases suspendidas (null si es un día
                // normal) y los próximos días sin clases de las siguientes 2 semanas
                'hoy'                  => $hoy ? collect($hoy)->except('detalle')->all() : null,
                'no_lectivos_proximos' => $noLectivos->all(),
                // Lo que falta para habilitar la matrícula ("Pagar matrícula": un solo comprobante); null si nada
                'matricula_pendiente' => RepartoPagoService::pendienteHabilitacion($userId),
                'materias_inscritas' => $materiasInscritas,
                'deuda_actual'       => Dinero::api($deudaActual),
                // Pago adelantado que aún no se aplicó (se aplica solo en la próxima matrícula)
                'saldo_a_favor'      => Dinero::api(SaldoAFavorService::disponibleTotal($userId)),
                'avisos_sin_leer'    => $avisosSinLeer,
                'avisos_recientes'   => $avisosRecientes,
                // Notificaciones push sin leer de la bandeja (últimos 30 días)
                'notificaciones_sin_leer' => \App\Services\Push\PushService::sinLeer($userId),
                // Etiquetas de la ficha del inicio: cómo ingresó y sus becas o convenios
                'ingreso'    => $ultimaMatricula?->carrera
                    ? \Illuminate\Support\Arr::only(\App\Services\PerfilAcademicoService::ingreso($userId, $ultimaMatricula->carrera), ['tipo', 'descripcion'])
                    : null,
                'beneficios' => \App\Services\PerfilAcademicoService::beneficios($userId, $periodoId),
            ],
        ]);
    }
}
