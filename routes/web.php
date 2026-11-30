<?php

use App\Http\Controllers\Administration\ActasOCSController;
use App\Http\Controllers\Administration\NormasAprobadasController;
use App\Http\Controllers\Administration\CarreraController;
use App\Http\Controllers\Administration\DocenteController;
use App\Http\Controllers\Administration\DocumentacionPersonalController;
use App\Http\Controllers\Administration\EstudianteController;
use App\Http\Controllers\Administration\HorarioController;
use App\Http\Controllers\Administration\MateriaController;
use App\Http\Controllers\Administration\MateriaPeriodoParaleloController;
use App\Http\Controllers\Administration\MatriculacionController;
use App\Http\Controllers\Administration\ParaleloController;
use App\Http\Controllers\Administration\PeriodoController;
use App\Http\Controllers\Administration\PracticasPreProfesionalesController;
use App\Http\Controllers\Administration\ProcesoTitulacionController;
use App\Http\Controllers\Administration\ReporteCarreraMateriaController;
use App\Http\Controllers\Administration\ReporteHorariosController;
use App\Http\Controllers\Administration\ReportesFinancierosController;
use App\Http\Controllers\Administration\RoleController;
use App\Http\Controllers\Administration\SemestreController;
use App\Http\Controllers\Administration\UserController;
use App\Http\Controllers\Docencia\AsistenciasController;
use App\Http\Controllers\Docencia\CalificacionesController;
use App\Http\Controllers\Estudiantil\ActaCalificacionesController;
use App\Http\Controllers\Estudiantil\CalificacionesController as EstudiantilCalificacionesController;
use App\Http\Controllers\Estudiantil\HorariosController;
use App\Http\Controllers\Estudiantil\PagosController as EstudiantilPagosController;
use App\Http\Controllers\Estudiantil\UserProfileController;
use App\Livewire\Administration\ActaCalificacionAdmin;
use App\Livewire\Administration\DocumentosPersonalForm;
use App\Livewire\Administration\ObligacionesEstudiante;
use App\Livewire\Administration\PagoMatricula;
use App\Livewire\Administration\SolicitudesGestion;
use App\Livewire\Administration\TiposSolicitudesGestion;
use App\Livewire\Administration\TiposBecaGestion;
use App\Livewire\Administration\BecasEstudiantes;
use App\Livewire\Administration\TiposConvenioGestion;
use App\Livewire\Administration\ConveniosEstudiantes;
use App\Livewire\Administration\TicketList;
use App\Livewire\Administration\TicketCreate;
use App\Livewire\Administration\TicketShow;
use App\Livewire\Administration\TicketMetricas;
use App\Livewire\Docente\AvisosDocente;
use App\Livewire\Estudiante\AvisosEstudiante;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
// Redirigir la raíz al login
Route::get('/', function () {
    if (Auth::check()) {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $welcomeMessage = "¡Bienvenido, " . $user->name . "!";
        // Prioridad de redirección basada en permisos
        if ($user->can('acceso_administrativo')) {
            session()->flash('success', $welcomeMessage);
            return redirect()->route('administracion.administrativa.dashboard');
        }

        if ($user->can('acceso_docencia')) {
            session()->flash('success', $welcomeMessage);
            return redirect()->route('administracion.docencia.dashboard');
        }

        if ($user->can('acceso_estudiantil')) {
            session()->flash('success', $welcomeMessage);
            return redirect()->route('administracion.estudiantil.dashboard');
        }

        if ($user->can('acceso_admision')) {
            session()->flash('success', $welcomeMessage);
            return redirect()->route('administracion.admision.dashboard');
        }

        // Si no tiene permisos, cerrar sesión
        Auth::logout();
        return redirect()->route('login')->with('error', 'No tienes permisos para acceder al sistema.');
    }

    return redirect()->route('login');
});

// Rutas para invitados (no autenticados)
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
});

