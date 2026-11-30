<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('cumpleanos:notificar')->dailyAt('08:00');

// Borra las sesiones vencidas de la app móvil (vencen a los 30 días)
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:00');

// Noticias y cursos del sitio informativo para la app (sin solaparse si una vuelta tarda)
Schedule::command('sitio:sincronizar')->everyThirtyMinutes()->withoutOverlapping();

// Notificaciones push: la bandeja dura 30 días y se quitan celulares sin uso
Schedule::command('notificaciones:limpiar')->dailyAt('03:30');

// Notificaciones push programadas (se sueltan a su hora) y recordatorio de días sin clases
Schedule::command('notificaciones:programadas')->everyMinute()->withoutOverlapping();
Schedule::command('notificaciones:recordar-no-lectivos')->dailyAt('18:00');
