<?php

/*
 * Crear y editar cohortes (/admin/cohortes):
 *  - el inicio de matrícula es obligatorio: un campo de fecha incompleto o inválido llega
 *    vacío desde el navegador, y antes eso reventaba en MySQL con "Incorrect date value: ''";
 *  - el inicio de clases es opcional, pero no puede ser antes del inicio de matrícula;
 *  - los opcionales vacíos se guardan como NULL (nunca '').
 */

use App\Livewire\Administration\GestionCohortes;
use App\Models\Cohorte;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    foreach (['gestionar_cohortes', 'acceso_administrativo'] as $p) Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Secretaria', 'guard_name' => 'web'])->syncPermissions(['gestionar_cohortes', 'acceso_administrativo']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $u = User::factory()->create(['is_active' => true]);
    $u->assignRole('Secretaria');
    $this->actingAs($u);
});

it('crea la cohorte con ambas fechas', function () {
    Livewire::test(GestionCohortes::class)
        ->call('abrirCrear')
        ->set('nombre', 'Cohorte Marzo 2027')
        ->set('fecha_inicio_matriculacion', '2027-01-10')
        ->set('fecha_inicio_clases', '2027-03-15')
        ->call('guardar')
        ->assertHasNoErrors();

    $c = Cohorte::firstWhere('nombre', 'Cohorte Marzo 2027');
    expect($c->fecha_inicio_matriculacion->toDateString())->toBe('2027-01-10')
        ->and($c->fecha_inicio_clases->toDateString())->toBe('2027-03-15')
        ->and($c->descripcion)->toBeNull()
        ->and($c->creado_por)->toBe(auth()->id());
});

it('sin inicio de matrícula muestra el error en el campo y no revienta', function () {
    Livewire::test(GestionCohortes::class)
        ->call('abrirCrear')
        ->set('nombre', 'Cohorte Marzo 2027')
        ->set('fecha_inicio_matriculacion', '')
        ->set('fecha_inicio_clases', '2027-03-15')
        ->call('guardar')
        ->assertHasErrors(['fecha_inicio_matriculacion' => 'required'])
        ->assertSee('Ingresa una fecha completa y válida');

    expect(Cohorte::count())->toBe(0);
});

it('el inicio de clases es opcional y se guarda como NULL', function () {
    Livewire::test(GestionCohortes::class)
        ->call('abrirCrear')
        ->set('nombre', 'Cohorte sin clases')
        ->set('fecha_inicio_matriculacion', '2027-01-10')
        ->set('fecha_inicio_clases', '')
        ->set('descripcion', '   ')
        ->call('guardar')
        ->assertHasNoErrors();

    $c = Cohorte::firstWhere('nombre', 'Cohorte sin clases');
    expect($c->getRawOriginal('fecha_inicio_clases'))->toBeNull()
        ->and($c->getRawOriginal('descripcion'))->toBeNull();
});

it('el inicio de clases no puede ser antes del inicio de matrícula', function () {
    Livewire::test(GestionCohortes::class)
        ->call('abrirCrear')
        ->set('nombre', 'Cohorte al revés')
        ->set('fecha_inicio_matriculacion', '2027-03-15')
        ->set('fecha_inicio_clases', '2027-01-10')
        ->call('guardar')
        ->assertHasErrors(['fecha_inicio_clases' => 'after_or_equal']);

    expect(Cohorte::count())->toBe(0);
});

it('al editar se puede borrar el inicio de clases sin reventar', function () {
    $c = Cohorte::create(['nombre' => 'Cohorte X', 'fecha_inicio_matriculacion' => '2027-01-10',
        'fecha_inicio_clases' => '2027-03-15', 'estado' => 'abierto']);

    Livewire::test(GestionCohortes::class)
        ->call('editar', $c->id)
        ->assertSet('fecha_inicio_matriculacion', '2027-01-10')
        ->set('fecha_inicio_clases', '')
        ->call('guardar')
        ->assertHasNoErrors();

    expect($c->fresh()->fecha_inicio_clases)->toBeNull();
});
