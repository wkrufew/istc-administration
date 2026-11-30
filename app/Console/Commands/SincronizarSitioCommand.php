<?php

namespace App\Console\Commands;

use App\Services\SitioInformativoService;
use Illuminate\Console\Command;

/** Lee las noticias y cursos que el sitio informativo marca para la app (cada 30 minutos). */
class SincronizarSitioCommand extends Command
{
    protected $signature = 'sitio:sincronizar';

    protected $description = 'Copia las noticias y cursos del sitio informativo marcados para la app';

    public function handle(): int
    {
        $r = SitioInformativoService::sincronizar();

        if (! $r->exitosa) {
            $this->warn('No se pudo leer el sitio: ' . $r->error);
            return self::SUCCESS; // no es un fallo de Ohana: se reintenta en la próxima vuelta
        }

        $this->info("Sitio leído: {$r->recibidas} publicaciones ({$r->nuevas} nuevas, {$r->ocultadas} ocultadas).");

        // Lo marcado "Enviar notificación" y reciente se avisa a los celulares
        $avisadas = \App\Services\Push\PushService::avisarPublicacionesSitio();
        if ($avisadas) $this->info("Notificaciones de noticias enviadas: {$avisadas}.");

        return self::SUCCESS;
    }
}
