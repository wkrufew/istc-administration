<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Archivos personales que no deben abrirse con un enlace público: comprobantes de pago,
 * documentos de admisión (cédula, título, CONADIS…), solicitudes, retiros, becas, convenios,
 * prácticas, validaciones y documentos del personal. Se guardan en el disco privado ('local', storage/app/private) y se abren solo con un
 * enlace firmado que vence (ArchivoPrivadoController): lo genera la pantalla que ya está
 * autorizada para mostrarlo (el estudiante dueño, secretaría, la app con su sesión) y nadie puede
 * cambiarlo para ver otro archivo ni usarlo después de vencido.
 *
 * Mientras se trasladan los archivos viejos (comando archivos:privatizar), se buscan también en
 * el disco público: ningún enlace deja de funcionar durante el cambio.
 */
final class ArchivoPrivado
{
    public const DISCO = 'local';

    /** Minutos que dura un enlace (se genera de nuevo cada vez que se muestra la pantalla). */
    public const MINUTOS = 60;

    /** Carpetas privadas (todas sus subcarpetas). Logos, normas y fotos de perfil siguen públicos. */
    public const CARPETAS = [
        'pagos/',
        'aspirantes/',
        'users/',                    // users/{id}/conadis (certificado de discapacidad)
        'solicitudes-documentos/',
        'retiros/',
        'becas/',
        'convenios/',
        'practicas/',
        'comunitarias/',
        'convalidaciones/',          // actas de validación y documentos validantes antiguos
        'documentos-personal/',      // cédula, hoja de vida, SENESCYT y contratos del personal (anteriores al expediente)
    ];

    public static function esPrivada(?string $ruta): bool
    {
        if (! $ruta || str_contains($ruta, '..') || str_starts_with($ruta, '/')) return false;

        foreach (self::CARPETAS as $carpeta) {
            if (str_starts_with($ruta, $carpeta)) return true;
        }
        return false;
    }

    /** Enlace firmado para abrir el archivo (null si no hay archivo). */
    public static function url(?string $ruta): ?string
    {
        if (! $ruta) return null;

        return URL::temporarySignedRoute('archivo.privado', now()->addMinutes(self::MINUTOS), ['ruta' => $ruta]);
    }

    /** Disco donde está hoy (privado; o público si aún no se trasladó). null si no existe. */
    public static function discoDe(?string $ruta): ?string
    {
        if (! $ruta) return null;
        if (Storage::disk(self::DISCO)->exists($ruta)) return self::DISCO;
        if (self::esPrivada($ruta) && Storage::disk('public')->exists($ruta)) return 'public';

        return null;
    }

    /** Borra el archivo esté donde esté (privado o, si aún no se trasladó, público). */
    public static function borrar(?string $ruta): void
    {
        if (! $ruta) return;

        Storage::disk(self::DISCO)->delete($ruta);
        if (self::esPrivada($ruta)) Storage::disk('public')->delete($ruta);
    }

    /** Borra una carpeta completa en los dos discos (p. ej. los documentos de un aspirante). */
    public static function borrarCarpeta(string $carpeta): void
    {
        Storage::disk(self::DISCO)->deleteDirectory($carpeta);
        if (self::esPrivada(rtrim($carpeta, '/') . '/')) Storage::disk('public')->deleteDirectory($carpeta);
    }
}
