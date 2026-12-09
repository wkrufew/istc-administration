<?php

/*
 * Eliminar una validación de conocimientos registrada por error (/admin/convalidaciones):
 *  - se puede solo si nada se construyó encima: ni matrícula regular posterior, ni prácticas
 *    posteriores, ni saldo/pagos/saldo a favor. Las matrículas anteriores no bloquean;
 *  - el bloqueo dura lo que dure la causa (al anular la matrícula posterior, se puede);
 *  - exige el código ISTC-VAL y un motivo; borra todo lo que generó y deja auditoría que se
 *    ve en la ficha del estudiante; solo con gestionar_matriculas.
 */

use App\Livewire\Administration\ConvalidacionesIndex;
use App\Models\AuditoriaGeneral;
use App\Models\Calificacion;
use App\Models\Carrera;
use App\Models\Convalidacion;
use App\Models\ConvalidacionDetalle;
use App\Models\DetalleMatricula;
use App\Models\Materia;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Periodo;
use App\Models\PracticaPreprofesional;
use App\Models\Semestre;
use App\Models\User;
use App\Services\ActaValidacionService;
use App\Services\EliminarValidacionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    // En SQLite las columnas tipo y estado de matrículas no tienen "Validacion" ni "Completada"
    \Illuminate\Support\Facades\DB::statement('PRAGMA ignore_check_constraints = ON');
    Storage::fake('local');
    foreach (['gestionar_matriculas', 'acceso_administrativo'] as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Secretaria', 'guard_name' => 'web'])->syncPermissions(['gestionar_matriculas', 'acceso_administrativo']);
    Role::firstOrCreate(['name' => 'Procuraduria', 'guard_name' => 'web'])->syncPermissions(['acceso_administrativo']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(fn() => \Illuminate\Support\Facades\DB::statement('PRAGMA ignore_check_constraints = OFF'));

function evPersona(string $rol): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole($rol);
    return $u;
}

/** Carrera con un semestre de 3 materias y un período. */
function evEscenario(): array
{
    $c = Carrera::create(['name' => 'Agro', 'code' => 'EV-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'costo_convalidacion' => 2200, 'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true]);
    $s = Semestre::create(['name' => 'S1', 'code' => 'S-' . uniqid(), 'order' => 1, 'creditos_minimos' => 0, 'creditos_maximos' => 40,
        'is_active' => true, 'carrera_id' => $c->id]);
    $materias = collect(['Suelos', 'Riego', 'Cultivos'])->map(fn($n) => Materia::create(['name' => $n, 'code' => 'M-' . uniqid(),
        'semestre_id' => $s->id, 'nota_minima_aprobacion' => 7, 'tipo' => 'Obligatoria', 'is_active' => true]));
    $p = Periodo::create(['code' => 'P-EV-' . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20']);

    return [$c, $p, $materias];
}

function evMatricula(User $u, Carrera $c, Periodo $p, string $tipo = 'Nueva'): Matricula
{
    return Matricula::create(['fecha_matricula' => now(), 'code' => ($tipo === 'Validacion' ? 'ISTC-VAL-' : 'ISTC-') . uniqid(),
        'tipo' => $tipo, 'estado' => $tipo === 'Validacion' ? 'Completada' : 'Habilitada',
        'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id]);
}

/** Lo mismo que genera el wizard al confirmar: validación, matrícula interna, detalles, notas. */
function evValidacion(User $u, Carrera $c, Periodo $p, $materias): Convalidacion
{
    $m = evMatricula($u, $c, $p, 'Validacion');
    $v = Convalidacion::create(['user_id' => $u->id, 'carrera_id' => $c->id, 'periodo_id' => $p->id, 'registrado_por' => $u->id,
        'estado' => 'Confirmada', 'matricula_id' => $m->id]);

    foreach ($materias as $mat) {
        // En producción paralelo_id queda vacío; en SQLite la columna no admite null
        $d = DetalleMatricula::create(['code' => $m->code . '-' . $mat->code, 'tipo' => 'Validacion', 'estado' => 'Finalizado',
            'costo_materia' => 0, 'es_repeticion' => false, 'matricula_id' => $m->id, 'materia_id' => $mat->id, 'user_id' => $u->id,
            'paralelo_id' => \App\Models\Paralelo::firstOrCreate(['code' => 'PA-EV'], ['name' => 'A', 'cupo_maximo' => 30, 'is_active' => true])->id]);
        Calificacion::create(['nota_final' => 8.5, 'estado_final' => 'Aprobado', 'detalle_matricula_id' => $d->id, 'docente_id' => $u->id,
            'es_borrador' => false, 'es_arrastre' => false, 'numero_intento' => 1]);
        ConvalidacionDetalle::create(['convalidacion_id' => $v->id, 'materia_id' => $mat->id, 'nota' => 8.5, 'estado' => 'Aprobado',
            'detalle_matricula_id' => $d->id]);
    }

    return $v->fresh();
}

test('sin nada encima: se elimina todo lo que generó, con auditoría visible en la ficha', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria'); // cualquier usuario sirve de estudiante
    $this->actingAs(evPersona('Secretaria'));
    $v = evValidacion($est, $c, $p, $materias);
    $acta = ActaValidacionService::subir($v, 'acta_evaluacion', UploadedFile::fake()->create('a.pdf', 50, 'application/pdf'));
    $matriculaId = $v->matricula_id;

    expect(EliminarValidacionService::bloqueos($v))->toBe([]);

    EliminarValidacionService::eliminar($v, EliminarValidacionService::codigo($v), 'materias equivocadas');

    expect(Convalidacion::find($v->id))->toBeNull()
        ->and(ConvalidacionDetalle::where('convalidacion_id', $v->id)->count())->toBe(0)
        ->and(Matricula::withTrashed()->find($matriculaId))->toBeNull()
        ->and(DetalleMatricula::withTrashed()->where('matricula_id', $matriculaId)->count())->toBe(0)
        ->and(Calificacion::count())->toBe(0);
    Storage::disk('local')->assertMissing($acta->archivo_path);

    $audit = AuditoriaGeneral::where('auditable_type', Convalidacion::class)->where('evento', 'deleted')->latest('id')->first();
    expect($audit->valores_despues['motivo'])->toBe('materias equivocadas')
        ->and($audit->valores_antes['materias'])->toContain('Suelos 8.50 (Aprobado)')
        ->and($audit->valores_antes['actas'])->not->toBe('Ninguna');

    $ficha = new \App\Livewire\Administration\Estudiantes\FichaEstudiante();
    $ficha->user = $est;
    $historial = (new ReflectionMethod($ficha, 'historial'))->invoke($ficha);
    expect($historial->pluck('id'))->toContain($audit->id);
});

test('una matrícula regular posterior bloquea; al anularla, se puede eliminar', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria');
    $v = evValidacion($est, $c, $p, $materias);
    $posterior = evMatricula($est, $c, $p);

    $bloqueos = EliminarValidacionService::bloqueos($v);
    expect($bloqueos)->toHaveCount(1)->and($bloqueos[0])->toContain($posterior->code);
    expect(fn() => EliminarValidacionService::eliminar($v, EliminarValidacionService::codigo($v), 'error de registro'))
        ->toThrow(\DomainException::class);
    expect(Convalidacion::find($v->id))->not->toBeNull();

    $posterior->forceDelete(); // anulada desde Matriculación

    expect(EliminarValidacionService::bloqueos($v->fresh()))->toBe([]);
});

test('una matrícula regular anterior (cursó 1.º y luego validó) no bloquea', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria');
    evMatricula($est, $c, $p);
    $v = evValidacion($est, $c, $p, $materias);

    expect(EliminarValidacionService::bloqueos($v))->toBe([]);
});

test('una práctica registrada después bloquea; una anterior no', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria');
    $practica = fn() => PracticaPreprofesional::create(['user_id' => $est->id, 'carrera_id' => $c->id, 'empresa' => 'Finca',
        'tutor_empresa' => 'Ing. Pérez', 'cargo_estudiante' => 'Asistente', 'fecha_inicio' => '2026-02-01']);

    $this->travelTo(now()->subDays(10));
    $practica();
    $this->travelBack();
    $v = evValidacion($est, $c, $p, $materias);
    expect(EliminarValidacionService::bloqueos($v))->toBe([]);

    $this->travel(1)->minutes();
    $practica();
    expect(EliminarValidacionService::bloqueos($v))->toHaveCount(1)
        ->and(EliminarValidacionService::bloqueos($v)[0])->toContain('práctica preprofesional');
});

test('el saldo de validación vigente bloquea', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria');
    $v = evValidacion($est, $c, $p, $materias);
    ObligacionesFinanciera::create(['user_id' => $est->id, 'periodo_id' => $p->id, 'matricula_id' => $v->matricula_id, 'tipo' => 'COLEGIATURA',
        'monto_original' => 100, 'descuento' => 0, 'monto_final' => 100, 'estado' => 'Pendiente', 'fecha_vencimiento' => now()->addDays(10)]);

    expect(EliminarValidacionService::bloqueos($v))->toHaveCount(1)
        ->and(EliminarValidacionService::bloqueos($v)[0])->toContain('saldo de validación');
});

