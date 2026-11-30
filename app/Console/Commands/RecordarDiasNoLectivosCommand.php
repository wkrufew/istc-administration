<?php

namespace App\Console\Commands;

use App\Services\Push\PushAutomatico;
use Illuminate\Console\Command;

/** Recordatorio de las 18:00: "Mañana no hay clases…" a los afectados. */
class RecordarDiasNoLectivosCommand extends Command
{
    protected $signature = 'notificaciones:recordar-no-lectivos';

    protected $description = 'Recuerda por notificación push los días sin clases de mañana';

    public function handle(): int
    {
        $this->info('Recordatorios enviados: ' . PushAutomatico::recordarManana() . '.');

        return self::SUCCESS;
    }
}
