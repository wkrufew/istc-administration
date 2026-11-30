<?php

namespace App\Jobs;

use App\Services\Push\PushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Entrega una notificación push por la cola (worker de supervisor). Un solo intento: si falla a
 * mitad, reintentar podría repetirla en los celulares que ya la recibieron; queda "fallida" con
 * el motivo y desde el historial se reintenta solo a quien no la recibió.
 *
 * 60 segundos alcanzan para miles de celulares (lotes de 500) y quedan por debajo del
 * retry_after de la cola (90), así la cola nunca la suelta dos veces.
 */
class EnviarNotificacionPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $notificacionId) {}

    public function handle(): void
    {
        PushService::enviar($this->notificacionId);
    }

    /** Si la cola la corta (tiempo agotado, proceso detenido), no queda "enviando" para siempre. */
    public function failed(?Throwable $e): void
    {
        PushService::marcarFallida($this->notificacionId, 'El envío se cortó: ' . ($e?->getMessage() ?: 'proceso de la cola detenido'));
    }
}
