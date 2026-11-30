<?php

namespace App\Services;

use App\Models\PublicacionSitio;
use App\Models\SincronizacionSitio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Noticias y cursos del sitio informativo (istcumanda.edu.ec) para la app.
 *
 * Cada 30 minutos (comando sitio:sincronizar) se lee la API pública del sitio
 * (/api/app/publicaciones) y se guarda una copia (publicaciones_sitio):
 *  - lo que llega queda visible; lo que ya no llega (desmarcado o borrado) se oculta;
 *  - todo se valida antes de guardar: textos limpios y recortados, y enlaces https del dominio del
 *    sitio (una imagen de otro dominio se descarta);
 *  - "notificada_at": la primera sincronización exitosa da todo por avisado (nada viejo se
 *    notifica); después, una publicación marcada "Enviar notificación" queda pendiente una sola
 *    vez (la toma el envío push). Editarla no vuelve a avisar.
 * Si el sitio falla o responde algo inesperado, la copia no se toca y queda el error registrado.
 *
 * La app lee portada(): el carrusel de noticias y las carreras (las novedades del instituto se
 * publican desde Ohana: PushService::carrusel).
 */
class SitioInformativoService
{
    public const CACHE_PORTADA = 'portada_publica';

    public const NOTICIAS_CARRUSEL = 8;

    /** Tope de lo que se acepta en una consulta (la API del sitio manda como máximo 150). */
    private const MAX_ELEMENTOS = 300;

    public static function sincronizar(): SincronizacionSitio
    {
        $base = rtrim((string) config('services.sitio_informativo.url'), '/');

        try {
            $respuesta = Http::acceptJson()
                ->withUserAgent('Ohana-Sincronizacion/1.0')
                ->connectTimeout(5)
                ->timeout((int) config('services.sitio_informativo.timeout', 15))
                ->retry(2, 2000, throw: false)
                ->get($base . '/api/app/publicaciones');

            if (! $respuesta->successful()) {
                throw new \RuntimeException('El sitio respondió con el código ' . $respuesta->status() . '.');
            }

            $datos = $respuesta->json();
            if (! is_array($datos) || ! is_array($datos['publicaciones'] ?? null) || ! is_array($datos['carreras'] ?? null)) {
                throw new \RuntimeException('La respuesta del sitio no tiene el formato esperado.');
            }
        } catch (\Throwable $e) {
            Log::warning('Sincronización del sitio informativo: ' . $e->getMessage());

            return self::registrar(['exitosa' => false, 'error' => Str::limit($e->getMessage(), 490)]);
        }

        $dominio  = (string) parse_url($base, PHP_URL_HOST);
        $recibido = collect([...$datos['publicaciones'], ...$datos['carreras']])
            ->take(self::MAX_ELEMENTOS)
            ->map(fn($item) => is_array($item) ? self::limpiar($item, $dominio) : null)
            ->filter()
            ->keyBy('clave');

        // Antes de la primera sincronización exitosa: todo lo que exista se da por avisado
        $primera   = ! SincronizacionSitio::where('exitosa', true)->exists();
        $nuevas    = 0;
        $ocultadas = 0;

        DB::transaction(function () use ($recibido, $primera, &$nuevas, &$ocultadas) {
            $existentes = PublicacionSitio::whereIn('clave', $recibido->keys())->get()->keyBy('clave');

            foreach ($recibido as $clave => $datos) {
                if ($publicacion = $existentes->get($clave)) {
                    $publicacion->fill($datos + ['visible' => true])->save();
                    continue;
                }

                PublicacionSitio::create($datos + [
                    'visible'       => true,
                    'notificada_at' => $primera ? now() : null,
                ]);
                $nuevas++;
            }

            // Lo que el sitio ya no manda (desmarcado, despublicado o borrado) deja de verse
            $ocultadas = PublicacionSitio::visibles()->whereNotIn('clave', $recibido->keys())->update(['visible' => false]);
        });

        Cache::forget(self::CACHE_PORTADA);

        return self::registrar([
            'exitosa'   => true,
            'recibidas' => $recibido->count(),
            'nuevas'    => $nuevas,
            'ocultadas' => $ocultadas,
        ]);
    }

