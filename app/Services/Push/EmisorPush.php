<?php

namespace App\Services\Push;

/**
 * Quien entrega las notificaciones a los celulares. En producción es Firebase (EmisorFirebase);
 * en las pruebas se usa uno simulado para no enviar nada real.
 */
interface EmisorPush
{
    /** Envía a una lista de celulares (tokens). */
    public function enviarATokens(array $tokens, MensajePush $mensaje): ResultadoEnvio;

    /** Envía a todos los celulares suscritos a un tema (p. ej. las noticias públicas). */
    public function enviarATema(string $tema, MensajePush $mensaje): bool;
}
