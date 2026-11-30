<?php

/*
 * Pago de admisión y saldo a favor (pago adelantado):
 *  - el pago cubre primero la matrícula de este semestre, luego la de los semestres que faltan
 *    (hasta la matrícula total de la carrera) y lo que sobra se abona a las cuotas en orden;
 *  - lo que no cabe en ningún lado queda a favor (antes se perdía);
 *  - en la siguiente matrícula se aplica solo y la deja pagada;
 *  - el último semestre cobra exactamente lo que falta (centavos);
 *  - anular el saldo exige motivo; anular la matrícula devuelve lo que usó y no borra el comprobante.
 * Caso del instituto: Producción Agropecuaria, $2,800 (validación $2,200), 4 semestres, pago de $300.
 */

use App\Livewire\Administration\AnularMatricula;
use App\Livewire\Administration\Matriculacion;
use App\Models\Aspirante;
use App\Models\Carrera;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Periodo;
use App\Models\SaldoAFavor;
use App\Models\User;
use App\Services\CalculoMatriculaService;
use App\Services\SaldoAFavorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

function carreraAgro(): Carrera
{
    return Carrera::create([
        'name' => 'Producción Agropecuaria', 'code' => 'AGRO-' . uniqid(), 'costo_credito' => 100,
        'costo_carrera' => 2800, 'costo_convalidacion' => 2200, 'duracion_semestres' => 4,
        'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true,
    ]);
}

function periodoSaldo(): Periodo
{
    static $n = 0;
    $n++;
    return Periodo::create([
        'code' => "P-SAF-{$n}-" . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20',
    ]);
}

