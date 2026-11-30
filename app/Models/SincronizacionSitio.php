<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Registro de cada consulta al sitio informativo (ver SitioInformativoService). */
class SincronizacionSitio extends Model
{
    protected $table = 'sincronizaciones_sitio';

    protected $fillable = ['exitosa', 'recibidas', 'nuevas', 'ocultadas', 'error'];

    protected $casts = ['exitosa' => 'boolean'];
}
