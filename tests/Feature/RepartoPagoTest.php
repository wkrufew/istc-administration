<?php

/*
 * Regla única de reparto de pagos (RepartoPagoService), igual en caja, pago general, portal y app:
 *   la obligación elegida primero; lo que sobra va a matrícula → arrastres → reintegro →
 *   inscripción → cuotas (de la más antigua a la más nueva).
 *  - el comprobante del estudiante se reparte al aprobarlo, con los datos de ese momento;
 *  - si ya no hay a dónde aplicar algo: duplicado (se rechaza) o dinero nuevo (saldo a favor);
 *  - el estudiante puede adelantar cuotas: máximo = lo que debe − lo que está en revisión.
 */

use App\Livewire\Administration\ObligacionesEstudiante;
use App\Livewire\Estudiante\ObligacionesFinancieras;
use App\Mail\PagoConfirmado;
use App\Models\Carrera;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Periodo;
use App\Models\SaldoAFavor;
use App\Models\User;
use App\Services\PagoEstudianteService;
use App\Services\RepartoPagoService;
use App\Services\SaldoAFavorService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    foreach (['acceso_estudiantil', 'ver_obligaciones_financieras', 'registrar_pagos', 'verificar_pagos'] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])
        ->syncPermissions(['acceso_estudiantil', 'ver_obligaciones_financieras']);
    Role::firstOrCreate(['name' => 'Secretaria', 'guard_name' => 'web'])
        ->syncPermissions(['registrar_pagos', 'verificar_pagos']);
    // El buscador del panel filtra por el rol "estudiante" (SQLite distingue mayúsculas)
    Role::firstOrCreate(['name' => 'estudiante', 'guard_name' => 'web']);

    // Las pantallas ordenan con FIELD() de MySQL; en la base de pruebas (SQLite) se simula
    DB::connection()->getPdo()->sqliteCreateFunction('FIELD',
        fn($valor, ...$lista) => ($i = array_search($valor, $lista, true)) === false ? 0 : $i + 1);
});

function rpEstudiante(): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    return $u;
}

function rpSecretaria(): User
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Secretaria');
    return $u;
}

function rpMatricula(User $u, string $estado = 'Habilitada'): Matricula
{
    $periodo = Periodo::create([
        'code' => 'P-RP-' . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20',
    ]);
    $carrera = Carrera::create([
        'name' => 'Carrera RP', 'code' => 'RP-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true,
    ]);

    return Matricula::create([
        'fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => $estado,
        'periodo_id' => $periodo->id, 'carrera_id' => $carrera->id, 'user_id' => $u->id,
    ]);
}

function rpObligacion(Matricula $m, string $tipo, float $monto, int $diasVence = 5): ObligacionesFinanciera
{
    return ObligacionesFinanciera::create([
        'user_id' => $m->user_id, 'periodo_id' => $m->periodo_id, 'matricula_id' => $m->id, 'tipo' => $tipo,
        'monto_original' => $monto, 'descuento' => 0, 'monto_final' => $monto, 'estado' => 'Pendiente',
        'fecha_vencimiento' => now()->addDays($diasVence),
    ]);
}

/** 5 cuotas de $100, una por mes. */
function rpCuotas(Matricula $m): array
{
    return array_map(fn($i) => rpObligacion($m, 'COLEGIATURA', 100, 30 * $i), range(1, 5));
}

function rpPagado(ObligacionesFinanciera $ob): float
{
    return round((float) Pago::where('obligacion_id', $ob->id)->where('estado', Pago::ESTADO_APROBADO)->sum('monto'), 2);
}

function rpComprobante(User $u, ObligacionesFinanciera $ob, float $monto): Pago
{
    return PagoEstudianteService::registrar($u, $ob->id, ['monto' => $monto, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));
}

// ── El caso del instituto ─────────────────────────────────────────────────────

