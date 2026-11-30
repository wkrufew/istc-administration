<?php

/*
 * Pantalla Notificaciones y avisos automáticos (emisor simulado, no se llama a Firebase):
 *  - novedades públicas: carrusel de máximo 3, 7 días cada una, al tema "novedades", con imagen;
 *  - programadas: salen a su hora (cron), se editan o cancelan antes; nunca salen dos veces;
 *  - dirigidas: a una carrera, un período, un curso o un estudiante;
 *  - automáticos: aviso del docente, nota publicada (una vez) y días sin clases con recordatorio
 *    de las 18:00; cada uno con su switch;
 *  - permiso "enviar_notificaciones_push" para la pantalla.
 */

use App\Livewire\Administration\NotificacionesPush;
use App\Models\AsignacionDocente;
use App\Models\Aviso;
use App\Models\Calificacion;
use App\Models\Carrera;
use App\Models\DetalleMatricula;
use App\Models\DiaNoLectivo;
use App\Models\Horario;
use App\Models\Materia;
use App\Models\Matricula;
use App\Models\Notificacion;
use App\Models\NotificacionDestinatario;
use App\Models\Paralelo;
use App\Models\Periodo;
use App\Models\Semestre;
use App\Models\User;
use App\Services\Push\AudienciaPush;
use App\Services\Push\EmisorPush;
use App\Services\Push\EmisorSimulado;
use App\Services\Push\PushAutomatico;
use App\Services\Push\PushService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('public');
    Carbon::setTestNow(Carbon::parse('2026-11-27 10:00:00'));   // viernes
    $this->emisor = new EmisorSimulado();
    app()->instance(EmisorPush::class, $this->emisor);

    foreach (['acceso_estudiantil', 'acceso_administrativo', 'enviar_notificaciones_push'] as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])->syncPermissions(['acceso_estudiantil']);
});

afterEach(fn() => Carbon::setTestNow());

function nnEstudiante(bool $conApp = true): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    if ($conApp) PushService::registrarDispositivo($u, 'tok' . str_repeat('X', 30) . uniqid());
    return $u;
}

function nnAdmin(bool $conPermiso = true): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->givePermissionTo($conPermiso ? ['acceso_administrativo', 'enviar_notificaciones_push'] : ['acceso_administrativo']);
    return $u;
}

