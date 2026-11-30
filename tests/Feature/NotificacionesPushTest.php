<?php

/*
 * Base de notificaciones push (PushService), con un emisor simulado (no se llama a Firebase):
 *  - registrar y quitar el celular desde la app; uno por token; máximo 5 por estudiante;
 *  - crear: una fila por estudiante (bandeja) y el envío por la cola;
 *  - enviar: solo a quien tiene celular; los celulares que ya no existen se borran; resumen;
 *  - bandeja: cada uno ve solo lo suyo; leída, tocada, leer todas y contador en el dashboard;
 *  - noticias del sitio: al tema "novedades", solo lo reciente, una sola vez;
 *  - limpieza: la bandeja dura 30 días y el resumen se conserva.
 */

use App\Jobs\EnviarNotificacionPushJob;
use App\Models\DispositivoPush;
use App\Models\Notificacion;
use App\Models\NotificacionDestinatario;
use App\Models\PublicacionSitio;
use App\Models\User;
use App\Services\Push\EmisorPush;
use App\Services\Push\EmisorSimulado;
use App\Services\Push\PushService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-27 10:00:00'));
    $this->emisor = new EmisorSimulado();
    app()->instance(EmisorPush::class, $this->emisor);

    Permission::firstOrCreate(['name' => 'acceso_estudiantil', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])->syncPermissions(['acceso_estudiantil']);
});

afterEach(fn() => Carbon::setTestNow());

function npEstudiante(?string $token = null): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    if ($token) PushService::registrarDispositivo($u, $token);
    return $u;
}

function npToken(string $base = 'tok'): string
{
    return $base . str_repeat('A', 30) . uniqid();
}

function npCrear(iterable $ids, array $extra = []): Notificacion
{
    return PushService::crear($extra + ['tipo' => 'manual', 'titulo' => 'Aviso', 'cuerpo' => 'Mañana no hay clases'], $ids);
}

test('la app registra el celular y lo quita al cerrar sesión', function () {
    $u = npEstudiante();
    Sanctum::actingAs($u);
    $token = npToken();

    $this->postJson('/api/estudiante/dispositivo', ['token' => $token, 'app_version' => '1.2.0'])->assertOk();
    $this->postJson('/api/estudiante/dispositivo', ['token' => $token])->assertOk();   // repetido: no duplica
    expect(DispositivoPush::where('user_id', $u->id)->count())->toBe(1);

    $this->postJson('/api/estudiante/dispositivo', ['token' => '<script>x</script>'])->assertStatus(422);

    $this->postJson('/api/auth/logout', ['token_push' => $token])->assertOk();
    expect(DispositivoPush::count())->toBe(0);
});

test('un celular que cambia de estudiante pasa al nuevo y nadie acumula más de 5', function () {
    $token = npToken();
    $a = npEstudiante($token);
    $b = npEstudiante();
    PushService::registrarDispositivo($b, $token);

    expect(DispositivoPush::where('token', $token)->value('user_id'))->toBe($b->id)
        ->and(DispositivoPush::where('user_id', $a->id)->count())->toBe(0);

    foreach (range(1, 7) as $i) {
        Carbon::setTestNow(now()->addMinute());
        PushService::registrarDispositivo($b, npToken("t{$i}"));
    }
    expect(DispositivoPush::where('user_id', $b->id)->count())->toBe(PushService::MAX_DISPOSITIVOS);
});

test('crear guarda la bandeja de cada estudiante y la envía por la cola', function () {
    Queue::fake();
    $a = npEstudiante();
    $b = npEstudiante();

    $n = npCrear([$a->id, $b->id, $a->id]);

    expect($n->total_destinatarios)->toBe(2)
        ->and(NotificacionDestinatario::where('notificacion_id', $n->id)->count())->toBe(2)
        ->and($n->estado)->toBe(Notificacion::ESTADO_PENDIENTE);
    Queue::assertPushed(EnviarNotificacionPushJob::class, fn($j) => $j->notificacionId === $n->id);
});

test('envía solo a quien tiene celular, borra los que ya no existen y deja el resumen', function () {
    $conApp   = npEstudiante($t1 = npToken());
    $sinApp   = npEstudiante();
    $viejo    = npEstudiante($t2 = npToken('invalido'));

    $n = npCrear([$conApp->id, $sinApp->id, $viejo->id], ['destino' => ['pantalla' => 'avisos', 'id' => 7]]);
    $n->refresh();

    expect($n->estado)->toBe(Notificacion::ESTADO_ENVIADA)
        ->and($n->total_destinatarios)->toBe(3)
        ->and($n->total_intentados)->toBe(2)
        ->and($n->total_aceptados)->toBe(1)
        ->and($this->emisor->envios)->toHaveCount(1)
        ->and($this->emisor->envios[0]['tokens'])->toEqualCanonicalizing([$t1, $t2])
        ->and($this->emisor->envios[0]['mensaje']->datos)->toMatchArray(['notificacion_id' => (string) $n->id, 'pantalla' => 'avisos', 'id' => '7'])
        ->and(DispositivoPush::where('token', $t2)->exists())->toBeFalse()
        ->and(DispositivoPush::where('token', $t1)->exists())->toBeTrue();

    // Volver a correr el trabajo no la repite
    PushService::enviar($n->id);
    expect($this->emisor->envios)->toHaveCount(1);
});

