<?php

namespace App\Http\Controllers\Api\Estudiante;

use App\Http\Controllers\Controller;
use App\Models\AsignacionDocente;
use App\Models\DetalleMatricula;
use App\Models\Horario;
use App\Models\Matricula;
use App\Models\Periodo;
use App\Services\DiasNoLectivosEstudianteService;
use Illuminate\Http\Request;

class HorariosController extends Controller
{
    public function periodos(Request $request)
    {
        $user = $request->user();

        // La matrícula actual: no la de validación ni una retirada o cancelada
        $ultimaMatricula  = Matricula::actualDelEstudiante($user->id, ['carrera']);
        $periodoDeCarrera = $ultimaMatricula?->carrera?->periodoActual();

        // Solo los períodos del estudiante (donde se matriculó) y el actual de su carrera
        $periodos = Periodo::where(fn($q) => $q
                ->whereHas('matriculas', fn($m) => $m->where('user_id', $user->id))
                ->when($periodoDeCarrera, fn($q) => $q->orWhere('id', $periodoDeCarrera->id)))
            ->orderBy('fecha_inicio', 'desc')->get()->map(fn($p) => [
            'id'          => $p->id,
            'descripcion' => $p->description,
            'es_actual'   => $p->id === $periodoDeCarrera?->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'periodo_actual_id' => $periodoDeCarrera?->id,
                'periodos'          => $periodos,
            ],
        ]);
    }

    public function horario(Request $request, int $periodoId)
    {
        $userId = $request->user()->id;

        $dias = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'];
        $horariosPorDia = array_fill_keys($dias, []);

        // Sus clases del período (la misma consulta que usa el aviso de días no lectivos)
        $horarios = DiasNoLectivosEstudianteService::horarios($userId, $periodoId)
            ->whereIn('dia_semana', $dias)
            ->values();

        if ($horarios->isEmpty()) {
            return response()->json([
                'success' => true,
                'data'    => ['periodo_id' => $periodoId, 'horarios_por_dia' => $horariosPorDia, 'hoy' => null, 'no_lectivos_proximos' => []],
            ]);
        }

        // Feriados y clases suspendidas de hoy a 2 semanas (misma regla que el horario web)
        $noLectivos  = DiasNoLectivosEstudianteService::proximos($userId, $periodoId, $horarios);
        $hoy         = DiasNoLectivosEstudianteService::hoy($noLectivos);
        $diaHoy      = DiasNoLectivosEstudianteService::DIAS[now()->dayOfWeekIso - 1];
        $suspendidas = collect($hoy['clases_suspendidas'] ?? [])->flip();
        $motivoDe    = fn(int $horarioId) => collect($hoy['detalle'] ?? [])
            ->first(fn($d) => in_array($horarioId, array_column($d['clases'], 'horario_id'), true))['nombre'] ?? null;

        // Docentes de todas sus materias en una sola consulta (antes: una por cada clase de la semana)
        $docentes = AsignacionDocente::with('docente:id,name')
            ->where('periodo_id', $periodoId)
            ->whereIn('materia_id', $horarios->pluck('materia_id')->unique())
            ->whereIn('paralelo_id', $horarios->pluck('paralelo_id')->unique())
            ->orderBy('id')
            ->get(['id', 'materia_id', 'paralelo_id', 'docente_id'])
            ->groupBy(fn($a) => $a->materia_id . '|' . $a->paralelo_id)
            ->map->first();

        foreach ($horarios as $h) {
            if (! array_key_exists($h->dia_semana, $horariosPorDia)) continue;

            $asignacion = $docentes->get($h->materia_id . '|' . $h->paralelo_id);

            $horariosPorDia[$h->dia_semana][] = [
                'id'           => $h->id,
                'materia'      => $h->materia?->name ?? 'Sin materia',
                'materia_code' => $h->materia?->code ?? '',
                'docente'      => $asignacion?->docente?->name ?? 'Sin docente asignado',
                'aula'         => $h->aula,
                // "HH:mm" en hora local (antes salía como fecha UTC y la app restaba 5 horas)
                'hora_inicio'  => DiasNoLectivosEstudianteService::hora($h->hora_inicio),
                'hora_fin'     => DiasNoLectivosEstudianteService::hora($h->hora_fin),
                'paralelo'     => $h->paralelo?->name,
                'modalidad'    => $h->modalidad_clase ?? null,
                'color'        => $this->colorMateria($h->materia_id),
                // Solo para las clases de hoy: feriado o clase suspendida (aviso amarillo de la app)
                'suspendida_hoy' => $h->dia_semana === $diaHoy && $suspendidas->has($h->id),
                'motivo_hoy'     => $h->dia_semana === $diaHoy && $suspendidas->has($h->id) ? $motivoDe($h->id) : null,
            ];
        }

        foreach ($horariosPorDia as $dia => $lista) {
            usort($lista, fn($a, $b) => strcmp($a['hora_inicio'], $b['hora_inicio']));
            $horariosPorDia[$dia] = array_values($lista);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'periodo_id'           => $periodoId,
                'horarios_por_dia'     => $horariosPorDia,
                // Resumen de hoy (null si es un día normal) y próximos días sin clases
                'hoy'                  => $hoy ? collect($hoy)->except('detalle')->all() : null,
                'no_lectivos_proximos' => $noLectivos->all(),
            ],
        ]);
    }

    private function colorMateria(int $materiaId): string
    {
        $paleta = ['#2563eb', '#16a34a', '#dc2626', '#7c3aed', '#ea580c', '#0891b2', '#0f766e', '#ca8a04'];
        return $paleta[$materiaId % count($paleta)];
    }
}