/** Aspirante con su pago de admisión confirmado por secretaría. */
function aspiranteQuePago(User $u, Carrera $carrera, float $monto): Aspirante
{
    $cohorte = DB::table('cohortes')->insertGetId(['nombre' => 'C ' . uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    return Aspirante::create([
        'user_id' => $u->id, 'cohorte_id' => $cohorte, 'carrera_id' => $carrera->id, 'estado' => 'aprobado',
        'pago_estado' => 'verificado', 'pago_monto' => $monto, 'pago_metodo' => 'Transferencia',
        'pago_fecha' => '2026-10-15', 'pago_verificado_at' => now(),
        'pago_comprobante_path' => "aspirantes/{$u->id}/pago/comprobante.pdf",
    ]);
}

/** Matrícula como la deja el asistente: matrícula (pago inmediato) y colegiatura en 5 cuotas. */
function matriculaConCuotas(User $u, Carrera $carrera, float $matricula, float $colegiaturaNeta, ?float $colegiaturaBase = null, float $inscripcion = 0): Matricula
{
    $periodo = periodoSaldo();
    $m = Matricula::create([
        'fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Nueva', 'estado' => 'Pendiente_Pago',
        'periodo_id' => $periodo->id, 'carrera_id' => $carrera->id, 'user_id' => $u->id,
    ]);
    ObligacionesFinanciera::create([
        'user_id' => $u->id, 'periodo_id' => $periodo->id, 'matricula_id' => $m->id, 'tipo' => 'MATRICULA',
        'monto_original' => $matricula, 'descuento' => 0, 'monto_final' => $matricula, 'estado' => 'Pendiente',
        'fecha_vencimiento' => now()->addDays(5),
    ]);
    $bases = CalculoMatriculaService::dividirEnCuotas($colegiaturaBase ?? $colegiaturaNeta);
    foreach (CalculoMatriculaService::dividirEnCuotas($colegiaturaNeta) as $n => $valor) {
        ObligacionesFinanciera::create([
            'user_id' => $u->id, 'periodo_id' => $periodo->id, 'matricula_id' => $m->id, 'tipo' => 'COLEGIATURA',
            'monto_original' => $bases[$n], 'descuento' => round($bases[$n] - $valor, 2), 'monto_final' => $valor,
            'estado' => $valor <= 0 ? 'Pagado' : 'Pendiente', 'fecha_vencimiento' => now()->addDays(5 + $n * 20),
        ]);
    }
    if ($inscripcion > 0) { // solo existe si su valor en Ajustes es mayor a cero
        ObligacionesFinanciera::create([
            'user_id' => $u->id, 'periodo_id' => $periodo->id, 'matricula_id' => $m->id, 'tipo' => 'INSCRIPCION',
            'monto_original' => $inscripcion, 'descuento' => 0, 'monto_final' => $inscripcion, 'estado' => 'Pendiente',
            'fecha_vencimiento' => now()->addDays(5),
        ]);
    }
    return $m->fresh();
}

function oblig(Matricula $m, string $tipo, int $n = 1): ObligacionesFinanciera
{
    return ObligacionesFinanciera::where('matricula_id', $m->id)->where('tipo', $tipo)
        ->orderBy('fecha_vencimiento')->orderBy('id')->skip($n - 1)->first();
}

beforeEach(fn() => Storage::fake('public'));

// ── El reparto ───────────────────────────────────────────────────────────────

test('reparto: matrícula de este semestre, luego las futuras, luego las cuotas en orden', function () {
    // Exoneró 2: matrícula $140, falta $140 del próximo semestre, cuotas de $220
    $r = SaldoAFavorService::distribuir(300, 140, 140, [1 => 220, 2 => 220, 3 => 220, 4 => 220, 5 => 220]);
    expect($r['matricula'])->toBe(140.0)->and($r['reserva'])->toBe(140.0)
        ->and($r['cuotas'])->toBe([1 => 20.0])->and($r['sobrante'])->toBe(0.0);

    // Exoneró 3: la matrícula de toda la carrera ($280) en un semestre, cuotas de $440
    $r = SaldoAFavorService::distribuir(300, 280, 0, [1 => 440, 2 => 440, 3 => 440, 4 => 440, 5 => 440]);
    expect($r['matricula'])->toBe(280.0)->and($r['reserva'])->toBe(0.0)->and($r['cuotas'])->toBe([1 => 20.0]);

    // Pago menor a la matrícula: no se reserva ni se abona nada
    $r = SaldoAFavorService::distribuir(100, 140, 140, [1 => 220]);
    expect($r['matricula'])->toBe(100.0)->and($r['reserva'])->toBe(0.0)->and($r['cuotas'])->toBe([]);

    // Cuotas en $0 (beca del 100%): lo que sobra no se pierde, queda a favor
    $r = SaldoAFavorService::distribuir(300, 280, 0, [1 => 0, 2 => 0]);
    expect($r['cuotas'])->toBe([])->and($r['sobrante'])->toBe(20.0)->and($r['queda'])->toBe(20.0);
});

// ── El caso del instituto ────────────────────────────────────────────────────

test('exoneró 2 y pagó $300: matrícula pagada, $140 adelantados y $20 a la cuota 1; el siguiente semestre ya no paga matrícula', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $aspirante = aspiranteQuePago($u, $carrera, 300);

    // Semestre 3: matrícula $280 ÷ 2 = $140, colegiatura $2,200 ÷ 2 = $1,100 (cuotas de $220)
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100);
    $r  = SaldoAFavorService::desdePagoAdmision($aspirante, $s3);

    expect($r['aplicado'])->toBe(140.0)->and($r['reservado'])->toBe(140.0)->and($r['cuotas'])->toBe([1 => 20.0])
        ->and($r['estado'])->toBe('Pagado')
        ->and(oblig($s3, 'MATRICULA')->estado)->toBe('Pagado')
        ->and(oblig($s3, 'COLEGIATURA', 1)->estado)->toBe('Parcial')
        ->and((float) oblig($s3, 'COLEGIATURA', 1)->saldo)->toBe(200.0)
        ->and(oblig($s3, 'COLEGIATURA', 2)->estado)->toBe('Pendiente')
        ->and($s3->fresh()->estado)->toBe('Habilitada');

    // Los pagos llevan la fecha, el método y el comprobante del pago original
    $pago = Pago::where('obligacion_id', oblig($s3, 'MATRICULA')->id)->first();
    expect($pago->fecha_pago->format('Y-m-d'))->toBe('2026-10-15')
        ->and($pago->comprobante_path)->toBe($aspirante->pago_comprobante_path)
        ->and($pago->saldo_a_favor_id)->not->toBeNull();

    // El pago ya no se vuelve a aplicar
    $aspirante->refresh();
    expect($aspirante->pago_aplicado_id)->toBe($pago->id)->and($aspirante->tienePagoAdmisionPorAplicar())->toBeFalse()
        ->and(SaldoAFavorService::disponibleTotal($u->id))->toBe(140.0);

    // Semestre 4: el adelanto cubre la matrícula, no toca las cuotas y el saldo se agota
    $s4 = matriculaConCuotas($u, $carrera, 140, 1100);
    $r  = SaldoAFavorService::aplicarAMatricula($s4);

    expect($r['aplicado'])->toBe(140.0)->and($r['cuotas'])->toBe([])->and($r['queda'])->toBe(0.0)
        ->and(oblig($s4, 'MATRICULA')->estado)->toBe('Pagado')
        ->and(oblig($s4, 'COLEGIATURA', 1)->estado)->toBe('Pendiente')
        ->and($s4->fresh()->estado)->toBe('Habilitada')
        ->and(SaldoAFavor::where('user_id', $u->id)->first()->estado)->toBe('agotado');
});

