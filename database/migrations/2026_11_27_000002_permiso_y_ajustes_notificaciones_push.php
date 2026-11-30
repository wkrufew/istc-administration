<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Notificaciones push (el deploy no corre los seeders, por eso va aquí):
 *  - permiso "enviar_notificaciones_push" (pantalla Notificaciones: enviar, programar, novedades,
 *    historial y switches), dado al rol Administrador como todos los permisos;
 *  - switches de los envíos automáticos (Configuración → grupo push), encendidos.
 */
return new class extends Migration
{
    private const PERMISO = 'enviar_notificaciones_push';

    private const SWITCHES = [
        'push.auto_avisos'      => ['Avisos de docentes', 'Notificación a los estudiantes del curso al crear un aviso'],
        'push.auto_notas'       => ['Notas publicadas', 'Notificación al estudiante cuando el docente publica su nota'],
        'push.auto_no_lectivos' => ['Feriados y suspensiones', 'Notificación al registrar un día sin clases y recordatorio a las 18:00 del día anterior'],
        'push.auto_noticias'    => ['Noticias del sitio', 'Notificación de lo marcado "Enviar notificación" en el sitio informativo'],
    ];

    public function up(): void
    {
        $ahora = now();

        $permisoId = DB::table('permissions')->where('name', self::PERMISO)->where('guard_name', 'web')->value('id');
        if (! $permisoId) {
            $permisoId = DB::table('permissions')->insertGetId([
                'name' => self::PERMISO, 'guard_name' => 'web', 'category' => 'Notificaciones',
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }

        $admin = DB::table('roles')->where('name', 'Administrador')->where('guard_name', 'web')->value('id');
        if ($admin && ! DB::table('role_has_permissions')->where(['permission_id' => $permisoId, 'role_id' => $admin])->exists()) {
            DB::table('role_has_permissions')->insert(['permission_id' => $permisoId, 'role_id' => $admin]);
        }

        foreach (self::SWITCHES as $clave => [$etiqueta, $descripcion]) {
            if (DB::table('settings')->where('key', $clave)->exists()) continue;
            DB::table('settings')->insert([
                'group' => 'push', 'key' => $clave, 'value' => '1', 'type' => 'boolean',
                'label' => $etiqueta, 'description' => $descripcion, 'is_encrypted' => false,
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }

        app()['cache']->forget(config('permission.cache.key', 'spatie.permission.cache'));
        app()['cache']->forget('app_settings');
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SWITCHES))->delete();
        $id = DB::table('permissions')->where('name', self::PERMISO)->value('id');
        if ($id) {
            DB::table('role_has_permissions')->where('permission_id', $id)->delete();
            DB::table('model_has_permissions')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
