<?php

/*
 * Datos nuevos de la API de la app móvil (fase 3). Todo se agrega sin quitar ni renombrar campos:
 *  - la matrícula "actual" ignora las de validación, retiradas, canceladas y en borrador;
 *  - resumen: saldo de carrera con el cálculo del cuadre, saldo a favor y detalle de la carrera;
 *  - dashboard: saldo a favor; materias inscritas solo del período en curso;
 *  - perfil: matrícula actual y proceso de ingreso;
 *  - obligaciones: en revisión, si se puede pagar y de dónde salió cada pago;
 *  - notas de un período: la matrícula regular antes que la de validación.
 */

use App\Models\Carrera;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Periodo;
use App\Models\SaldoAFavor;
use App\Models\User;
use App\Services\PagoEstudianteService;
use App\Services\RepartoPagoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    foreach (['acceso_estudiantil', 'ver_obligaciones_financieras'] as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])->syncPermissions(['acceso_estudiantil', 'ver_obligaciones_financieras']);

    // En SQLite las columnas tipo y estado de matrículas no tienen "Validacion" ni "Retirada"
    // (se agregaron solo para MySQL): se desactiva esa revisión para poder simularlas
    DB::statement('PRAGMA ignore_check_constraints = ON');
});

afterEach(fn() => DB::statement('PRAGMA ignore_check_constraints = OFF'));

function adEstudiante(): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    return $u;
}

function adCarrera(): Carrera
{
    return Carrera::create([
        'name' => 'Agropecuaria', 'code' => 'AG-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true,
    ]);
}

function adPeriodo(Carrera $c, bool $actual = false): Periodo
{
    $p = Periodo::create([
        'code' => 'P-AD-' . uniqid(), 'description' => 'Período ' . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20',
    ]);
    DB::table('carrera_periodo')->insert(['carrera_id' => $c->id, 'periodo_id' => $p->id, 'is_current' => $actual, 'is_active' => true]);
    return $p;
}

function adMatricula(User $u, Carrera $c, Periodo $p, string $estado = 'Habilitada', string $tipo = 'Renovacion'): Matricula
{
    return Matricula::create([
        'fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => $tipo, 'estado' => $estado,
        'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id,
    ]);
}

function adObligacion(Matricula $m, string $tipo, float $monto, int $dias = 10): ObligacionesFinanciera
{
    return ObligacionesFinanciera::create([
        'user_id' => $m->user_id, 'periodo_id' => $m->periodo_id, 'matricula_id' => $m->id, 'tipo' => $tipo,
        'monto_original' => $monto, 'descuento' => 0, 'monto_final' => $monto, 'estado' => 'Pendiente',
        'fecha_vencimiento' => now()->addDays($dias),
    ]);
}

// ── Matrícula actual ──────────────────────────────────────────────────────────

test('la matrícula actual ignora validación, retiradas y canceladas; si solo hay esas, usa la última', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $regular = adMatricula($u, $c, adPeriodo($c));
    adMatricula($u, $c, adPeriodo($c), 'Habilitada', Matricula::TIPO_VALIDACION);
    adMatricula($u, adCarrera(), adPeriodo($c), 'Retirada');
    adMatricula($u, $c, adPeriodo($c), 'Cancelada');

    expect(Matricula::actualDelEstudiante($u->id)->id)->toBe($regular->id);

    $soloRetiro = adEstudiante();
    $retirada = adMatricula($soloRetiro, $c, adPeriodo($c), 'Retirada');
    expect(Matricula::actualDelEstudiante($soloRetiro->id)->id)->toBe($retirada->id);
});

