<?php

/*
 * 1. Perfiles: deciden los permisos. Super Admin no es estudiante ni docente; el Administrador
 *    (o cualquier administrativo con docencia) aparece en Docentes; el Administrador aparece en
 *    Estudiantes solo si se matriculó. Sin ficha → lápiz desactivado con el motivo.
 * 2. Correo de primera matrícula: no anuncia "contraseña = cédula" al personal que se matricula.
 * 3. Actas de validación: 3 tipos, PDF ≤ 5 MB, privadas, subir/reemplazar/eliminar con auditoría
 *    y sin archivos sueltos; pantallas protegidas con gestionar_matriculas; el documento antiguo
 *    se borra del servidor y de la tabla; la ficha PDF las muestra solo si es de validación.
 */

use App\Mail\MatriculaConfirmada;
use App\Models\AuditoriaGeneral;
use App\Models\Carrera;
use App\Models\Convalidacion;
use App\Models\ConvalidacionDocumento;
use App\Models\Matricula;
use App\Models\Periodo;
use App\Models\User;
use App\Services\ActaValidacionService;
use App\Services\FichaPdfService;
use App\Support\PerfilUsuario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function rolPerfil(string $nombre, array $permisos): void
{
    foreach ($permisos as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => $nombre, 'guard_name' => 'web'])->syncPermissions($permisos);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function personaPerfil(string $rol, array $datos = []): User
{
    $u = User::factory()->create($datos + ['is_active' => true, 'cedula' => (string) fake()->unique()->numerify('09########')]);
    $u->assignRole($rol);
    return $u->fresh();
}