test('exoneró 3 y pagó $300: la matrícula de toda la carrera ($280) pagada y $20 a la cuota 1', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $aspirante = aspiranteQuePago($u, $carrera, 300);

    $s4 = matriculaConCuotas($u, $carrera, 280, 2200); // cuotas de $440
    $r  = SaldoAFavorService::desdePagoAdmision($aspirante, $s4);

    expect($r['aplicado'])->toBe(280.0)->and($r['reservado'])->toBe(0.0)->and($r['cuotas'])->toBe([1 => 20.0])
        ->and((float) oblig($s4, 'COLEGIATURA', 1)->saldo)->toBe(420.0)
        ->and(SaldoAFavorService::disponibleTotal($u->id))->toBe(0.0);
});

test('beca del 100%: lo que sobra del pago queda a favor (antes se perdía)', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $aspirante = aspiranteQuePago($u, $carrera, 300);

    $s4 = matriculaConCuotas($u, $carrera, 280, 0, 2200); // cuotas en $0
    $r  = SaldoAFavorService::desdePagoAdmision($aspirante, $s4);

    expect($r['aplicado'])->toBe(280.0)->and($r['abonado'])->toBe(0.0)->and($r['queda'])->toBe(20.0)
        ->and(SaldoAFavorService::disponibleTotal($u->id))->toBe(20.0);
});

test('regular que paga $150: $70 a la matrícula y $80 adelantados, que se van usando semestre a semestre', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $aspirante = aspiranteQuePago($u, $carrera, 150);

    $s1 = matriculaConCuotas($u, $carrera, 70, 700);
    $r  = SaldoAFavorService::desdePagoAdmision($aspirante, $s1);
    expect($r['aplicado'])->toBe(70.0)->and($r['reservado'])->toBe(80.0)->and($r['cuotas'])->toBe([]);

    $s2 = matriculaConCuotas($u, $carrera, 70, 700);
    $r  = SaldoAFavorService::aplicarAMatricula($s2);
    expect($r['aplicado'])->toBe(70.0)->and($r['queda'])->toBe(10.0)->and($r['cuotas'])->toBe([]);

    // Semestre 3: los $10 que quedan no alcanzan; se cobra el resto normalmente
    $s3 = matriculaConCuotas($u, $carrera, 70, 700);
    $r  = SaldoAFavorService::aplicarAMatricula($s3);
    expect($r['aplicado'])->toBe(10.0)->and($r['estado'])->toBe('Parcial')->and($r['faltante'])->toBe(60.0);
});

