<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una de las 3 actas de una validación de conocimientos (ver ActaValidacionService). */
class ConvalidacionDocumento extends Model
{
    protected $table = 'convalidacion_documentos';

    /** Las 3 actas, en el orden en que se elaboran. */
    public const TIPOS = [
        'acta_evaluacion'    => 'Acta de Calificación de Evaluación de Conocimientos',
        'acta_cualitativa'   => 'Acta de Calificación Cualitativa',
        'acta_consolidacion' => 'Acta de consolidación de resultados',
    ];

    public const DISCO = 'local';

    /** Tamaño máximo del PDF, en KB. */
    public const MAX_KB = 5120;

    protected $fillable = ['convalidacion_id', 'tipo', 'archivo_path', 'nombre_original', 'tamano', 'subido_por'];

    public function convalidacion(): BelongsTo
    {
        return $this->belongsTo(Convalidacion::class);
    }

    public function subidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por');
    }

    public function nombreTipo(): string
    {
        return self::TIPOS[$this->tipo] ?? $this->tipo;
    }
}
