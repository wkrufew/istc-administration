<?php

/*
 * Eficiencia de la API de la app móvil (fase 2): los mismos datos de siempre, pero con un número
 * de consultas que NO crece con la cantidad de registros (antes: una consulta por obligación,
 * por clase del horario o por materia de la malla).
 *
 * Cada prueba mide las consultas con pocos datos y con muchos: deben ser las mismas.
 */

use App\Models\AsignacionDocente;
use App\Models\Aviso;
use App\Models\AvisoLectura;
use App\Models\Calificacion;
use App\Models\Carrera;
use App\Models\DetalleMatricula;
use App\Models\Horario;
use App\Models\Materia;
use App\Models\Matricula;
use App\Models\NotaTitulacion;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Paralelo;
use App\Models\Periodo;
use App\Models\Semestre;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    foreach (['acceso_estudiantil', 'ver_obligaciones_financieras'] as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])->syncPermissions(['acceso_estudiantil', 'ver_obligaciones_financieras']);
    foreach (['Super Admin', 'Administrador'] as $r) Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
});

function efConsultas(callable $fn): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $fn();
    $n = count(DB::getQueryLog());
    DB::disableQueryLog();
    return $n;
}

function efEstudiante(): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    return $u;
}

/** Carrera con su período actual (carrera_periodo.is_current) y una malla de $materias materias. */
function efCarrera(int $semestres = 1, int $materiasPorSemestre = 2): array
{
    $c = Carrera::create([
        'name' => 'Desarrollo de Software', 'code' => 'DS-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => $semestres, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true,
    ]);
    $p = Periodo::create([
        'code' => 'P-EF-' . uniqid(), 'description' => '2026-I', 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20',
    ]);
    DB::table('carrera_periodo')->insert(['carrera_id' => $c->id, 'periodo_id' => $p->id, 'is_current' => true, 'is_active' => true]);

    $materias = collect();
    foreach (range(1, $semestres) as $n) {
        $s = Semestre::create(['name' => "Semestre {$n}", 'code' => 'S-' . uniqid(), 'order' => $n, 'creditos_minimos' => 0,
            'creditos_maximos' => 40, 'is_active' => true, 'carrera_id' => $c->id]);
        foreach (range(1, $materiasPorSemestre) as $i) {
            $materias->push(Materia::create(['name' => "Materia {$n}.{$i}", 'code' => 'M-' . uniqid(), 'semestre_id' => $s->id,
                'nota_minima_aprobacion' => 7, 'tipo' => 'Obligatoria', 'is_active' => true]));
        }
    }

    return [$c, $p, $materias, Paralelo::create(['name' => 'A', 'code' => 'PA-' . uniqid(), 'cupo_maximo' => 30, 'is_active' => true])];
}

function efMatricula(User $u, Carrera $c, Periodo $p): Matricula
{
    return Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Nueva', 'estado' => 'Habilitada',
        'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id]);
}

function efInscribir(User $u, Matricula $m, Materia $mat, Paralelo $par, ?string $estadoFinal = null, ?float $nota = null): DetalleMatricula
{
    $d = DetalleMatricula::create(['code' => 'D-' . uniqid(), 'matricula_id' => $m->id, 'materia_id' => $mat->id,
        'paralelo_id' => $par->id, 'user_id' => $u->id, 'tipo' => 'Normal', 'estado' => 'Inscrito']);
    if ($estadoFinal) {
        $docente = User::factory()->create();
        Calificacion::create(['detalle_matricula_id' => $d->id, 'docente_id' => $docente->id, 'nota_final' => $nota,
            'estado_final' => $estadoFinal, 'numero_intento' => 1]);
    }
    return $d;
}

function efObligaciones(User $u, Matricula $m, int $cuantas): void
{
    foreach (range(1, $cuantas) as $i) {
        $ob = ObligacionesFinanciera::create(['user_id' => $u->id, 'periodo_id' => $m->periodo_id, 'matricula_id' => $m->id,
            'tipo' => 'COLEGIATURA', 'monto_original' => 100, 'descuento' => 0, 'monto_final' => 100,
            'estado' => 'Parcial', 'fecha_vencimiento' => now()->addDays($i)]);
        Pago::create(['numero_comprobante' => 'A-' . uniqid(), 'obligacion_id' => $ob->id, 'monto' => 30, 'metodo_pago' => 'Efectivo',
            'estado' => Pago::ESTADO_APROBADO, 'numero_cuota' => 1, 'fecha_pago' => now()]);
        Pago::create(['numero_comprobante' => 'P-' . uniqid(), 'obligacion_id' => $ob->id, 'monto' => 20, 'metodo_pago' => 'Transferencia',
            'estado' => Pago::ESTADO_PENDIENTE, 'numero_cuota' => 2, 'fecha_pago' => now()]);
    }
}

// ── Obligaciones ──────────────────────────────────────────────────────────────