test('cuota 3 de $100 pagada con $150: completa la 3 y deja la 4 parcial con $50', function () {
    $u = rpEstudiante();
    [$c1, $c2, $c3, $c4, $c5] = rpCuotas(rpMatricula($u));
    foreach ([$c1, $c2] as $c) RepartoPagoService::registrarEnCaja($u->id, $c->id, ['monto' => 100, 'metodo_pago' => 'Efectivo']);

    $r = RepartoPagoService::registrarEnCaja($u->id, $c3->id, [
        'monto' => 150, 'metodo_pago' => 'Transferencia', 'comprobante_path' => 'pagos/comprobantes/x.pdf',
    ]);

    expect(rpPagado($c3))->toEqual(100.0)->and($c3->fresh()->estado)->toBe('Pagado')
        ->and(rpPagado($c4))->toEqual(50.0)->and($c4->fresh()->estado)->toBe('Parcial')
        ->and(rpPagado($c5))->toEqual(0.0);

    // La parte de la cuota 4 es el mismo comprobante, enlazado y con su observación
    $parte = Pago::where('obligacion_id', $c4->id)->first();
    expect($parte->pago_origen_id)->toBe($r['pago']->id)
        ->and($parte->comprobante_path)->toBe('pagos/comprobantes/x.pdf')
        ->and($parte->numero_comprobante)->toBe($r['pago']->numero_comprobante . '-2')
        ->and($parte->descripcion)->toContain('Excedente del comprobante ' . $r['pago']->numero_comprobante)
        ->and($parte->descripcion)->toContain('cuota 4');
});

test('caja: no se puede cobrar más de lo que el estudiante debe', function () {
    $u = rpEstudiante();
    $cuotas = rpCuotas(rpMatricula($u));

    expect(fn() => RepartoPagoService::registrarEnCaja($u->id, $cuotas[4]->id, ['monto' => 500.01, 'metodo_pago' => 'Efectivo']))
        ->toThrow(ValidationException::class, 'El monto supera lo que el estudiante debe ($500.00).');
    expect(Pago::count())->toBe(0);
});

test('orden fijo: matrícula, arrastres, reintegro, inscripción y cuotas; la matrícula se habilita', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u, 'Pendiente_Pago');
    $cuotas  = rpCuotas($m);
    $insc    = rpObligacion($m, 'INSCRIPCION', 20);
    $reint   = rpObligacion($m, 'REINTEGRO', 250);
    $arr     = rpObligacion($m, 'ARRASTRE', 40);
    $mat     = rpObligacion($m, 'MATRICULA', 80);

    // Pago general (sin obligación elegida): 80 + 40 + 250 + 20 = 390; sobran 80 para la cuota 1
    RepartoPagoService::registrarEnCaja($u->id, null, ['monto' => 470, 'metodo_pago' => 'Efectivo', 'serie' => 'PG']);

    expect(rpPagado($mat))->toEqual(80.0)->and(rpPagado($arr))->toEqual(40.0)
        ->and(rpPagado($reint))->toEqual(250.0)->and(rpPagado($insc))->toEqual(20.0)
        ->and(rpPagado($cuotas[0]))->toEqual(80.0)->and(rpPagado($cuotas[1]))->toEqual(0.0)
        ->and($m->fresh()->estado)->toBe('Habilitada');
    expect(Pago::where('numero_comprobante', 'like', 'ISTC-PG-%')->count())->toBe(5);
});

test('la obligación elegida va primero aunque no sea la que bloquea', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u, 'Pendiente_Pago');
    $cuotas = rpCuotas($m);
    $mat    = rpObligacion($m, 'MATRICULA', 80);

    RepartoPagoService::registrarEnCaja($u->id, $cuotas[2]->id, ['monto' => 150, 'metodo_pago' => 'Efectivo']);

    // Cuota 3 completa; el resto va primero a la matrícula (bloquea), no a la cuota 4
    expect(rpPagado($cuotas[2]))->toEqual(100.0)->and(rpPagado($mat))->toEqual(50.0)
        ->and(rpPagado($cuotas[3]))->toEqual(0.0);
});

// ── Comprobante del estudiante ────────────────────────────────────────────────

test('el estudiante puede adelantar cuotas: el máximo es lo que debe menos lo que está en revisión', function () {
    $u = rpEstudiante();
    $cuotas = rpCuotas(rpMatricula($u));

    rpComprobante($u, $cuotas[0], 250);                       // cuota 1 + adelanto de 2 y media
    $limite = PagoEstudianteService::limites($cuotas[3]);
    expect($limite['maximo'])->toEqual(250.0)->and($limite['en_revision'])->toEqual(250.0);

    expect(fn() => rpComprobante($u, $cuotas[3], 260))
        ->toThrow(ValidationException::class, 'Ya tienes $250.00 en revisión. Como máximo puedes enviar $250.00.');
    rpComprobante($u, $cuotas[3], 250);
    expect(PagoEstudianteService::limites($cuotas[4])['maximo'])->toEqual(0.0);
});

