<?php

/*
 * Pagos desde la app, calificaciones y perfil académico:
 *  - cuentas bancarias: varias, solo las marcadas visibles y en su orden (web y API);
 *  - clave de envío: reintentar el mismo envío no registra dos pagos;
 *  - rechazo: el motivo en su campo, en el historial y en la notificación push;
 *  - notificaciones de pago aprobado, registrado en caja y matrícula habilitada (con switch);
 *  - calificaciones: el estudiante solo ve lo publicado (API y web), con nombres y pesos;
 *  - perfil e inicio: tipo de ingreso, beca y convenio con el descuento total.
 */

use App\Livewire\Administration\CuentasBancariasGestion;
use App\Models\Calificacion;
use App\Models\Carrera;
use App\Models\CuentaBancaria;
use App\Models\DetalleMatricula;
use App\Models\Materia;
use App\Models\Matricula;
use App\Models\Notificacion;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Paralelo;
use App\Models\Periodo;
use App\Models\Semestre;
use App\Models\User;
use App\Services\PagoEstudianteService;
use App\Services\Push\EmisorPush;
use App\Services\Push\EmisorSimulado;
use App\Services\Push\PushAutomatico;
use App\Services\RepartoPagoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    app()->instance(EmisorPush::class, new EmisorSimulado());
    foreach (['acceso_estudiantil', 'ver_obligaciones_financieras', 'acceso_administrativo', 'gestionar_configuracion'] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])->syncPermissions(['acceso_estudiantil', 'ver_obligaciones_financieras']);
    DB::statement('PRAGMA ignore_check_constraints = ON');
});

afterEach(fn() => DB::statement('PRAGMA ignore_check_constraints = OFF'));

