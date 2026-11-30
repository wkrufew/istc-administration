<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pagos desde la app y la web:
 *  - cuentas_bancarias: las cuentas donde el estudiante transfiere o deposita. Se muestran solo
 *    las que Configuración marca "Mostrar a los estudiantes" (pueden ser varias), arriba del
 *    formulario de pago (web y app). Cada cambio queda en la auditoría;
 *  - pagos.motivo_rechazo: el motivo que escribe secretaría al rechazar (antes solo se pegaba a
 *    la descripción); la app lo muestra con "Volver a enviar";
 *  - pagos.clave_envio: clave única que manda la app con cada envío. Si la conexión se corta
 *    después de que el comprobante llegó y el estudiante reintenta, no se registra dos veces;
 *  - switch "Pagos" de los envíos automáticos (aprobado, rechazado, matrícula habilitada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cuentas_bancarias', function (Blueprint $table) {
            $table->id();
            $table->string('banco', 100);
            $table->string('tipo_cuenta', 20)->default('Ahorros');   // Ahorros | Corriente
            $table->string('numero', 40);
            $table->string('titular', 150);
            $table->string('identificacion', 20)->nullable();         // RUC o cédula del titular
            $table->string('nota', 200)->nullable();                  // p. ej. "Enviar el comprobante por la app"
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('visible')->default(false);               // "Mostrar a los estudiantes"
            $table->timestamps();
        });

        Schema::table('pagos', function (Blueprint $table) {
            if (! Schema::hasColumn('pagos', 'motivo_rechazo')) {
                $table->string('motivo_rechazo', 500)->nullable()->after('descripcion');
            }
            if (! Schema::hasColumn('pagos', 'clave_envio')) {
                $table->string('clave_envio', 64)->nullable()->unique()->after('motivo_rechazo');
            }
        });

        if (! DB::table('settings')->where('key', 'push.auto_pagos')->exists()) {
            DB::table('settings')->insert([
                'group' => 'push', 'key' => 'push.auto_pagos', 'value' => '1', 'type' => 'boolean',
                'label' => 'Pagos', 'description' => 'Pago aprobado o rechazado y matrícula habilitada',
                'is_encrypted' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            app()['cache']->forget('app_settings');
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'push.auto_pagos')->delete();
        Schema::table('pagos', function (Blueprint $table) {
            if (Schema::hasColumn('pagos', 'clave_envio')) {
                $table->dropUnique(['clave_envio']);
                $table->dropColumn('clave_envio');
            }
            if (Schema::hasColumn('pagos', 'motivo_rechazo')) $table->dropColumn('motivo_rechazo');
        });
        Schema::dropIfExists('cuentas_bancarias');
    }
};
