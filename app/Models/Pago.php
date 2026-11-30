<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Pago extends Model
{
    protected $fillable = [
        'numero_comprobante',
        'codigo_referencia',
        'obligacion_id',
        'monto',
        'metodo_pago',
        'numero_cuota',
        'estado',
        'fecha_pago',
        'fecha_vencimiento',
        'descripcion',
        'datos_gateway',
        'comprobante_path',
        'saldo_a_favor_id',
        'pago_origen_id',
        'motivo_rechazo',   // lo escribe secretaría al rechazar (la app lo muestra con "Volver a enviar")
        'clave_envio',      // clave única de cada envío desde la app (evita duplicados al reintentar)
    ];

    protected $casts = [
        'monto'            => 'decimal:2',
        'fecha_pago'       => 'datetime',
        'fecha_vencimiento' => 'date',
        'datos_gateway'    => 'array',
    ];

    /*
    |--------------------------------------------------------------------------
    | CONSTANTES
    |--------------------------------------------------------------------------
    */

    const ESTADO_PENDIENTE   = 'Pendiente';
    const ESTADO_PROCESANDO  = 'Procesando';
    const ESTADO_APROBADO    = 'Aprobado';
    const ESTADO_RECHAZADO   = 'Rechazado';
    const ESTADO_REEMBOLSADO = 'Reembolsado';

    const METODO_TRANSFERENCIA = 'Transferencia';
    const METODO_EFECTIVO      = 'Efectivo';
    const METODO_TARJETA       = 'Tarjeta';
    const METODO_DEPOSITO      = 'Deposito';
    const METODO_PAYPHONE      = 'Payphone';

    /*
    |--------------------------------------------------------------------------
    | BOOT
    |--------------------------------------------------------------------------
    */

    /* protected static function booted()
    {
        static::creating(function ($pago) {

            if (empty($pago->numero_comprobante)) {
                $ultimo = self::max('id') + 1;
                $pago->numero_comprobante =
                    'TRX-' . now()->year . '-' .
                    str_pad($ultimo, 5, '0', STR_PAD_LEFT);
            }

            if (empty($pago->estado)) {
                $pago->estado = self::ESTADO_PENDIENTE;
            }

            if (empty($pago->metodo_pago)) {
                $pago->metodo_pago = self::METODO_TRANSFERENCIA;
            }
        });

        static::updated(function ($pago) {

            if ($pago->estado === self::ESTADO_APROBADO) {
                $pago->obligacion->actualizarEstado();
            }
        });
    } */

    /**
     * Número temporal hasta conocer el id (el definitivo lo lleva). Es único: antes todos se
     * creaban como "TEMP" y, como la columna es única, dos pagos guardados al mismo tiempo chocaban.
     */
    public static function numeroProvisional(): string
    {
        return 'TMP-' . \Illuminate\Support\Str::uuid();
    }

    /*
    |--------------------------------------------------------------------------
    | RELACIONES
    |--------------------------------------------------------------------------
    */

    public function obligacion()
    {
        return $this->belongsTo(ObligacionesFinanciera::class, 'obligacion_id');
    }

    /** Saldo a favor del que salió este pago (null = dinero recibido en el momento). */
    public function saldoAFavor()
    {
        return $this->belongsTo(SaldoAFavor::class, 'saldo_a_favor_id');
    }

    /** Comprobante del que salió esta parte (null = es el pago original). */
    public function pagoOrigen()
    {
        return $this->belongsTo(Pago::class, 'pago_origen_id');
    }

    /** Saldos a favor que salieron de este pago (excedente, retiro o descuento de beca). */
    public function saldosGenerados()
    {
        return $this->hasMany(SaldoAFavor::class, 'pago_id');
    }

    /** Aprobado sin monto: todo lo que se pagó pasó a saldo a favor (se muestra así, no como $0). */
    public function getPasoASaldoAttribute(): bool
    {
        return $this->estado === self::ESTADO_APROBADO && (float) $this->monto <= 0;
    }

    /** Partes del mismo comprobante aplicadas a otras obligaciones (excedente repartido). */
    public function partes()
    {
        return $this->hasMany(Pago::class, 'pago_origen_id');
    }

    /*
    |--------------------------------------------------------------------------
    | ACCESSORS
    |--------------------------------------------------------------------------
    */

    public function getMontoFormateadoAttribute()
    {
        return '$' . number_format($this->monto, 2);
    }

    public function getEsAprobadoAttribute()
    {
        return $this->estado === self::ESTADO_APROBADO;
    }

    /* public function getComprobanteUrlAttribute()
    {
        return $this->comprobante_path
            ? asset('storage/' . $this->comprobante_path)
            : null;
    } */
}