test('perfil y dashboard muestran la carrera de la matrícula actual, no la de un retiro posterior', function () {
    $u = adEstudiante();
    $agro = adCarrera();
    $p = adPeriodo($agro, actual: true);
    adMatricula($u, $agro, $p);
    adMatricula($u, adCarrera(), adPeriodo($agro), 'Retirada'); // otra carrera, más reciente pero retirada
    Sanctum::actingAs($u);

    $this->getJson('/api/estudiante/perfil')->assertOk()
        ->assertJsonPath('data.carrera.id', $agro->id)
        ->assertJsonPath('data.matricula_actual.estado', 'Habilitada')
        ->assertJsonPath('data.proceso_ingreso.tipo', 'regular')
        ->assertJsonPath('data.proceso_ingreso.semestres_exonerados', 0);

    $this->getJson('/api/estudiante/dashboard')->assertOk()
        ->assertJsonPath('data.carrera.id', $agro->id)
        ->assertJsonPath('data.periodo_actual.id', $p->id);
});

test('notas de un período: con matrícula regular y de validación, se muestran las regulares', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $p = adPeriodo($c);
    $regular = adMatricula($u, $c, $p);
    adMatricula($u, $c, $p, 'Habilitada', Matricula::TIPO_VALIDACION); // creada después
    Sanctum::actingAs($u);

    $this->getJson("/api/estudiante/calificaciones/{$p->id}")->assertOk()
        ->assertJsonPath('data.matricula.id', $regular->id);
});

// ── Resumen financiero ────────────────────────────────────────────────────────

test('resumen: detalle de la carrera, saldo a favor y saldo de carrera con el mismo cálculo del cuadre', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $m = adMatricula($u, $c, adPeriodo($c, actual: true));
    $mat = adObligacion($m, 'MATRICULA', 280);
    adObligacion($m, 'COLEGIATURA', 700);
    adObligacion($m, 'ARRASTRE', 40); // cargo aparte: no cuenta en la carrera
    RepartoPagoService::registrarEnCaja($u->id, $mat->id, ['monto' => 280, 'metodo_pago' => 'Efectivo']);
    SaldoAFavor::create(['user_id' => $u->id, 'carrera_id' => $c->id, 'origen' => SaldoAFavor::ORIGEN_EXCEDENTE_PAGO,
        'monto' => 100, 'metodo_pago' => 'Efectivo', 'estado' => SaldoAFavor::ESTADO_VIGENTE]);
    Sanctum::actingAs($u);

    // Corresponde: matrícula 280 (10% de 2800) + colegiatura 2800 = 3080. Pagado 280. A favor 100.
    $r = $this->getJson('/api/estudiante/obligaciones/resumen')->assertOk()
        ->assertJsonPath('data.carrera.carrera', 'Agropecuaria')
        ->assertJsonPath('data.carrera.proceso', 'Regular')
        ->assertJsonPath('data.carrera.matricula.total', 280)
        ->assertJsonPath('data.carrera.matricula.pagado', 280)
        ->assertJsonPath('data.carrera.colegiatura.total', 2800)
        ->assertJsonPath('data.carrera.colegiatura.pendiente', 700)
        ->assertJsonPath('data.carrera.colegiatura.por_generar', 2100)
        ->assertJsonPath('data.saldo_a_favor', 100)
        ->assertJsonPath('data.saldo_carrera', 2700); // 700 + 2100 − 100

    // Los campos que ya usa la app siguen ahí
    expect($r->json('data'))->toHaveKeys(['periodo_actual_id', 'periodos', 'deuda_actual', 'total_pagado', 'saldo_carrera']);
    // Al estudiante no se le muestra el diagnóstico interno de secretaría
    expect($r->json('data.carrera'))->not->toHaveKey('estado')->not->toHaveKey('explicacion');
});

