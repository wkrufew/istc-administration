<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Imagen de una notificación o novedad: se endereza (las fotos del celular guardan el giro
 * aparte), se recorta al centro en proporción 2:1 (todas iguales en el carrusel), se reduce a
 * 1200×600 como máximo y se vuelve a guardar como JPG liviano (Google pide menos de 1 MB). Al
 * dibujarla de nuevo se descarta todo lo que no sea la imagen (datos ocultos, metadatos,
 * ubicación de la foto). Es información pública: disco "public".
 */
class ImagenNovedad
{
    public const ANCHO = 1200;
    public const ALTO  = 600;
    public const MIN_ANCHO = 400;
    /** Más grande no se procesa: una foto de 50 megapíxeles ocupa ~200 MB de memoria al abrirla. */
    public const MAX_LADO = 6000;
    public const CARPETA = 'notificaciones';

    public static function guardar(UploadedFile $archivo): string
    {
        $ruta = $archivo->getRealPath();

        // Se miran las medidas antes de abrirla (abrir una gigante puede tumbar el proceso)
        $info = @getimagesize($ruta);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('El archivo no es una imagen JPG, PNG o WebP válida.');
        }
        if ($info[0] > self::MAX_LADO || $info[1] > self::MAX_LADO) {
            throw new RuntimeException('La imagen es demasiado grande: máximo ' . self::MAX_LADO . ' píxeles por lado.');
        }

        $contenido = file_get_contents($ruta);
        $origen = $contenido !== false ? @imagecreatefromstring($contenido) : false;
        if (! $origen) throw new RuntimeException('El archivo no es una imagen válida.');

        if ($info[2] === IMAGETYPE_JPEG) $origen = self::enderezar($origen, $ruta);

        $ancho = imagesx($origen);
        $alto  = imagesy($origen);
        if ($ancho < self::MIN_ANCHO) {
            imagedestroy($origen);
            throw new RuntimeException('La imagen es muy pequeña: debe tener al menos ' . self::MIN_ANCHO . ' píxeles de ancho.');
        }

        // Recorte al centro en 2:1
        if ($ancho / $alto > 2) {
            $recorteAlto  = $alto;
            $recorteAncho = (int) round($alto * 2);
        } else {
            $recorteAncho = $ancho;
            $recorteAlto  = (int) round($ancho / 2);
        }
        $x = (int) floor(($ancho - $recorteAncho) / 2);
        $y = (int) floor(($alto - $recorteAlto) / 2);

        $destinoAncho = min(self::ANCHO, $recorteAncho);
        $destinoAlto  = (int) round($destinoAncho / 2);

        $lienzo = imagecreatetruecolor($destinoAncho, $destinoAlto);
        // Fondo blanco para las imágenes con transparencia (PNG/WebP)
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $origen, 0, 0, $x, $y, $destinoAncho, $destinoAlto, $recorteAncho, $recorteAlto);
        imagedestroy($origen);

        ob_start();
        imagejpeg($lienzo, null, 82);
        $jpg = ob_get_clean();
        imagedestroy($lienzo);

        $destino = self::CARPETA . '/' . now()->format('Y/m') . '/' . Str::uuid() . '.jpg';
        Storage::disk('public')->put($destino, $jpg);

        return $destino;
    }

    public static function borrar(?string $ruta): void
    {
        if ($ruta && str_starts_with($ruta, self::CARPETA . '/')) {
            Storage::disk('public')->delete($ruta);
        }
    }

    /** Aplica el giro que el celular guardó en la foto (EXIF "Orientation"). */
    private static function enderezar(\GdImage $img, string $ruta): \GdImage
    {
        if (! function_exists('exif_read_data')) return $img;

        $exif = @exif_read_data($ruta);
        $orientacion = (int) ($exif['Orientation'] ?? 1);
        if ($orientacion <= 1 || $orientacion > 8) return $img;

        // 3 = de cabeza, 6 = girada a la derecha, 8 = girada a la izquierda; 2, 4, 5 y 7 además espejadas
        $giro = match ($orientacion) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };
        if ($giro) {
            $girada = imagerotate($img, $giro, 0);
            if ($girada) {
                imagedestroy($img);
                $img = $girada;
            }
        }
        if (in_array($orientacion, [2, 4, 5, 7], true)) imageflip($img, IMG_FLIP_HORIZONTAL);

        return $img;
    }
}