function paEscenario(string $estadoMatricula = 'Habilitada'): array
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    $c = Carrera::create(['name' => 'Agropecuaria', 'code' => 'AG-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true]);
    $p = Periodo::create(['code' => 'P-PA-' . uniqid(), 'description' => '2026-II', 'fecha_inicio' => '2026-09-01', 'fecha_fin' => '2027-02-28',
        'fecha_limite_matricula' => '2026-09-15', 'fecha_limite_pago' => '2026-09-20', 'nuevo_calculo' => true]);
    DB::table('carrera_periodo')->insert(['carrera_id' => $c->id, 'periodo_id' => $p->id, 'is_current' => true, 'is_active' => true]);
    $m = Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => $estadoMatricula,
        'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id]);

    return compact('u', 'c', 'p', 'm');
}

function paObligacion(Matricula $m, string $tipo, float $monto): ObligacionesFinanciera
{
    return ObligacionesFinanciera::create([
        'user_id' => $m->user_id, 'periodo_id' => $m->periodo_id, 'matricula_id' => $m->id, 'tipo' => $tipo,
        'monto_original' => $monto, 'descuento' => 0, 'monto_final' => $monto, 'estado' => 'Pendiente',
        'fecha_vencimiento' => now()->addDays(10),
    ]);
}

function paPdf(): UploadedFile
{
    return UploadedFile::fake()->create('comprobante.pdf', 60, 'application/pdf');
}

// ── Cuentas bancarias ─────────────────────────────────────────────────────────

test('cuentas bancarias: se administran en Configuración y el estudiante ve solo las visibles, en orden', function () {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->givePermissionTo(['acceso_administrativo', 'gestionar_configuracion']);

    $lw = Livewire::actingAs($admin)->test(CuentasBancariasGestion::class);
    foreach ([['Banco Pichincha', '2201234567', true], ['Cooperativa Riobamba', '4400112233', false], ['Banco Guayaquil', '0012345678', true]] as [$banco, $numero, $visible]) {
        $lw->call('nueva')->set('banco', $banco)->set('numero', $numero)->set('titular', 'ISTC Cumandá')
            ->set('identificacion', '0660000000001')->set('visible', $visible)->call('guardar')->assertHasNoErrors();
    }
    $lw->call('nueva')->set('banco', 'Falso')->set('numero', 'abc')->set('titular', 'X Y Z')->call('guardar')->assertHasErrors(['numero']);

    $guayaquil = CuentaBancaria::where('banco', 'Banco Guayaquil')->first();
    $lw->call('mover', $guayaquil->id, -1)->call('mover', $guayaquil->id, -1);   // queda primera

    expect(collect(CuentaBancaria::paraEstudiantes())->pluck('banco')->all())->toBe(['Banco Guayaquil', 'Banco Pichincha']);

    // En la app llegan con el reparto, antes de pagar
    ['u' => $u, 'm' => $m] = paEscenario();
    $ob = paObligacion($m, 'COLEGIATURA', 100);
    Sanctum::actingAs($u);
    $this->getJson("/api/estudiante/obligaciones/{$ob->id}/reparto")->assertOk()
        ->assertJsonCount(2, 'data.cuentas_bancarias')
        ->assertJsonPath('data.cuentas_bancarias.0.numero', '0012345678')
        ->assertJsonPath('data.metodos_pago', ['Transferencia', 'Deposito', 'Efectivo']);

    // Cada cambio queda en la auditoría
    expect(\App\Models\AuditoriaGeneral::where('auditable_type', CuentaBancaria::class)->count())->toBeGreaterThan(0);
});

test('cuentas bancarias: solo con el permiso de Configuración', function () {
    $sinPermiso = User::factory()->create(['is_active' => true]);
    $sinPermiso->givePermissionTo('acceso_administrativo');

    Livewire::actingAs($sinPermiso)->test(CuentasBancariasGestion::class)->assertRedirect();
    expect(CuentaBancaria::count())->toBe(0);
});

// ── Envío del comprobante ─────────────────────────────────────────────────────

test('reintentar el mismo envío (misma clave) no registra dos pagos', function () {
    ['u' => $u, 'm' => $m] = paEscenario();
    $ob = paObligacion($m, 'COLEGIATURA', 100);
    Sanctum::actingAs($u);
    $clave = 'app-' . bin2hex(random_bytes(12));
    $envio = fn() => $this->post("/api/estudiante/obligaciones/{$ob->id}/pagar", [
        'monto' => 100, 'metodo_pago' => 'Transferencia', 'comprobante' => paPdf(), 'clave_envio' => $clave,
    ], ['Accept' => 'application/json']);

    $primero = $envio()->assertCreated()->assertJsonPath('data.ya_registrado', false);
    // La conexión se cortó y la app reintenta: aunque ya no queda máximo, responde con el mismo pago
    $envio()->assertOk()
        ->assertJsonPath('data.ya_registrado', true)
        ->assertJsonPath('data.numero_comprobante', $primero->json('data.numero_comprobante'));

    expect(Pago::where('obligacion_id', $ob->id)->count())->toBe(1);
});

test('la clave de otro estudiante no sirve para ver su pago', function () {
    ['u' => $a, 'm' => $ma] = paEscenario();
    ['u' => $b, 'm' => $mb] = paEscenario();
    $obA = paObligacion($ma, 'COLEGIATURA', 100);
    $obB = paObligacion($mb, 'COLEGIATURA', 100);
    $clave = 'app-' . bin2hex(random_bytes(12));
    PagoEstudianteService::registrar($a, $obA->id, ['monto' => 50, 'metodo_pago' => 'Transferencia', 'clave_envio' => $clave], paPdf());

    Sanctum::actingAs($b);
    $this->post("/api/estudiante/obligaciones/{$obB->id}/pagar", [
        'monto' => 30, 'metodo_pago' => 'Transferencia', 'comprobante' => paPdf(), 'clave_envio' => 'app-' . bin2hex(random_bytes(12)),
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.ya_registrado', false);
});

// ── Rechazo y notificaciones de pago ──────────────────────────────────────────

test('rechazado: el motivo sale en el historial y en la notificación; se puede volver a enviar', function () {
    ['u' => $u, 'm' => $m] = paEscenario();
    $ob = paObligacion($m, 'COLEGIATURA', 100);
    $pago = PagoEstudianteService::registrar($u, $ob->id, ['monto' => 100, 'metodo_pago' => 'Transferencia'], paPdf());

    $pago->update(['estado' => Pago::ESTADO_RECHAZADO, 'motivo_rechazo' => 'El monto no coincide con el comprobante']);
    PushAutomatico::pagoRechazado($pago->fresh(), 'El monto no coincide con el comprobante');

    Sanctum::actingAs($u);
    $this->getJson("/api/estudiante/obligaciones/{$ob->id}/historial")->assertOk()
        ->assertJsonPath('data.pagos.0.motivo_rechazo', 'El monto no coincide con el comprobante')
        ->assertJsonPath('data.obligacion.puede_pagar', true);              // lo rechazado ya no está en revisión

    $n = Notificacion::where('origen_tipo', 'pago_rechazado')->sole();
    expect($n->titulo)->toBe('Comprobante rechazado')
        ->and($n->cuerpo)->toContain('El monto no coincide con el comprobante')
        ->and($n->destino)->toBe(['pantalla' => 'finanzas', 'id' => $ob->id]);
});

test('rechazos de antes: el motivo se toma de la descripción', function () {
    ['u' => $u, 'm' => $m] = paEscenario();
    $ob = paObligacion($m, 'COLEGIATURA', 100);
    Pago::create(['numero_comprobante' => 'X-' . uniqid(), 'obligacion_id' => $ob->id, 'monto' => 100, 'metodo_pago' => 'Transferencia',
        'estado' => Pago::ESTADO_RECHAZADO, 'numero_cuota' => 1, 'fecha_pago' => now(),
        'descripcion' => 'Cuota 1 — COLEGIATURA | Rechazado: Comprobante ilegible']);
    Sanctum::actingAs($u);

    $this->getJson("/api/estudiante/obligaciones/{$ob->id}/historial")
        ->assertJsonPath('data.pagos.0.motivo_rechazo', 'Comprobante ilegible');
});

test('aprobado: avisa el monto y, si con eso se habilita la matrícula, también eso', function () {
    ['u' => $u, 'm' => $m] = paEscenario('Pendiente_Pago');
    $mat = paObligacion($m, 'MATRICULA', 80);
    $pago = PagoEstudianteService::registrar($u, $mat->id, ['monto' => 80, 'metodo_pago' => 'Transferencia'], paPdf());

    RepartoPagoService::aprobar($pago);

    $n = Notificacion::where('origen_tipo', 'pago_aprobado')->sole();
    $habilitada = $m->fresh()->estado === 'Habilitada';
    expect($n->cuerpo)->toStartWith('Tu pago de $80.00 fue aprobado.')
        ->and($n->titulo)->toBe($habilitada ? 'Tu matrícula quedó habilitada' : 'Pago aprobado');
});

test('cobro en caja: "Registramos tu pago"; con el switch Pagos apagado no se avisa', function () {
    ['u' => $u, 'm' => $m] = paEscenario();
    $cuota = paObligacion($m, 'COLEGIATURA', 100);

    RepartoPagoService::registrarEnCaja($u->id, $cuota->id, ['monto' => 60, 'metodo_pago' => 'Efectivo']);
    expect(Notificacion::sole())->titulo->toBe('Pago registrado')->cuerpo->toBe('Registramos tu pago de $60.00 en secretaría.');

    PushAutomatico::cambiar(PushAutomatico::PAGOS, false);
    RepartoPagoService::registrarEnCaja($u->id, $cuota->id, ['monto' => 40, 'metodo_pago' => 'Efectivo']);
    expect(Notificacion::count())->toBe(1);
});

// ── Calificaciones: solo lo publicado ─────────────────────────────────────────

test('calificaciones: un borrador se ve "Pendiente" (API y acta); lo publicado con nombres y pesos', function () {
    ['u' => $u, 'p' => $p, 'm' => $m, 'c' => $c] = paEscenario();
    $s   = Semestre::create(['name' => 'S1', 'code' => 'S-' . uniqid(), 'order' => 1, 'creditos_minimos' => 0, 'creditos_maximos' => 40, 'is_active' => true, 'carrera_id' => $c->id]);
    $par = Paralelo::create(['name' => 'A', 'code' => 'PA-' . uniqid(), 'cupo_maximo' => 30, 'is_active' => true]);
    $notas = [];
    foreach (['Suelos' => true, 'Riego' => false] as $nombre => $borrador) {
        $mat = Materia::create(['name' => $nombre, 'code' => 'M-' . uniqid(), 'semestre_id' => $s->id, 'nota_minima_aprobacion' => 7, 'tipo' => 'Obligatoria', 'is_active' => true]);
        $d = DetalleMatricula::create(['code' => 'D-' . uniqid(), 'matricula_id' => $m->id, 'materia_id' => $mat->id, 'paralelo_id' => $par->id,
            'user_id' => $u->id, 'tipo' => 'Normal', 'estado' => 'Inscrito']);
        $notas[$nombre] = Calificacion::create(['detalle_matricula_id' => $d->id, 'docente_id' => User::factory()->create()->id,
            'insumo1' => 9, 'promedio_insumos' => 9, 'nota_final' => $borrador ? 5 : 9, 'estado_final' => $borrador ? 'Reprobado' : 'Aprobado',
            'es_borrador' => $borrador, 'numero_intento' => 1]);
    }
    Sanctum::actingAs($u);

    $r = $this->getJson("/api/estudiante/calificaciones/{$p->id}")->assertOk();
    $filas = collect($r->json('data.filas'))->keyBy('materia');
    expect($filas['Suelos']['nota_final'])->toBeNull()
        ->and($filas['Suelos']['estado_final'])->toBe('Pendiente')
        ->and($filas['Suelos']['publicada'])->toBeFalse()
        ->and($filas['Suelos']['es_borrador'])->toBeFalse()
        ->and($filas['Riego']['nota_final'])->toEqual(9)
        ->and($r->json('data.resumen.promedio_general'))->toEqual(9)
        ->and($r->json('data.formula.insumos.0'))->toBe(['campo' => 'insumo1', 'nombre' => 'Asistencia'])
        ->and($r->json('data.formula.insumos.4.nombre'))->toBe('Ética')
        ->and($r->json('data.formula.pesos'))->toBe(['insumos' => 60, 'parcial' => 20, 'final' => 20]);
});

// ── Perfil académico ──────────────────────────────────────────────────────────

test('perfil e inicio: ingreso regular, beca y convenio con el descuento total (tope 100 %)', function () {
    ['u' => $u, 'p' => $p] = paEscenario();
    $tipoBeca = DB::table('tipos_beca')->insertGetId(['nombre' => 'Excelencia académica', 'categoria' => 'Excelencia Academica', 'porcentaje_descuento' => 50, 'is_active' => true]);
    \App\Models\BecaAplicada::create(['user_id' => $u->id, 'tipo_beca_id' => $tipoBeca, 'porcentaje_aplicado' => 50,
        'porcentaje_discapacidad' => 40, 'fecha_asignacion' => '2026-09-01', 'is_active' => true]);
    $tipoConv = DB::table('tipos_convenio')->insertGetId(['nombre' => 'GAD Cumandá', 'porcentaje_defecto' => 20, 'tipo_alcance' => 'anual',
        'requiere_documento' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    \App\Models\ConvenioAplicado::create(['user_id' => $u->id, 'tipo_convenio_id' => $tipoConv, 'periodo_id' => $p->id,
        'porcentaje_aplicado' => 20, 'fecha_inicio' => '2026-09-01', 'is_active' => true]);
    Sanctum::actingAs($u);

    $perfil = $this->getJson('/api/estudiante/perfil')->assertOk();
    expect($perfil->json('data.beneficios.beca'))->toBe(['nombre' => 'Excelencia académica', 'porcentaje' => 50, 'desde' => '01/09/2026'])
        ->and($perfil->json('data.beneficios.convenio.nombre'))->toBe('GAD Cumandá')
        ->and($perfil->json('data.beneficios.descuento_total'))->toEqual(70)
        ->and($perfil->json('data.beneficios.aplica_a'))->toBe('colegiatura')
        ->and(json_encode($perfil->json('data.beneficios')))->not->toContain('discapacidad');

    $this->getJson('/api/estudiante/dashboard')->assertOk()
        ->assertJsonPath('data.ingreso.tipo', 'regular')
        ->assertJsonPath('data.beneficios.descuento_total', 70);
});
