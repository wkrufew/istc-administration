<?php

/*
 * Fase 4: comprobantes y documentos personales en el disco privado.
 *  - lo nuevo se guarda en privado; se abre solo con enlace firmado que vence;
 *  - el enlace no sirve si se altera, si venció o si apunta fuera de las carpetas privadas;
 *  - mientras se trasladan, lo viejo se sigue abriendo desde el disco público;
 *  - el comando traslada lo existente sin pisar nada, actualiza el expediente y se puede revertir.
 */

use App\Models\Carrera;
use App\Models\ExpedienteDocumento;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Periodo;
use App\Models\User;
use App\Services\PagoEstudianteService;
use App\Support\ArchivoPrivado;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();
    foreach (['acceso_estudiantil', 'ver_obligaciones_financieras'] as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])->syncPermissions(['acceso_estudiantil', 'ver_obligaciones_financieras']);
});

function apEstudianteConCuota(): array
{
    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Estudiante');
    $c = Carrera::create(['name' => 'Agro', 'code' => 'AG-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true]);
    $p = Periodo::create(['code' => 'P-AP-' . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20']);
    $m = Matricula::create(['fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Renovacion', 'estado' => 'Habilitada',
        'periodo_id' => $p->id, 'carrera_id' => $c->id, 'user_id' => $u->id]);
    $ob = ObligacionesFinanciera::create(['user_id' => $u->id, 'periodo_id' => $p->id, 'matricula_id' => $m->id, 'tipo' => 'COLEGIATURA',
        'monto_original' => 100, 'descuento' => 0, 'monto_final' => 100, 'estado' => 'Pendiente', 'fecha_vencimiento' => now()->addDays(10)]);
    return [$u, $ob];
}

test('un comprobante nuevo se guarda en el disco privado, no en el público', function () {
    [$u, $ob] = apEstudianteConCuota();
    $pago = PagoEstudianteService::registrar($u, $ob->id, ['monto' => 50, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));

    Storage::disk('local')->assertExists($pago->comprobante_path);
    Storage::disk('public')->assertMissing($pago->comprobante_path);
});

test('el enlace firmado abre el archivo; alterado, vencido o sin firma no', function () {
    Storage::disk('local')->put('pagos/comprobantes/c1.pdf', '%PDF-1.4 uno');
    Storage::disk('local')->put('pagos/comprobantes/c2.pdf', '%PDF-1.4 dos');

    $url = ArchivoPrivado::url('pagos/comprobantes/c1.pdf');
    expect($this->get($url)->assertOk()->streamedContent())->toBe('%PDF-1.4 uno');

    // Cambiar la ruta para ver otro archivo rompe la firma (mensaje claro, sin redirigir)
    $this->get(str_replace('c1.pdf', 'c2.pdf', $url))->assertForbidden()->assertSee('El enlace del documento venció o no es válido');
    // Sin firma
    $this->get('/archivo?ruta=pagos/comprobantes/c1.pdf')->assertForbidden();
    // Vencido
    $this->travel(ArchivoPrivado::MINUTOS + 1)->minutes();
    $this->get($url)->assertForbidden();
});

test('aun firmado, solo abre carpetas privadas (ni logos ni rutas con ..)', function () {
    Storage::disk('public')->put('settings/logo.png', 'logo');
    Storage::disk('local')->put('expediente/1/cedula/x.pdf', 'otro sistema');

    foreach (['settings/logo.png', 'pagos/../expediente/1/cedula/x.pdf', 'expediente/1/cedula/x.pdf'] as $ruta) {
        $this->get(URL::temporarySignedRoute('archivo.privado', now()->addMinutes(5), ['ruta' => $ruta]))->assertNotFound();
    }
});

test('un archivo viejo que aún está en el disco público se sigue abriendo', function () {
    Storage::disk('public')->put('aspirantes/7/cedula/vieja.pdf', '%PDF-1.4 vieja');

    expect($this->get(ArchivoPrivado::url('aspirantes/7/cedula/vieja.pdf'))->assertOk()->streamedContent())->toBe('%PDF-1.4 vieja');
});

test('borrar limpia el archivo esté en el disco privado o en el público', function () {
    Storage::disk('local')->put('becas/documentos/a.pdf', 'a');
    Storage::disk('public')->put('becas/documentos/b.pdf', 'b');

    ArchivoPrivado::borrar('becas/documentos/a.pdf');
    ArchivoPrivado::borrar('becas/documentos/b.pdf');

    Storage::disk('local')->assertMissing('becas/documentos/a.pdf');
    Storage::disk('public')->assertMissing('becas/documentos/b.pdf');
});

test('el traslado mueve solo lo personal, no pisa nada, actualiza el expediente y se puede revertir', function () {
    $u = User::factory()->create();
    Storage::disk('public')->put('pagos/comprobantes/p.pdf', 'pago');
    Storage::disk('public')->put('aspirantes/3/cedula/c.pdf', 'cedula');
    Storage::disk('public')->put('users/' . $u->id . '/conadis/d.pdf', 'conadis');
    Storage::disk('public')->put('settings/logo.png', 'logo');                       // público: se queda
    Storage::disk('public')->put('users-data/profile-photos/f.jpg', 'foto');        // público: se queda
    Storage::disk('public')->put('retiros/9/r.pdf', 'nuevo');
    Storage::disk('local')->put('retiros/9/r.pdf', 'ya estaba');                     // no se pisa
    $exp = ExpedienteDocumento::create(['user_id' => $u->id, 'tipo' => 'cedula', 'archivo_path' => 'aspirantes/3/cedula/c.pdf',
        'disco' => 'public', 'nombre_original' => 'c.pdf', 'estado' => 'aprobado', 'origen' => 'admision', 'vigente' => true]);

    Artisan::call('archivos:privatizar');

    foreach (['pagos/comprobantes/p.pdf', 'aspirantes/3/cedula/c.pdf', 'users/' . $u->id . '/conadis/d.pdf'] as $r) {
        Storage::disk('local')->assertExists($r);
        Storage::disk('public')->assertMissing($r);
    }
    Storage::disk('public')->assertExists('settings/logo.png');
    Storage::disk('public')->assertExists('users-data/profile-photos/f.jpg');
    expect(Storage::disk('local')->get('retiros/9/r.pdf'))->toBe('ya estaba');
    expect($exp->fresh()->disco)->toBe('local');

    // Repetirlo no hace nada nuevo
    Artisan::call('archivos:privatizar');
    Storage::disk('local')->assertExists('pagos/comprobantes/p.pdf');

    // Revertir los devuelve al disco público
    Artisan::call('archivos:privatizar', ['--revertir' => true]);
    Storage::disk('public')->assertExists('pagos/comprobantes/p.pdf');
    Storage::disk('local')->assertMissing('pagos/comprobantes/p.pdf');
    expect($exp->fresh()->disco)->toBe('public');
});

test('el traslado incluye los documentos del personal y las validaciones antiguas, y el expediente sigue abriéndolos', function () {
    $u = User::factory()->create();
    Storage::disk('public')->put('documentos-personal/cv.pdf', '%PDF-1.4 cv');
    Storage::disk('public')->put('convalidaciones/vieja.pdf', 'validacion');
    $exp = ExpedienteDocumento::create(['user_id' => $u->id, 'tipo' => 'hoja_vida', 'archivo_path' => 'documentos-personal/cv.pdf',
        'disco' => 'public', 'nombre_original' => 'cv.pdf', 'estado' => 'aprobado', 'origen' => 'secretaria', 'vigente' => true]);

    Artisan::call('archivos:privatizar');

    foreach (['documentos-personal/cv.pdf', 'convalidaciones/vieja.pdf'] as $r) {
        Storage::disk('local')->assertExists($r);
        Storage::disk('public')->assertMissing($r);
    }
    expect($exp->fresh()->disco)->toBe('local');
    expect(Storage::disk($exp->fresh()->disco)->get($exp->archivo_path))->toBe('%PDF-1.4 cv');
});

test('app: el historial trae el enlace firmado del comprobante y abre', function () {
    [$u, $ob] = apEstudianteConCuota();
    $pago = PagoEstudianteService::registrar($u, $ob->id, ['monto' => 50, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));
    Sanctum::actingAs($u);

    $url = collect($this->getJson("/api/estudiante/obligaciones/{$ob->id}/historial")->assertOk()->json('data.pagos'))
        ->firstWhere('id', $pago->id)['comprobante_url'];

    expect($url)->toContain('/archivo?')->toContain('signature=')->not->toContain('/storage/');
    $this->get($url)->assertOk();
});

test('portal web: el enlace del comprobante ya no es la carpeta pública', function () {
    [$u, $ob] = apEstudianteConCuota();
    PagoEstudianteService::registrar($u, $ob->id, ['monto' => 50, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));
    \Illuminate\Support\Facades\DB::connection()->getPdo()->sqliteCreateFunction('FIELD',
        fn($valor, ...$lista) => ($i = array_search($valor, $lista, true)) === false ? 0 : $i + 1);
    $this->actingAs($u);

    \Livewire\Livewire::test(\App\Livewire\Estudiante\ObligacionesFinancieras::class)
        ->call('abrirHistorial', $ob->id)
        ->assertSee('/archivo?expires=')
        ->assertSee('signature=')
        ->assertDontSee('/storage/pagos/');
});