test('la vista previa del estudiante descuenta primero lo que ya está en revisión', function () {
    $u = rpEstudiante();
    $cuotas = rpCuotas(rpMatricula($u));
    rpComprobante($u, $cuotas[0], 100);

    // Eligiendo otra vez la cuota 1 (ya cubierta por el comprobante en revisión), va a la 2
    $sim = RepartoPagoService::simularEstudiante($u->id, $cuotas[0]->id, 150);
    expect(collect($sim['partes'])->pluck('monto', 'concepto')->all())->toBe(['Cuota 2' => 100.0, 'Cuota 3' => 50.0]);
});

test('al aprobar se reparte: completa la elegida y lo demás va a las siguientes cuotas', function () {
    $u = rpEstudiante();
    $cuotas = rpCuotas(rpMatricula($u));
    $pago = rpComprobante($u, $cuotas[0], 230);

    $r = RepartoPagoService::aprobar($pago);

    expect(rpPagado($cuotas[0]))->toEqual(100.0)->and(rpPagado($cuotas[1]))->toEqual(100.0)
        ->and(rpPagado($cuotas[2]))->toEqual(30.0)->and($cuotas[2]->fresh()->estado)->toBe('Parcial')
        ->and($r['sobrante'])->toEqual(0.0)
        ->and($pago->fresh()->monto)->toEqual('100.00')
        ->and($pago->partes()->count())->toBe(2);
});

test('cuota 5 cobrada en caja mientras el comprobante esperaba: sobra todo y secretaría decide', function () {
    $u = rpEstudiante();
    $cuotas = rpCuotas(rpMatricula($u));
    foreach (array_slice($cuotas, 0, 4) as $c) RepartoPagoService::registrarEnCaja($u->id, $c->id, ['monto' => 100, 'metodo_pago' => 'Efectivo']);

    $pago = rpComprobante($u, $cuotas[4], 100);
    RepartoPagoService::registrarEnCaja($u->id, $cuotas[4]->id, ['monto' => 100, 'metodo_pago' => 'Efectivo']);

    expect(RepartoPagoService::previaAprobacion($pago->fresh())['sobrante'])->toEqual(100.0);

    // Sin confirmar que es dinero nuevo no se aprueba
    expect(fn() => RepartoPagoService::aprobar($pago))->toThrow(\DomainException::class, 'supera en $100.00');
    expect($pago->fresh()->estado)->toBe(Pago::ESTADO_PENDIENTE);

    // Dinero nuevo: todo queda a favor; la cuota no se paga de más
    RepartoPagoService::aprobar($pago, sobranteAFavor: true);
    $saldo = SaldoAFavor::where('pago_id', $pago->id)->first();
    expect(rpPagado($cuotas[4]))->toEqual(100.0)
        ->and($saldo->origen)->toBe(SaldoAFavor::ORIGEN_EXCEDENTE_PAGO)
        ->and((float) $saldo->monto)->toEqual(100.0)
        ->and($saldo->disponible())->toEqual(100.0)
        ->and($pago->fresh()->estado)->toBe(Pago::ESTADO_APROBADO)
        ->and((float) $pago->fresh()->monto)->toEqual(0.0);
});

test('última cuota con una parte cobrada: se aplica lo que falta y el resto queda a favor', function () {
    $u = rpEstudiante();
    $c = rpObligacion(rpMatricula($u), 'COLEGIATURA', 100);
    $pago = rpComprobante($u, $c, 100);
    RepartoPagoService::registrarEnCaja($u->id, $c->id, ['monto' => 40, 'metodo_pago' => 'Efectivo']);

    RepartoPagoService::aprobar($pago, sobranteAFavor: true);

    expect(rpPagado($c))->toEqual(100.0)->and($c->fresh()->estado)->toBe('Pagado')
        ->and((float) SaldoAFavor::where('pago_id', $pago->id)->value('monto'))->toEqual(40.0)
        ->and($pago->fresh()->descripcion)->toContain('$40.00 quedaron como saldo a favor');
});

