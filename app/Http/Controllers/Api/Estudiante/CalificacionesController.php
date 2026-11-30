<?php

namespace App\Http\Controllers\Api\Estudiante;

use App\Http\Controllers\Controller;
use App\Models\DetalleMatricula;
use App\Models\Matricula;
use App\Models\Periodo;
use Illuminate\Http\Request;

class CalificacionesController extends Controller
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
            ->orderBy('id', 'desc')->get()->map(fn($p) => [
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

    public function notas(Request $request, int $periodoId)
    {
        $userId = $request->user()->id;

        // Con matrícula regular y de validación en el mismo período, se muestran las notas regulares
        $matricula = Matricula::delEstudianteEnPeriodo($userId, $periodoId);

        if (! $matricula) {
            return response()->json([
                'success' => true,
                'data'    => ['matricula' => null, 'filas' => [], 'resumen' => null],
            ]);
        }

        $detalles = DetalleMatricula::with([
            'materia:id,name,code,nota_minima_aprobacion',
            'paralelo:id,code',
            'calificacion.docente:id,name',
        ])
            ->where('matricula_id', $matricula->id)
            ->where('estado', 'Inscrito')
            ->orderBy('materia_id')
            ->get();

        $filas = $detalles->map(function ($d) {
            // El estudiante solo ve las notas que el docente publicó: un borrador se ve "Pendiente"
            $cal = $d->calificacion?->es_borrador ? null : $d->calificacion;
            return [
                'detalle_id'       => $d->id,
                'materia'          => $d->materia?->name ?? '---',
                'materia_code'     => $d->materia?->code ?? '',
                'nota_minima'      => $d->materia?->nota_minima_aprobacion,
                'paralelo'         => $d->paralelo?->code ?? '---',
                'tipo'             => $d->tipo,
                'es_repeticion'    => (bool) $d->es_repeticion,
                'insumo1'          => $cal?->insumo1,
                'insumo2'          => $cal?->insumo2,
                'insumo3'          => $cal?->insumo3,
                'insumo4'          => $cal?->insumo4,
                'insumo5'          => $cal?->insumo5,
                'promedio_insumos' => $cal?->promedio_insumos,
                'examen_parcial'   => $cal?->examen_parcial,
                'examen_final'     => $cal?->examen_final,
                'nota_final'       => $cal?->nota_final,
                'nota_suspenso'    => $cal?->nota_suspenso,
                'estado_final'     => $cal?->estado_final ?? 'Pendiente',
                // Siempre false: los borradores ya no se envían (se deja el campo para la app publicada)
                'es_borrador'      => false,
                'publicada'        => $cal !== null,
                'docente'          => $cal?->docente?->name ?? '---',
            ];
        })->values();

        $notasValidas = $filas->pluck('nota_final')->filter(fn($n) => $n !== null);

        return response()->json([
            'success' => true,
            'data' => [
                'periodo_id' => $periodoId,
                'matricula'  => ['id' => $matricula->id, 'code' => $matricula->code],
                'filas'      => $filas,
                'resumen'    => [
                    'total_materias'   => $filas->count(),
                    'aprobadas'        => $filas->where('estado_final', 'Aprobado')->count(),
                    'reprobadas'       => $filas->where('estado_final', 'Reprobado')->count(),
                    'promedio_general' => $notasValidas->count() > 0 ? round($notasValidas->avg(), 2) : 0,
                ],
                // Nombres de los 5 insumos y pesos de cada parte según la fórmula del período
                'formula'    => \App\Support\FormulaCalificacion::paraApi((bool) Periodo::whereKey($periodoId)->value('nuevo_calculo')),
            ],
        ]);
    }
}
