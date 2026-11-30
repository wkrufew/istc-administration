<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Cuenta donde el estudiante transfiere o deposita. Se administra en Configuración → Cuentas
 * bancarias; los estudiantes solo ven las marcadas "Mostrar a los estudiantes", en el orden
 * elegido, arriba del formulario de pago (web y app). Cada cambio queda en la auditoría.
 */
class CuentaBancaria extends Model
{
    protected $table = 'cuentas_bancarias';

    public const TIPOS = ['Ahorros', 'Corriente'];

    protected $fillable = ['banco', 'tipo_cuenta', 'numero', 'titular', 'identificacion', 'nota', 'orden', 'visible'];

    protected $casts = ['visible' => 'boolean', 'orden' => 'integer'];

    public function scopeVisibles(Builder $q): Builder
    {
        return $q->where('visible', true)->orderBy('orden')->orderBy('id');
    }

    /** Lo que ve el estudiante (web y app). */
    public static function paraEstudiantes(): array
    {
        return static::visibles()->get()->map(fn(self $c) => [
            'id'             => $c->id,
            'banco'          => $c->banco,
            'tipo_cuenta'    => $c->tipo_cuenta,
            'numero'         => $c->numero,
            'titular'        => $c->titular,
            'identificacion' => $c->identificacion,
            'nota'           => $c->nota,
        ])->all();
    }
}