test('si Firebase falla queda fallida con el motivo', function () {
    $roto = new class implements EmisorPush {
        public function enviarATokens(array $tokens, \App\Services\Push\MensajePush $m): \App\Services\Push\ResultadoEnvio { throw new RuntimeException('Credencial inválida'); }
        public function enviarATema(string $tema, \App\Services\Push\MensajePush $m): bool { return false; }
    };
    app()->instance(EmisorPush::class, $roto);
    $u = npEstudiante(npToken());

    $n = npCrear([$u->id])->refresh();

    expect($n->estado)->toBe(Notificacion::ESTADO_FALLIDA)->and($n->error)->toContain('Credencial inválida');
});

test('bandeja: cada estudiante ve solo lo suyo y la marca leída o tocada', function () {
    $a = npEstudiante(npToken());
    $b = npEstudiante(npToken());
    $n1 = npCrear([$a->id], ['titulo' => 'Para A']);
    $n2 = npCrear([$a->id, $b->id], ['titulo' => 'Para todos']);

    Sanctum::actingAs($a);
    $this->getJson('/api/estudiante/notificaciones')->assertOk()
        ->assertJsonCount(2, 'data.notificaciones')
        ->assertJsonPath('data.sin_leer', 2)
        ->assertJsonPath('data.notificaciones.0.leida', false);
    $this->getJson('/api/estudiante/dashboard')->assertOk()->assertJsonPath('data.notificaciones_sin_leer', 2);

    $this->postJson("/api/estudiante/notificaciones/{$n1->id}/leer")->assertOk()->assertJsonPath('sin_leer', 1);
    $this->postJson("/api/estudiante/notificaciones/{$n2->id}/tocar")->assertOk()->assertJsonPath('sin_leer', 0);

    expect($n2->refresh())->total_tocados->toBe(1)->total_leidos->toBe(1);

    // B no puede marcar la de A
    Sanctum::actingAs($b);
    $this->postJson("/api/estudiante/notificaciones/{$n1->id}/leer")->assertNotFound();
    $this->getJson('/api/estudiante/notificaciones')->assertJsonCount(1, 'data.notificaciones')
        ->assertJsonPath('data.notificaciones.0.titulo', 'Para todos');

    $this->postJson('/api/estudiante/notificaciones/leer-todas')->assertOk();
    expect(PushService::sinLeer($b->id))->toBe(0)->and($n2->refresh()->total_leidos)->toBe(2);
});

test('noticias del sitio: al tema novedades, solo lo reciente y una sola vez', function () {
    $conApp = npEstudiante(npToken());
    $base = ['origen' => 'noticia', 'tipo' => 'Noticias', 'resumen' => 'Inscripciones abiertas hasta el viernes',
        'url' => 'https://istcumanda.edu.ec/noticias/x', 'visible' => true, 'notificar' => true];
    $nueva = PublicacionSitio::create($base + ['clave' => 'noticia-1', 'id_origen' => 1, 'titulo' => 'Matrículas', 'publicado_en' => now()->subHours(3)]);
    $vieja = PublicacionSitio::create($base + ['clave' => 'noticia-2', 'id_origen' => 2, 'titulo' => 'Antigua', 'publicado_en' => now()->subDays(5)]);

    expect(PushService::avisarPublicacionesSitio())->toBe(1)
        ->and(PushService::avisarPublicacionesSitio())->toBe(0);

    expect($this->emisor->temas)->toHaveCount(1)
        ->and($this->emisor->temas[0]['tema'])->toBe(PushService::TEMA_NOVEDADES)
        ->and($this->emisor->temas[0]['mensaje']->titulo)->toBe('Novedad: Matrículas')
        ->and($this->emisor->temas[0]['mensaje']->cuerpo)->toBe('Inscripciones abiertas hasta el viernes')
        ->and($this->emisor->envios)->toHaveCount(0)                       // no se manda dos veces
        ->and($nueva->refresh()->notificada_at)->not->toBeNull()
        ->and($vieja->refresh()->notificada_at)->not->toBeNull();          // vieja: se da por avisada sin enviar

    // El estudiante con la app la tiene en su bandeja
    expect(PushService::sinLeer($conApp->id))->toBe(1);
});

test('limpieza: la bandeja dura 30 días, el resumen se conserva; corre todos los días', function () {
    $u = npEstudiante(npToken());
    $n = npCrear([$u->id]);

    Carbon::setTestNow(now()->addDays(31));
    Artisan::call('notificaciones:limpiar');

    expect(NotificacionDestinatario::count())->toBe(0)
        ->and(Notificacion::find($n->id))->not->toBeNull()
        ->and(Notificacion::find($n->id)->total_aceptados)->toBe(1);

    $tarea = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn($e) => str_contains((string) $e->command, 'notificaciones:limpiar'));
    expect($tarea)->not->toBeNull();
});

test('las rutas de notificaciones piden sesión de estudiante', function () {
    $this->getJson('/api/estudiante/notificaciones')->assertUnauthorized();
    $this->postJson('/api/estudiante/dispositivo', ['token' => npToken()])->assertUnauthorized();
});
