<?php

/*
 * App móvil:
 *  - días no lectivos: aviso de hoy (feriado o clase suspendida), marca en cada clase de hoy y
 *    próximos días sin clases; misma regla que el horario web (feriados del período del
 *    estudiante y suspensiones de sus propias clases);
 *  - contrato de montos: ningún monto de la API sale como texto (formato único, App\Support\Dinero).
 */

use App\Models\AsignacionDocente;
use App\Models\Carrera;
use App\Models\DetalleMatricula;
use App\Models\DiaNoLectivo;
use App\Models\Horario;
use App\Models\Materia;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Paralelo;
use App\Models\Periodo;
use App\Models\SaldoAFavor;
use App\Models\Semestre;
use App\Models\TipoSolicitud;
use App\Models\User;
use App\Services\DiasNoLectivosEstudianteService;
use App\Services\PagoEstudianteService;
use App\Services\RepartoPagoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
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
    // Un miércoles: hay clases ese día y el anterior/siguiente son días hábiles
    Carbon::setTestNow(Carbon::parse('2026-11-25 09:00:00'));
});

afterEach(fn() => Carbon::setTestNow());

/** Estudiante matriculado en el período en curso con 2 clases el miércoles y 1 el jueves. */
function dnEscenario(): array
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    $c = Carrera::create(['name' => 'Agropecuaria', 'code' => 'AG-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true]);
    $p = Periodo::create(['code' => 'P-DN-' . uniqid(), 'description' => '2026-II', 'fecha_inicio' => '2026-09-01', 'fecha_fin' => '2027-02-28',
        'fecha_limite_matricula' => '2026-09-15', 'fecha_limite_pago' => '2026-09-20']);
    DB::table('carrera_periodo')->insert(['carrera_id' => $c->id, 'periodo_id' => $p->id, 'is_current' => true, 'is_active' => true]);
    $m = Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => 'Habilitada',
        'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id]);
    $s   = Semestre::create(['name' => 'S1', 'code' => 'S-' . uniqid(), 'order' => 1, 'creditos_minimos' => 0, 'creditos_maximos' => 40, 'is_active' => true, 'carrera_id' => $c->id]);
    $par = Paralelo::create(['name' => 'A', 'code' => 'PA-' . uniqid(), 'cupo_maximo' => 30, 'is_active' => true]);

    $clases = [];
    foreach ([['Suelos', 'Miércoles', '08:00'], ['Riego', 'Miércoles', '10:00'], ['Botánica', 'Jueves', '08:00']] as [$nombre, $dia, $hora]) {
        $mat = Materia::create(['name' => $nombre, 'code' => 'M-' . uniqid(), 'semestre_id' => $s->id, 'nota_minima_aprobacion' => 7, 'tipo' => 'Obligatoria', 'is_active' => true]);
        DetalleMatricula::create(['code' => 'D-' . uniqid(), 'matricula_id' => $m->id, 'materia_id' => $mat->id, 'paralelo_id' => $par->id,
            'user_id' => $u->id, 'tipo' => 'Normal', 'estado' => 'Inscrito']);
        $a = AsignacionDocente::create(['docente_id' => User::factory()->create()->id, 'materia_id' => $mat->id, 'periodo_id' => $p->id, 'paralelo_id' => $par->id]);
        $clases[$nombre] = Horario::create(['dia_semana' => $dia, 'hora_inicio' => $hora, 'hora_fin' => '09:59', 'materia_id' => $mat->id,
            'paralelo_id' => $par->id, 'periodo_id' => $p->id, 'asignacion_docente_id' => $a->id, 'aula' => 'A1']);
    }

    return [$u, $p, $clases, $m];
}

function dnDia(Periodo $p, string $fecha, string $nombre, string $alcance = 'global', ?int $horarioId = null, string $tipo = 'feriado'): DiaNoLectivo
{
    return DiaNoLectivo::create(['periodo_id' => $p->id, 'fecha' => $fecha, 'nombre' => $nombre, 'tipo' => $tipo,
        'alcance' => $alcance, 'horario_id' => $horarioId, 'creado_por_id' => User::factory()->create()->id]);
}

// ── Días no lectivos ──────────────────────────────────────────────────────────

test('feriado hoy: el inicio dice que no hay clases y todas sus clases de hoy salen suspendidas', function () {
    [$u, $p, $clases] = dnEscenario();
    dnDia($p, '2026-11-25', 'Fiesta de Cuenca');
    Sanctum::actingAs($u);

    $this->getJson('/api/estudiante/dashboard')->assertOk()
        ->assertJsonPath('data.hoy.sin_clases', true)
        ->assertJsonPath('data.hoy.mensaje', 'Hoy no hay clases: Fiesta de Cuenca.')
        ->assertJsonPath('data.hoy.clases_suspendidas', [$clases['Suelos']->id, $clases['Riego']->id]);

    $miercoles = collect($this->getJson("/api/estudiante/horarios/{$p->id}")->assertOk()->json('data.horarios_por_dia.Miércoles'));
    expect($miercoles->pluck('suspendida_hoy')->all())->toBe([true, true])
        ->and($miercoles->pluck('motivo_hoy')->unique()->all())->toBe(['Fiesta de Cuenca'])
        ->and($miercoles->pluck('hora_inicio')->all())->toBe(['08:00', '10:00']); // hora local, no fecha UTC

    // El jueves no está afectado
    $jueves = $this->getJson("/api/estudiante/horarios/{$p->id}")->json('data.horarios_por_dia.Jueves');
    expect($jueves[0]['suspendida_hoy'])->toBeFalse();
});

test('clase suspendida hoy: solo esa clase, con su materia y hora', function () {
    [$u, $p, $clases] = dnEscenario();
    dnDia($p, '2026-11-25', 'Docente en capacitación', 'horario', $clases['Riego']->id, 'suspension');
    Sanctum::actingAs($u);

    $this->getJson('/api/estudiante/dashboard')->assertOk()
        ->assertJsonPath('data.hoy.sin_clases', false)
        ->assertJsonPath('data.hoy.mensaje', 'Hoy no se dicta tu clase de Riego (10:00): Docente en capacitación.')
        ->assertJsonPath('data.hoy.clases_suspendidas', [$clases['Riego']->id]);

    $miercoles = collect($this->getJson("/api/estudiante/horarios/{$p->id}")->json('data.horarios_por_dia.Miércoles'))->keyBy('materia');
    expect($miercoles['Suelos']['suspendida_hoy'])->toBeFalse()->and($miercoles['Riego']['suspendida_hoy'])->toBeTrue();
});

test('próximos días sin clases: con anticipación y solo lo que le afecta', function () {
    [$u, $p, $clases] = dnEscenario();
    dnDia($p, '2026-11-26', 'Suspensión de Botánica', 'horario', $clases['Botánica']->id, 'suspension'); // mañana, su clase
    dnDia($p, '2026-12-02', 'Feriado');                                                                   // dentro de 2 semanas
    dnDia($p, '2026-12-25', 'Navidad');                                                                   // muy lejos: aún no
    $otroPeriodo = Periodo::create(['code' => 'P-OTRO', 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20']);
    dnDia($otroPeriodo, '2026-11-27', 'Feriado de otro período');                                         // no es su período
    $ajeno = Horario::create(['dia_semana' => 'Viernes', 'hora_inicio' => '08:00', 'hora_fin' => '10:00',
        'materia_id' => $clases['Suelos']->materia_id, 'paralelo_id' => Paralelo::create(['name' => 'B', 'code' => 'PB-' . uniqid(), 'cupo_maximo' => 30, 'is_active' => true])->id,
        'periodo_id' => $p->id, 'asignacion_docente_id' => $clases['Suelos']->asignacion_docente_id]);
    dnDia($p, '2026-11-27', 'Clase de otro paralelo', 'horario', $ajeno->id, 'suspension');              // no es su clase
    Sanctum::actingAs($u);

    $proximos = collect($this->getJson('/api/estudiante/dashboard')->assertOk()->json('data.no_lectivos_proximos'));
    expect($proximos->pluck('nombre')->all())->toBe(['Suspensión de Botánica', 'Feriado'])
        ->and($proximos[0]['mensaje'])->toBe('El jueves 26/11 no se dicta tu clase de Botánica (08:00): Suspensión de Botánica.')
        ->and($proximos[1]['mensaje'])->toBe('El miércoles 02/12 no hay clases: Feriado.')
        ->and($proximos[1]['clases'])->toHaveCount(2)  // sus dos clases de los miércoles
        ->and($this->getJson('/api/estudiante/dashboard')->json('data.hoy'))->toBeNull();
});

test('el servicio usa la misma regla que el horario web para hoy', function () {
    [$u, $p, $clases] = dnEscenario();
    dnDia($p, '2026-11-25', 'Fiesta');
    $hoy = DiasNoLectivosEstudianteService::hoy(DiasNoLectivosEstudianteService::proximos($u->id, $p->id));

    expect($hoy['sin_clases'])->toBeTrue()->and($hoy['dia'])->toBe('Miércoles');
});

// ── Contrato de montos ────────────────────────────────────────────────────────

/** Recorre la respuesta y junta los montos que salieron como texto (no debe haber ninguno). */
function dnMontosComoTexto(mixed $datos, string $ruta = ''): array
{
    $malos = [];
    foreach ((array) $datos as $clave => $valor) {
        $aqui = ltrim($ruta . '.' . $clave, '.');
        if (is_array($valor)) {
            $malos = [...$malos, ...dnMontosComoTexto($valor, $aqui)];
        } elseif (is_string($clave)
            && preg_match('/^(monto|precio|saldo|descuento|deuda|pagado|pendiente|por_generar|por_enviar|maximo|en_revision|a_saldo_a_favor|otros_pendientes|falta_total|total_pagado|total_por_pagar)/', $clave)
            && is_string($valor)) {
            $malos[] = "{$aqui} = \"{$valor}\"";
        }
    }
    return $malos;
}

test('ningún monto de la API sale como texto', function () {
    [$u, $p, , $m] = dnEscenario();
    $mat   = ObligacionesFinanciera::create(['user_id' => $u->id, 'periodo_id' => $p->id, 'matricula_id' => $m->id, 'tipo' => 'MATRICULA',
        'monto_original' => 280, 'descuento' => 0, 'monto_final' => 280, 'estado' => 'Pendiente', 'fecha_vencimiento' => now()->addDays(5)]);
    $cuota = ObligacionesFinanciera::create(['user_id' => $u->id, 'periodo_id' => $p->id, 'matricula_id' => $m->id, 'tipo' => 'COLEGIATURA',
        'monto_original' => 100, 'descuento' => 10, 'monto_final' => 90, 'estado' => 'Pendiente', 'fecha_vencimiento' => now()->addDays(30)]);
    RepartoPagoService::registrarEnCaja($u->id, $cuota->id, ['monto' => 50.5, 'metodo_pago' => 'Efectivo']);
    PagoEstudianteService::registrar($u, $cuota->id, ['monto' => 20, 'metodo_pago' => 'Transferencia'], UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));
    SaldoAFavor::create(['user_id' => $u->id, 'carrera_id' => $m->carrera_id, 'origen' => SaldoAFavor::ORIGEN_RETIRO,
        'monto' => 15.25, 'metodo_pago' => 'Efectivo', 'estado' => SaldoAFavor::ESTADO_VIGENTE]);
    TipoSolicitud::create(['nombre' => 'Certificado', 'precio' => 5, 'requiere_documento' => false, 'is_active' => true]);
    Sanctum::actingAs($u);

    $rutas = ['/api/estudiante/dashboard', '/api/estudiante/obligaciones/resumen', '/api/estudiante/obligaciones',
        "/api/estudiante/obligaciones/{$cuota->id}/historial", "/api/estudiante/obligaciones/{$mat->id}/reparto?monto=100",
        '/api/estudiante/solicitudes/tipos', '/api/estudiante/solicitudes', '/api/estudiante/perfil'];

    foreach ($rutas as $ruta) {
        $json = $this->getJson($ruta)->assertOk()->json();
        expect(dnMontosComoTexto($json))->toBe([], "Montos como texto en {$ruta}");
    }

    // Y los montos llegan como número con sus decimales
    expect($this->getJson("/api/estudiante/obligaciones/{$cuota->id}/historial")->json('data.obligacion.descuento'))->toEqual(10)
        ->and($this->getJson('/api/estudiante/obligaciones/resumen')->json('data.saldo_a_favor'))->toEqual(15.25);
});
