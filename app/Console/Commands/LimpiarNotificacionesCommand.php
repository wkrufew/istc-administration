<?php

namespace App\Console\Commands;

use App\Services\Push\PushService;
use Illuminate\Console\Command;

/** Borra la bandeja de más de 30 días y los celulares sin uso en 90 días (todos los días). */
class LimpiarNotificacionesCommand extends Command
{
    protected $signature = 'notificaciones:limpiar';

    protected $description = 'Limpia la bandeja de notificaciones vieja y los celulares sin uso';

    public function handle(): int
    {
        $r = PushService::limpiar();
        $this->info("Bandeja: {$r['bandeja']} borradas. Celulares sin uso: {$r['dispositivos']} borrados.");

        return self::SUCCESS;
    }
}