/** Carrera, período en curso y un curso (materia + paralelo + docente) con sus estudiantes. */
function nnCurso(array $estudiantes, string $materia = 'Contabilidad I'): array
{
    $c = Carrera::create(['name' => 'Agropecuaria', 'code' => 'AG-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true]);
    $p = Periodo::create(['code' => 'P-NN-' . uniqid(), 'description' => '2026-II', 'fecha_inicio' => '2026-09-01', 'fecha_fin' => '2027-02-28',
        'fecha_limite_matricula' => '2026-09-15', 'fecha_limite_pago' => '2026-09-20']);
    DB::table('carrera_periodo')->insert(['carrera_id' => $c->id, 'periodo_id' => $p->id, 'is_current' => true, 'is_active' => true]);
    $s   = Semestre::create(['name' => 'S1', 'code' => 'S-' . uniqid(), 'order' => 1, 'creditos_minimos' => 0, 'creditos_maximos' => 40, 'is_active' => true, 'carrera_id' => $c->id]);
    $par = Paralelo::create(['name' => 'A', 'code' => 'PA-' . uniqid(), 'cupo_maximo' => 30, 'is_active' => true]);
    $mat = Materia::create(['name' => $materia, 'code' => 'M-' . uniqid(), 'semestre_id' => $s->id, 'nota_minima_aprobacion' => 7, 'tipo' => 'Obligatoria', 'is_active' => true]);
    $docente = User::factory()->create();
    $a = AsignacionDocente::create(['docente_id' => $docente->id, 'materia_id' => $mat->id, 'periodo_id' => $p->id, 'paralelo_id' => $par->id]);
    $h = Horario::create(['dia_semana' => 'Lunes', 'hora_inicio' => '08:00', 'hora_fin' => '09:59', 'materia_id' => $mat->id,
        'paralelo_id' => $par->id, 'periodo_id' => $p->id, 'asignacion_docente_id' => $a->id, 'aula' => 'A1']);

    $detalles = [];
    foreach ($estudiantes as $u) {
        $m = Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => 'Habilitada',
            'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id]);
        $detalles[$u->id] = DetalleMatricula::create(['code' => 'D-' . uniqid(), 'matricula_id' => $m->id, 'materia_id' => $mat->id,
            'paralelo_id' => $par->id, 'user_id' => $u->id, 'tipo' => 'Normal', 'estado' => 'Inscrito']);
    }

    return compact('c', 'p', 'a', 'h', 'docente', 'detalles');
}

function nnNovedad(string $titulo, array $extra = []): Notificacion
{
    return PushService::crear($extra + [
        'tipo' => 'novedad', 'titulo' => $titulo, 'detalle' => "Detalle de {$titulo}",
        'audiencia' => ['tipo' => 'publico', 'etiqueta' => 'Todos'], 'tema' => PushService::TEMA_NOVEDADES,
    ]);
}

// ── Novedades y carrusel ──────────────────────────────────────────────────────

test('novedad: al tema público, en el carrusel 7 días y en la bandeja de los estudiantes con la app', function () {
    $conApp = nnEstudiante();
    nnEstudiante(false);

    $n = nnNovedad('Casa abierta')->refresh();

    expect($this->emisor->temas)->toHaveCount(1)
        ->and($this->emisor->temas[0]['tema'])->toBe('novedades')
        ->and($this->emisor->temas[0]['mensaje']->datos)->toMatchArray(['pantalla' => 'novedad', 'id' => (string) $n->id])
        ->and($n->mostrar_hasta->toDateTimeString())->toBe('2026-12-04 10:00:00')
        ->and($n->total_destinatarios)->toBe(1)
        ->and(PushService::sinLeer($conApp->id))->toBe(1);

    $this->getJson('/api/publico/portada')->assertOk()
        ->assertJsonCount(1, 'data.novedades')
        ->assertJsonPath('data.novedades.0.titulo', 'Casa abierta')
        ->assertJsonPath('data.novedades.0.detalle', 'Detalle de Casa abierta')
        ->assertJsonPath('data.novedades.0.mostrar_hasta', $n->mostrar_hasta->toIso8601String());

    // A los 7 días sale sola del carrusel, pero se puede abrir desde la notificación
    Carbon::setTestNow(now()->addDays(7)->addMinute());
    PushService::olvidarCarrusel();
    $this->getJson('/api/publico/portada')->assertJsonCount(0, 'data.novedades');
    $this->getJson("/api/publico/novedades/{$n->id}")->assertOk()->assertJsonPath('data.titulo', 'Casa abierta');
});

test('carrusel: máximo 3, la más nueva primero; al publicar una cuarta sale la más vieja', function () {
    foreach (['Primera', 'Segunda', 'Tercera', 'Cuarta'] as $i => $t) {
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00:00')->addHours($i));
        nnNovedad($t);
    }

    expect(collect(PushService::carrusel())->pluck('titulo')->all())->toBe(['Cuarta', 'Tercera', 'Segunda']);

    // Quitar una a mano: entra de nuevo la anterior que sigue vigente
    PushService::quitarDelCarrusel(Notificacion::where('titulo', 'Cuarta')->first());
    expect(collect(PushService::carrusel())->pluck('titulo')->all())->toBe(['Tercera', 'Segunda', 'Primera']);
});

test('una notificación dirigida o programada no sale en el inicio público', function () {
    $u = nnEstudiante();
    PushService::crear(['tipo' => 'dirigida', 'titulo' => 'Privada', 'detalle' => 'Solo para ti',
        'audiencia' => ['tipo' => 'estudiante', 'id' => $u->id]]);
    nnNovedad('Futura', ['programada_para' => now()->addDay()]);

    expect(PushService::carrusel())->toBe([]);
    $this->getJson('/api/publico/novedades/' . Notificacion::where('titulo', 'Privada')->value('id'))->assertNotFound();
    $this->getJson('/api/publico/novedades/' . Notificacion::where('titulo', 'Futura')->value('id'))->assertNotFound();
});

// ── Programadas ───────────────────────────────────────────────────────────────

test('programada: no sale antes de su hora; a su hora sale una sola vez y calcula a quién con los datos de ese momento', function () {
    $n = nnNovedad('Mañana', ['programada_para' => '2026-11-28 08:00:00']);
    expect($n->estado)->toBe('programada');

    Artisan::call('notificaciones:programadas');
    expect($this->emisor->temas)->toHaveCount(0);

    $llegoDespues = nnEstudiante();                     // instaló la app después de programarla
    Carbon::setTestNow('2026-11-28 08:00:30');
    Artisan::call('notificaciones:programadas');
    Artisan::call('notificaciones:programadas');

    expect($this->emisor->temas)->toHaveCount(1)
        ->and($n->refresh()->estado)->toBe('enviada')
        ->and($n->mostrar_hasta->toDateTimeString())->toBe('2026-12-05 08:00:30')
        ->and(PushService::sinLeer($llegoDespues->id))->toBe(1);

    $tarea = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn($e) => str_contains((string) $e->command, 'notificaciones:programadas'));
    expect($tarea->expression)->toBe('* * * * *');
});

test('programada cancelada nunca sale y se borra su imagen', function () {
    Storage::disk('public')->put('notificaciones/x.jpg', 'img');
    $n = nnNovedad('Se cancela', ['programada_para' => now()->addHour(), 'imagen_path' => 'notificaciones/x.jpg']);

    expect(PushService::cancelar($n))->toBeTrue()
        ->and(PushService::cancelar($n))->toBeFalse();
    Storage::disk('public')->assertMissing('notificaciones/x.jpg');

    Carbon::setTestNow(now()->addHours(2));
    Artisan::call('notificaciones:programadas');
    expect($this->emisor->temas)->toHaveCount(0)->and($n->refresh()->estado)->toBe('cancelada');
});

// ── Audiencias ────────────────────────────────────────────────────────────────

test('audiencias: curso sin los retirados de la materia, período y carrera sin matrículas no vigentes, estudiante inactivo fuera', function () {
    [$a, $b, $retirado, $inactivo] = [nnEstudiante(), nnEstudiante(), nnEstudiante(), nnEstudiante()];
    $curso = nnCurso([$a, $b, $retirado, $inactivo]);
    $curso['detalles'][$retirado->id]->update(['estado' => 'Retirado']);
    $inactivo->update(['is_active' => false]);

    $cancelado = nnEstudiante();
    DB::statement('PRAGMA ignore_check_constraints = ON');
    Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => 'Cancelada',
        'periodo_id' => $curso['p']->id, 'carrera_id' => $curso['c']->id, 'user_id' => $cancelado->id]);
    DB::statement('PRAGMA ignore_check_constraints = OFF');

    $ids = fn(string $tipo, int $id) => AudienciaPush::usuarios(['tipo' => $tipo, 'id' => $id])->sort()->values()->all();

    expect($ids('curso', $curso['a']->id))->toBe([$a->id, $b->id])
        ->and($ids('periodo', $curso['p']->id))->toBe([$a->id, $b->id, $retirado->id])
        ->and($ids('carrera', $curso['c']->id))->not->toContain($cancelado->id)
        ->and($ids('estudiante', $inactivo->id))->toBe([])
        ->and(AudienciaPush::contar(['tipo' => 'curso', 'id' => $curso['a']->id]))->toBe(['estudiantes' => 2, 'con_app' => 2]);
});