test('si la obligación elegida ya estaba pagada, el comprobante pasa a lo siguiente en orden', function () {
    $u = rpEstudiante();
    [$c1, $c2] = rpCuotas(rpMatricula($u));
    $pago = rpComprobante($u, $c1, 100);
    RepartoPagoService::registrarEnCaja($u->id, $c1->id, ['monto' => 100, 'metodo_pago' => 'Efectivo']);

    RepartoPagoService::aprobar($pago);

    expect($pago->fresh()->obligacion_id)->toBe($c2->id)
        ->and(rpPagado($c1))->toEqual(100.0)->and($c1->fresh()->estado)->toBe('Pagado')
        ->and(rpPagado($c2))->toEqual(100.0)->and($c2->fresh()->estado)->toBe('Pagado');
});

test('un comprobante ya revisado no se aprueba dos veces', function () {
    $u = rpEstudiante();
    $c = rpObligacion(rpMatricula($u), 'COLEGIATURA', 100);
    $pago = rpComprobante($u, $c, 100);
    RepartoPagoService::aprobar($pago);

    expect(fn() => RepartoPagoService::aprobar($pago))->toThrow(\DomainException::class, 'ya fue revisado');
    expect(rpPagado($c))->toEqual(100.0);
});

test('"Pagar matrícula": un comprobante cubre matrícula, arrastres y reintegro y la habilita', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u, 'Pendiente_Pago');
    $cuotas = rpCuotas($m);
    rpObligacion($m, 'MATRICULA', 80);
    rpObligacion($m, 'ARRASTRE', 40);
    rpObligacion($m, 'REINTEGRO', 250);

    $pend = RepartoPagoService::pendienteHabilitacion($u->id);
    expect($pend['total'])->toEqual(370.0)
        ->and(collect($pend['conceptos'])->pluck('concepto')->all())->toBe(['Matrícula', 'Arrastres', 'Reintegro']);

    $pago = rpComprobante($u, ObligacionesFinanciera::find($pend['obligacion_id']), 400);
    RepartoPagoService::aprobar($pago);

    expect($m->fresh()->estado)->toBe('Habilitada')
        ->and(rpPagado($cuotas[0]))->toEqual(30.0)
        ->and(RepartoPagoService::pendienteHabilitacion($u->id))->toBeNull();
});

// ── Pantallas ─────────────────────────────────────────────────────────────────

test('portal: "Pagar matrícula" abre el modal con todo lo que falta y muestra el reparto', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u, 'Pendiente_Pago');
    rpCuotas($m);
    rpObligacion($m, 'MATRICULA', 80);
    rpObligacion($m, 'ARRASTRE', 40);

    $this->actingAs($u);
    $c = Livewire::test(ObligacionesFinancieras::class)
        ->call('abrirPagoMatricula')
        ->assertSet('pagoDeMatricula', true)
        ->assertSet('montoPago', 120.0)
        ->assertSet('disponiblePago', 620.0)
        ->assertSee('Pagar matrícula')
        ->assertSee(RepartoPagoService::MENSAJE_LIMITE)
        ->set('montoPago', 200)
        ->assertSee('Cuota 1');

    expect(collect($c->instance()->repartoPago['partes'])->pluck('monto', 'concepto')->all())
        ->toBe(['Matrícula' => 80.0, 'Arrastres' => 40.0, 'Cuota 1' => 80.0]);
});

