<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Guarda archivos subidos sin confiar en el nombre que manda el navegador o el teléfono.
 *
 * - La extensión sale del CONTENIDO real del archivo, no del nombre: un archivo que por dentro
 *   es una imagen pero se llama "algo.php" se guarda como .jpg y nunca se ejecuta.
 * - Solo se aceptan tipos de documento e imagen; cualquier otro se rechaza.
 * - El nombre lleva una parte aleatoria, así nadie puede adivinar la dirección de un archivo
 *   ajeno (comprobantes, documentos de solicitudes…).
 */
final class ArchivoSeguro
{
    /** Tipos que el sistema guarda (según el contenido). Sin svg/html: pueden llevar scripts. */
    const PERMITIDAS = [
        'pdf', 'jpg', 'png', 'webp', 'gif', 'ico',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp',
    ];

    /**
     * Documentos de Office que por dentro son un .zip (o un contenedor OLE): el detector a veces
     * los reconoce solo como "zip". Ninguno se ejecuta en el servidor, así que en ese caso se
     * respeta la extensión del nombre siempre que sea una de estas.
     */
    private const OFFICE = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp'];

    /**
     * Quien reemplaza un archivo debe guardar primero el nuevo y recién después borrar el anterior:
     * si el nuevo se rechaza, el anterior sigue en su lugar.
     *
     * @param  string       $carpeta  carpeta dentro del disco
     * @param  string|null  $prefijo  texto legible al inicio del nombre (p. ej. "comprobante"), máx. 60
     * @param  string       $campo    campo del formulario donde se muestra el error si se rechaza
     * @return string ruta relativa guardada en el disco
     */
    public static function guardar(
        UploadedFile $archivo,
        string $carpeta,
        string $disco = 'public',
        ?string $prefijo = null,
        string $campo = 'archivo',
    ): string {
        $extension = self::extensionReal($archivo, $campo);

        $prefijo = Str::limit(Str::slug((string) $prefijo, '_'), 60, '');
        $base    = ($prefijo !== '' ? $prefijo . '_' : '') . Str::random(40);

        $ruta = $archivo->storeAs($carpeta, $base . '.' . $extension, $disco);

        if ($ruta === false) {
            throw new RuntimeException('No se pudo guardar el archivo.');
        }

        return $ruta;
    }

    /** Extensión según el contenido del archivo; rechaza lo que no sea documento o imagen. */
    public static function extensionReal(UploadedFile $archivo, string $campo = 'archivo'): string
    {
        try {
            $detectada = strtolower((string) $archivo->guessExtension());
        } catch (\Throwable) {
            $detectada = null; // no se pudo leer el contenido (p. ej. lo bloqueó un antivirus): se rechaza
        }
        if ($detectada === 'jpeg') $detectada = 'jpg';

        if ($detectada !== null && in_array($detectada, self::PERMITIDAS, true)) {
            return $detectada;
        }

        $delNombre = strtolower((string) $archivo->getClientOriginalExtension());
        // '' = se leyó pero el tipo no tiene extensión conocida (p. ej. .doc antiguo); null = no se pudo leer
        if (in_array($detectada, ['zip', 'bin', 'cdf', ''], true) && in_array($delNombre, self::OFFICE, true)) {
            return $delNombre;
        }

        throw ValidationException::withMessages([
            $campo => 'El tipo de archivo no está permitido. Sube un PDF, una imagen o un documento de Office.',
        ]);
    }
}