test('audiencias: una carrera es solo su período actual (no egresados); un feriado, solo quien tiene materias inscritas', function () {
    [$actual, $egresado, $validacion] = [nnEstudiante(), nnEstudiante(), nnEstudiante()];
    $curso = nnCurso([$actual]);

    // Egresado: matrícula de un período anterior de la misma carrera
    $viejo = Periodo::create(['code' => 'P-OLD-' . uniqid(), 'description' => '2024-I', 'fecha_inicio' => '2024-03-01', 'fecha_fin' => '2024-08-30',
        'fecha_limite_matricula' => '2024-03-15', 'fecha_limite_pago' => '2024-03-20']);
    DB::table('carrera_periodo')->insert(['carrera_id' => $curso['c']->id, 'periodo_id' => $viejo->id, 'is_current' => false, 'is_active' => false]);
    Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => 'Habilitada',
        'periodo_id' => $viejo->id, 'carrera_id' => $curso['c']->id, 'user_id' => $egresado->id]);

    // Matrícula del período actual sin materias inscritas (p. ej. validación de conocimientos)
    Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => 'Habilitada',
        'periodo_id' => $curso['p']->id, 'carrera_id' => $curso['c']->id, 'user_id' => $validacion->id]);

    expect(AudienciaPush::usuarios(['tipo' => 'carrera', 'id' => $curso['c']->id])->sort()->values()->all())->toBe([$actual->id, $validacion->id])
        ->and(AudienciaPush::usuarios(['tipo' => 'periodo_con_clases', 'id' => $curso['p']->id])->all())->toBe([$actual->id]);
});

