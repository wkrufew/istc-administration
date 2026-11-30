<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pago que se cubrió con un saldo a favor (no es dinero nuevo: sale de ese saldo). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos', function (Blueprint $table) {
            $table->foreignId('saldo_a_favor_id')->nullable()->after('comprobante_path')
                ->constrained('saldos_a_favor')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pagos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('saldo_a_favor_id');
        });
    }
};