test('panel: con sobrante se pregunta; "es duplicado" rechaza y "dinero nuevo" deja saldo a favor', function () {
    $u = rpEstudiante();
    $c = rpObligacion(rpMatricula($u), 'COLEGIATURA', 100);
    $dup  = rpComprobante($u, $c, 100);
    RepartoPagoService::registrarEnCaja($u->id, $c->id, ['monto' => 100, 'metodo_pago' => 'Efectivo']);

    $this->actingAs(rpSecretaria());
    Livewire::test(ObligacionesEstudiante::class)
        ->call('abrirVerificacion', $dup->id)
        ->assertSee('Es duplicado: rechazar')
        ->assertSee('Es dinero nuevo: aprobar')
        ->call('aprobarPago')                      // el botón normal no aprueba con sobrante
        ->assertDispatched('swal');
    expect($dup->fresh()->estado)->toBe(Pago::ESTADO_PENDIENTE);

    Livewire::test(ObligacionesEstudiante::class)
        ->call('abrirVerificacion', $dup->id)
        ->call('rechazarDuplicado')
        ->assertHasNoErrors();
    expect($dup->fresh()->estado)->toBe(Pago::ESTADO_RECHAZADO)
        ->and($dup->fresh()->descripcion)->toContain('Pago duplicado');

    // Otro comprobante que sí es dinero nuevo (la obligación ya está pagada: se envía con una multa)
    $multa = ObligacionesFinanciera::create([
        'user_id' => $u->id, 'periodo_id' => $c->periodo_id, 'tipo' => 'MULTA', 'monto_original' => 10,
        'descuento' => 0, 'monto_final' => 10, 'estado' => 'Pendiente', 'fecha_vencimiento' => now()->addDay(),
    ]);
    $nuevo = rpComprobante($u, $multa, 10);
    RepartoPagoService::registrarEnCaja($u->id, $multa->id, ['monto' => 10, 'metodo_pago' => 'Efectivo']);

    Livewire::test(ObligacionesEstudiante::class)
        ->call('abrirVerificacion', $nuevo->id)
        ->call('aprobarPago', true);
    expect($nuevo->fresh()->estado)->toBe(Pago::ESTADO_APROBADO)
        ->and((float) SaldoAFavor::where('pago_id', $nuevo->id)->value('monto'))->toEqual(10.0);
});

test('panel: caja reparte el excedente y avisa si hay comprobantes en revisión', function () {
    $u = rpEstudiante();
    $cuotas = rpCuotas(rpMatricula($u));
    rpComprobante($u, $cuotas[4], 100);

    $this->actingAs(rpSecretaria());
    Livewire::test(ObligacionesEstudiante::class)
        ->call('abrirModalPago', $cuotas[0]->id)
        ->assertSee('esperando revisión')
        ->set('montoPago', 150)
        ->set('metodoPago', 'Efectivo')
        ->call('guardarPago')
        ->assertHasNoErrors();

    expect(rpPagado($cuotas[0]))->toEqual(100.0)->and(rpPagado($cuotas[1]))->toEqual(50.0);
});

// ── App móvil ─────────────────────────────────────────────────────────────────

test('app: misma regla que la web (vista previa, pago mayor a la cuota y matrícula pendiente)', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u, 'Pendiente_Pago');
    $cuotas = rpCuotas($m);
    $mat = rpObligacion($m, 'MATRICULA', 80);
    Sanctum::actingAs($u);

    $this->getJson("/api/estudiante/obligaciones/{$mat->id}/reparto?monto=150")->assertOk()
        ->assertJsonPath('data.maximo', 580)
        ->assertJsonPath('data.monto_sugerido', 80)
        ->assertJsonPath('data.excede', false)
        ->assertJsonPath('data.partes.1.concepto', 'Cuota 1')
        ->assertJsonPath('data.partes.1.monto', 70)
        ->assertJsonPath('data.mensaje_limite', RepartoPagoService::MENSAJE_LIMITE);

    $this->getJson("/api/estudiante/obligaciones/{$mat->id}/reparto?monto=600")->assertOk()
        ->assertJsonPath('data.excede', true)
        ->assertJsonPath('data.partes', []);

    $this->getJson('/api/estudiante/dashboard')->assertOk()
        ->assertJsonPath('data.matricula_pendiente.total', 80)
        ->assertJsonPath('data.matricula_pendiente.obligacion_id', $mat->id);

    $this->postJson("/api/estudiante/obligaciones/{$cuotas[0]->id}/pagar", [
        'monto' => 250, 'metodo_pago' => 'Transferencia',
        'comprobante' => UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'),
    ])->assertCreated()
        ->assertJsonPath('data.reparto_estimado.0.concepto', 'Cuota 1')
        ->assertJsonPath('data.reparto_estimado.1.concepto', 'Matrícula');

    $this->postJson("/api/estudiante/obligaciones/{$cuotas[0]->id}/pagar", [
        'monto' => 400, 'metodo_pago' => 'Transferencia',
        'comprobante' => UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'),
    ])->assertUnprocessable()
        ->assertJsonPath('errors.monto.0', 'Ya tienes $250.00 en revisión. Como máximo puedes enviar $330.00.');
});