// ── Centavos ─────────────────────────────────────────────────────────────────

test('el último semestre cobra exactamente lo que falta: $280 ÷ 3 = 93.33 + 93.33 + 93.34', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();

    // Exoneró 1: cursa 3. Colegiatura de validación $2,200 ÷ 3
    $m = CalculoMatriculaService::montosSemestre($carrera, $u->id, true, 1, 0);
    expect($m['matricula'])->toBe(93.33)->and($m['colegiatura'])->toBe(733.33);

    matriculaConCuotas($u, $carrera, 93.33, 733.33);
    matriculaConCuotas($u, $carrera, 93.33, 733.33);

    $ultimo = CalculoMatriculaService::montosSemestre($carrera, $u->id, true, 1, 0);
    expect($ultimo['matricula'])->toBe(93.34)->and($ultimo['colegiatura'])->toBe(733.34);
});

test('una diferencia que no es de redondeo no se toca', function () {
    expect(CalculoMatriculaService::ajustarCentavos(93.33, 93.34))->toBe(93.34)
        ->and(CalculoMatriculaService::ajustarCentavos(70.0, 210.0))->toBe(70.0)
        ->and(CalculoMatriculaService::ajustarCentavos(70.0, 0.0))->toBe(70.0);
});

// ── Anular ───────────────────────────────────────────────────────────────────

test('anular un saldo a favor: exige motivo, deja de aplicarse y no se anula dos veces', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), $s3);
    $saldo = SaldoAFavor::where('user_id', $u->id)->first();

    expect(fn() => SaldoAFavorService::anular($saldo, 'no'))->toThrow(DomainException::class);

    SaldoAFavorService::anular($saldo, 'Se le devolvió el dinero por transferencia');
    $saldo->refresh();
    expect($saldo->estado)->toBe('anulado')->and((float) $saldo->monto_anulado)->toBe(140.0)
        ->and($saldo->disponible())->toBe(0.0)
        ->and(fn() => SaldoAFavorService::anular($saldo, 'Otra vez por error'))->toThrow(DomainException::class);

    // La siguiente matrícula se cobra normalmente
    expect(SaldoAFavorService::aplicarAMatricula(matriculaConCuotas($u, $carrera, 140, 1100)))->toBeNull();
});

test('anular la matrícula donde nació el saldo: se borra el saldo, el pago vuelve a quedar por aplicar y el comprobante no se borra', function () {
    Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('Administrador');
    $this->actingAs($admin);

    $carrera = carreraAgro();
    $u = User::factory()->create();
    $aspirante = aspiranteQuePago($u, $carrera, 300);
    Storage::disk('public')->put($aspirante->pago_comprobante_path, 'pdf');

    $s3 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::desdePagoAdmision($aspirante, $s3);

    Livewire::test(AnularMatricula::class)
        ->call('abrir', $u->id)
        ->call('seleccionarMatricula', $s3->id)
        ->set('codigoIngresado', $s3->code)
        ->call('anular');

    expect(Matricula::find($s3->id))->toBeNull()
        ->and(SaldoAFavor::where('user_id', $u->id)->exists())->toBeFalse()
        ->and($aspirante->fresh()->tienePagoAdmisionPorAplicar())->toBeTrue()
        ->and(Storage::disk('public')->exists($aspirante->pago_comprobante_path))->toBeTrue();
});

test('si el adelanto ya cubrió la matrícula siguiente, primero se anula esa', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), $s3);

    expect(SaldoAFavorService::bloqueoAnulacion($s3))->toBeNull();

    $s4 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::aplicarAMatricula($s4);

    expect(SaldoAFavorService::bloqueoAnulacion($s3))->toContain($s4->code)->toContain('Anula primero esa matrícula')
        ->and(SaldoAFavorService::bloqueoAnulacion($s4))->toBeNull();
});