// Archivos privados (comprobantes, documentos de admisión, solicitudes, retiros, becas, prácticas):
// solo con un enlace firmado que vence, generado por una pantalla que ya autorizó al usuario
// (web, portal del aspirante o la app). Sin sesión porque la app los abre fuera del navegador.
Route::get('archivo', [\App\Http\Controllers\ArchivoPrivadoController::class, 'ver'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('archivo.privado');

// Rutas protegidas para usuarios autenticados con roles específicos
Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {

    // Archivos del expediente (estudiantes y docentes): el controlador verifica que quien lo
    // abre sea el dueño o personal con permiso. Fuera de 'admin' porque también lo usan los portales.
    Route::get('expediente/archivo/{documento}', [\App\Http\Controllers\ExpedienteArchivoController::class, 'ver'])
        ->name('expediente.archivo');

    // Rutas específicas por rol
    Route::middleware('permisos:acceso_administrativo')->prefix('admin')->name('administracion.administrativa.')->group(function () {
        Route::get('/', function () {
            return view('administracion.administrativa');
        })->name('dashboard');
        // Notificaciones push de la app: novedades, envíos dirigidos, historial y automáticos
        Route::get('notificaciones', \App\Livewire\Administration\NotificacionesPush::class)
            ->middleware('permission:enviar_notificaciones_push')
            ->name('notificaciones.index');
        // GESTIÓN DE ROLES - Solo para usuarios con permisos específicos
        Route::middleware('permission:asignar_roles')->group(function () {
            Route::resource('roles', RoleController::class)->names('roles')->except('show');
        });
        // ── PERSONAS ──────────────────────────────────────────────────────────
        // Cada sección tiene sus propias direcciones (así el menú queda marcado bien y "volver"
        // regresa a la sección correcta) y exige su permiso. Las acciones dentro de cada pantalla
        // verifican además su permiso propio (editar_usuarios, asignar_roles, crear_usuarios...).

        // Perfil propio (disponible para todos los administrativos)
        Route::get('users/profile', [UserController::class, 'profile'])->name('users.profile');
        // Reporte de estudiantes (verifica 'gestionar_estudiantes' en el controlador)
        Route::get('users/reporte/estudiantes', [UserController::class, 'reporteEstudiantes'])->name('users.reporte.estudiantes');

        // USUARIOS: cuentas de acceso (rol, correo, estado, credenciales)
        Route::middleware('permission:gestionar_usuarios')->group(function () {
            Route::get('users', [UserController::class, 'index'])->name('users.index');
            Route::get('users/crear', [UserController::class, 'create'])->name('users.create');
            Route::get('users/eliminados', \App\Livewire\Administration\UsersEliminados::class)->name('users.eliminados');
            Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
            Route::get('users/{usuario}/moodle', \App\Livewire\Administration\MoodleGestion::class)->name('users.moodle');
        });

        // DOCENTES: datos del docente, documentos y materias asignadas
        Route::middleware('permission:gestionar_docentes')->group(function () {
            Route::get('docentes', [DocenteController::class, 'index'])->name('docentes.index');
            Route::get('docentes/crear', [DocenteController::class, 'create'])->name('docentes.create');
            Route::get('docentes/{docente}/editar', [DocenteController::class, 'edit'])->name('docentes.edit');
            Route::get('docentes/{usuario}/moodle', \App\Livewire\Administration\MoodleGestion::class)->name('docentes.moodle');
            Route::get('docentes/{docente}/asignar', [DocenteController::class, 'showAsignar'])->name('docentes.asignar.form');
            Route::post('docentes/{docente}/asignar', [DocenteController::class, 'storeAsignacion'])->name('docentes.asignar.store');
            Route::get('docentes/{user}/documentos', DocumentosPersonalForm::class)->name('docentes.documentos');
            Route::get('docentes/{docente}/ficha-pdf', [\App\Http\Controllers\Administration\FichaPdfController::class, 'docente'])->name('docentes.ficha-pdf');
            Route::get('documentacion-personal', [DocumentacionPersonalController::class, 'index'])->name('documentacion-personal.index');
        });

        // ESTUDIANTES: datos del estudiante
        Route::middleware('permission:gestionar_estudiantes')->group(function () {
            Route::get('estudiantes', [EstudianteController::class, 'index'])->name('estudiantes.index');
            Route::get('estudiantes/create', [EstudianteController::class, 'create'])->name('estudiantes.create');
            Route::get('estudiantes/import-users', [EstudianteController::class, 'import'])->name('estudiantes.import');
            Route::get('estudiantes/{estudiante}/edit', [EstudianteController::class, 'edit'])->name('estudiantes.edit');
            Route::get('estudiantes/{usuario}/moodle', \App\Livewire\Administration\MoodleGestion::class)->name('estudiantes.moodle');
            Route::get('estudiantes/{estudiante}/ficha-pdf', [\App\Http\Controllers\Administration\FichaPdfController::class, 'estudiante'])->name('estudiantes.ficha-pdf');
        });
        //Crear un permiso para la parte de gestion academica
        // GESTIÓN ACADÉMICA
        //Route::middleware('permission:gestionar_estructura_academica')->group(function () {
        // Períodos
        Route::get('periodos', \App\Livewire\Administration\PeriodosIndex::class)->name('periodos.index');
        Route::resource('periodos', PeriodoController::class)->names('periodos')->except('index');
        // Carreras
        Route::resource('carreras', CarreraController::class)->names('carreras');
        // Semestres
        Route::resource('semestres', SemestreController::class)->names('semestres');
        // Materias — índice vía Livewire (modal create/edit integrado)
        Route::get('materias', \App\Livewire\Administration\MateriasIndex::class)->name('materias.index');
        // Paralelos
        Route::resource('paralelos', ParaleloController::class)->names('paralelos');
        // Horarios
        Route::get('horarios', \App\Livewire\Administration\HorariosIndex::class)->name('horarios.index');
        Route::resource('horarios', HorarioController::class)->names('horarios')->only('create', 'edit', 'destroy');
        // Días no lectivos (feriados y suspensiones)
        Route::get('dias-no-lectivos', \App\Livewire\Administration\DiasNoLectivosIndex::class)->name('dias_no_lectivos.index');
        //MODULOS POR MATERIA
        Route::resource('materia-periodo-paralelo', MateriaPeriodoParaleloController::class)
            ->names('materia_periodo_paralelo')
            ->only('index', 'create', 'edit', 'destroy');
        // Matriculacion
        Route::resource('matriculacion', MatriculacionController::class)->names('matriculacion');
        Route::get('/matriculas/{matricula}/pago', PagoMatricula::class)->name('matriculas.pago');
        //obligaciones financiera
        Route::get('/obligaciones', ObligacionesEstudiante::class)->name('obligaciones.index');

        //Reportes Financieron
        Route::get('/reportes-financieros', [ReportesFinancierosController::class, 'index'])->name('reportes-financieros');
        //Procesos de Titulacion
        Route::get('/practicas-pre-profesionales', [PracticasPreProfesionalesController::class, 'index'])->name('practicas-pre-profesionales');
        // PRACTICAS COMUNITARIAS
        Route::get('/practicas-comunitarias', [PracticasPreProfesionalesController::class, 'comunitaria'])->name('practicas-comunitarias');

        Route::get('/procesos-titulacion', [ProcesoTitulacionController::class, 'index'])->name('proceso-titulacion.index');

        Route::get('titulacion/acta/{userId}', ActaCalificacionAdmin::class)->name('titulacion.acta');

        // Validación de conocimientos: es parte de la matriculación (mismo permiso que el menú)
        Route::get('convalidaciones', \App\Livewire\Administration\ConvalidacionesIndex::class)
             ->middleware('permission:gestionar_matriculas')
             ->name('convalidaciones.index');
        Route::get('convalidacion/{userId}', \App\Livewire\Administration\ConvalidacionConocimiento::class)
             ->middleware('permission:gestionar_matriculas')
             ->name('convalidacion.conocimiento');
        // Ver un acta: quien gestiona matrículas o estudiantes (lo verifica el controlador)
        Route::get('convalidaciones/actas/{documento}', [\App\Http\Controllers\Administration\ActaValidacionController::class, 'ver'])
             ->name('convalidaciones.acta');
        // Actas de organo de colegiado superior
        Route::resource('actas-colegiado', ActasOCSController::class)->names('actas-colegiado');
        // Normas Aprobadas
        Route::resource('normas-aprobadas', NormasAprobadasController::class)->names('normas-aprobadas');

        Route::get('reportes-carrera-materia', [ReporteCarreraMateriaController::class, 'index'])->name('reportes.carrera-materia');
        Route::get('reportes-horarios', [ReporteHorariosController::class, 'index'])->name('reportes.horarios');
        Route::get('consolidado-cohortes', fn() => view('administracion.consolidado-cohortes.index'))->name('consolidado-cohortes');

        // Tickets de soporte
        Route::get('tickets', TicketList::class)->name('tickets.index');
        Route::get('tickets/create', TicketCreate::class)->name('tickets.create');
        Route::get('tickets/metricas', TicketMetricas::class)->name('tickets.metricas');
        Route::get('tickets/{ticket}', TicketShow::class)->name('tickets.show');

        // Auditoría del sistema
        Route::get('auditoria', \App\Livewire\Administration\AuditoriaAdmin::class)->name('auditoria.index');

        // Configuración del sistema
        Route::get('settings', \App\Livewire\Administration\AdminSettings::class)->name('settings');

        // Módulo Solicitudes
        Route::get('solicitudes', SolicitudesGestion::class)->name('solicitudes.index');
        Route::get('tipos-solicitudes', TiposSolicitudesGestion::class)->name('tipos-solicitudes.index');

        // Módulo Becas
        Route::get('tipos-beca', TiposBecaGestion::class)->name('tipos-beca.index');
        Route::get('becas', BecasEstudiantes::class)->name('becas.index');

        // Módulo Convenios
        Route::get('tipos-convenio', TiposConvenioGestion::class)->name('tipos-convenio.index');
        Route::get('convenios', ConveniosEstudiantes::class)->name('convenios.index');

        // Módulo Admisión — Cohortes y Aspirantes
        Route::get('cohortes', \App\Livewire\Administration\GestionCohortes::class)->name('cohortes.index');
        Route::get('aspirantes/registrar', \App\Livewire\Administration\RegistrarAspirante::class)->name('aspirantes.registrar');
        Route::get('aspirantes/papelera', \App\Livewire\Administration\BandejaAspirantes::class)->name('aspirantes.papelera');
        Route::get('aspirantes/reporte-cohorte/{cohorte}', \App\Http\Controllers\Administration\ReporteCohorteAspirantesController::class)->name('aspirantes.reporte-cohorte');
        Route::get('aspirantes/{id}/eliminar', \App\Livewire\Administration\EliminarAspirantePermanente::class)->name('aspirantes.eliminar');
        Route::get('aspirantes', \App\Livewire\Administration\GestionAspirantes::class)->name('aspirantes.index');
        Route::get('aspirantes/{aspirante}/ficha-pdf', [\App\Http\Controllers\Administration\FichaPdfController::class, 'aspirante'])
            ->middleware('permission:gestionar_aspirantes')->name('aspirantes.ficha-pdf');

    });

    Route::middleware('permisos:acceso_docencia')->prefix('docencia')->name('administracion.docencia.')->group(function () {
        Route::get('/', function () {
            return view('docencia.dashboard-estudiantil');
        })->name('dashboard'); //administracion.docencia.dashboard

        // Calificaciones
        Route::resource('calificaciones', CalificacionesController::class)->names('calificaciones');
        Route::get('asistencias-correccion', [AsistenciasController::class, 'asistenciacorreccion'])->name('asistencias.correccion');
        Route::resource('asistencias', AsistenciasController::class)->names('asistencias');
        Route::get('/docente-perfil', function () {
            return view('docencia.docente-perfil.index');
        })->name('docente-profile');

        // Avisos a estudiantes
        Route::get('avisos', AvisosDocente::class)->name('avisos');
    });

    Route::middleware('permisos:acceso_estudiantil')->prefix('estudiantil')->name('administracion.estudiantil.')->group(function () {
        Route::get('/', function () {
            return view('estudiantil.dashboard-estudiantil');
        })->name('dashboard');

        // Horarios
        Route::get('horarios', [HorariosController::class, 'index'])->name('horarios');
        Route::get('calificaciones', [EstudiantilCalificacionesController::class, 'index'])->name('calificaciones');
        Route::get('perfil-estudiante', [UserProfileController::class, 'index'])->name('estudiante-profile');
        Route::get('obligaciones-financieras', [EstudiantilPagosController::class, 'index'])->name('obligaciones-financieras');
        Route::get('acta-calificaciones', [ActaCalificacionesController::class, 'index'])->name('acta-calificaciones.index');
        Route::get('avisos', AvisosEstudiante::class)->name('avisos');
        Route::get('solicitudes', \App\Livewire\Estudiante\SolicitudesEstudiante::class)->name('solicitudes');
        Route::get('calendario-moodle', fn () => view('estudiantil.calendario-moodle'))->name('calendario-moodle');
    });

    Route::middleware('permisos:acceso_admision')->prefix('admision')->name('administracion.admision.')->group(function () {
        Route::get('/', \App\Livewire\Admision\PortalAspirante::class)->name('dashboard');
    });
});
