<?php

namespace App\Support;

/**
 * Nombres de los 5 insumos (los mismos del portal del docente) y pesos de cada parte según la
 * fórmula del período (campo periodos.nuevo_calculo): nueva 60/20/20, antigua 30/30/40.
 * La app los recibe de la API: si un nombre cambia aquí, la app se actualiza sola.
 */
final class FormulaCalificacion
{
    public const INSUMOS = [
        'insumo1' => 'Asistencia',
        'insumo2' => 'Actividades Autónomas',
        'insumo3' => 'Actividades Prácticas',
        'insumo4' => 'Actividades con Docente',
        'insumo5' => 'Ética',
    ];

    /** @return array{insumos: list<array{campo: string, nombre: string}>, pesos: array{insumos: int, parcial: int, final: int}} */
    public static function paraApi(bool $nuevoCalculo): array
    {
        return [
            'insumos' => collect(self::INSUMOS)->map(fn($nombre, $campo) => ['campo' => $campo, 'nombre' => $nombre])->values()->all(),
            'pesos'   => $nuevoCalculo
                ? ['insumos' => 60, 'parcial' => 20, 'final' => 20]
                : ['insumos' => 30, 'parcial' => 30, 'final' => 40],
        ];
    }
}