test('si el saldo se anuló (devolución), la matrícula donde nació ya no se puede anular', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), $s3);
    SaldoAFavorService::anular(SaldoAFavor::where('user_id', $u->id)->first(), 'Devolución por transferencia');

    expect(SaldoAFavorService::bloqueoAnulacion($s3))->toContain('se anuló ($140.00')->toContain('ya se devolvió');
});

test('anular la matrícula devuelve el aspirante a Aprobado aunque su saldo no haya generado pagos', function () {
    Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('Administrador');
    $this->actingAs($admin);

    // Carrera sin costo: no hay nada que pagar, el dinero queda todo a favor
    $carrera = carreraAgro();
    $carrera->update(['costo_carrera' => 0, 'costo_convalidacion' => 0]);
    $u = User::factory()->create();
    $aspirante = aspiranteQuePago($u, $carrera, 300);
    $m = matriculaConCuotas($u, $carrera, 0, 0);
    SaldoAFavorService::desdePagoAdmision($aspirante, $m);
    $aspirante->update(['estado' => 'matriculado']);
    expect($aspirante->fresh()->pago_aplicado_id)->toBeNull();

    Livewire::test(AnularMatricula::class)
        ->call('abrir', $u->id)->call('seleccionarMatricula', $m->id)
        ->set('codigoIngresado', $m->code)->call('anular');

    $aspirante->refresh();
    expect($aspirante->estado)->toBe('aprobado')->and($aspirante->tienePagoAdmisionPorAplicar())->toBeTrue();
});

// ── Inscripción, cambio de carrera, reversión ────────────────────────────────

test('con inscripción configurada: matrícula, luego inscripción, luego las futuras y lo demás a la cuota 1', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100, null, 10);

    $r = SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), $s3);

    expect($r['aplicado'])->toBe(140.0)->and($r['inscripcion'])->toBe(10.0)
        ->and($r['reservado'])->toBe(140.0)->and($r['cuotas'])->toBe([1 => 10.0])
        ->and(oblig($s3, 'INSCRIPCION')->estado)->toBe('Pagado');
});

test('sin inscripción (valor en cero en Ajustes) no se toca nada: los $20 van a la cuota 1', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100); // no se crea obligación de inscripción

    $r = SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), $s3);
    expect($r['inscripcion'])->toBe(0.0)->and($r['cuotas'])->toBe([1 => 20.0]);
});

test('si cambia de carrera, el pago adelantado se aplica en la nueva', function () {
    $agro  = carreraAgro();
    $otra  = carreraAgro();
    $u = User::factory()->create();
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $agro, 300), matriculaConCuotas($u, $agro, 140, 1100));

    $enOtra = matriculaConCuotas($u, $otra, 70, 700);
    $r = SaldoAFavorService::aplicarAMatricula($enOtra);

    expect($r['aplicado'])->toBe(70.0)->and(oblig($enOtra, 'MATRICULA')->estado)->toBe('Pagado')
        ->and(SaldoAFavorService::disponibleTotal($u->id))->toBe(70.0);
});

test('deshacer lo cubierto con saldo a favor (revertir saldo de validación) devuelve el dinero al saldo', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), matriculaConCuotas($u, $carrera, 140, 1100));
    $s4 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::aplicarAMatricula($s4);
    expect(SaldoAFavor::where('user_id', $u->id)->first()->estado)->toBe('agotado');

    $devuelto = SaldoAFavorService::devolverPagos(Pago::where('obligacion_id', oblig($s4, 'MATRICULA')->id)->get());

    expect($devuelto)->toBe(140.0)
        ->and(SaldoAFavorService::disponibleTotal($u->id))->toBe(140.0)
        ->and(SaldoAFavor::where('user_id', $u->id)->first()->estado)->toBe('vigente')
        ->and(oblig($s4, 'MATRICULA')->estado)->toBe('Pendiente');
});

// ── Ficha PDF y reportes ─────────────────────────────────────────────────────

