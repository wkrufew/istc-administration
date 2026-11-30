<?php

namespace App\Support;

/**
 * Formato único de los montos que envía la API: siempre número (nunca texto como "100.00"),
 * redondeado a 2 decimales. La web no lo necesita (muestra con number_format en la vista).
 *
 * Toda respuesta de la API que lleve dinero pasa por aquí: si mañana cambia el formato, se
 * cambia solo en este archivo. La prueba ApiMontosContratoTest verifica que ningún monto salga
 * como texto.
 */
final class Dinero
{
    /** Monto para la API (null se mantiene null: "no aplica" no es lo mismo que $0). */
    public static function api(mixed $valor): ?float
    {
        if ($valor === null || $valor === '') return null;

        return round((float) $valor, 2);
    }
}
