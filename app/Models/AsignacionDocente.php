<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AsignacionDocente extends Model
{
    protected $table = 'asignacion_docentes';

    protected $fillable = [
        'docente_id',
        'materia_id',
        'periodo_id',
        'paralelo_id',
        'file_contrato',
    ];

    /**
     * Docente asignado
     */
    public function docente()
    {
        return $this->belongsTo(User::class, 'docente_id');
    }

    /**
     * Materia asignada
     */
    /* public function materia()
    {
        return $this->belongsTo(Materia::class);
    } */
    public function materia()
    {
        return $this->belongsTo(Materia::class, 'materia_id');
    }

    /**
     * Período de la asignación
     */
    /* public function periodo()
    {
        return $this->belongsTo(Periodo::class);
    } */
    public function periodo()
    {
        return $this->belongsTo(Periodo::class, 'periodo_id');
    }

    /**
     * Paralelo asignado
     */
    /* public function paralelo()
    {
        return $this->belongsTo(Paralelo::class);
    } */
    public function paralelo()
    {
        return $this->belongsTo(Paralelo::class, 'paralelo_id');
    }

    /**
     * Horarios de la asignación
     */
    /* public function horarios()
    {
        return $this->hasMany(Horario::class);
    } */
    public function horarios()
    {
        return $this->hasMany(Horario::class, 'asignacion_docente_id');
    }

    /**
     * Ids de las asignaciones (materia + paralelo) en las que el estudiante está matriculado en el
     * período: de ahí salen los avisos que le corresponden. Una sola consulta.
     */
    public static function idsDelEstudiante(int $userId, int $periodoId): \Illuminate\Support\Collection
    {
        return static::where('periodo_id', $periodoId)
            ->whereExists(fn($q) => $q->select(\Illuminate\Support\Facades\DB::raw(1))
                ->from('detalle_matriculas')
                ->join('matriculas', 'matriculas.id', '=', 'detalle_matriculas.matricula_id')
                ->whereColumn('detalle_matriculas.materia_id', 'asignacion_docentes.materia_id')
                ->whereColumn('detalle_matriculas.paralelo_id', 'asignacion_docentes.paralelo_id')
                ->where('matriculas.user_id', $userId)
                ->where('matriculas.periodo_id', $periodoId))
            ->pluck('id');
    }
}
