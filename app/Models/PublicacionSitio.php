<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Copia de una noticia o curso del sitio informativo que se muestra en la app (ver
 * SitioInformativoService). Solo la escribe la sincronización.
 */
class PublicacionSitio extends Model
{
    protected $table = 'publicaciones_sitio';

    protected $fillable = [
        'clave', 'origen', 'id_origen', 'tipo', 'categoria', 'titulo', 'resumen', 'imagen_url', 'url',
        'enlace_externo', 'modalidad', 'duracion', 'relevante', 'notificar', 'publicado_en', 'actualizado_en',
        'visible', 'notificada_at',
    ];

    protected $casts = [
        'relevante'      => 'boolean',
        'notificar'      => 'boolean',
        'visible'        => 'boolean',
        'publicado_en'   => 'datetime',
        'actualizado_en' => 'datetime',
        'notificada_at'  => 'datetime',
    ];

    public function scopeVisibles(Builder $q): Builder
    {
        return $q->where('visible', true);
    }

    /** Marcadas "Enviar notificación" que aún no se avisaron (las toma el envío push). */
    public function scopePorNotificar(Builder $q): Builder
    {
        return $q->visibles()->where('notificar', true)->whereNull('notificada_at');
    }
}