test('obligaciones: pagado y saldo correctos (solo aprobados) y consultas que no crecen', function () {
    [$c, $p] = efCarrera();
    $u = efEstudiante();
    $m = efMatricula($u, $c, $p);
    efObligaciones($u, $m, 2);
    Sanctum::actingAs($u);
    $this->getJson('/api/estudiante/obligaciones'); // calienta la caché de permisos

    $pocas = efConsultas(fn() => $this->getJson('/api/estudiante/obligaciones')->assertOk());
    efObligaciones($u, $m, 7);
    $muchas = efConsultas(function () {
        $r = $this->getJson('/api/estudiante/obligaciones')->assertOk()->assertJsonPath('meta.total', 9);
        expect($r->json('data.0.total_pagado'))->toEqual(30)   // el de $20 en revisión no cuenta
            ->and($r->json('data.0.saldo'))->toEqual(70)
            ->and($r->json('data.0.periodo.descripcion'))->toBe('2026-I');
    });

    expect($muchas)->toBe($pocas);
});

test('obligaciones: pendientes primero, luego parciales, vencidas y pagadas (sin FIELD de MySQL)', function () {
    [$c, $p] = efCarrera();
    $u = efEstudiante();
    $m = efMatricula($u, $c, $p);
    foreach (['Pagado', 'Vencido', 'Pendiente', 'Parcial'] as $i => $estado) {
        ObligacionesFinanciera::create(['user_id' => $u->id, 'periodo_id' => $p->id, 'matricula_id' => $m->id, 'tipo' => 'COLEGIATURA',
            'monto_original' => 10, 'descuento' => 0, 'monto_final' => 10, 'estado' => $estado, 'fecha_vencimiento' => now()->addDays($i)]);
    }
    Sanctum::actingAs($u);

    $estados = collect($this->getJson('/api/estudiante/obligaciones')->assertOk()->json('data'))->pluck('estado')->all();
    expect($estados)->toBe(['Pendiente', 'Parcial', 'Vencido', 'Pagado']);

    $this->getJson('/api/estudiante/obligaciones?periodo_id=abc')->assertUnprocessable();
});

test('historial: totales de la obligación sin consultas extra', function () {
    [$c, $p] = efCarrera();
    $u = efEstudiante();
    efObligaciones($u, efMatricula($u, $c, $p), 1);
    Sanctum::actingAs($u);

    $ob = ObligacionesFinanciera::first();
    $this->getJson("/api/estudiante/obligaciones/{$ob->id}/historial")->assertOk()
        ->assertJsonPath('data.obligacion.total_pagado', 30)
        ->assertJsonPath('data.obligacion.saldo', 70)
        ->assertJsonCount(2, 'data.pagos');
});

test('resumen: saldo de carrera = lo que falta de matrícula y colegiatura (fase 3, mismo cálculo del cuadre)', function () {
    [$c, $p] = efCarrera();
    $u = efEstudiante();
    efObligaciones($u, efMatricula($u, $c, $p), 3);
    Sanctum::actingAs($u);

    // Matrícula de la carrera (10% de 2800 = 280) + colegiatura (2800) − 3 × 30 pagados = 2990
    $this->getJson('/api/estudiante/obligaciones/resumen')->assertOk()
        ->assertJsonPath('data.saldo_carrera', 2990)
        ->assertJsonPath('data.total_pagado', 90)
        ->assertJsonPath('data.deuda_actual', 210);
});

// ── Horarios ──────────────────────────────────────────────────────────────────

test('horarios: el docente de cada clase con consultas que no crecen', function () {
    [$c, $p, $materias, $par] = efCarrera(1, 4);
    $u = efEstudiante();
    $m = efMatricula($u, $c, $p);
    $docentes = [];

    $agregar = function (Materia $mat) use ($u, $m, $p, $par, &$docentes) {
        efInscribir($u, $m, $mat, $par);
        $doc = User::factory()->create(['name' => 'Docente ' . $mat->name]);
        $a = AsignacionDocente::create(['docente_id' => $doc->id, 'materia_id' => $mat->id, 'periodo_id' => $p->id, 'paralelo_id' => $par->id]);
        foreach (['Lunes', 'Miércoles'] as $dia) {
            Horario::create(['dia_semana' => $dia, 'hora_inicio' => '08:00', 'hora_fin' => '10:00', 'materia_id' => $mat->id,
                'paralelo_id' => $par->id, 'periodo_id' => $p->id, 'asignacion_docente_id' => $a->id, 'aula' => 'A1']);
        }
        $docentes[$mat->name] = $doc->name;
    };

    $agregar($materias[0]);
    Sanctum::actingAs($u);
    $this->getJson("/api/estudiante/horarios/{$p->id}");

    $pocas = efConsultas(fn() => $this->getJson("/api/estudiante/horarios/{$p->id}")->assertOk());
    $agregar($materias[1]);
    $agregar($materias[2]);
    $agregar($materias[3]);
    $muchas = efConsultas(function () use ($p, $docentes) {
        $lunes = $this->getJson("/api/estudiante/horarios/{$p->id}")->assertOk()->json('data.horarios_por_dia.Lunes');
        expect($lunes)->toHaveCount(4);
        foreach ($lunes as $clase) expect($clase['docente'])->toBe($docentes[$clase['materia']]);
    });

    expect($muchas)->toBe($pocas);
});

