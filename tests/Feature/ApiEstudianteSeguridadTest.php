<?php

/*
 * Seguridad de la API de la app móvil (fase 1):
 *  - quién entra: solo estudiantes de verdad (Super Admin nunca; Administrador solo matriculado);
 *  - las sesiones de la app vencen a los 30 días;
 *  - límites de consultas y de envíos;
 *  - pagos en revisión: nunca superan la deuda (app y portal web, mismo servicio);
 *  - archivos: extensión según el contenido y nombre no adivinable;
 *  - solicitudes solo de tipos activos; períodos solo del estudiante; 404 sin nombres internos.
 */

use App\Livewire\Estudiante\ObligacionesFinancieras;
use App\Models\Carrera;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Periodo;
use App\Models\TipoSolicitud;
use App\Models\User;
use App\Services\PagoEstudianteService;
use App\Support\ArchivoSeguro;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const PERMISOS_API = ['acceso_estudiantil', 'ver_obligaciones_financieras', 'acceso_administrativo', 'acceso_docencia'];

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local'); // fase 4: comprobantes y documentos van al disco privado
    foreach (PERMISOS_API as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);

    Role::firstOrCreate(['name' => 'Estudiante', 'guard_name' => 'web'])
        ->syncPermissions(['acceso_estudiantil', 'ver_obligaciones_financieras']);
    foreach (['Super Admin', 'Administrador'] as $r) {
        Role::firstOrCreate(['name' => $r, 'guard_name' => 'web'])->syncPermissions(PERMISOS_API);
    }
});

function apiUsuario(string $rol = 'Estudiante', array $extra = []): User
{
    $u = User::factory()->create(['is_active' => true, 'password' => bcrypt('secreta123')] + $extra);
    $u->assignRole($rol);
    return $u;
}

function apiPeriodo(): Periodo
{
    static $n = 0;
    $n++;
    return Periodo::create([
        'code' => "P-API-{$n}-" . uniqid(), 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-06-30',
        'fecha_limite_matricula' => '2026-01-15', 'fecha_limite_pago' => '2026-01-20',
    ]);
}

function apiMatricula(User $u, ?Periodo $periodo = null): Matricula
{
    $carrera = Carrera::create([
        'name' => 'Carrera API', 'code' => 'API-' . uniqid(), 'costo_credito' => 100, 'costo_carrera' => 2800,
        'duracion_semestres' => 4, 'modalidad' => 'Presencial', 'tipo' => 'Tecnologica', 'is_active' => true,
    ]);
    $periodo ??= apiPeriodo();
    return Matricula::create([
        'fecha_matricula' => now(), 'code' => 'MAT-' . uniqid(), 'tipo' => 'Nueva', 'estado' => 'Habilitada',
        'periodo_id' => $periodo->id, 'carrera_id' => $carrera->id, 'user_id' => $u->id,
    ]);
}

function apiObligacion(User $u, float $monto = 100): ObligacionesFinanciera
{
    $m = apiMatricula($u);
    return ObligacionesFinanciera::create([
        'user_id' => $u->id, 'periodo_id' => $m->periodo_id, 'matricula_id' => $m->id, 'tipo' => 'COLEGIATURA',
        'monto_original' => $monto, 'descuento' => 0, 'monto_final' => $monto, 'estado' => 'Pendiente',
        'fecha_vencimiento' => now()->addDays(10),
    ]);
}

function apiPagar(ObligacionesFinanciera $ob, float $monto, ?UploadedFile $archivo = null)
{
    return test()->postJson("/api/estudiante/obligaciones/{$ob->id}/pagar", [
        'monto' => $monto, 'metodo_pago' => 'Transferencia',
        'comprobante' => $archivo ?? UploadedFile::fake()->create('comprobante.pdf', 100, 'application/pdf'),
    ]);
}

// ── Quién entra a la app ──────────────────────────────────────────────────────

test('login: el estudiante entra y su sesión vence a los 30 días', function () {
    $u = apiUsuario();

    $r = $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'secreta123'])
        ->assertOk()->assertJsonPath('success', true)->assertJsonStructure(['token', 'expira_en', 'user']);

    $token = PersonalAccessToken::findToken($r->json('token'));
    expect($token->expires_at->diffInDays(now(), true))->toBeGreaterThan(29)->toBeLessThan(31);
});

test('login: un nuevo inicio cierra la sesión anterior de la app', function () {
    $u = apiUsuario();
    $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'secreta123'])->assertOk();
    $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'secreta123'])->assertOk();

    expect($u->tokens()->where('name', 'mobile-app')->count())->toBe(1);
});

