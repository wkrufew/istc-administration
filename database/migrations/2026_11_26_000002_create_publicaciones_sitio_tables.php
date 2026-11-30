<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Copia de lo que el sitio informativo (istcumanda.edu.ec) marca "Mostrar en la app": noticias y
 * cursos. La llena SitioInformativoService cada 30 minutos; la app la lee por /api/publico/portada.
 *  - publicaciones_sitio: una fila por noticia o curso ("clave" = noticia-12 / curso-5).
 *    visible = estaba en la última consulta; notificada_at = ya se avisó (o no corresponde).
 *  - sincronizaciones_sitio: registro de cada consulta (para ver si falla y saber si ya hubo una).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publicaciones_sitio', function (Blueprint $table) {
            $table->id();
            $table->string('clave', 40)->unique();
            $table->string('origen', 10);                 // noticia | curso
            $table->unsignedBigInteger('id_origen');
            $table->string('tipo', 60)->nullable();       // Noticias, Eventos, Convocatorias, Flash Informativo
            $table->string('categoria', 80)->nullable();  // de los cursos: Formación Tecnológica…
            $table->string('titulo', 200);
            $table->string('resumen', 300)->nullable();
            $table->string('imagen_url', 500)->nullable();
            $table->string('url', 500);
            $table->string('enlace_externo', 500)->nullable();
            $table->string('modalidad', 40)->nullable();
            $table->string('duracion', 60)->nullable();
            $table->boolean('relevante')->default(false);
            $table->boolean('notificar')->default(false);
            $table->dateTime('publicado_en')->nullable();
            $table->dateTime('actualizado_en')->nullable();
            $table->boolean('visible')->default(true);
            $table->dateTime('notificada_at')->nullable();
            $table->timestamps();

            $table->index(['visible', 'origen', 'publicado_en']);
        });

        Schema::create('sincronizaciones_sitio', function (Blueprint $table) {
            $table->id();
            $table->boolean('exitosa');
            $table->unsignedInteger('recibidas')->default(0);
            $table->unsignedInteger('nuevas')->default(0);
            $table->unsignedInteger('ocultadas')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sincronizaciones_sitio');
        Schema::dropIfExists('publicaciones_sitio');
    }
};
