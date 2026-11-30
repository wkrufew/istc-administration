<?php

namespace App\Console\Commands;

use App\Services\Push\PushService;
use Illuminate\Console\Command;

/**
 * Cada minuto: envía las notificaciones programadas cuya hora llegó y deja como "fallidas" las
 * que quedaron a medias (para poder reintentarlas).
 */
class LiberarNotificacionesProgramadasCommand extends Command
{
    protected $signature = 'notificaciones:programadas';

    protected $description = 'Envía las notificaciones push programadas cuya hora ya llegó y rescata las atascadas';

    public function handle(): int
    {
        $n = PushService::liberarProgramadas();
        if ($n) $this->info("Notificaciones programadas enviadas: {$n}.");

        $atascadas = PushService::recuperarAtascadas();
        if ($atascadas) $this->warn("Notificaciones interrumpidas marcadas como fallidas: {$atascadas}.");

        return self::SUCCESS;
    }
}
