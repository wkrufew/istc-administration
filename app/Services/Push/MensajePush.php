<?php

namespace App\Services\Push;

/**
 * Lo que se muestra en el celular: título, texto y datos para que la app abra la pantalla
 * correcta al tocarla (todos los datos van como texto, así lo exige Firebase).
 */
final class MensajePush
{
    /** @param array<string, string> $datos */
    public function __construct(
        public readonly string $titulo,
        public readonly string $cuerpo,
        public readonly array $datos = [],
        // Imagen grande al desplegar la notificación (URL pública https; opcional)
        public readonly ?string $imagen = null,
    ) {}
}
