<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saldo a favor: dinero que el estudiante ya pagó y todavía no se aplicó a una obligación
 * (hoy, el pago de admisión que supera la matrícula del semestre). Lo aplicado se registra
 * como pagos normales enlazados con saldo_a_favor_id; lo disponible es monto − aplicado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saldos_a_favor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('carrera_id')->nullable()->constrained('carreras')->nullOnDelete();
            $table->foreignId('aspirante_id')->nullable()->constrained('aspirantes')->nullOnDelete();
            $table->foreignId('matricula_origen_id')->nullable()->constrained('matriculas')->nullOnDelete();
            $table->string('origen', 30)->default('pago_admision');
            $table->decimal('monto', 10, 2);
            $table->string('metodo_pago', 30)->nullable();
            $table->dateTime('fecha_pago')->nullable();
            $table->string('comprobante_path')->nullable();
            $table->string('estado', 15)->default('vigente'); // vigente | agotado | anulado
            $table->decimal('monto_anulado', 10, 2)->nullable();
            $table->text('motivo_anulacion')->nullable();
            $table->foreignId('anulado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('anulado_at')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saldos_a_favor');
    }
};