test('login: Super Admin nunca entra; Administrador solo si está matriculado', function () {
    $super = apiUsuario('Super Admin');
    $admin = apiUsuario('Administrador');

    $this->postJson('/api/auth/login', ['email' => $super->email, 'password' => 'secreta123'])
        ->assertForbidden()->assertJsonPath('message', 'No tienes acceso al portal estudiantil.');
    $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'secreta123'])->assertForbidden();

    apiMatricula($admin);
    $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'secreta123'])->assertOk();

    expect($super->tokens()->count())->toBe(0);
});

test('cada consulta revisa que sea estudiante (un token de Administrador sin matrícula no sirve)', function () {
    Sanctum::actingAs(apiUsuario('Administrador'));
    $this->getJson('/api/estudiante/calificaciones')->assertForbidden();

    Sanctum::actingAs(apiUsuario('Super Admin'));
    $this->getJson('/api/estudiante/horarios')->assertForbidden();
});

test('un token vencido ya no sirve', function () {
    $u     = apiUsuario();
    $token = $u->createToken('mobile-app')->plainTextToken;
    PersonalAccessToken::findToken($token)->forceFill(['created_at' => now()->subDays(31)])->save();

    $this->withToken($token)->getJson('/api/estudiante/calificaciones')
        ->assertUnauthorized()->assertJsonPath('message', 'Tu sesión expiró. Inicia sesión nuevamente.');
});

test('un token con fecha de vencimiento pasada ya no sirve', function () {
    $u     = apiUsuario();
    $token = $u->createToken('mobile-app', ['*'], now()->subMinute())->plainTextToken;

    $this->withToken($token)->getJson('/api/estudiante/calificaciones')->assertUnauthorized();
});

// ── Límites ───────────────────────────────────────────────────────────────────

test('login: 5 intentos por minuto por correo; otro estudiante del mismo wifi sí puede entrar', function () {
    $a = apiUsuario();
    $b = apiUsuario();

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/auth/login', ['email' => $a->email, 'password' => 'mal'])->assertUnauthorized();
    }
    $this->postJson('/api/auth/login', ['email' => $a->email, 'password' => 'secreta123'])
        ->assertStatus(429)->assertJsonPath('success', false);

    $this->postJson('/api/auth/login', ['email' => $b->email, 'password' => 'secreta123'])->assertOk();
});

test('envíos: más de 10 por minuto se bloquean con mensaje en español', function () {
    Sanctum::actingAs(apiUsuario());

    foreach (range(1, 10) as $i) {
        $this->postJson('/api/estudiante/solicitudes', [])->assertUnprocessable();
    }
    $this->postJson('/api/estudiante/solicitudes', [])
        ->assertStatus(429)->assertJsonPath('message', 'Enviaste demasiadas solicitudes seguidas. Espera un minuto e inténtalo de nuevo.');
});

test('consultas: más de 60 por minuto se bloquean', function () {
    Sanctum::actingAs(apiUsuario());

    foreach (range(1, 60) as $i) {
        $this->getJson('/api/estudiante/solicitudes/tipos')->assertOk();
    }
    $this->getJson('/api/estudiante/solicitudes/tipos')->assertStatus(429);
});

// ── Pagos en revisión ─────────────────────────────────────────────────────────

test('app: los pagos en revisión nunca superan la deuda', function () {
    $u  = apiUsuario();
    $ob = apiObligacion($u, 100);
    Sanctum::actingAs($u);

    apiPagar($ob, 60)->assertCreated();
    apiPagar($ob, 60)->assertUnprocessable()
        ->assertJsonPath('errors.monto.0', 'Ya tienes $60.00 en revisión. Como máximo puedes enviar $40.00.');
    apiPagar($ob, 40)->assertCreated();
    apiPagar($ob, 0.01)->assertUnprocessable();

    expect(Pago::where('obligacion_id', $ob->id)->sum('monto'))->toEqual(100)
        ->and($ob->fresh()->estado)->toBe('Parcial');
});

test('app: un pago rechazado vuelve a liberar ese monto', function () {
    $u  = apiUsuario();
    $ob = apiObligacion($u, 100);
    Sanctum::actingAs($u);

    apiPagar($ob, 100)->assertCreated();
    Pago::where('obligacion_id', $ob->id)->update(['estado' => Pago::ESTADO_RECHAZADO]);

    apiPagar($ob, 100)->assertCreated();
});