test('dashboard: saldo a favor y materias inscritas solo del período en curso', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $anterior = adMatricula($u, $c, adPeriodo($c));
    adPeriodo($c, actual: true); // período en curso sin matrícula todavía
    $semestre = \App\Models\Semestre::create(['name' => 'Semestre 1', 'code' => 'S-' . uniqid(), 'order' => 1, 'creditos_minimos' => 0,
        'creditos_maximos' => 40, 'is_active' => true, 'carrera_id' => $c->id]);
    $materia = \App\Models\Materia::create(['name' => 'Suelos', 'code' => 'M-' . uniqid(), 'semestre_id' => $semestre->id,
        'nota_minima_aprobacion' => 7, 'tipo' => 'Obligatoria', 'is_active' => true]);
    $paralelo = \App\Models\Paralelo::create(['name' => 'A', 'code' => 'PA-' . uniqid(), 'cupo_maximo' => 30, 'is_active' => true]);
    \App\Models\DetalleMatricula::create(['code' => 'D-' . uniqid(), 'matricula_id' => $anterior->id, 'materia_id' => $materia->id,
        'paralelo_id' => $paralelo->id, 'user_id' => $u->id, 'tipo' => 'Normal', 'estado' => 'Inscrito']);
    SaldoAFavor::create(['user_id' => $u->id, 'carrera_id' => $c->id, 'origen' => SaldoAFavor::ORIGEN_RETIRO,
        'monto' => 150, 'metodo_pago' => 'Efectivo', 'estado' => SaldoAFavor::ESTADO_VIGENTE]);
    Sanctum::actingAs($u);

    $this->getJson('/api/estudiante/dashboard')->assertOk()
        ->assertJsonPath('data.saldo_a_favor', 150)
        ->assertJsonPath('data.materias_inscritas', 0); // la materia es del semestre anterior
});

// ── Obligaciones e historial ──────────────────────────────────────────────────

test('obligaciones: lo que está en revisión y si se puede pagar', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $m = adMatricula($u, $c, adPeriodo($c, actual: true), 'Pendiente_Pago');
    $mat   = adObligacion($m, 'MATRICULA', 80);
    $cuota = adObligacion($m, 'COLEGIATURA', 100);
    $otra  = adObligacion($m, 'COLEGIATURA', 100, 40);
    $insc  = adObligacion($m, 'INSCRIPCION', 20);
    PagoEstudianteService::registrar($u, $cuota->id, ['monto' => 60, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));
    PagoEstudianteService::registrar($u, $otra->id, ['monto' => 100, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));
    Sanctum::actingAs($u);

    $lista = collect($this->getJson('/api/estudiante/obligaciones')->assertOk()->json('data'))->keyBy('id');
    expect($lista[$cuota->id]['en_revision'])->toEqual(60)
        ->and($lista[$cuota->id]['puede_pagar'])->toBeTrue()
        ->and($lista[$otra->id]['puede_pagar'])->toBeFalse()    // lo que está en revisión ya la cubre
        ->and($lista[$insc->id]['puede_pagar'])->toBeFalse();   // su matrícula sigue abierta: se cubre con ella

    // Pagar o ver el reparto de esa inscripción directamente: se rechaza con el motivo
    $this->getJson("/api/estudiante/obligaciones/{$insc->id}/reparto")->assertStatus(422)
        ->assertJsonPath('message', PagoEstudianteService::MENSAJE_INSCRIPCION);
    $this->postJson("/api/estudiante/obligaciones/{$insc->id}/pagar", [
        'monto' => 20, 'metodo_pago' => 'Transferencia', 'comprobante' => UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'),
    ])->assertStatus(422);

    // Con la matrícula pagada, la inscripción que quedó pendiente sí se puede pagar sola
    RepartoPagoService::registrarEnCaja($u->id, $mat->id, ['monto' => 80, 'metodo_pago' => 'Efectivo']);
    $lista = collect($this->getJson('/api/estudiante/obligaciones')->json('data'))->keyBy('id');
    expect($lista[$insc->id]['puede_pagar'])->toBeTrue();
});

