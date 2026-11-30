<?php

/*
 * Noticias y cursos del sitio informativo en la app (SitioInformativoService):
 *  - copia de lo marcado; lo desmarcado se oculta; si el sitio falla, la copia no se toca;
 *  - validación: enlaces https del dominio del sitio, textos limpios, claves válidas;
 *  - la primera sincronización da todo por avisado; después, lo nuevo marcado "notificar" queda
 *    pendiente una sola vez;
 *  - portada para la app: novedad (7 días, gana "relevante"), 8 noticias sin repetir y carreras.
 */

use App\Models\PublicacionSitio;
use App\Models\SincronizacionSitio;
use App\Services\SitioInformativoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

const SITIO = 'https://istcumanda.edu.ec';

beforeEach(function () {
    config(['services.sitio_informativo.url' => SITIO]);
    Carbon::setTestNow(Carbon::parse('2026-11-26 10:00:00'));
});

afterEach(fn() => Carbon::setTestNow());

function siNoticia(int $id, array $extra = []): array
{
    return $extra + [
        'id' => "noticia-{$id}", 'origen' => 'noticia', 'id_origen' => $id, 'tipo' => 'Noticias',
        'titulo' => "Noticia {$id}", 'resumen' => 'Resumen', 'imagen_url' => SITIO . "/storage/posts/{$id}.jpg",
        'url' => SITIO . "/noticias/n-{$id}", 'enlace_externo' => null, 'relevante' => false, 'notificar' => false,
        'publicado_en' => now()->subDay()->toIso8601String(), 'actualizado_en' => now()->toIso8601String(),
    ];
}

function siCurso(int $id, array $extra = []): array
{
    return $extra + [
        'id' => "curso-{$id}", 'origen' => 'curso', 'id_origen' => $id, 'categoria' => 'Formación Tecnológica',
        'titulo' => "Carrera {$id}", 'resumen' => 'Carrera', 'imagen_url' => SITIO . "/storage/courses/{$id}.jpg",
        'url' => SITIO . "/cursos/c-{$id}", 'modalidad' => 'Hibrida', 'duracion' => '2 años', 'notificar' => false,
        'publicado_en' => now()->subMonths(3)->toIso8601String(), 'actualizado_en' => now()->toIso8601String(),
    ];
}

function siSitioResponde(array $publicaciones, array $carreras = [], int $estado = 200): void
{
    // Cada llamada reemplaza la respuesta anterior (Http::fake acumula y gana la primera)
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([SITIO . '/api/app/publicaciones' => Http::response(
        ['version' => 1, 'publicaciones' => $publicaciones, 'carreras' => $carreras], $estado)]);
}

test('copia lo marcado y oculta lo que el sitio ya no manda', function () {
    siSitioResponde([siNoticia(1), siNoticia(2)], [siCurso(5)]);
    $r = SitioInformativoService::sincronizar();
    expect($r->exitosa)->toBeTrue()->and($r->recibidas)->toBe(3)
        ->and(PublicacionSitio::visibles()->count())->toBe(3);

    siSitioResponde([siNoticia(1, ['titulo' => 'Editada'])], [siCurso(5)]);
    $r = SitioInformativoService::sincronizar();

    expect($r->ocultadas)->toBe(1)
        ->and(PublicacionSitio::where('clave', 'noticia-2')->value('visible'))->toBeFalse()
        ->and(PublicacionSitio::where('clave', 'noticia-1')->value('titulo'))->toBe('Editada');
});

test('si el sitio falla o responde algo raro, la copia no se toca y queda el error', function () {
    siSitioResponde([siNoticia(1)]);
    SitioInformativoService::sincronizar();

    siSitioResponde([], [], 500);
    $r = SitioInformativoService::sincronizar();
    expect($r->exitosa)->toBeFalse()->and($r->error)->toContain('500')
        ->and(PublicacionSitio::visibles()->count())->toBe(1);

    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([SITIO . '/api/app/publicaciones' => Http::response('<html>error</html>', 200)]);
    expect(SitioInformativoService::sincronizar()->exitosa)->toBeFalse()
        ->and(PublicacionSitio::visibles()->count())->toBe(1);
});