// ── Pantalla Notificaciones ───────────────────────────────────────────────────

test('pantalla: pide el permiso', function () {
    // Sin permiso: el sistema lo devuelve con el aviso "Acceso denegado" (como en todo Ohana)
    $this->actingAs(nnAdmin(false))->get(route('administracion.administrativa.notificaciones.index'))
        ->assertRedirect()->assertSessionHas('swal');
    $this->actingAs(nnAdmin())->get(route('administracion.administrativa.notificaciones.index'))->assertOk()->assertSee('Notificaciones de la app');
});

test('pantalla: publica una novedad con imagen recortada a 2:1 y limpia el formulario', function () {
    nnEstudiante();
    $admin = nnAdmin();

    Livewire::actingAs($admin)->test(NotificacionesPush::class)
        ->set('tipo', 'novedad')
        ->set('titulo', 'Inscripciones abiertas')
        ->set('detalle', "Del 1 al 15 de diciembre.\n\nRequisitos en secretaría.")
        ->set('imagen', UploadedFile::fake()->image('foto.png', 1600, 1200))
        ->call('enviar')
        ->assertHasNoErrors()
        ->assertSet('titulo', '');

    $n = Notificacion::firstOrFail();
    expect($n->tipo)->toBe('novedad')->and($n->tema)->toBe('novedades')->and($n->creada_por)->toBe($admin->id)
        ->and($n->detalle)->toBe("Del 1 al 15 de diciembre.\n\nRequisitos en secretaría.")
        ->and($n->cuerpo)->toBe('Del 1 al 15 de diciembre. Requisitos en secretaría.')
        ->and($this->emisor->temas[0]['mensaje']->imagen)->toBe($n->imagen_url);

    Storage::disk('public')->assertExists($n->imagen_path);
    [$ancho, $alto] = getimagesizefromstring(Storage::disk('public')->get($n->imagen_path));
    expect([$ancho, $alto])->toBe([1200, 600]);
});

test('pantalla: notificación dirigida a un curso, validaciones y programación', function () {
    [$a, $b] = [nnEstudiante(), nnEstudiante()];
    $otro = nnEstudiante();
    $curso = nnCurso([$a, $b]);

    $lw = Livewire::actingAs(nnAdmin())->test(NotificacionesPush::class)
        ->set('tipo', 'dirigida')
        ->set('audiencia', 'curso')
        ->set('titulo', 'Cambio de aula')
        ->set('detalle', 'Desde el lunes la clase es en el aula 5.')
        ->call('enviar')
        ->assertHasErrors(['asignacion_id' => 'required']);

    $lw->set('periodo_id', $curso['p']->id)->set('asignacion_id', $curso['a']->id)
        ->assertSet('alcance', ['estudiantes' => 2, 'con_app' => 2])
        ->call('enviar')->assertHasNoErrors();

    expect($this->emisor->envios)->toHaveCount(1)->and($this->emisor->envios[0]['tokens'])->toHaveCount(2)
        ->and(PushService::sinLeer($otro->id))->toBe(0)
        ->and(Notificacion::first()->audiencia['etiqueta'])->toBe('Curso: Contabilidad I — A');

    // Programar en el pasado no se puede; en el futuro queda programada
    $lw->set('tipo', 'dirigida')->set('audiencia', 'todos')->set('titulo', 'Recordatorio')->set('detalle', 'Texto')
        ->set('cuando', 'programar')->set('programada_para', '2026-11-26T10:00')
        ->call('enviar')->assertHasErrors(['programada_para']);
    $lw->set('programada_para', '2026-11-30T09:00')->call('enviar')->assertHasNoErrors();

    expect(Notificacion::where('estado', 'programada')->value('programada_para')->toDateTimeString())->toBe('2026-11-30 09:00:00');
});