// ── Aviso al estudiante ───────────────────────────────────────────────────────

test('el correo muestra el total recibido y cómo se repartió', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u);
    $cuotas = rpCuotas($m);
    $pago = rpComprobante($u, $cuotas[0], 150);
    RepartoPagoService::aprobar($pago);

    $correo = new PagoConfirmado($pago->fresh(), $m);
    expect($correo->montoFormateado)->toBe('$150.00')
        ->and($correo->reparto)->toBe([['concepto' => 'Cuota 1', 'monto' => 100.0], ['concepto' => 'Cuota 2', 'monto' => 50.0]]);
    $correo->assertSeeInHtml('Cómo se aplicó tu pago');
});

// ── Correcciones de la revisión ───────────────────────────────────────────────

/**
 * Una matrícula ya habilitada con su matrícula todavía abierta (como el saldo de validación de
 * conocimientos): no bloquea nada. (En SQLite el tipo "Validacion" no está en la columna; para la
 * regla solo importa que la matrícula no espere pago.)
 */
function rpSaldoValidacion(User $u, float $monto = 280): ObligacionesFinanciera
{
    return rpObligacion(rpMatricula($u, 'Habilitada'), 'MATRICULA', $monto, 2); // vence antes que la nueva
}

test('el dinero de una matrícula pendiente la habilita primero, aunque haya un saldo de validación abierto', function () {
    $u = rpEstudiante();
    $valMat = rpSaldoValidacion($u);
    $m = rpMatricula($u, 'Pendiente_Pago');
    rpCuotas($m);
    $mat = rpObligacion($m, 'MATRICULA', 80);
    $arr = rpObligacion($m, 'ARRASTRE', 40);

    RepartoPagoService::registrarEnCaja($u->id, $mat->id, ['monto' => 120, 'metodo_pago' => 'Efectivo']);

    expect(rpPagado($mat))->toEqual(80.0)->and(rpPagado($arr))->toEqual(40.0)
        ->and(rpPagado($valMat))->toEqual(0.0)
        ->and($m->fresh()->estado)->toBe('Habilitada');

    // Lo que ya no bloquea (saldo de validación, cuotas) va después, por fecha de vencimiento
    $sim = RepartoPagoService::previaCaja($u->id, null, 300);
    expect($sim['partes'][0]['obligacion_id'])->toBe($valMat->id);
});

test('"Pagar matrícula" con saldo de validación abierto cubre solo esa matrícula primero', function () {
    $u = rpEstudiante();
    rpSaldoValidacion($u);
    $m = rpMatricula($u, 'Pendiente_Pago');
    rpObligacion($m, 'MATRICULA', 80);
    rpObligacion($m, 'REINTEGRO', 250);

    $pend = RepartoPagoService::pendienteHabilitacion($u->id);
    $pago = rpComprobante($u, ObligacionesFinanciera::find($pend['obligacion_id']), $pend['total']);
    RepartoPagoService::aprobar($pago);

    expect($m->fresh()->estado)->toBe('Habilitada');
});

test('aviso de matrícula: cuenta como "en revisión" el sobrante de una cuota que la cubriría', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u, 'Pendiente_Pago');
    $cuotas = rpCuotas($m);
    rpObligacion($m, 'MATRICULA', 80);

    rpComprobante($u, $cuotas[0], 150); // cuota 1 + 50 que irán a la matrícula
    $pend = RepartoPagoService::pendienteHabilitacion($u->id);
    expect($pend['en_revision'])->toEqual(50.0)->and($pend['por_enviar'])->toEqual(30.0);

    rpComprobante($u, $cuotas[1], 130); // cuota 2 completa y lo que sobra cubre lo que falta de la matrícula
    expect(RepartoPagoService::pendienteHabilitacion($u->id)['por_enviar'])->toEqual(0.0);
});

