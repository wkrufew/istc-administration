<?php

namespace App\Services\Push;

/**
 * Emisor para pruebas: no envía nada, guarda lo que se habría enviado. Los tokens que empiezan
 * con "invalido" se responden como celulares que ya no existen.
 */
class EmisorSimulado implements EmisorPush
{
    /** @var list<array{tokens: list<string>, mensaje: MensajePush}> */
    public array $envios = [];

    /** @var list<array{tema: string, mensaje: MensajePush}> */
    public array $temas = [];

    public function enviarATokens(array $tokens, MensajePush $mensaje): ResultadoEnvio
    {
        $this->envios[] = ['tokens' => array_values($tokens), 'mensaje' => $mensaje];
        $invalidos = array_values(array_filter($tokens, fn($t) => str_starts_with($t, 'invalido')));

        return new ResultadoEnvio(array_values(array_diff($tokens, $invalidos)), $invalidos, count($invalidos));
    }

    public function enviarATema(string $tema, MensajePush $mensaje): bool
    {
        $this->temas[] = ['tema' => $tema, 'mensaje' => $mensaje];

        return true;
    }
}
