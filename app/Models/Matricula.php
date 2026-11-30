<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Matricula extends Model
{
    use SoftDeletes;

    const TIPO_NUEVA      = 'Nueva';
    const TIPO_RENOVACION = 'Renovacion';
    const TIPO_ARRASTRE   = 'Arrastre';
    const TIPO_VALIDACION = 'Validacion';

    protected $fillable = [
        'fecha_matricula',
        'code',
        'tipo',
        'estado',
        /* 'total_creditos',
        'costo_total',
        'descuento',
        'total_pagar', */
        'observaciones',
        'periodo_id',
        'carrera_id',
        'user_id',
        'num_cuotas_arancel',
    ];

    protected $casts = [
        'fecha_matricula' => 'date',
        /* 'total_creditos' => 'decimal:2',
        'costo_total' => 'decimal:2',
        'descuento' => 'decimal:2',
        'total_pagar' => 'decimal:2', */
    ];

    /**
     * Estudiante matriculado
     */
    public function estudiante()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Período académico
     */
    public function periodo()
    {
        return $this->belongsTo(Periodo::class);
    }

    /**
     * Carrera
     */
    public function carrera()
    {
        return $this->belongsTo(Carrera::class);
    }

    /**
     * Detalles de la matrícula
     */
    public function detalles()
    {
        return $this->hasMany(DetalleMatricula::class);
    }

    /**
     * Pagos de la matrícula (vía obligaciones financieras)
     */
    public function pagos()
    {
        return $this->hasManyThrough(
            Pago::class,
            ObligacionesFinanciera::class,
            'matricula_id',  // FK en obligaciones_financieras
            'obligacion_id', // FK en pagos
            'id',
            'id'
        );
    }

    public function obligacionesFinancieras()
    {
        return $this->hasMany(ObligacionesFinanciera::class);
    }

    public function convalidacion()
    {
        return $this->hasOne(Convalidacion::class);
    }

    public function retiro()
    {
        return $this->hasOne(Retiro::class);
    }

    public function esValidacion(): bool
    {
        return $this->tipo === self::TIPO_VALIDACION;
    }

    /** Estados que no cuentan como matrícula en curso para el portal y la app. */
    public const ESTADOS_NO_VIGENTES = ['Retirada', 'Cancelada', 'Borrador'];

    /**
     * La matrícula que el portal y la app muestran como "actual": la más reciente que no sea de
     * validación de conocimientos ni esté retirada, cancelada o en borrador. Si no tiene ninguna
     * así (solo hizo validación, o está retirado), la más reciente de cualquier tipo, para no
     * perder su carrera.
     */
    public static function actualDelEstudiante(int $userId, array $with = []): ?self
    {
        $consulta = fn() => self::with($with)->where('user_id', $userId)->latest('id');

        return $consulta()
                ->where('tipo', '!=', self::TIPO_VALIDACION)
                ->whereNotIn('estado', self::ESTADOS_NO_VIGENTES)
                ->first()
            ?? $consulta()->first();
    }

    /**
     * La matrícula del estudiante en un período: la regular antes que la de validación y la
     * vigente antes que una retirada o cancelada (puede tener más de una en el mismo período).
     */
    public static function delEstudianteEnPeriodo(int $userId, int $periodoId): ?self
    {
        return self::where('user_id', $userId)
            ->where('periodo_id', $periodoId)
            ->orderByRaw("CASE WHEN tipo = ? THEN 1 ELSE 0 END", [self::TIPO_VALIDACION])
            ->orderByRaw("CASE WHEN estado IN ('Retirada', 'Cancelada', 'Borrador') THEN 1 ELSE 0 END")
            ->latest('id')
            ->first();
    }
}
