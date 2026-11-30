<?php

/*
 * Cuadre de carrera: lo que corresponde pagar en toda la carrera vs lo generado.
 *  - matrícula = 10% del costo; colegiatura = costo de la carrera o Arancel Convalidación;
 *  - el pago adelantado cuenta como cubierto; retiradas e invalidadas no cuentan;
 *  - en matrículas antiguas los arrastres iban dentro de la matrícula: se descuentan;
 *  - estados: Cuadra / En curso / Falta cobrar (ya no le quedan materias) / Cobro de más.
 */

use App\Models\Carrera;
use App\Models\Convalidacion;
use App\Models\DetalleMatricula;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Periodo;
use App\Models\User;
use App\Services\CuadreCarreraService;
use App\Services\SaldoAFavorService;
use Illuminate\Support\Facades\DB;

function carreraCuadre(): Carrera
{
    return Carrera::create([
        'name' => 'Producción Agropecuaria', 'code' => 'CUA-' . uniqid(), 'costo_credito' => 100,
        'costo_carrera' => 2800, 'costo_convalidacion' => 2200, 'duracion_semestres' => 4,
        'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true,
    ]);
}

/** Matrícula con su obligación de matrícula y la colegiatura (una obligación basta para el cuadre). */
function semestreCuadre(User $u, Carrera $c, float $matricula, float $colegiatura, array $extra = []): Matricula
{
    $p = Periodo::create(['code' => 'P-CUA-' . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20']);
    $m = Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Nueva',
        'estado' => $extra['estado'] ?? 'Habilitada', 'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id]);
    foreach (['MATRICULA' => $matricula, 'COLEGIATURA' => $colegiatura] as $tipo => $monto) {
        ObligacionesFinanciera::create(['user_id' => $u->id, 'periodo_id' => $p->id, 'matricula_id' => $m->id, 'tipo' => $tipo,
            'monto_original' => $monto, 'descuento' => 0, 'monto_final' => $monto, 'estado' => 'Pendiente', 'fecha_vencimiento' => now()]);
    }
    return $m;
}

test('regular: en curso mientras le falten semestres, y cuadra al completar los 4', function () {
    $c = carreraCuadre();
    $u = User::factory()->create();

    semestreCuadre($u, $c, 70, 700);
    $q = CuadreCarreraService::enCarrera($u->id, $c);
    expect($q['estado'])->toBe('en_curso')
        ->and($q['matricula']['esperado'])->toBe(280.0)->and($q['matricula']['generado'])->toBe(70.0)
        ->and($q['colegiatura']['esperado'])->toBe(2800.0)->and($q['proceso'])->toBe('Regular');

    foreach (range(1, 3) as $i) semestreCuadre($u, $c, 70, 700);
    $q = CuadreCarreraService::enCarrera($u->id, $c);
    expect($q['estado'])->toBe('completo')->and($q['matriculas'])->toBe(4);
});

test('una matrícula repetida aparece como cobro de más', function () {
    $c = carreraCuadre();
    $u = User::factory()->create();
    foreach (range(1, 5) as $i) semestreCuadre($u, $c, 70, 700);

    $q = CuadreCarreraService::enCarrera($u->id, $c);
    expect($q['estado'])->toBe('cobro_de_mas')
        ->and($q['matricula']['diferencia'])->toBe(70.0)
        ->and($q['explicacion'])->toContain('matrícula y colegiatura');
});

test('la matrícula retirada o cancelada no cuenta (se vuelve a cobrar al reintegrarse)', function () {
    $c = carreraCuadre();
    $u = User::factory()->create();
    // En SQLite el enum no incluye 'Retirada' (se agrega solo en MySQL); 'Cancelada' sigue la misma regla
    semestreCuadre($u, $c, 70, 700, ['estado' => 'Cancelada']);
    foreach (range(1, 4) as $i) semestreCuadre($u, $c, 70, 700);

    $q = CuadreCarreraService::enCarrera($u->id, $c);
    expect($q['estado'])->toBe('completo')->and($q['retiradas'])->toBe(1);
});

test('validación directa: la colegiatura corresponde al Arancel Convalidación y el adelanto cuenta como cubierto', function () {
    $c = carreraCuadre();
    $u = User::factory()->create();
    $p = Periodo::create(['code' => 'P-CONV-' . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20']);
    $conv = Convalidacion::create(['user_id' => $u->id, 'carrera_id' => $c->id, 'periodo_id' => $p->id,
        'registrado_por' => $u->id, 'estado' => 'Confirmada']);
    $conv->forceFill(['created_at' => now()->subDay()])->save();

    // Semestre 3 de 4 con $140 de matrícula y $140 adelantados para el semestre 4
    semestreCuadre($u, $c, 140, 1100);
    \App\Models\SaldoAFavor::create(['user_id' => $u->id, 'carrera_id' => $c->id, 'origen' => 'pago_admision',
        'monto' => 140, 'estado' => 'vigente']);

    $q = CuadreCarreraService::enCarrera($u->id, $c);
    expect($q['proceso'])->toBe('Validación de conocimientos')
        ->and($q['usa_arancel_convalidacion'])->toBeTrue()
        ->and($q['colegiatura']['esperado'])->toBe(2200.0)
        ->and($q['matricula']['reservado'])->toBe(140.0)
        ->and($q['matricula']['estado'])->toBe('completo')
        ->and($q['colegiatura']['estado'])->toBe('en_curso')
        ->and($q['saldo_favor'])->toBe(140.0);
});

test('matrículas antiguas: el arrastre que iba dentro de la matrícula no se cuenta como matrícula', function () {
    $c = carreraCuadre();
    $u = User::factory()->create();
    $m = semestreCuadre($u, $c, 100, 700); // $70 de matrícula + $30 de arrastre, sin obligación ARRASTRE
    $semestre = DB::table('semestres')->insertGetId(['name' => 'Primero', 'code' => 'S-' . uniqid(), 'order' => 1,
        'carrera_id' => $c->id, 'created_at' => now(), 'updated_at' => now()]);
    $materia = DB::table('materias')->insertGetId(['semestre_id' => $semestre, 'name' => 'Suelos', 'code' => 'SU-' . uniqid(), 'credits' => 3,
        'horas_teoricas' => 48, 'horas_practicas' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $paralelo = DB::table('paralelos')->insertGetId(['name' => 'A', 'code' => 'A', 'created_at' => now(), 'updated_at' => now()]);
    DetalleMatricula::create(['asignacion' => now(), 'code' => 'D-' . uniqid(), 'tipo' => 'Arrastre', 'estado' => 'Inscrito', 'paralelo_id' => $paralelo,
        'costo_materia' => 30, 'es_repeticion' => true, 'matricula_id' => $m->id, 'materia_id' => $materia, 'user_id' => $u->id]);

    expect(CuadreCarreraService::enCarrera($u->id, $c)['matricula']['generado'])->toBe(70.0);
});

test('sin materias pendientes y con menos de lo que corresponde: falta cobrar', function () {
    $c = carreraCuadre();
    $u = User::factory()->create();
    semestreCuadre($u, $c, 70, 700);

    // La malla completa se simula: es la única parte que depende de las notas
    $calcular = new ReflectionMethod(CuadreCarreraService::class, 'calcular');
    $obligaciones = ObligacionesFinanciera::where('user_id', $u->id)->withSum('pagos as pagado', 'monto')->get();
    $q = $calcular->invoke(null, $c, ['es_convalidacion' => false, 'exonerados' => 0, 'cursados' => 1],
        $obligaciones, [], 0.0, 0, fn() => true);

    expect($q['estado'])->toBe('falta_cobrar')->and($q['explicacion'])->toContain('saldo de validación');
});

test('el reporte de la carrera lista solo los descuadres, del más grave al menos grave', function () {
    $c = carreraCuadre();
    $bien  = User::factory()->create(['name' => 'Ana Cuadra']);
    $doble = User::factory()->create(['name' => 'Beto Doble']);
    foreach (range(1, 4) as $i) semestreCuadre($bien, $c, 70, 700);
    foreach (range(1, 5) as $i) semestreCuadre($doble, $c, 70, 700);
    semestreCuadre(User::factory()->create(['name' => 'Carla Curso']), $c, 70, 700);

    $problemas = CuadreCarreraService::deCarrera($c);
    expect($problemas)->toHaveCount(1)->and($problemas[0]['estudiante']->id)->toBe($doble->id);

    $todos = CuadreCarreraService::deCarrera($c, soloProblemas: false);
    expect($todos)->toHaveCount(3)->and($todos[0]['estado'])->toBe('cobro_de_mas');

    expect(CuadreCarreraService::deCarrera($c, false, 'Ana'))->toHaveCount(1);
});

test('el panel de obligaciones y el PDF muestran el cuadre', function () {
    foreach (['acceso_estudiantil', 'acceso_docencia', 'ver_obligaciones_financieras'] as $p) {
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
    $c = carreraCuadre();
    $u = User::factory()->create();
    semestreCuadre($u, $c, 70, 700);

    $html = view('components.cuadre-carrera', ['cuadre' => CuadreCarreraService::enCarrera($u->id, $c)])->render();
    expect($html)->toContain('Cuadre de carrera · Producción Agropecuaria')->toContain('En curso')->toContain('$280.00');

    $bloque = collect(\App\Services\FichaPdfService::estudiante($u->fresh(), true)['bloques'])->firstWhere('titulo', 'Cuadre de carrera');
    expect($bloque['filas'])->toHaveCount(2)->and($bloque['filas'][0][2])->toBe('$280.00');
});
