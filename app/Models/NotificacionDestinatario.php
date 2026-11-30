<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una notificación para un estudiante: su bandeja en la app (se borra a los 30 días). */
class NotificacionDestinatario extends Model
{
    protected $table = 'notificacion_destinatarios';

    protected $fillable = ['notificacion_id', 'user_id', 'intentado', 'aceptada_at', 'tocada_at', 'leida_at'];

    protected $casts = [
        'intentado'   => 'boolean',
        'aceptada_at' => 'datetime',
        'tocada_at'   => 'datetime',
        'leida_at'    => 'datetime',
    ];

    public function notificacion()
    {
        return $this->belongsTo(Notificacion::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