test('retiro: lo pagado de las cuotas anuladas y de las adelantadas queda como saldo a favor', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u);
    [$c1, $c2, $c3, $c4, $c5] = rpCuotas($m); // vencen a los 30, 60, 90, 120 y 150 días
    RepartoPagoService::registrarEnCaja($u->id, $c1->id, ['monto' => 250, 'metodo_pago' => 'Efectivo']); // 1, 2 y media 3
    RepartoPagoService::registrarEnCaja($u->id, $c4->id, ['monto' => 100, 'metodo_pago' => 'Efectivo']); // cuota 4 adelantada

    $aFavor = SaldoAFavorService::liberarPorRetiro($m, now()->addDays(70));

    expect($aFavor)->toEqual(150.0)
        // Las que vencieron antes del retiro y están pagadas no se tocan
        ->and($c1->fresh()->estado)->toBe('Pagado')->and(rpPagado($c1))->toEqual(100.0)
        ->and($c2->fresh()->estado)->toBe('Pagado')
        // Abonada a medias, adelantada y pendiente: se anulan; lo pagado queda a favor
        ->and($c3->fresh()->estado)->toBe('Invalidado')->and(rpPagado($c3))->toEqual(0.0)
        ->and($c4->fresh()->estado)->toBe('Invalidado')->and(rpPagado($c4))->toEqual(0.0)
        ->and($c5->fresh()->estado)->toBe('Invalidado');

    $saldos = SaldoAFavor::where('user_id', $u->id)->get();
    expect($saldos->every(fn($s) => $s->origen === SaldoAFavor::ORIGEN_RETIRO))->toBeTrue()
        ->and((float) $saldos->sum('monto'))->toEqual(150.0)
        ->and(SaldoAFavorService::disponibleTotal($u->id))->toEqual(150.0)
        ->and($saldos->first()->pago_id)->not->toBeNull();
});

test('retiro: lo que vino de un saldo a favor vuelve a ese mismo saldo', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u);
    [, , , $c4] = rpCuotas($m);
    $saldo = SaldoAFavor::create([
        'user_id' => $u->id, 'carrera_id' => $m->carrera_id, 'origen' => SaldoAFavor::ORIGEN_PAGO_ADMISION,
        'monto' => 100, 'metodo_pago' => 'Transferencia', 'estado' => SaldoAFavor::ESTADO_VIGENTE,
    ]);
    Pago::create(['numero_comprobante' => 'SAF-1', 'obligacion_id' => $c4->id, 'monto' => 100, 'metodo_pago' => 'Transferencia',
        'estado' => Pago::ESTADO_APROBADO, 'numero_cuota' => 1, 'fecha_pago' => now(), 'saldo_a_favor_id' => $saldo->id]);
    expect($saldo->fresh()->disponible())->toEqual(0.0);

    SaldoAFavorService::liberarPorRetiro($m, now()->addDays(70));

    expect($saldo->fresh()->disponible())->toEqual(100.0)
        ->and(SaldoAFavor::count())->toBe(1); // no se crea otro saldo
});

test('beca asignada después de adelantar: la cuota se rebaja y lo pagado de más queda a favor', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u);
    DB::table('carrera_periodo')->insert(['carrera_id' => $m->carrera_id, 'periodo_id' => $m->periodo_id, 'is_current' => true, 'is_active' => true]);
    [$c1, $c2, $c3] = rpCuotas($m);
    $c1->update(['fecha_vencimiento' => now()->subDay()]);          // ya vencida
    RepartoPagoService::registrarEnCaja($u->id, $c1->id, ['monto' => 250, 'metodo_pago' => 'Efectivo']); // 1, 2 y media 3

    $tipo = DB::table('tipos_beca')->insertGetId(['nombre' => 'Excelencia', 'categoria' => 'Excelencia Academica', 'porcentaje_descuento' => 50, 'is_active' => true]);
    \App\Models\BecaAplicada::create(['user_id' => $u->id, 'tipo_beca_id' => $tipo, 'porcentaje_aplicado' => 50, 'fecha_asignacion' => now(), 'is_active' => true]);

    \App\Services\BeneficiosService::recalcularCuotasPendientes($u->id);

    // Cuota 1 ya vencida: se pagó al precio de ese momento
    expect((float) $c1->fresh()->monto_final)->toEqual(100.0)
        // Cuota 2 adelantada: baja a $50 y los $50 de más quedan a favor
        ->and((float) $c2->fresh()->monto_final)->toEqual(50.0)->and($c2->fresh()->estado)->toBe('Pagado')
        // Cuota 3 con $50 abonados: baja a $50 y queda pagada, sin sobrante
        ->and((float) $c3->fresh()->monto_final)->toEqual(50.0)->and($c3->fresh()->estado)->toBe('Pagado')
        ->and((float) SaldoAFavor::where('origen', SaldoAFavor::ORIGEN_AJUSTE_BECA)->sum('monto'))->toEqual(50.0);
});

