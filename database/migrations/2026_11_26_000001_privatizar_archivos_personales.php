<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Fase 4: los comprobantes y documentos personales pasan al disco privado al desplegar (las
 * migraciones corren solas en producción). El traslado lo hace el comando archivos:privatizar,
 * que se puede repetir sin riesgo; si un archivo no se pudo mover, sigue abriéndose desde el
 * disco público hasta que se vuelva a correr el comando.
 */
return new class extends Migration
{
    public function up(): void
    {
        // En las pruebas la base se recrea en cada corrida: no se tocan los archivos del equipo
        if (app()->runningUnitTests()) return;

        Artisan::call('archivos:privatizar');
    }

    public function down(): void
    {
        if (app()->runningUnitTests()) return;

        Artisan::call('archivos:privatizar', ['--revertir' => true]);
    }
};
