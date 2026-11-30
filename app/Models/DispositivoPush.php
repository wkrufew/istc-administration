<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Celular de un estudiante con la app (token de Firebase). Ver PushService. */
class DispositivoPush extends Model
{
    protected $table = 'dispositivos_push';

    protected $fillable = ['user_id', 'token', 'plataforma', 'app_version', 'ultimo_uso_at'];

    protected $casts = ['ultimo_uso_at' => 'datetime'];

    // El token es secreto: nunca sale en respuestas ni en la auditoría
    protected $hidden = ['token'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
