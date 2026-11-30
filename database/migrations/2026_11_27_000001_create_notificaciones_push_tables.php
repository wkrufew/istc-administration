<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notificaciones push de la app (Firebase Cloud Messaging). Ver App\Services\Push\PushService.
 *  - dispositivos_push: el celular de cada estudiante con la app (token de Firebase). Se registra
 *    al iniciar sesión y se borra al cerrarla o cuando Firebase dice que ya no existe.
 *  - notificaciones: lo que se envió (título, texto, detalle, imagen, a quién, a qué pantalla lleva)
 *    y su resumen (intentados, aceptados por Google, tocados, leídos). El resumen se conserva
 *    siempre. Las novedades públicas salen además en el carrusel del inicio de la app (7 días).
 *  - notificacion_destinatarios: una fila por estudiante (es su bandeja en la app). Se borra a
 *    los 30 días.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispositivos_push', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token', 512)->unique();
            $table->string('plataforma', 20)->default('android');
            $table->string('app_version', 30)->nullable();
            $table->timestamp('ultimo_uso_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notificaciones', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 30);                       // novedad, dirigida, aviso_docente, nota, dia_no_lectivo, noticia_sitio
            $table->string('titulo', 150);
            $table->string('cuerpo', 500);                    // lo que se ve en la barra del celular
            $table->text('detalle')->nullable();              // texto completo al abrirla en la app
            $table->string('imagen_path')->nullable();        // disco public: novedades/… (información pública)
            $table->json('audiencia')->nullable();            // {tipo, id, etiqueta} para el historial
            $table->json('destino')->nullable();              // {pantalla, id} pantalla de la app al tocarla
            $table->string('tema', 60)->nullable();           // tema de Firebase (noticias públicas)
            $table->string('origen_tipo', 40)->nullable();    // qué la generó (aviso, calificacion…) para no repetir
            $table->unsignedBigInteger('origen_id')->nullable();
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 15)->default('pendiente'); // programada | pendiente | enviando | enviada | fallida | cancelada
            $table->timestamp('programada_para')->nullable(); // envío programado (el cron la suelta a esa hora)
            $table->timestamp('mostrar_hasta')->nullable();   // novedades: hasta cuándo sale en el carrusel (7 días)
            $table->unsignedInteger('total_destinatarios')->default(0);
            $table->unsignedInteger('total_intentados')->default(0);
            $table->unsignedInteger('total_aceptados')->default(0);
            $table->unsignedInteger('total_tocados')->default(0);
            $table->unsignedInteger('total_leidos')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('enviada_at')->nullable();
            $table->timestamps();

            $table->index(['origen_tipo', 'origen_id']);
            $table->index('created_at');
            $table->index(['estado', 'programada_para']);
            $table->index(['tipo', 'mostrar_hasta']);
        });

        Schema::create('notificacion_destinatarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notificacion_id')->constrained('notificaciones')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('intentado')->default(false);     // tenía al menos un celular
            $table->timestamp('aceptada_at')->nullable();     // Google aceptó el envío a algún celular suyo
            $table->timestamp('tocada_at')->nullable();
            $table->timestamp('leida_at')->nullable();
            $table->timestamps();

            $table->unique(['notificacion_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacion_destinatarios');
        Schema::dropIfExists('notificaciones');
        Schema::dropIfExists('dispositivos_push');
    }
};