test('historial: de dónde salió cada pago (reparto de un comprobante, saldo a favor, pago general)', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $m = adMatricula($u, $c, adPeriodo($c, actual: true));
    $c1 = adObligacion($m, 'COLEGIATURA', 100, 10);
    $c2 = adObligacion($m, 'COLEGIATURA', 100, 40);
    $r = RepartoPagoService::registrarEnCaja($u->id, $c1->id, ['monto' => 150, 'metodo_pago' => 'Efectivo']);
    RepartoPagoService::registrarEnCaja($u->id, null, ['monto' => 20, 'metodo_pago' => 'Efectivo', 'serie' => 'PG']);
    $saldo = SaldoAFavor::create(['user_id' => $u->id, 'carrera_id' => $c->id, 'origen' => SaldoAFavor::ORIGEN_RETIRO,
        'monto' => 30, 'metodo_pago' => 'Efectivo', 'estado' => SaldoAFavor::ESTADO_VIGENTE]);
    Pago::create(['numero_comprobante' => 'SAF-' . uniqid(), 'obligacion_id' => $c2->id, 'monto' => 30, 'metodo_pago' => 'Efectivo',
        'estado' => Pago::ESTADO_APROBADO, 'numero_cuota' => 3, 'fecha_pago' => now(), 'saldo_a_favor_id' => $saldo->id]);
    Sanctum::actingAs($u);

    $pagos = collect($this->getJson("/api/estudiante/obligaciones/{$c2->id}/historial")->assertOk()->json('data.pagos'))
        ->pluck('origen.tipo')->sort()->values()->all();
    expect($pagos)->toBe(['pago_general', 'reparto', 'saldo_a_favor']);

    $parte = collect($this->getJson("/api/estudiante/obligaciones/{$c2->id}/historial")->json('data.pagos'))->firstWhere('origen.tipo', 'reparto');
    expect($parte['origen']['comprobante_origen'])->toBe($r['pago']->numero_comprobante);
});

test('el número provisional de cada pago es único (dos pagos a la vez no chocan)', function () {
    expect(Pago::numeroProvisional())->not->toBe(Pago::numeroProvisional())
        ->and(strlen(Pago::numeroProvisional()))->toBeLessThan(60);
});

// ── Correcciones de la revisión de la fase 3 ──────────────────────────────────

test('saldo de carrera: la colegiatura por generar se estima con la beca activa', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $m = adMatricula($u, $c, adPeriodo($c, actual: true));
    adObligacion($m, 'MATRICULA', 280);
    adObligacion($m, 'COLEGIATURA', 700);
    $tipo = DB::table('tipos_beca')->insertGetId(['nombre' => 'Excelencia', 'categoria' => 'Excelencia Academica', 'porcentaje_descuento' => 100, 'is_active' => true]);
    \App\Models\BecaAplicada::create(['user_id' => $u->id, 'tipo_beca_id' => $tipo, 'porcentaje_aplicado' => 100, 'fecha_asignacion' => now(), 'is_active' => true]);
    Sanctum::actingAs($u);

    // Beca del 100%: no se le proyectan los $2,100 de colegiatura que faltan generar
    $this->getJson('/api/estudiante/obligaciones/resumen')->assertOk()
        ->assertJsonPath('data.carrera.colegiatura.por_generar', 0)
        ->assertJsonPath('data.carrera.colegiatura.beca_porcentaje', 100)
        ->assertJsonPath('data.saldo_carrera', 980); // 280 + 700 ya generados (la cuota se generó sin beca)
});

test('saldo de carrera: los cargos aparte van en otros pendientes y el total los suma', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $m = adMatricula($u, $c, adPeriodo($c, actual: true));
    adObligacion($m, 'REINTEGRO', 280);
    adObligacion($m, 'ARRASTRE', 40);
    ObligacionesFinanciera::create(['user_id' => $u->id, 'periodo_id' => $m->periodo_id, 'tipo' => 'MULTA', 'monto_original' => 10,
        'descuento' => 0, 'monto_final' => 10, 'estado' => 'Pendiente', 'fecha_vencimiento' => now()->addDay()]);
    Sanctum::actingAs($u);

    $r = $this->getJson('/api/estudiante/obligaciones/resumen')->assertOk()
        ->assertJsonPath('data.carrera.otros_pendientes', 330)
        ->assertJsonPath('data.saldo_carrera', 3080);   // la carrera sola: 280 + 2800
    expect($r->json('data.carrera.total_por_pagar'))->toEqual(3410)
        ->and(collect($r->json('data.carrera.otros_detalle'))->pluck('monto', 'concepto')->all())
        ->toEqual(['Reintegro' => 280, 'Arrastres' => 40, 'Multa' => 10]);
});

