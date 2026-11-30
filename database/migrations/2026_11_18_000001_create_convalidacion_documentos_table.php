<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actas de la validación de conocimientos (ver ConvalidacionDocumento::TIPOS): una por tipo y
 * por validación. Las sube y gestiona el personal con gestionar_matriculas; el archivo se guarda
 * en el disco privado y solo se abre a través del sistema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('convalidacion_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('convalidacion_id')->constrained('convalidaciones')->cascadeOnDelete();
            $table->string('tipo', 40);
            $table->string('archivo_path');
            $table->string('nombre_original')->nullable();
            $table->unsignedInteger('tamano')->nullable(); // bytes
            $table->foreignId('subido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['convalidacion_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('convalidacion_documentos');
    }
};
