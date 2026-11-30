<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un comprobante puede cubrir varias obligaciones (ver RepartoPagoService):
 *  - pagos.pago_origen_id: la parte de un comprobante que se aplicó a otra obligación apunta
 *    al pago original (mismo archivo, mismo dinero);
 *  - saldos_a_favor.pago_id: el pago cuyo excedente quedó a favor del estudiante.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos', function (Blueprint $table) {
            $table->foreignId('pago_origen_id')->nullable()->after('saldo_a_favor_id')
                ->constrained('pagos')->nullOnDelete();
        });

        Schema::table('saldos_a_favor', function (Blueprint $table) {
            $table->foreignId('pago_id')->nullable()->after('matricula_origen_id')
                ->constrained('pagos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('saldos_a_favor', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pago_id');
        });

        Schema::table('pagos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pago_origen_id');
        });
    }
};
