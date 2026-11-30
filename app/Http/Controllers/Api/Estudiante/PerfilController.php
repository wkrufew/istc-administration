<?php

namespace App\Http\Controllers\Api\Estudiante;

use App\Http\Controllers\Controller;
use App\Models\Matricula;
use Illuminate\Http\Request;

class PerfilController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        // La matrícula actual: no la de validación ni una retirada o cancelada (solo se carga una)
        $ultimaMatricula = Matricula::actualDelEstudiante($user->id, ['carrera', 'periodo:id,description']);
        $carrera         = $ultimaMatricula?->carrera;

        return response()->json([
            'success' => true,
            'data' => [
                'id'               => $user->id,
                'nombre'           => $user->name,
                'first_name'       => $user->first_name,
                'last_name'        => $user->last_name,
                'email'            => $user->email,
                'cedula'           => $user->cedula,
                'phone'            => $user->phone,
                'address'          => $user->address,
                'fecha_nacimiento' => $user->fecha_nacimiento?->format('d/m/Y'),
                'genero'           => $user->genero,
                'estado_civil'     => $user->estado_civil,
                'nacionalidad'     => $user->nacionalidad,
                'matricula_numero' => $user->matricula_numero,
                'carrera'          => $carrera ? [
                    'id'     => $carrera->id,
                    'nombre' => $carrera->name,
                    'codigo' => $carrera->code,
                ] : null,
                // Período de su matrícula actual (se mantiene así: la app ya lo usa)
                'periodo_actual' => $ultimaMatricula ? [
                    'id'          => $ultimaMatricula->periodo_id,
                    'descripcion' => $ultimaMatricula->periodo?->description,
                ] : null,
                // Período en curso de su carrera (el mismo del inicio de la app), aunque aún no se matricule
                'periodo_en_curso' => ($enCurso = $carrera?->periodoActual()) ? [
                    'id'          => $enCurso->id,
                    'descripcion' => $enCurso->description,
                    'matriculado' => (int) $ultimaMatricula->periodo_id === (int) $enCurso->id,
                ] : null,
                'matricula_actual' => $ultimaMatricula ? [
                    'codigo' => $ultimaMatricula->code,
                    'tipo'   => $ultimaMatricula->tipo,
                    'estado' => $ultimaMatricula->estado,
                ] : null,
                'proceso_ingreso' => $carrera ? \App\Services\PerfilAcademicoService::ingreso($user->id, $carrera) : null,
                // Beca y convenio vigentes y el descuento total en la colegiatura
                'beneficios'      => \App\Services\PerfilAcademicoService::beneficios($user->id, $enCurso?->id),
            ],
        ]);
    }
}
