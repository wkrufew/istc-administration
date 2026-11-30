<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Notificación push enviada (o por enviar) y su resumen. El resumen se conserva siempre; el
 * detalle por estudiante (destinatarios) se borra a los 30 días. Ver PushService.
 *
 * Tipos: novedad (pública: carrusel del inicio de la app y tema "novedades"), dirigida (a un
 * grupo de estudiantes) y las automáticas (aviso_docente, nota, dia_no_lectivo, noticia_sitio).
 */
class Notificacion extends Model
{
    protected $table = 'notificaciones';

    public const ESTADO_PROGRAMADA = 'programada';
    public const ESTADO_PENDIENTE  = 'pendiente';
    public const ESTADO_ENVIANDO   = 'enviando';
    public const ESTADO_ENVIADA    = 'enviada';
    public const ESTADO_FALLIDA    = 'fallida';
    public const ESTADO_CANCELADA  = 'cancelada';

    public const TIPO_NOVEDAD  = 'novedad';
    public const TIPO_DIRIGIDA = 'dirigida';

    public const TIPOS = [
        'novedad'        => 'Novedad',
        'dirigida'       => 'Dirigida',
        'aviso_docente'  => 'Aviso docente',
        'nota'           => 'Nota publicada',
        'dia_no_lectivo' => 'Día sin clases',
        'noticia_sitio'  => 'Noticia del sitio',
        'pago'           => 'Pago',
    ];

    protected $fillable = [
        'tipo', 'titulo', 'cuerpo', 'detalle', 'imagen_path', 'audiencia', 'destino', 'tema', 'origen_tipo',
        'origen_id', 'creada_por', 'estado', 'programada_para', 'mostrar_hasta', 'total_destinatarios',
        'total_intentados', 'total_aceptados', 'total_tocados', 'total_leidos', 'error', 'enviada_at',
    ];

    protected $casts = [
        'audiencia'       => 'array',
        'destino'         => 'array',
        'programada_para' => 'datetime',
        'mostrar_hasta'   => 'datetime',
        'enviada_at'      => 'datetime',
    ];

    public function destinatarios()
    {
        return $this->hasMany(NotificacionDestinatario::class);
    }

    public function creadaPor()
    {
        return $this->belongsTo(User::class, 'creada_por');
    }

    /** Novedades que hoy salen en el carrusel del inicio de la app (las 3 más nuevas). */
    public function scopeEnCarrusel(Builder $q): Builder
    {
        return $q->where('tipo', self::TIPO_NOVEDAD)
            ->whereNotIn('estado', [self::ESTADO_PROGRAMADA, self::ESTADO_CANCELADA])
            ->where('mostrar_hasta', '>', now());
    }

    public function getImagenUrlAttribute(): ?string
    {
        return $this->imagen_path ? Storage::disk('public')->url($this->imagen_path) : null;
    }

    public function getTipoLabelAttribute(): string
    {
        return self::TIPOS[$this->tipo] ?? ucfirst(str_replace('_', ' ', $this->tipo));
    }

    public function getEsProgramadaAttribute(): bool
    {
        return $this->estado === self::ESTADO_PROGRAMADA;
    }
}