test('saldo revertido: sin pagos se borra con la validación; con pagos bloquea', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria');
    $this->actingAs(evPersona('Secretaria'));
    $obligacion = fn(Convalidacion $v) => ObligacionesFinanciera::create(['user_id' => $est->id, 'periodo_id' => $p->id,
        'matricula_id' => $v->matricula_id, 'tipo' => 'COLEGIATURA', 'monto_original' => 100, 'descuento' => 0, 'monto_final' => 100,
        'estado' => 'Invalidado', 'fecha_vencimiento' => now()->addDays(10)]);

    $sinPagos = evValidacion($est, $c, $p, $materias);
    $ob = $obligacion($sinPagos);
    expect(EliminarValidacionService::bloqueos($sinPagos))->toBe([]);
    EliminarValidacionService::eliminar($sinPagos, EliminarValidacionService::codigo($sinPagos), 'materias equivocadas');
    expect(ObligacionesFinanciera::find($ob->id))->toBeNull();

    $conPagos = evValidacion($est, $c, $p, $materias);
    \App\Models\Pago::create(['numero_comprobante' => 'EV-' . uniqid(), 'obligacion_id' => $obligacion($conPagos)->id, 'monto' => 30,
        'metodo_pago' => 'Efectivo', 'estado' => 'Rechazado', 'fecha_pago' => now()]);
    expect(EliminarValidacionService::bloqueos($conPagos))->toHaveCount(1)
        ->and(EliminarValidacionService::bloqueos($conPagos)[0])->toContain('pagos registrados');
});