test('pantalla: editar una programada y enviarla ya; lo que ya salió no se edita', function () {
    nnEstudiante();
    $n = nnNovedad('Borrador', ['programada_para' => now()->addDay()]);

    $lw = Livewire::actingAs(nnAdmin())->test(NotificacionesPush::class)
        ->call('editar', $n->id)
        ->assertSet('titulo', 'Borrador')
        ->assertSet('cuando', 'programar')
        ->set('titulo', 'Versión final')
        ->set('cuando', 'ahora')
        ->call('enviar')
        ->assertHasNoErrors();

    expect($n->refresh())->titulo->toBe('Versión final')->estado->toBe('enviada')
        ->and($this->emisor->temas)->toHaveCount(1);

    $lw->call('editar', $n->id)->assertSet('editandoId', null);
});

test('pantalla: los switches se guardan y un estudiante elegido debe ser estudiante', function () {
    $noEstudiante = User::factory()->create(['is_active' => true]);

    Livewire::actingAs(nnAdmin())->test(NotificacionesPush::class)
        ->call('cambiarSwitch', PushAutomatico::AVISOS)
        ->call('cambiarSwitch', 'push.inventado')
        ->set('tipo', 'dirigida')->set('audiencia', 'estudiante')->set('estudiante_id', $noEstudiante->id)
        ->set('titulo', 'Hola')->set('detalle', 'Texto')
        ->call('enviar')
        ->assertHasErrors(['estudiante_id']);

    expect(PushAutomatico::activo(PushAutomatico::AVISOS))->toBeFalse()
        ->and(PushAutomatico::activo(PushAutomatico::NOTAS))->toBeTrue()
        ->and(Notificacion::count())->toBe(0);
});

// ── Automáticos ───────────────────────────────────────────────────────────────

test('aviso del docente: llega a su curso una sola vez y abre Avisos; con el switch apagado no', function () {
    [$a, $b] = [nnEstudiante(), nnEstudiante()];
    $curso = nnCurso([$a, $b]);

    $aviso = Aviso::create(['asignacion_docente_id' => $curso['a']->id, 'titulo' => 'Prueba el lunes',
        'descripcion' => '<p>Estudien el <strong>capítulo 3</strong></p>', 'tipo' => 'examen', 'fecha_aviso' => '2026-11-30']);
    $aviso->update(['titulo' => 'Prueba el martes']);   // editar no vuelve a notificar

    $n = Notificacion::firstOrFail();
    expect(Notificacion::count())->toBe(1)
        ->and($n->tipo)->toBe('aviso_docente')
        ->and($n->titulo)->toBe('Contabilidad I: Prueba el lunes')
        ->and($n->cuerpo)->toBe('Estudien el capítulo 3')
        ->and($n->creada_por)->toBe($curso['docente']->id)
        ->and($this->emisor->envios[0]['tokens'])->toHaveCount(2)
        ->and($this->emisor->envios[0]['mensaje']->datos)->toMatchArray(['pantalla' => 'avisos', 'id' => (string) $aviso->id]);

    PushAutomatico::cambiar(PushAutomatico::AVISOS, false);
    Aviso::create(['asignacion_docente_id' => $curso['a']->id, 'titulo' => 'Otro', 'descripcion' => 'x', 'tipo' => 'general', 'fecha_aviso' => '2026-11-30']);
    expect(Notificacion::count())->toBe(1);
});