function carreraActas(): Carrera
{
    return Carrera::create(['name' => 'Producción Agropecuaria', 'code' => 'ACT-' . uniqid(), 'costo_credito' => 100,
        'costo_carrera' => 2800, 'costo_convalidacion' => 2200, 'duracion_semestres' => 4,
        'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true]);
}

function periodoActas(): Periodo
{
    return Periodo::create(['code' => 'P-ACT-' . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20']);
}

function matriculaPerfil(User $u): Matricula
{
    return Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Nueva', 'estado' => 'Habilitada',
        'periodo_id' => periodoActas()->id, 'carrera_id' => carreraActas()->id, 'user_id' => $u->id]);
}

function validacionDe(User $u): Convalidacion
{
    return Convalidacion::create(['user_id' => $u->id, 'carrera_id' => carreraActas()->id, 'periodo_id' => periodoActas()->id,
        'registrado_por' => $u->id, 'estado' => 'Confirmada']);
}

function pdfActa(string $nombre = 'acta.pdf', int $kb = 100): UploadedFile
{
    return UploadedFile::fake()->create($nombre, $kb, 'application/pdf');
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    $todos = ['acceso_administrativo', 'acceso_docencia', 'acceso_estudiantil', 'gestionar_matriculas', 'gestionar_estudiantes', 'gestionar_docentes', 'editar_usuarios', 'asignar_roles'];
    rolPerfil('Super Admin', $todos);
    rolPerfil('Administrador', $todos);
    rolPerfil('Vicerrectora', ['acceso_administrativo', 'acceso_docencia']);
    rolPerfil('Coordinador General', ['acceso_administrativo']);
    rolPerfil('Docente', ['acceso_docencia']);
    rolPerfil('Estudiante', ['acceso_estudiantil']);
    rolPerfil('Secretaria', ['acceso_administrativo', 'gestionar_matriculas', 'gestionar_estudiantes']);
    rolPerfil('Procuraduria', ['acceso_administrativo']);
});

// ── 1. Perfiles ──────────────────────────────────────────────────────────────

test('docentes: el Administrador y los administrativos con docencia sí; Super Admin y administrativos sin docencia no', function () {
    $admin  = personaPerfil('Administrador');
    $super  = personaPerfil('Super Admin');
    $vice   = personaPerfil('Vicerrectora');
    $coord  = personaPerfil('Coordinador General');
    $docente = personaPerfil('Docente');

    $ids = PerfilUsuario::docentes()->pluck('id');
    expect($ids)->toContain($admin->id)->toContain($vice->id)->toContain($docente->id)
        ->not->toContain($super->id)->not->toContain($coord->id)
        ->and(PerfilUsuario::esDocente($admin))->toBeTrue()
        ->and(PerfilUsuario::esDocente($super))->toBeFalse();
});

test('estudiantes: el Administrador aparece solo cuando se matricula; Super Admin nunca', function () {
    $admin = personaPerfil('Administrador');
    $super = personaPerfil('Super Admin');
    $est   = personaPerfil('Estudiante');

    expect(PerfilUsuario::estudiantes()->pluck('id'))->toContain($est->id)->not->toContain($admin->id)->not->toContain($super->id)
        ->and(PerfilUsuario::esEstudiante($admin))->toBeFalse()
        ->and(PerfilUsuario::tipoFicha($admin))->toBe('docente');

    matriculaPerfil($admin);
    matriculaPerfil($super);
    expect(PerfilUsuario::estudiantes()->pluck('id'))->toContain($admin->id)->not->toContain($super->id)
        ->and(PerfilUsuario::esEstudiante($admin))->toBeTrue();
});

test('usuarios: con ficha hay atajo; sin ficha o sin permiso, el lápiz explica por qué', function () {
    $this->actingAs(personaPerfil('Administrador'));
    $coord = personaPerfil('Coordinador General');
    $admin = personaPerfil('Administrador');

    expect(PerfilUsuario::rutaFicha($admin))->toContain('/docentes/')
        ->and(PerfilUsuario::motivoSinFicha($admin))->toBeNull()
        ->and(PerfilUsuario::motivoSinFicha($coord))->toContain('no tiene ficha de datos personales');

    // Quien no gestiona docentes no tiene atajo, aunque la persona sí tenga ficha
    expect(PerfilUsuario::motivoSinFicha(personaPerfil('Docente'), personaPerfil('Procuraduria')))->toContain('No tienes permiso');
});

// ── 2. Correo ────────────────────────────────────────────────────────────────

test('correo de primera matrícula: credenciales con la cédula al estudiante, no al personal que se matricula', function () {
    $est   = personaPerfil('Estudiante');
    $admin = personaPerfil('Administrador');
    $mEst  = matriculaPerfil($est);
    $mAdm  = matriculaPerfil($admin);

    expect(MatriculaConfirmada::credencialesNuevas($mEst))->toBeTrue()
        ->and(MatriculaConfirmada::credencialesNuevas($mAdm))->toBeFalse();

    $html = (new MatriculaConfirmada($mAdm->fresh(), true))->render();
    expect($html)->toContain('contraseña de siempre')->not->toContain('Contraseña inicial');

    expect((new MatriculaConfirmada($mEst->fresh(), true))->render())->toContain('Contraseña inicial');
});

// ── 3. Actas ─────────────────────────────────────────────────────────────────

test('subir, reemplazar y eliminar un acta: el archivo anterior se borra y todo queda en auditoría', function () {
    $this->actingAs(personaPerfil('Secretaria'));
    $v = validacionDe(personaPerfil('Estudiante'));

    $doc = ActaValidacionService::subir($v, 'acta_evaluacion', pdfActa('evaluacion-v1.pdf'));
    $primero = $doc->archivo_path;
    Storage::disk('local')->assertExists($primero);

    $doc = ActaValidacionService::subir($v, 'acta_evaluacion', pdfActa('evaluacion-v2.pdf'));
    Storage::disk('local')->assertMissing($primero);
    Storage::disk('local')->assertExists($doc->archivo_path);
    expect($v->documentos()->count())->toBe(1)->and($doc->nombre_original)->toBe('evaluacion-v2.pdf');

    ActaValidacionService::eliminar($v, 'acta_evaluacion');
    Storage::disk('local')->assertMissing($doc->archivo_path);
    expect($v->documentos()->count())->toBe(0);

    $acciones = AuditoriaGeneral::where('auditable_type', Convalidacion::class)->where('auditable_id', $v->id)
        ->orderBy('id')->get()->map(fn($a) => $a->valores_despues['accion'])->all();
    expect($acciones)->toBe(['Subió un acta de validación', 'Reemplazó un acta de validación', 'Eliminó un acta de validación']);
});

test('solo PDF de hasta 5 MB y solo los 3 tipos de acta', function () {
    $v = validacionDe(personaPerfil('Estudiante'));

    expect(fn() => ActaValidacionService::subir($v, 'acta_evaluacion', UploadedFile::fake()->create('foto.jpg', 100, 'image/jpeg')))
        ->toThrow(DomainException::class, 'PDF')
        ->and(fn() => ActaValidacionService::subir($v, 'acta_evaluacion', pdfActa('grande.pdf', 6000)))
        ->toThrow(DomainException::class, '5 MB')
        ->and(fn() => ActaValidacionService::subir($v, 'otro_documento', pdfActa()))
        ->toThrow(DomainException::class, 'no válido');

    expect(Storage::disk('local')->allFiles())->toBe([]); // nada quedó suelto
});

test('ver un acta: con gestionar matrículas o estudiantes; sin permiso no', function () {
    $v   = validacionDe(personaPerfil('Estudiante'));
    $doc = ActaValidacionService::subir($v, 'acta_cualitativa', pdfActa());
    $url = route('administracion.administrativa.convalidaciones.acta', $doc);

    // Sin permiso: el sistema redirige con el aviso de acceso denegado (no entrega el PDF)
    $this->actingAs(personaPerfil("Procuraduria"))->get($url)->assertRedirect();
    expect(session("swal")["text"])->toContain("No tienes permiso para ver las actas");
    $this->actingAs(personaPerfil('Secretaria'))->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

test('las pantallas de validación exigen gestionar matrículas', function () {
    $est = personaPerfil('Estudiante');

    $this->actingAs(personaPerfil('Procuraduria'))
        ->get(route('administracion.administrativa.convalidacion.conocimiento', $est->id))->assertRedirect();
    $this->actingAs(personaPerfil('Procuraduria'))
        ->get(route('administracion.administrativa.convalidaciones.index'))->assertRedirect();
});

test('al anular la validación sus actas y archivos se van con ella', function () {
    $v = validacionDe(personaPerfil('Estudiante'));
    $doc = ActaValidacionService::subir($v, 'acta_consolidacion', pdfActa());

    DB::transaction(fn() => ActaValidacionService::eliminarTodas($v));

    expect($v->documentos()->count())->toBe(0);
    Storage::disk('local')->assertMissing($doc->archivo_path);
});

test('migración: el documento antiguo se borra del servidor y su ruta queda vacía', function () {
    $v = validacionDe(personaPerfil('Estudiante'));
    Storage::disk('public')->put('convalidaciones/viejo.pdf', 'pdf');
    $v->update(['documento_path' => 'convalidaciones/viejo.pdf']);

    (require database_path('migrations/2026_11_18_000002_eliminar_documento_antiguo_de_convalidaciones.php'))->up();

    Storage::disk('public')->assertMissing('convalidaciones/viejo.pdf');
    expect($v->fresh()->documento_path)->toBeNull();
});

test('ficha PDF: las actas aparecen solo si el estudiante es de validación', function () {
    $this->actingAs(personaPerfil('Secretaria'));
    $regular = personaPerfil('Estudiante');
    $deValidacion = personaPerfil('Estudiante');
    $v = validacionDe($deValidacion);
    ActaValidacionService::subir($v, 'acta_evaluacion', pdfActa());

    $bloque = fn(User $u) => collect(FichaPdfService::estudiante($u->fresh())['bloques'])->firstWhere('titulo', 'Actas de validación de conocimientos');

    expect($bloque($regular))->toBeNull();
    $filas = $bloque($deValidacion)['filas'];
    expect($filas)->toHaveCount(3)
        ->and($filas[0][2])->toBe('Subida')
        ->and($filas[1][2])->toBe('Pendiente');
});

test('pantalla de validación: al elegir el PDF en el historial se sube, y se puede eliminar', function () {
    $this->actingAs(personaPerfil('Secretaria'));
    $est = personaPerfil('Estudiante');
    $v   = validacionDe($est);

    $w = \Livewire\Livewire::test(\App\Livewire\Administration\ConvalidacionConocimiento::class, ['userId' => $est->id])
        ->set("archivosActa.{$v->id}.acta_evaluacion", pdfActa('evaluacion.pdf'))
        ->assertHasNoErrors();
    expect($v->documentos()->where('tipo', 'acta_evaluacion')->value('nombre_original'))->toBe('evaluacion.pdf');

    // Una validación de otro estudiante no se toca desde esta pantalla
    $otra = validacionDe(personaPerfil('Estudiante'));
    $w->set("archivosActa.{$otra->id}.acta_evaluacion", pdfActa());
    expect($otra->documentos()->count())->toBe(0);

    $w->call('eliminarActa', $v->id, 'acta_evaluacion');
    expect($v->documentos()->count())->toBe(0);
});

// ── Protección de cuentas y ajustes de la revisión ───────────────────────────

test('la cuenta del Administrador solo la modifica un Administrador o un Super Admin', function () {
    rolPerfil('SecretariaCuentas', ['acceso_administrativo', 'gestionar_docentes', 'editar_usuarios', 'reenviar_credenciales']);
    $admin      = personaPerfil('Administrador');
    $secretaria = personaPerfil('SecretariaCuentas');
    $otroAdmin  = personaPerfil('Administrador');

    expect(PerfilUsuario::motivoNoPuedeModificar($admin, 'desactivar', $secretaria))->toContain('Solo un Administrador o un Super Admin')
        ->and(PerfilUsuario::motivoNoPuedeModificar($admin, 'desactivar', $otroAdmin))->toBeNull()
        // Un docente cualquiera sí lo gestiona secretaría
        ->and(PerfilUsuario::motivoNoPuedeModificar(personaPerfil('Docente'), 'desactivar', $secretaria))->toBeNull();

    // Reenviar credenciales al Administrador (restablece su contraseña): no desde secretaría
    $this->actingAs($secretaria);
    expect(\App\Services\CredencialesService::motivoNoReenvioAcceso($admin->load('roles')))->toContain('restablecer la contraseña de');
});

test('desde Docentes, quien tiene acceso administrativo solo lo activa o desactiva quien puede editar usuarios', function () {
    rolPerfil('SecretariaDocentes', ['acceso_administrativo', 'gestionar_docentes']);
    $this->actingAs(personaPerfil('SecretariaDocentes'));
    $vice    = personaPerfil('Vicerrectora');
    $admin   = personaPerfil('Administrador');
    $docente = personaPerfil('Docente');

    $lista = \Livewire\Livewire::test(\App\Livewire\Administration\DocenteAdministration::class);
    $lista->call('toggleStatus', $vice->id);
    $lista->call('toggleStatus', $admin->id);
    $lista->call('toggleStatus', $docente->id);

    expect($vice->fresh()->is_active)->toBeTrue()
        ->and($admin->fresh()->is_active)->toBeTrue()
        ->and($docente->fresh()->is_active)->toBeFalse();
});

test('ficha de docente del Administrador editada por secretaría: datos personales sí, correo y contraseña no', function () {
    rolPerfil('SecretariaCuentas', ['acceso_administrativo', 'gestionar_docentes', 'editar_usuarios']);
    $this->actingAs(personaPerfil('SecretariaCuentas'));
    $admin = personaPerfil('Administrador', ['phone' => '0990000000', 'first_name' => 'Smith', 'last_name' => 'Aviles']);
    $correo = $admin->email;
    $clave  = $admin->password;

    \Livewire\Livewire::test(\App\Livewire\Administration\Docentes\EditarDocente::class, ['docente' => $admin])
        ->set('email', 'otro@correo.com')
        ->set('password', 'NuevaClave123')->set('password_confirmation', 'NuevaClave123')
        ->set('phone', '0991111111')
        ->call('guardar');

    $admin->refresh();
    expect($admin->email)->toBe($correo)
        ->and($admin->password)->toBe($clave)
        ->and($admin->phone)->toBe('0991111111');
});

test('lápiz sin ficha: menciona Editar cuenta solo a quien ve ese botón', function () {
    $coord = personaPerfil('Coordinador General');

    expect(PerfilUsuario::motivoSinFicha($coord, personaPerfil('Procuraduria')))->not->toContain('Editar cuenta')
        ->and(PerfilUsuario::atajoFicha($coord, personaPerfil('Administrador'))['motivo'])->toContain('Editar cuenta')
        ->and(PerfilUsuario::atajoFicha(personaPerfil('Docente'), personaPerfil('Administrador'))['ruta'])->toContain('/docentes/');
});

test('auditoría: el filtro incluye validación de conocimientos y saldo a favor', function () {
    expect(\App\Livewire\Administration\AuditoriaAdmin::MODELOS)
        ->toHaveKey(Convalidacion::class)->toHaveKey(\App\Models\SaldoAFavor::class);
});

test('historial de la ficha del estudiante: incluye los movimientos de sus actas', function () {
    $this->actingAs(personaPerfil('Secretaria'));
    $est = personaPerfil('Estudiante');
    ActaValidacionService::subir(validacionDe($est), 'acta_evaluacion', pdfActa());

    $ficha = new \App\Livewire\Administration\Estudiantes\FichaEstudiante();
    $ficha->user = $est;
    $historial = (new ReflectionMethod($ficha, 'historial'))->invoke($ficha);

    expect($historial->where('auditable_type', Convalidacion::class)->first()?->valores_despues['accion'])->toBe('Subió un acta de validación');
});

test('matriculación: el Super Admin no aparece ni se puede matricular', function () {
    $super = personaPerfil('Super Admin', ['estado_academico' => 'Activo']);
    $admin = personaPerfil('Administrador', ['estado_academico' => 'Activo']);

    $ids = (new \App\Livewire\Administration\Matriculacion())->estudiantes()->pluck('id');
    expect($ids)->toContain($admin->id)->not->toContain($super->id);
});

test('correo del personal con la plataforma virtual activa: portal con su contraseña, plataforma con la explicación de la cédula', function () {
    $_SERVER['MOODLE_MODE'] = $_ENV['MOODLE_MODE'] = '1';
    foreach (['moodle.activo' => '1', 'moodle.url' => 'https://aula.ejemplo.edu.ec'] as $clave => $valor) {
        \App\Models\Setting::updateOrCreate(['key' => $clave], ['group' => 'moodle', 'value' => $valor, 'type' => 'string', 'label' => $clave]);
    }
    \App\Services\SettingService::flush();

    try {
        $admin = personaPerfil('Administrador');
        $html  = (new MatriculaConfirmada(matriculaPerfil($admin)->fresh(), true))->render();

        expect($html)->toContain('ingresa con tu cuenta y contraseña de siempre')
            ->toContain('https://aula.ejemplo.edu.ec')
            ->toContain('Si es tu primera vez en la plataforma, tu contraseña es tu número de cédula')
            ->toContain($admin->cedula)
            ->not->toContain('Contraseña inicial');
    } finally {
        unset($_SERVER['MOODLE_MODE'], $_ENV['MOODLE_MODE']);
        \App\Services\SettingService::flush();
    }
});

test('cuenta protegida: secretaría no cambia la cédula del Administrador desde su ficha', function () {
    rolPerfil('SecretariaCuentas', ['acceso_administrativo', 'gestionar_docentes', 'editar_usuarios']);
    $this->actingAs(personaPerfil('SecretariaCuentas'));
    $admin  = personaPerfil('Administrador', ['phone' => '0990000000', 'first_name' => 'Smith', 'last_name' => 'Aviles']);
    $cedula = $admin->cedula;

    \Livewire\Livewire::test(\App\Livewire\Administration\Docentes\EditarDocente::class, ['docente' => $admin])
        ->set('cedula', '0912345678')
        ->set('phone', '0992222222')
        ->call('guardar');

    $admin->refresh();
    expect($admin->cedula)->toBe($cedula)->and($admin->phone)->toBe('0992222222');
});

test('interruptor de estado: se vuelve a dibujar aunque el cambio se rechace', function () {
    rolPerfil('SecretariaDocentes', ['acceso_administrativo', 'gestionar_docentes']);
    $this->actingAs(personaPerfil('SecretariaDocentes'));
    $vice = personaPerfil('Vicerrectora');

    $lista = \Livewire\Livewire::test(\App\Livewire\Administration\DocenteAdministration::class)
        ->call('toggleStatus', $vice->id);

    expect($lista->get('versionEstado'))->toBe(1)->and($vice->fresh()->is_active)->toBeTrue();
    $lista->assertSeeHtml('wire:key="estado-' . $vice->id . '-1-1"');
});

// ── Validación: carrera fijada por admisión ──────────────────────────────────

function aspiranteDeValidacion(User $u, int $carreraId, string $estado = 'aprobado'): \App\Models\Aspirante
{
    $cohorte = DB::table('cohortes')->insertGetId(['nombre' => 'C ' . uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    return \App\Models\Aspirante::create(['user_id' => $u->id, 'cohorte_id' => $cohorte, 'carrera_id' => $carreraId,
        'estado' => $estado, 'tipo_proceso' => 'validacion_conocimientos']);
}

test('validación: viene de admisión → carrera seleccionada y bloqueada; aunque se fuerce otra, vuelve a la de admisión', function () {
    $this->actingAs(personaPerfil('Secretaria'));
    $est     = personaPerfil('Estudiante');
    $aviacion = carreraActas();
    $otra     = carreraActas();
    aspiranteDeValidacion($est, $aviacion->id);

    $w = \Livewire\Livewire::test(\App\Livewire\Administration\ConvalidacionConocimiento::class, ['userId' => $est->id]);
    expect($w->get('carreraId'))->toBe($aviacion->id);
    $w->assertSee('La carrera es la elegida en admisión');

    $w->set('carreraId', $otra->id)->assertHasErrors('carreraId');
    expect($w->get('carreraId'))->toBe($aviacion->id);
});

test('validación: sin admisión, ya matriculado o aspirante sin carrera → la carrera se elige libremente', function () {
    $this->actingAs(personaPerfil('Secretaria'));
    $libre = fn(User $u) => \Livewire\Livewire::test(\App\Livewire\Administration\ConvalidacionConocimiento::class, ['userId' => $u->id])
        ->get('carreraId');

    // Estudiante sin postulación
    expect($libre(personaPerfil('Estudiante')))->toBeNull();

    // Aspirante ya matriculado
    $matriculado = personaPerfil('Estudiante');
    aspiranteDeValidacion($matriculado, carreraActas()->id, 'matriculado');
    expect($libre($matriculado))->toBeNull();

    // Aspirante que ya tiene una matrícula regular
    $conMatricula = personaPerfil('Estudiante');
    aspiranteDeValidacion($conMatricula, carreraActas()->id);
    matriculaPerfil($conMatricula);
    expect($libre($conMatricula))->toBeNull();
});

test('validación: la carrera de admisión desactivada se muestra igual, con aviso', function () {
    $this->actingAs(personaPerfil('Secretaria'));
    $est = personaPerfil('Estudiante');
    $carrera = carreraActas();
    $carrera->update(['is_active' => false]);
    aspiranteDeValidacion($est, $carrera->id);

    \Livewire\Livewire::test(\App\Livewire\Administration\ConvalidacionConocimiento::class, ['userId' => $est->id])
        ->assertSet('carreraId', $carrera->id)
        ->assertSee($carrera->name)
        ->assertSee('Esta carrera está desactivada');
});
