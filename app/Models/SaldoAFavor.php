<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dinero que el estudiante ya pagó y aún no se aplicó (ver SaldoAFavorService).
 * Lo aplicado son los pagos aprobados enlazados con saldo_a_favor_id.
 */
class SaldoAFavor extends Model
{
    protected $table = 'saldos_a_favor';

    public const ESTADO_VIGENTE = 'vigente';
    public const ESTADO_AGOTADO = 'agotado';
    public const ESTADO_ANULADO = 'anulado';

    public const ORIGEN_PAGO_ADMISION = 'pago_admision';
    /** Lo que sobró de un comprobante cuando ya no había deudas a las cuales aplicarlo. */
    public const ORIGEN_EXCEDENTE_PAGO = 'excedente_pago';
    /** Lo pagado de lo que se anuló al retirarse (cuotas adelantadas o abonadas a medias). */
    public const ORIGEN_RETIRO = 'retiro';
    /** La diferencia cuando una beca o convenio rebaja cuotas que ya estaban pagadas. */
    public const ORIGEN_AJUSTE_BECA = 'ajuste_beca';

    protected $fillable = [
        'user_id',
        'carrera_id',
        'aspirante_id',
        'matricula_origen_id',
        'pago_id',
        'origen',
        'monto',
        'metodo_pago',
        'fecha_pago',
        'comprobante_path',
        'estado',
        'monto_anulado',
        'motivo_anulacion',
        'anulado_por',
        'anulado_at',
        'registrado_por',
    ];

    protected $casts = [
        'monto'         => 'decimal:2',
        'monto_anulado' => 'decimal:2',
        'fecha_pago'    => 'datetime',
        'anulado_at'    => 'datetime',
    ];

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function carrera(): BelongsTo
    {
        return $this->belongsTo(Carrera::class);
    }

    public function aspirante(): BelongsTo
    {
        return $this->belongsTo(Aspirante::class);
    }

    public function matriculaOrigen(): BelongsTo
    {
        return $this->belongsTo(Matricula::class, 'matricula_origen_id');
    }

    /** Pago cuyo excedente originó este saldo (solo ORIGEN_EXCEDENTE_PAGO). */
    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class, 'saldo_a_favor_id');
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('estado', self::ESTADO_VIGENTE);
    }

    /** Lo que ya se usó para pagar obligaciones. */
    public function aplicado(): float
    {
        return round((float) $this->pagos()->where('estado', Pago::ESTADO_APROBADO)->sum('monto'), 2);
    }

    /** Lo que queda por aplicar (un saldo anulado ya no tiene nada disponible). */
    public function disponible(): float
    {
        if ($this->estado === self::ESTADO_ANULADO) return 0.0;

        return max(0, round((float) $this->monto - $this->aplicado(), 2));
    }

    /** Vigente mientras quede algo por aplicar; agotado cuando se usó todo. El anulado no cambia. */
    public function recalcularEstado(): void
    {
        if ($this->estado === self::ESTADO_ANULADO) return;

        $estado = $this->disponible() > 0 ? self::ESTADO_VIGENTE : self::ESTADO_AGOTADO;
        if ($estado !== $this->estado) {
            $this->update(['estado' => $estado]);
        }
    }

    public function origenLabel(): string
    {
        return match ($this->origen) {
            self::ORIGEN_PAGO_ADMISION  => 'Pago de admisión',
            self::ORIGEN_EXCEDENTE_PAGO => 'Excedente de un pago',
            self::ORIGEN_RETIRO         => 'Pagado antes del retiro',
            self::ORIGEN_AJUSTE_BECA    => 'Descuento sobre cuotas ya pagadas',
            default                   => 'Saldo a favor',
        };
    }
}