test('nota publicada: solo a ese estudiante, sin la nota en el mensaje, una sola vez', function () {
    $u = nnEstudiante();
    $curso = nnCurso([$u]);
    $cal = Calificacion::create(['detalle_matricula_id' => $curso['detalles'][$u->id]->id, 'docente_id' => $curso['docente']->id,
        'nota_final' => 8.5, 'estado_final' => 'Aprobado', 'es_borrador' => false, 'numero_intento' => 1]);

    PushAutomatico::notaPublicada($cal);
    PushAutomatico::notaPublicada($cal);

    $n = Notificacion::sole();
    expect($n->cuerpo)->toBe('Ya puedes ver tu nota de Contabilidad I.')
        ->and($n->cuerpo)->not->toContain('8.5')
        ->and(NotificacionDestinatario::where('notificacion_id', $n->id)->pluck('user_id')->all())->toBe([$u->id])
        ->and($this->emisor->envios[0]['mensaje']->datos)->toMatchArray(['pantalla' => 'calificaciones', 'id' => (string) $curso['p']->id]);

    // Un borrador no se notifica
    $cal->update(['es_borrador' => true]);
    PushAutomatico::notaPublicada(Calificacion::create(['detalle_matricula_id' => $curso['detalles'][$u->id]->id,
        'docente_id' => $curso['docente']->id, 'es_borrador' => true, 'numero_intento' => 2]));
    expect(Notificacion::count())->toBe(1);
});

test('feriado que falta una semana o menos: aviso al registrarlo y recordatorio a las 18:00 del día anterior', function () {
    $u = nnEstudiante();
    $curso = nnCurso([$u]);

    $dia = DiaNoLectivo::create(['periodo_id' => $curso['p']->id, 'fecha' => '2026-12-04', 'nombre' => 'Fiestas de Cumandá',
        'tipo' => 'feriado', 'alcance' => 'global', 'creado_por_id' => User::factory()->create()->id]);

    expect(Notificacion::sole())->titulo->toBe('El viernes 04/12 no hay clases')->cuerpo->toBe('Fiestas de Cumandá');

    // El jueves 3 a las 18:00
    Carbon::setTestNow('2026-12-03 18:00:00');
    Artisan::call('notificaciones:recordar-no-lectivos');
    Artisan::call('notificaciones:recordar-no-lectivos');

    $recordatorio = Notificacion::where('origen_tipo', 'dia_no_lectivo_recordatorio')->sole();
    expect($recordatorio->titulo)->toBe('Recordatorio: Mañana no hay clases')
        ->and($recordatorio->origen_id)->toBe($dia->id)
        ->and($this->emisor->envios)->toHaveCount(2);

    $tarea = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn($e) => str_contains((string) $e->command, 'notificaciones:recordar-no-lectivos'));
    expect($tarea->expression)->toBe('0 18 * * *');
});

test('feriados cargados con anticipación: no llegan todos juntos, solo el recordatorio de la tarde anterior', function () {
    $u = nnEstudiante();
    $curso = nnCurso([$u]);
    foreach (['2026-12-25' => 'Navidad', '2027-01-01' => 'Año Nuevo', '2026-12-03' => 'Fiesta local'] as $fecha => $nombre) {
        DiaNoLectivo::create(['periodo_id' => $curso['p']->id, 'fecha' => $fecha, 'nombre' => $nombre, 'tipo' => 'feriado',
            'alcance' => 'global', 'creado_por_id' => User::factory()->create()->id]);
    }

    // Solo el que falta una semana o menos (3 de diciembre)
    expect(Notificacion::pluck('cuerpo')->all())->toBe(['Fiesta local']);

    Carbon::setTestNow('2026-12-24 18:00:00');
    Artisan::call('notificaciones:recordar-no-lectivos');
    expect(Notificacion::where('origen_tipo', 'dia_no_lectivo_recordatorio')->sole())
        ->titulo->toBe('Recordatorio: Mañana no hay clases')->cuerpo->toBe('Navidad');
});

test('suspensión registrada hoy para mañana: un solo aviso (sin recordatorio) y solo a esa clase', function () {
    $u = nnEstudiante();
    $otro = nnEstudiante();
    $curso = nnCurso([$u]);
    nnCurso([$otro], 'Riego');

    DiaNoLectivo::create(['periodo_id' => $curso['p']->id, 'fecha' => '2026-11-28', 'nombre' => 'Docente en capacitación',
        'tipo' => 'suspension', 'alcance' => 'horario', 'horario_id' => $curso['h']->id, 'creado_por_id' => User::factory()->create()->id]);

    Carbon::setTestNow('2026-11-27 18:00:00');
    Artisan::call('notificaciones:recordar-no-lectivos');

    $n = Notificacion::sole();
    expect($n->audiencia)->toMatchArray(['tipo' => 'curso', 'id' => $curso['a']->id])   // la asignación, como en todo el sistema
        ->and($n->titulo)->toBe('Mañana no se dicta Contabilidad I')
        ->and($n->cuerpo)->toBe('Tu clase de Contabilidad I (08:00) no se dicta: Docente en capacitación')
        ->and(NotificacionDestinatario::where('notificacion_id', $n->id)->pluck('user_id')->all())->toBe([$u->id]);
});