test('valida lo que llega: enlaces del sitio en https, textos limpios y claves válidas', function () {
    siSitioResponde([
        siNoticia(1, ['titulo' => '<script>alert(1)</script>Inscripciones   abiertas', 'imagen_url' => 'https://otro-sitio.com/x.jpg']),
        siNoticia(2, ['url' => 'https://phishing.test/noticias/x']),          // enlace de otro dominio: se descarta
        siNoticia(3, ['url' => 'http://istcumanda.edu.ec/noticias/x']),       // sin https: se descarta
        siNoticia(4, ['id' => 'usuario-4']),                                  // clave inválida
        siNoticia(5, ['enlace_externo' => 'javascript:alert(1)']),
        siNoticia(6, ['titulo' => '']),
    ]);
    SitioInformativoService::sincronizar();

    expect(PublicacionSitio::pluck('clave')->sort()->values()->all())->toBe(['noticia-1', 'noticia-5'])
        ->and(PublicacionSitio::where('clave', 'noticia-1')->first())
        ->titulo->toBe('alert(1)Inscripciones abiertas')
        ->imagen_url->toBeNull()
        ->and(PublicacionSitio::where('clave', 'noticia-5')->value('enlace_externo'))->toBeNull();
});

test('la primera sincronización da todo por avisado; después lo nuevo queda pendiente una sola vez', function () {
    siSitioResponde([siNoticia(1, ['notificar' => true])]);
    SitioInformativoService::sincronizar();
    expect(PublicacionSitio::porNotificar()->count())->toBe(0);   // lo que ya existía no se avisa

    siSitioResponde([siNoticia(1, ['notificar' => true]), siNoticia(2, ['notificar' => true]), siNoticia(3)]);
    SitioInformativoService::sincronizar();
    expect(PublicacionSitio::porNotificar()->pluck('clave')->all())->toBe(['noticia-2']);

    // Una vez avisada, editarla no la vuelve a dejar pendiente
    PublicacionSitio::where('clave', 'noticia-2')->update(['notificada_at' => now()]);
    siSitioResponde([siNoticia(2, ['notificar' => true, 'titulo' => 'Cambio de fecha'])]);
    SitioInformativoService::sincronizar();
    expect(PublicacionSitio::porNotificar()->count())->toBe(0);
});

test('aunque la primera consulta llegue vacía, lo primero que se marque sí se avisa', function () {
    siSitioResponde([]);
    SitioInformativoService::sincronizar();

    siSitioResponde([siNoticia(9, ['notificar' => true])]);
    SitioInformativoService::sincronizar();

    expect(PublicacionSitio::porNotificar()->pluck('clave')->all())->toBe(['noticia-9']);
});

test('portada: las 8 noticias más nuevas, carreras ordenadas y las novedades de Ohana aparte', function () {
    $noticias = collect(range(1, 10))->map(fn($i) => siNoticia($i, ['publicado_en' => now()->subDays($i)->toIso8601String()]))->all();
    siSitioResponde($noticias, [siCurso(2, ['titulo' => 'Zootecnia']), siCurso(1, ['titulo' => 'Agropecuaria'])]);
    SitioInformativoService::sincronizar();

    $this->getJson('/api/publico/portada')->assertOk()
        ->assertJsonCount(8, 'data.noticias')
        ->assertJsonPath('data.noticias.0.id', 'noticia-1')
        ->assertJsonPath('data.carreras.0.titulo', 'Agropecuaria')
        ->assertJsonPath('data.novedades', [])                           // se publican desde Ohana
        ->assertJsonMissingPath('data.novedad')
        ->assertJsonMissingPath('data.noticias.0.notificar');
});

test('portada: pública, sin sesión, y con límite de consultas', function () {
    foreach (range(1, 60) as $i) $this->getJson('/api/publico/portada')->assertOk();
    $this->getJson('/api/publico/portada')->assertStatus(429);
});

test('el comando corre la sincronización y la deja programada cada 30 minutos', function () {
    siSitioResponde([siNoticia(1)]);
    Artisan::call('sitio:sincronizar');

    expect(SincronizacionSitio::where('exitosa', true)->count())->toBe(1);
    $tarea = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn($e) => str_contains((string) $e->command, 'sitio:sincronizar'));
    expect($tarea)->not->toBeNull()->and($tarea->expression)->toBeIn(['0,30 * * * *', '*/30 * * * *']);
});