test('ficha PDF y reportes financieros muestran el saldo a favor', function () {
    foreach (['acceso_estudiantil', 'acceso_docencia', 'ver_obligaciones_financieras'] as $p) {
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), $s3);

    $ficha  = \App\Services\FichaPdfService::estudiante($u->fresh(), true);
    $bloque = collect($ficha['bloques'])->firstWhere('titulo', 'Saldo a favor (pago adelantado)');
    $totales = collect(collect($ficha['bloques'])->firstWhere('titulo', 'Totales y beneficios')['campos'])->pluck('valor', 'etiqueta');
    expect($bloque['filas'][0][4])->toBe('$140.00')
        ->and($totales['Saldo a favor'])->toStartWith('$140.00');

    $reporte = new \App\Livewire\Administration\ReportesFinancieros();
    $reporte->periodoId = $s3->periodo_id;
    $reporte->carreraId = $carrera->id;
    expect($reporte->stats()['adelantado'])->toBe(140.0)->and($reporte->stats()['estudiantes_adelanto'])->toBe(1);
});

// ── Correo ───────────────────────────────────────────────────────────────────

test('correo de la primera matrícula: cómo se aplicó el pago, la matrícula total pagada y lo abonado en cada cuota', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    $s3 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), $s3);

    $html = (new \App\Mail\MatriculaConfirmada($s3->fresh(), true))->render();

    expect($html)->toContain('Tu pago de admisión')
        ->toContain('Pagaste <strong>$300.00</strong> el 15/10/2026')
        ->toContain('Matrícula de los próximos semestres (pagada por adelantado)')
        ->toContain('Abono a la cuota 1 de colegiatura')
        ->toContain('Ya está pagada por completo')
        ->toContain('Abonado')->toContain('$200.00');
});

test('correo del semestre siguiente: la matrícula se cubrió con el pago adelantado', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    SaldoAFavorService::desdePagoAdmision(aspiranteQuePago($u, $carrera, 300), matriculaConCuotas($u, $carrera, 140, 1100));
    $s4 = matriculaConCuotas($u, $carrera, 140, 1100);
    SaldoAFavorService::aplicarAMatricula($s4);

    $html = (new \App\Mail\MatriculaConfirmada($s4->fresh(), false))->render();

    expect($html)->toContain('Tu pago adelantado')
        ->toContain('Cubierta con el pago adelantado que realizaste en admisión')
        ->not->toContain('Abonado'); // sus cuotas no tienen abonos
});

// ── Asistente ────────────────────────────────────────────────────────────────

test('asistente: la vista previa muestra la matrícula total cubierta y el abono parcial a la cuota 1', function () {
    $carrera = carreraAgro();
    $u = User::factory()->create();
    aspiranteQuePago($u, $carrera, 300);

    $w = new Matriculacion();
    $w->estudiante          = $u->fresh();
    $w->carrera_id          = $carrera->id;
    $w->semestresExonerados = 2;
    $w->montoMatricula      = 140;
    $w->montoArancel        = 1100;

    $plan = $w->planSaldo();
    expect($plan['origen'])->toBe('admision')
        ->and($plan['aplicado'])->toBe(140.0)
        ->and($plan['reserva'])->toBe(140.0)
        ->and($plan['cuotas'])->toBe([1 => ['abono' => 20.0, 'valor' => 220.0, 'pendiente' => 200.0]])
        ->and($plan['matricula_total'])->toBe(280.0)
        ->and($plan['matricula_cubierta'])->toBe(280.0)
        ->and($plan['matriculas_cubiertas'])->toBe(2)
        ->and($plan['semestres'])->toBe(2);
});

test('asistente: avisa cuando una carrera de validación no tiene Arancel Convalidación', function () {
    $carrera = carreraAgro();
    $carrera->update(['costo_convalidacion' => null]);

    $w = new Matriculacion();
    $w->carrera_id      = $carrera->id;
    $w->esConvalidacion = true;
    expect($w->sinArancelConvalidacion())->toBeTrue();

    $carrera->update(['costo_convalidacion' => 2200]);
    expect($w->sinArancelConvalidacion())->toBeFalse();
});