test('app: el comprobante se guarda con nombre aleatorio y la extensión de su contenido', function () {
    $u  = apiUsuario();
    $ob = apiObligacion($u, 100);
    Sanctum::actingAs($u);

    // Un nombre .php lo frena la validación de Laravel (mimes)
    apiPagar($ob, 10, UploadedFile::fake()->image('shell.php'))->assertUnprocessable();

    // Una imagen PNG que llega llamada ".jpg" se guarda como .png (manda el contenido, no el nombre)
    $png = UploadedFile::fake()->image('real.png');
    apiPagar($ob, 50, new UploadedFile($png->getRealPath(), 'comprobante.jpg', null, null, true))->assertCreated();
    apiPagar($ob, 50)->assertCreated();

    $rutas = Pago::where('obligacion_id', $ob->id)->pluck('comprobante_path');
    expect($rutas[0])->toMatch('#^pagos/comprobantes/comprobante_[A-Za-z0-9]{40}\.png$#')
        ->and($rutas[1])->toMatch('#^pagos/comprobantes/comprobante_[A-Za-z0-9]{40}\.pdf$#')
        ->and($rutas->implode(' '))->not->toContain($u->cedula ?? '#')->not->toContain('.php');
    Storage::disk('local')->assertExists($rutas->all()); // disco privado (fase 4)
});

test('app: pagar exige el permiso de obligaciones, como la web', function () {
    $u = apiUsuario();
    $u->givePermissionTo('acceso_estudiantil');
    $u->roles()->first()->revokePermissionTo('ver_obligaciones_financieras');
    $ob = apiObligacion($u->fresh(), 100);
    Sanctum::actingAs($u->fresh());

    apiPagar($ob, 10)->assertForbidden();
    expect(Pago::count())->toBe(0);
});

test('app: no se puede pagar la obligación de otro estudiante y el 404 no revela nombres internos', function () {
    $otro = apiUsuario();
    $ob   = apiObligacion($otro, 100);
    Sanctum::actingAs(apiUsuario());

    $r = apiPagar($ob, 10)->assertNotFound()->assertJsonPath('message', 'No se encontró lo que buscas.');
    expect($r->getContent())->not->toContain('App\\\\Models')->not->toContain('ObligacionesFinanciera');
    expect(Pago::count())->toBe(0);
    $this->getJson("/api/estudiante/obligaciones/{$ob->id}/historial")->assertNotFound();
});