    /**
     * Lo que muestra el inicio público de la app (para todos, con o sin sesión).
     *  - novedad: lo más reciente de los últimos 7 días (noticia o curso); gana lo marcado
     *    "relevante" aunque haya algo más nuevo. Sin nada reciente, no hay novedad.
     *  - noticias: las 8 más recientes, sin repetir la novedad.
     *  - carreras: los cursos visibles, por categoría y nombre.
     */
    public static function portada(): array
    {
        return Cache::remember(self::CACHE_PORTADA, now()->addMinutes(5), function () {
            $visibles = PublicacionSitio::visibles()->orderByDesc('publicado_en')->orderByDesc('id')->get();

            return [
                'noticias'       => $visibles->where('origen', 'noticia')
                    ->take(self::NOTICIAS_CARRUSEL)
                    ->map(fn($p) => self::formato($p))
                    ->values()
                    ->all(),
                'carreras'       => $visibles->where('origen', 'curso')
                    ->sortBy([['categoria', 'asc'], ['titulo', 'asc']])
                    ->map(fn($p) => self::formato($p))
                    ->values()
                    ->all(),
                'actualizado_en' => SincronizacionSitio::where('exitosa', true)->latest('id')->value('created_at')?->toIso8601String(),
            ];
        });
    }

    /** Datos públicos de una publicación para la app. */
    private static function formato(PublicacionSitio $p): array
    {
        return [
            'id'             => $p->clave,
            'origen'         => $p->origen,
            'tipo'           => $p->tipo,
            'categoria'      => $p->categoria,
            'titulo'         => $p->titulo,
            'resumen'        => $p->resumen,
            'imagen_url'     => $p->imagen_url,
            'url'            => $p->url,
            'enlace_externo' => $p->enlace_externo,
            'modalidad'      => $p->modalidad,
            'duracion'       => $p->duracion,
            'relevante'      => $p->relevante,
            'publicado_en'   => $p->publicado_en?->toIso8601String(),
        ];
    }

    /**
     * Valida y limpia un elemento de la API del sitio. null si no se puede usar (clave inválida,
     * sin título o con un enlace que no es del sitio).
     */
    private static function limpiar(array $item, string $dominio): ?array
    {
        $clave = is_string($item['id'] ?? null) ? $item['id'] : '';
        if (! preg_match('/^(noticia|curso)-(\d{1,10})$/', $clave, $m)) return null;

        $titulo = self::texto($item['titulo'] ?? null, 200);
        $url    = self::enlaceDelSitio($item['url'] ?? null, $dominio);
        if ($titulo === '' || ! $url) return null;

        return [
            'clave'          => $clave,
            'origen'         => $m[1],
            'id_origen'      => (int) $m[2],
            'tipo'           => self::texto($item['tipo'] ?? null, 60) ?: null,
            'categoria'      => self::texto($item['categoria'] ?? null, 80) ?: null,
            'titulo'         => $titulo,
            'resumen'        => self::texto($item['resumen'] ?? null, 300) ?: null,
            'imagen_url'     => self::enlaceDelSitio($item['imagen_url'] ?? null, $dominio),
            'url'            => $url,
            'enlace_externo' => self::enlaceExterno($item['enlace_externo'] ?? null),
            'modalidad'      => self::texto($item['modalidad'] ?? null, 40) ?: null,
            'duracion'       => self::texto($item['duracion'] ?? null, 60) ?: null,
            'relevante'      => ($item['relevante'] ?? false) === true,
            'notificar'      => ($item['notificar'] ?? false) === true,
            'publicado_en'   => self::fecha($item['publicado_en'] ?? null) ?? now(),
            'actualizado_en' => self::fecha($item['actualizado_en'] ?? null),
        ];
    }

    private static function texto(mixed $valor, int $max): string
    {
        if (! is_string($valor)) return '';
        $plano = trim(preg_replace('/\s+/u', ' ', strip_tags($valor)));

        return Str::limit($plano, $max - 1, '…');
    }

    /** Solo https y solo del dominio del sitio (o un subdominio suyo). */
    private static function enlaceDelSitio(mixed $url, string $dominio): ?string
    {
        if (! is_string($url) || strlen($url) > 500 || ! filter_var($url, FILTER_VALIDATE_URL)) return null;
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') return null;

        $host = (string) parse_url($url, PHP_URL_HOST);

        return $host === $dominio || str_ends_with($host, '.' . $dominio) ? $url : null;
    }

    /** Un enlace externo que el sitio agregó a la noticia: cualquier dominio, pero solo https. */
    private static function enlaceExterno(mixed $url): ?string
    {
        return is_string($url) && strlen($url) <= 500 && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === 'https' ? $url : null;
    }

    private static function fecha(mixed $valor): ?Carbon
    {
        if (! is_string($valor) || $valor === '') return null;

        try {
            return Carbon::parse($valor)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    private static function registrar(array $datos): SincronizacionSitio
    {
        $registro = SincronizacionSitio::create($datos);
        // Se guarda solo el último mes
        SincronizacionSitio::where('created_at', '<', now()->subDays(30))->delete();

        return $registro;
    }
}