test('un día sin clases ya pasado no se avisa, y con el switch apagado tampoco', function () {
    $u = nnEstudiante();
    $curso = nnCurso([$u]);
    $base = ['periodo_id' => $curso['p']->id, 'nombre' => 'X', 'tipo' => 'feriado', 'alcance' => 'global', 'creado_por_id' => User::factory()->create()->id];

    DiaNoLectivo::create($base + ['fecha' => '2026-11-20']);
    PushAutomatico::cambiar(PushAutomatico::NO_LECTIVOS, false);
    DiaNoLectivo::create($base + ['fecha' => '2026-12-10']);

    expect(Notificacion::count())->toBe(0);
});

test('si el envío automático falla, el aviso igual se guarda', function () {
    $u = nnEstudiante();
    $curso = nnCurso([$u]);
    app()->instance(EmisorPush::class, new class implements EmisorPush {
        public function enviarATokens(array $t, \App\Services\Push\MensajePush $m): \App\Services\Push\ResultadoEnvio { throw new RuntimeException('Sin conexión'); }
        public function enviarATema(string $t, \App\Services\Push\MensajePush $m): bool { throw new RuntimeException('Sin conexión'); }
    });

    $aviso = Aviso::create(['asignacion_docente_id' => $curso['a']->id, 'titulo' => 'Hola', 'descripcion' => 'x', 'tipo' => 'general', 'fecha_aviso' => '2026-11-30']);

    expect(Aviso::find($aviso->id))->not->toBeNull()
        ->and(Notificacion::sole()->estado)->toBe('fallida');

    // Reintentar: solo a quien Google no aceptó
    app()->instance(EmisorPush::class, $this->emisor);
    PushService::reintentar(Notificacion::sole());
    expect(Notificacion::sole())->estado->toBe('enviada')->total_aceptados->toBe(1);
});

// ── Correcciones de la revisión (2026-11-27) ─────────────────────────────────

test('si Firebase no se puede preparar (credencial faltante), queda fallida con el motivo y no "enviando"', function () {
    nnEstudiante();
    app()->bind(EmisorPush::class, fn() => throw new RuntimeException('Falta la credencial de Firebase'));

    $n = PushService::crear(['tipo' => 'dirigida', 'titulo' => 'Hola', 'detalle' => 'x', 'audiencia' => ['tipo' => 'todos']])->refresh();

    expect($n->estado)->toBe('fallida')->and($n->error)->toContain('credencial');
});

test('sin celulares a los que enviar no se llama a Firebase', function () {
    $sinApp = nnEstudiante(false);
    app()->bind(EmisorPush::class, fn() => throw new RuntimeException('No debía prepararse'));

    $n = PushService::crear(['tipo' => 'nota', 'titulo' => 'Nota publicada', 'cuerpo' => 'x'], [$sinApp->id])->refresh();

    expect($n->estado)->toBe('enviada')->and($n->total_intentados)->toBe(0)
        ->and(PushService::sinLeer($sinApp->id))->toBe(1);   // la verá en su bandeja si instala la app
});

test('las que quedaron a medias pasan a fallidas y se pueden reintentar', function () {
    nnEstudiante();
    $enviando = Notificacion::create(['tipo' => 'dirigida', 'titulo' => 'A', 'cuerpo' => 'x', 'estado' => 'enviando']);
    $enCola   = Notificacion::create(['tipo' => 'dirigida', 'titulo' => 'B', 'cuerpo' => 'x', 'estado' => 'pendiente']);
    $reciente = Notificacion::create(['tipo' => 'dirigida', 'titulo' => 'C', 'cuerpo' => 'x', 'estado' => 'enviando']);
    Notificacion::whereKey($enviando->id)->update(['updated_at' => now()->subMinutes(11)]);
    Notificacion::whereKey($enCola->id)->update(['updated_at' => now()->subMinutes(31)]);

    Artisan::call('notificaciones:programadas');

    expect($enviando->refresh()->estado)->toBe('fallida')
        ->and($enviando->error)->toContain('interrumpió')
        ->and($enCola->refresh()->estado)->toBe('fallida')
        ->and($reciente->refresh()->estado)->toBe('enviando')
        ->and(PushService::reintentar($enviando))->toBeTrue();
});