test('web: el portal del estudiante aplica el mismo tope', function () {
    $u  = apiUsuario();
    $ob = apiObligacion($u, 100);
    PagoEstudianteService::registrar($u, $ob->id, ['monto' => 70, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'));

    // La pantalla ordena con FIELD() de MySQL; en la base de pruebas (SQLite) se simula
    \Illuminate\Support\Facades\DB::connection()->getPdo()->sqliteCreateFunction('FIELD',
        fn($valor, ...$lista) => ($i = array_search($valor, $lista, true)) === false ? 0 : $i + 1);

    $this->actingAs($u);
    Livewire::test(ObligacionesFinancieras::class)
        ->call('abrirModalPago', $ob->id)
        ->assertSet('disponiblePago', 30.0)
        ->assertSet('enRevisionPago', 70.0)
        ->set('montoPago', 50)
        ->set('comprobante', UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'))
        ->call('guardarPago')
        ->assertHasErrors('montoPago')
        ->set('montoPago', 30)
        ->call('guardarPago')
        ->assertHasNoErrors();

    expect(Pago::where('obligacion_id', $ob->id)->sum('monto'))->toEqual(100);

    // Ya no queda nada por enviar: el modal ni se abre
    Livewire::test(ObligacionesFinancieras::class)
        ->call('abrirModalPago', $ob->id)
        ->assertSet('obligacionSeleccionada', null);
});

test('servicio: si falla el registro, el archivo subido no queda huérfano', function () {
    $u  = apiUsuario();
    $ob = apiObligacion($u, 100);

    expect(fn() => PagoEstudianteService::registrar($u, $ob->id, ['monto' => 500, 'metodo_pago' => 'Transferencia'],
        UploadedFile::fake()->create('c.pdf', 50, 'application/pdf')))->toThrow(ValidationException::class);

    expect(Storage::disk('local')->allFiles('pagos/comprobantes'))->toBe([]);
});

// ── Archivos ──────────────────────────────────────────────────────────────────

/** Archivo real en disco (los "fake" de Laravel deducen el tipo por el nombre, no por el contenido). */
function apiArchivoReal(string $nombre, string $contenido): UploadedFile
{
    $ruta = tempnam(sys_get_temp_dir(), 'api');
    file_put_contents($ruta, $contenido);
    return new UploadedFile($ruta, $nombre, null, null, true);
}

test('ArchivoSeguro rechaza código aunque se llame .pdf y respeta documentos de Office', function () {
    // (código inofensivo: el antivirus de Windows bloquea la lectura de un webshell real)
    expect(fn() => ArchivoSeguro::guardar(apiArchivoReal('factura.pdf', "<?php echo 'hola'; ?>"), 'pruebas'))
        ->toThrow(ValidationException::class);
    expect(fn() => ArchivoSeguro::guardar(apiArchivoReal('foto.jpg', '<html><script>alert(1)</script></html>'), 'pruebas'))
        ->toThrow(ValidationException::class);
    expect(fn() => ArchivoSeguro::guardar(apiArchivoReal('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'pruebas'))
        ->toThrow(ValidationException::class);

    expect(ArchivoSeguro::guardar(apiArchivoReal('acta.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n"), 'pruebas', 'public', 'acta'))
        ->toMatch('#^pruebas/acta_[A-Za-z0-9]{40}\.pdf$#');

    // Un .docx es un zip por dentro: se respeta su extensión (no se ejecuta en el servidor)
    $zip = tempnam(sys_get_temp_dir(), 'docx');
    $z = new ZipArchive();
    $z->open($zip, ZipArchive::OVERWRITE);
    $z->addFromString('word/document.xml', '<w:document/>');
    $z->close();
    $docx = new UploadedFile($zip, 'informe.docx', null, null, true);
    expect(ArchivoSeguro::guardar($docx, 'pruebas', 'public', 'informe'))->toEndWith('.docx');

    // El logo también cambia de nombre en cada subida (el navegador no muestra el viejo en caché)
    expect(ArchivoSeguro::guardar(UploadedFile::fake()->image('logo.png'), 'settings', 'public', 'logo'))
        ->toMatch('#^settings/logo_[A-Za-z0-9]{40}\.png$#');

    // Títulos largos: el prefijo se corta a 60 caracteres (los nombres de archivo tienen límite)
    $largo = ArchivoSeguro::guardar(UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), 'normas', 'public', str_repeat('reglamento interno ', 20));
    expect(strlen(basename($largo)))->toBeLessThan(110);

    // El error se muestra en el campo del formulario que se indique
    try {
        ArchivoSeguro::guardar(apiArchivoReal('x.pdf', '<html></html>'), 'pruebas', 'public', null, 'nuevoLogo');
        $this->fail('debía rechazarse');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('nuevoLogo');
    }
});

test('login: un correo enviado como lista no rompe el servidor', function () {
    $this->postJson('/api/auth/login', ['email' => ['a@b.com'], 'password' => 'x'])->assertUnprocessable();
});

// ── Solicitudes, períodos ─────────────────────────────────────────────────────

test('solicitudes: un tipo desactivado no se puede solicitar', function () {
    Sanctum::actingAs(apiUsuario());
    $tipo = TipoSolicitud::create(['nombre' => 'Certificado viejo', 'precio' => 5, 'requiere_documento' => false, 'is_active' => false]);

    $this->postJson('/api/estudiante/solicitudes', ['tipo_solicitud_id' => $tipo->id, 'descripcion' => 'Necesito el certificado por favor'])
        ->assertUnprocessable()->assertJsonPath('errors.tipo_solicitud_id.0', 'Este tipo de solicitud no está disponible.');

    $tipo->update(['is_active' => true]);
    $this->postJson('/api/estudiante/solicitudes', ['tipo_solicitud_id' => $tipo->id, 'descripcion' => 'Necesito el certificado por favor'])
        ->assertCreated();
});

test('solicitudes: el documento se guarda con nombre aleatorio y sin el nombre del estudiante', function () {
    $u = apiUsuario();
    Sanctum::actingAs($u);
    $tipo = TipoSolicitud::create(['nombre' => 'Justificación', 'precio' => 0, 'requiere_documento' => true, 'is_active' => true]);

    $this->post('/api/estudiante/solicitudes', [
        'tipo_solicitud_id' => $tipo->id, 'descripcion' => 'Adjunto mi certificado médico',
        'documento' => UploadedFile::fake()->create('certificado.pdf', 80, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertCreated();

    $ruta = \App\Models\Solicitud::first()->documento_path;
    expect($ruta)->toMatch("#^solicitudes-documentos/{$u->id}/solicitud_[A-Za-z0-9]{40}\.pdf$#")
        ->and($ruta)->not->toContain(\Illuminate\Support\Str::slug($u->name));
});

test('calificaciones y horarios: solo los períodos del estudiante', function () {
    $u = apiUsuario();
    $suyo  = apiPeriodo();
    $ajeno = apiPeriodo();
    apiMatricula($u, $suyo);
    Sanctum::actingAs($u);

    foreach (['/api/estudiante/calificaciones', '/api/estudiante/horarios'] as $url) {
        $ids = collect($this->getJson($url)->assertOk()->json('data.periodos'))->pluck('id');
        expect($ids->all())->toBe([$suyo->id])->and($ids)->not->toContain($ajeno->id);
    }
});

test('rutas con id no numérico responden 404 en vez de error del servidor', function () {
    Sanctum::actingAs(apiUsuario());
    $this->getJson('/api/estudiante/calificaciones/abc')->assertNotFound();
    $this->postJson('/api/estudiante/avisos/abc/leer')->assertNotFound();
});