// ── Acta ──────────────────────────────────────────────────────────────────────

test('acta: toma la inscripción más reciente de cada materia y no consulta materia por materia', function () {
    [$c, $p, $materias, $par] = efCarrera(3, 3);
    $u = efEstudiante();
    $m = efMatricula($u, $c, $p);

    // Primera materia: reprobó y luego aprobó (manda la más reciente)
    $viejo = efInscribir($u, $m, $materias[0], $par, 'Reprobado', 5);
    $viejo->forceFill(['created_at' => now()->subYear()])->save();
    efInscribir($u, $m, $materias[0], $par, 'Aprobado', 8);

    Sanctum::actingAs($u);
    $this->getJson('/api/estudiante/acta');

    $pocas = efConsultas(function () {
        $r = $this->getJson('/api/estudiante/acta')->assertOk();
        expect($r->json('data.semestres.0.materias.0.estado_final'))->toBe('Aprobado')
            ->and($r->json('data.semestres.0.materias.0.nota_final'))->toEqual(8)
            ->and($r->json('data.malla_completa'))->toBeFalse();
    });

    foreach ($materias->slice(1) as $mat) efInscribir($u, $m, $mat, $par, 'Aprobado', 9);
    $muchas = efConsultas(fn() => expect($this->getJson('/api/estudiante/acta')->assertOk()->json('data.malla_completa'))->toBeTrue());

    expect($muchas)->toBe($pocas);
});

test('malla completa: mismo resultado que antes', function () {
    [$c, $p, $materias, $par] = efCarrera(2, 2);
    $u = efEstudiante();
    $m = efMatricula($u, $c, $p);

    expect(NotaTitulacion::mallaCurricular_Completada($u->id, $c->id))->toBeFalse();

    foreach ($materias->slice(0, 3) as $mat) efInscribir($u, $m, $mat, $par, 'Aprobado', 8);
    efInscribir($u, $m, $materias[3], $par, 'Reprobado', 4);
    expect(NotaTitulacion::mallaCurricular_Completada($u->id, $c->id))->toBeFalse();

    // Basta con haberla aprobado alguna vez (aunque la última inscripción no tenga nota)
    efInscribir($u, $m, $materias[3], $par, 'Aprobado', 7);
    efInscribir($u, $m, $materias[3], $par);
    expect(NotaTitulacion::mallaCurricular_Completada($u->id, $c->id))->toBeTrue();

    // Otro estudiante no cuenta
    expect(NotaTitulacion::mallaCurricular_Completada(efEstudiante()->id, $c->id))->toBeFalse();
});

// ── Avisos ────────────────────────────────────────────────────────────────────

test('avisos: no leídos bien contados y "leer todos" en un solo registro, sin duplicar', function () {
    [$c, $p, $materias, $par] = efCarrera(1, 1);
    $u = efEstudiante();
    efInscribir($u, efMatricula($u, $c, $p), $materias[0], $par);
    $a = AsignacionDocente::create(['docente_id' => User::factory()->create()->id, 'materia_id' => $materias[0]->id,
        'periodo_id' => $p->id, 'paralelo_id' => $par->id]);
    foreach (range(1, 4) as $i) {
        Aviso::create(['asignacion_docente_id' => $a->id, 'titulo' => "Aviso {$i}", 'descripcion' => 'x', 'tipo' => 'tarea',
            'fecha_aviso' => now()->addDays($i)->toDateString()]);
    }
    Aviso::create(['asignacion_docente_id' => $a->id, 'titulo' => 'Viejo', 'descripcion' => 'x', 'tipo' => 'general',
        'fecha_aviso' => now()->subDays(3)->toDateString()]);
    Sanctum::actingAs($u);

    $this->postJson('/api/estudiante/avisos/' . Aviso::first()->id . '/leer')->assertOk();
    $this->getJson('/api/estudiante/avisos')->assertOk()
        ->assertJsonPath('data.total_no_leidos', 3)->assertJsonPath('data.total_pasados', 1);

    $this->postJson('/api/estudiante/avisos/leer-todos')->assertOk()->assertJsonPath('data.marcados', 4);
    $this->postJson('/api/estudiante/avisos/leer-todos')->assertOk();

    expect(AvisoLectura::where('user_id', $u->id)->count())->toBe(4);
    $this->getJson('/api/estudiante/avisos')->assertJsonPath('data.total_no_leidos', 0);
    $this->getJson('/api/estudiante/dashboard')->assertOk()->assertJsonPath('data.avisos_sin_leer', 0);
});

// ── Perfil ────────────────────────────────────────────────────────────────────

test('perfil: muestra la carrera de la última matrícula', function () {
    [$c1, $p1] = efCarrera();
    [$c2, $p2] = efCarrera();
    $u = efEstudiante();
    efMatricula($u, $c1, $p1);
    efMatricula($u, $c2, $p2);
    Sanctum::actingAs($u);

    $this->getJson('/api/estudiante/perfil')->assertOk()
        ->assertJsonPath('data.carrera.id', $c2->id)
        ->assertJsonPath('data.periodo_actual.descripcion', '2026-I');
});