test('el trabajo de la cola dura 60 segundos y si se corta la deja fallida', function () {
    $n = Notificacion::create(['tipo' => 'dirigida', 'titulo' => 'A', 'cuerpo' => 'x', 'estado' => 'enviando']);
    $job = new \App\Jobs\EnviarNotificacionPushJob($n->id);

    expect($job->timeout)->toBeLessThan((int) config('queue.connections.database.retry_after'));
    $job->failed(new RuntimeException('Tiempo agotado'));
    expect($n->refresh())->estado->toBe('fallida')->error->toContain('Tiempo agotado');
});

test('leídas y tocadas: suman una sola vez aunque la app avise repetido', function () {
    $u = nnEstudiante();
    $n = PushService::crear(['tipo' => 'dirigida', 'titulo' => 'A', 'cuerpo' => 'x'], [$u->id]);

    PushService::marcarLeida($u, $n->id);
    PushService::marcarLeida($u, $n->id);
    PushService::marcarTocada($u, $n->id);
    PushService::marcarTocada($u, $n->id);
    PushService::leerTodas($u);

    expect($n->refresh())->total_leidos->toBe(1)->total_tocados->toBe(1);
});

test('imagen: la foto girada del celular se endereza y una gigante se rechaza sin abrirla', function () {
    // JPG apaisado de 1600×800 marcado con giro 6 (el celular la tomó vertical): debe quedar vertical antes de recortar
    $tmp = tempnam(sys_get_temp_dir(), 'img') . '.jpg';
    $img = imagecreatetruecolor(1600, 800);
    imagejpeg($img, $tmp);
    imagedestroy($img);
    $jpg = file_get_contents($tmp);
    // Segmento APP1 Exif mínimo con Orientation = 6
    $tiff = "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00" . "\x00\x00\x00\x00";
    $app1 = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\x00\x00" . $tiff;
    file_put_contents($tmp, substr($jpg, 0, 2) . $app1 . substr($jpg, 2));

    $ruta = \App\Support\ImagenNovedad::guardar(new UploadedFile($tmp, 'foto.jpg', 'image/jpeg', null, true));
    [$ancho, $alto] = getimagesizefromstring(Storage::disk('public')->get($ruta));
    // Enderezada queda 800×1600: el recorte 2:1 toma el ancho (800) → 800×400
    expect([$ancho, $alto])->toBe([800, 400]);

    $grande = UploadedFile::fake()->image('enorme.jpg', 6500, 3000);
    expect(fn() => \App\Support\ImagenNovedad::guardar($grande))->toThrow(RuntimeException::class, 'demasiado grande');
});

test('pantalla: un archivo que no es imagen se descarta apenas se sube', function () {
    Livewire::actingAs(nnAdmin())->test(NotificacionesPush::class)
        ->set('imagen', UploadedFile::fake()->create('documento.pdf', 100, 'application/pdf'))
        ->assertSet('imagen', null)
        ->assertHasErrors('imagen');
});

test('pantalla: el historial muestra por defecto lo enviado a mano; lo automático con el filtro', function () {
    $u = nnEstudiante();
    PushService::crear(['tipo' => 'dirigida', 'titulo' => 'Manual', 'cuerpo' => 'x', 'audiencia' => ['tipo' => 'todos']]);
    PushService::crear(['tipo' => 'nota', 'titulo' => 'Nota publicada', 'cuerpo' => 'x'], [$u->id]);

    $lw = Livewire::actingAs(nnAdmin())->test(NotificacionesPush::class)->set('pestana', 'historial');
    expect($lw->instance()->historial->pluck('titulo')->all())->toBe(['Manual']);

    $lw->set('filtroTipo', 'todos');
    expect($lw->instance()->historial->pluck('titulo')->all())->toBe(['Nota publicada', 'Manual']);
});
