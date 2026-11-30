<?php

namespace App\Services\Push;

/** Resultado de enviar a varios celulares. */
final class ResultadoEnvio
{
    /**
     * @param list<string> $aceptados tokens que Google aceptó
     * @param list<string> $invalidos tokens que ya no existen (se borran)
     */
    public function __construct(
        public readonly array $aceptados = [],
        public readonly array $invalidos = [],
        public readonly int $fallidos = 0,
    ) {}
}