test('el saldo a favor también cubre arrastres y reintegro al matricular', function () {
    $reparto = SaldoAFavorService::distribuir(400, 80, 0, [1 => 100, 2 => 100], 20, 40, 250);
    expect($reparto['matricula'])->toEqual(80.0)->and($reparto['arrastre'])->toEqual(40.0)
        ->and($reparto['reintegro'])->toEqual(250.0)->and($reparto['inscripcion'])->toEqual(20.0)
        ->and($reparto['cuotas'])->toBe([1 => 10.0]);

    $u = rpEstudiante();
    $m = rpMatricula($u, 'Pendiente_Pago');
    rpObligacion($m, 'MATRICULA', 80);
    $arr   = rpObligacion($m, 'ARRASTRE', 40);
    $reint = rpObligacion($m, 'REINTEGRO', 250);
    SaldoAFavor::create(['user_id' => $u->id, 'carrera_id' => $m->carrera_id, 'origen' => SaldoAFavor::ORIGEN_RETIRO,
        'monto' => 370, 'metodo_pago' => 'Efectivo', 'estado' => SaldoAFavor::ESTADO_VIGENTE]);

    $r = SaldoAFavorService::aplicarAMatricula($m);

    expect(rpPagado($arr))->toEqual(40.0)->and(rpPagado($reint))->toEqual(250.0)
        ->and($r['arrastre'])->toEqual(40.0)->and($r['reintegro'])->toEqual(250.0)
        ->and($m->fresh()->estado)->toBe('Habilitada');
});

test('correo: si todo el comprobante quedó a favor, se explica', function () {
    $u = rpEstudiante();
    $m = rpMatricula($u);
    $c = rpObligacion($m, 'COLEGIATURA', 100);
    $pago = rpComprobante($u, $c, 100);
    RepartoPagoService::registrarEnCaja($u->id, $c->id, ['monto' => 100, 'metodo_pago' => 'Efectivo']);
    RepartoPagoService::aprobar($pago, sobranteAFavor: true);

    $correo = new PagoConfirmado($pago->fresh(), $m);
    expect($correo->montoFormateado)->toBe('$100.00')
        ->and($correo->reparto)->toBe([['concepto' => 'Saldo a favor', 'monto' => 100.0]])
        ->and($pago->fresh()->paso_a_saldo)->toBeTrue();
});

test('app: el historial envía los montos como número y lo que pasó a saldo a favor', function () {
    $u = rpEstudiante();
    $c = rpObligacion(rpMatricula($u), 'COLEGIATURA', 100);
    $pago = rpComprobante($u, $c, 100);
    RepartoPagoService::registrarEnCaja($u->id, $c->id, ['monto' => 40, 'metodo_pago' => 'Efectivo']);
    RepartoPagoService::aprobar($pago, sobranteAFavor: true);
    Sanctum::actingAs($u);

    $pagos = collect($this->getJson("/api/estudiante/obligaciones/{$c->id}/historial")->assertOk()->json('data.pagos'));
    $delComprobante = $pagos->firstWhere('id', $pago->id);
    expect($delComprobante['monto'])->toBeNumeric()->not->toBeString()
        ->and($delComprobante['monto'])->toEqual(60)
        ->and($delComprobante['a_saldo_a_favor'])->toEqual(40);
});

test('aprobar: la nota dice "ya no estaba vigente" si la obligación elegida se anuló', function () {
    $u = rpEstudiante();
    [$c1, $c2] = rpCuotas(rpMatricula($u));
    $pago = rpComprobante($u, $c1, 100);
    $c1->update(['estado' => 'Invalidado']);

    RepartoPagoService::aprobar($pago);

    expect($pago->fresh()->obligacion_id)->toBe($c2->id)
        ->and($pago->fresh()->descripcion)->toContain('ya no estaba vigente');
});