test('el código se acepta sin importar mayúsculas; las actas de una validación eliminada siguen en la ficha', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria');
    $this->actingAs(evPersona('Secretaria'));
    $v = evValidacion($est, $c, $p, $materias);
    ActaValidacionService::subir($v, 'acta_evaluacion', UploadedFile::fake()->create('a.pdf', 50, 'application/pdf'));

    EliminarValidacionService::eliminar($v, ' ' . strtolower(EliminarValidacionService::codigo($v)) . ' ', 'materias equivocadas');
    expect(Convalidacion::find($v->id))->toBeNull();

    $ficha = new \App\Livewire\Administration\Estudiantes\FichaEstudiante();
    $ficha->user = $est;
    $acciones = (new ReflectionMethod($ficha, 'historial'))->invoke($ficha)->pluck('valores_despues.accion');
    expect($acciones)->toContain('Subió un acta de validación')->toContain('Eliminó la validación de conocimientos');
});

test('el código debe coincidir y el motivo es obligatorio', function () {
    [$c, $p, $materias] = evEscenario();
    $v = evValidacion(evPersona('Secretaria'), $c, $p, $materias);

    expect(fn() => EliminarValidacionService::eliminar($v, 'ISTC-VAL-OTRO', 'materias equivocadas'))->toThrow(\DomainException::class, 'no coincide');
    expect(fn() => EliminarValidacionService::eliminar($v, EliminarValidacionService::codigo($v), '  '))->toThrow(\DomainException::class, 'motivo');
    expect(Convalidacion::find($v->id))->not->toBeNull();
});

test('pantalla: con gestionar matrículas se elimina desde el modal; sin el permiso no', function () {
    [$c, $p, $materias] = evEscenario();
    $v = evValidacion(evPersona('Secretaria'), $c, $p, $materias);
    $codigo = EliminarValidacionService::codigo($v);

    $this->actingAs(evPersona('Secretaria'));
    Livewire::test(ConvalidacionesIndex::class)
        ->call('abrirEliminar', $v->id)
        ->assertSee('Nada depende de esta validación')
        ->assertSee($codigo)
        ->assertSee('Suelos')
        ->set('motivoEliminar', 'materias equivocadas')
        ->set('codigoEliminar', 'otro')
        ->call('confirmarEliminar')
        ->assertHasErrors('eliminar')
        ->set('codigoEliminar', $codigo)
        ->call('confirmarEliminar')
        ->assertHasNoErrors()
        ->assertSet('eliminarId', null);
    expect(Convalidacion::find($v->id))->toBeNull();

    $otra = evValidacion(evPersona('Secretaria'), $c, $p, $materias);
    $this->actingAs(evPersona('Procuraduria'));
    Livewire::test(ConvalidacionesIndex::class)
        ->set('eliminarId', $otra->id)
        ->set('motivoEliminar', 'materias equivocadas')
        ->set('codigoEliminar', EliminarValidacionService::codigo($otra))
        ->call('confirmarEliminar');
    expect(Convalidacion::find($otra->id))->not->toBeNull();
});

test('pantalla: si algo bloquea, el modal lo explica y no ofrece eliminar', function () {
    [$c, $p, $materias] = evEscenario();
    $est = evPersona('Secretaria');
    $v = evValidacion($est, $c, $p, $materias);
    $posterior = evMatricula($est, $c, $p);

    $this->actingAs(evPersona('Secretaria'));
    Livewire::test(ConvalidacionesIndex::class)
        ->call('abrirEliminar', $v->id)
        ->assertSee('No se puede eliminar todavía')
        ->assertSee($posterior->code)
        ->assertDontSee('Eliminar validación</span>', false);
});