test('perfil: el período en curso de su carrera aunque su matrícula sea de un semestre anterior', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $anterior = adPeriodo($c);
    adMatricula($u, $c, $anterior);
    $enCurso = adPeriodo($c, actual: true);
    Sanctum::actingAs($u);

    $this->getJson('/api/estudiante/perfil')->assertOk()
        ->assertJsonPath('data.periodo_actual.id', $anterior->id)      // se mantiene igual que antes
        ->assertJsonPath('data.periodo_en_curso.id', $enCurso->id)
        ->assertJsonPath('data.periodo_en_curso.matriculado', false);
});

test('historial: el comprobante original dice a cuántas obligaciones más se aplicó', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $m = adMatricula($u, $c, adPeriodo($c, actual: true));
    $c1 = adObligacion($m, 'COLEGIATURA', 100, 10);
    adObligacion($m, 'COLEGIATURA', 100, 40);
    adObligacion($m, 'COLEGIATURA', 100, 70);
    RepartoPagoService::registrarEnCaja($u->id, $c1->id, ['monto' => 250, 'metodo_pago' => 'Efectivo']);
    Sanctum::actingAs($u);

    $original = $this->getJson("/api/estudiante/obligaciones/{$c1->id}/historial")->assertOk()->json('data.pagos.0.origen');
    expect($original['tipo'])->toBe('repartido')->and($original['partes'])->toBe(2)
        ->and($original['texto'])->toContain('2 obligaciones más');
});

test('portal web: calificaciones y horario usan la misma matrícula actual que la app', function () {
    $u = adEstudiante();
    $c = adCarrera();
    $p = adPeriodo($c, actual: true);
    $regular = adMatricula($u, $c, $p);
    adMatricula($u, $c, $p, 'Habilitada', Matricula::TIPO_VALIDACION); // más nueva, mismo período
    adMatricula($u, adCarrera(), adPeriodo(adCarrera(), actual: true), 'Retirada');
    $this->actingAs($u);

    \Livewire\Livewire::test(\App\Livewire\Estudiante\CalificacionesEstudiante::class)
        ->assertSet('periodo_id', $p->id)
        ->assertSet('matricula.id', $regular->id);
    \Livewire\Livewire::test(\App\Livewire\Estudiante\HorarioEstudiante::class)
        ->assertSet('periodo_id', $p->id);
});

test('caja "Pago de matrícula": los pagos de cada concepto quedan enlazados como un solo comprobante', function () {
    Permission::firstOrCreate(['name' => 'gestionar_matriculas', 'guard_name' => 'web']);
    $secretaria = User::factory()->create(['is_active' => true]);
    $secretaria->givePermissionTo('gestionar_matriculas');

    $u = adEstudiante();
    $c = adCarrera();
    $m = adMatricula($u, $c, adPeriodo($c, actual: true), 'Pendiente_Pago');
    $mat = adObligacion($m, 'MATRICULA', 80);
    adObligacion($m, 'ARRASTRE', 40);
    adObligacion($m, 'REINTEGRO', 250);
    $this->actingAs($secretaria);

    \Livewire\Livewire::test(\App\Livewire\Administration\PagoMatricula::class, ['matricula' => $m])
        ->set('metodoPago', 'Efectivo')
        ->call('guardarPago')
        ->assertHasNoErrors();

    $original = Pago::where('obligacion_id', $mat->id)->first();
    expect($original->pago_origen_id)->toBeNull()
        ->and($original->partes()->count())->toBe(2)
        ->and($m->fresh()->estado)->toBe('Habilitada')
        ->and(Pago::where('numero_comprobante', 'like', 'TMP-%')->count())->toBe(0);
});
