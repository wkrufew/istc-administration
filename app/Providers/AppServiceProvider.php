<?php

namespace App\Providers;

use Illuminate\Auth\Events\Login as EventsLogin;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Http\Requests\LoginRequest;
use App\Models\User;
use App\Observers\AuditObserver;
use App\Observers\PagoObserver;
use Illuminate\Support\Facades\Hash;
use App\Models\Asistencia;
use App\Models\Aviso;
use App\Models\Calificacion;
use App\Models\Carrera;
use App\Models\Materia;
use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\Semestre;
use App\Models\Ticket;
use App\Policies\AsistenciaPolicy;
use App\Policies\AvisoPolicy;
use App\Policies\CalificacionPolicy;
use App\Policies\MatriculaPolicy;
use App\Policies\TicketPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Notificaciones push: Firebase de verdad; las pruebas lo cambian por EmisorSimulado
        $this->app->bind(\App\Services\Push\EmisorPush::class, \App\Services\Push\EmisorFirebase::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ── Registro explícito de Policies ────────────────────────────────────
        Gate::policy(Ticket::class,      TicketPolicy::class);
        Gate::policy(Aviso::class,       AvisoPolicy::class);
        Gate::policy(Calificacion::class, CalificacionPolicy::class);
        Gate::policy(Asistencia::class,  AsistenciaPolicy::class);
        Gate::policy(Matricula::class,   MatriculaPolicy::class);

        Pago::observe(PagoObserver::class);

        // Notificaciones push automáticas: se escucha la creación, venga de donde venga
        // (cada una revisa su switch y nunca impide guardar). La nota se avisa al publicarla.
        Aviso::created(fn(Aviso $aviso) => \App\Services\Push\PushAutomatico::avisoCreado($aviso));
        \App\Models\DiaNoLectivo::created(fn($dia) => \App\Services\Push\PushAutomatico::diaNoLectivoCreado($dia));

        // Auditoría general — registra cambios en modelos críticos
        $auditables = [Matricula::class, Carrera::class, Semestre::class, Materia::class, ObligacionesFinanciera::class, Pago::class, \App\Models\SaldoAFavor::class,
            // Cuentas donde pagan los estudiantes: quién cambió un número queda registrado
            \App\Models\CuentaBancaria::class];
        foreach ($auditables as $model) {
            $model::observe(AuditObserver::class);
        }

        $this->limitesApi();

        Fortify::loginView(function () {
            return view('auth.login');
        });

        // Validación personalizada al autenticar
        Fortify::authenticateUsing(function ($request) {
            $user = User::where('email', $request->email)->first();

            if ($user && Hash::check($request->password, $user->password)) {
                // Verificar si el usuario está activo
                if (!$user->is_active) {
                    session()->flash('error', 'Tu cuenta ha sido desactivada. Contacta al administrador.');
                    return null;
                }

                // Verificar permisos básicos aquí también (opcional)
                if (!$user->hasAnyPermission([
                    'acceso_administrativo',
                    'acceso_docencia',
                    'acceso_estudiantil',
                    'acceso_admision',
                ])) {
                    session()->flash('error', 'Acceso denegado. No tienes permisos para acceder al sistema.');
                    return null;
                }

                return $user;
            }
            session()->flash('error', 'Estas credenciales no coinciden con nuestros registros.');
            return null;
        });
    }

    /**
     * Límites de consultas de la app móvil.
     *  - api-login:   5 intentos por minuto por correo + IP, y 30 por IP (los estudiantes del
     *                 instituto comparten la IP del wifi; así uno no bloquea a los demás).
     *  - api-estudiante: 60 consultas por minuto por estudiante.
     *  - api-envios:  10 por minuto por estudiante para enviar pagos y solicitudes.
     */
    private function limitesApi(): void
    {
        $demasiadas = fn(string $mensaje) => fn(Request $request, array $headers) => response()->json([
            'success' => false,
            'message' => $mensaje,
        ], 429, $headers);

        // Si "email" no llega como texto (p. ej. una lista) no se usa: evita un error del servidor
        $correo = fn(Request $request) => is_string($e = $request->input('email')) ? mb_strtolower(trim($e)) : '';

        RateLimiter::for('api-login', fn(Request $request) => [
            Limit::perMinute(5)
                ->by('login|' . $correo($request) . '|' . $request->ip())
                ->response($demasiadas('Demasiados intentos de inicio de sesión. Espera un minuto e inténtalo de nuevo.')),
            Limit::perMinute(30)
                ->by('login-ip|' . $request->ip())
                ->response($demasiadas('Demasiados intentos de inicio de sesión. Espera un minuto e inténtalo de nuevo.')),
        ]);

        RateLimiter::for('api-estudiante', fn(Request $request) => Limit::perMinute(60)
            ->by('api|' . ($request->user()?->id ?: $request->ip()))
            ->response($demasiadas('Demasiadas consultas seguidas. Espera un momento e inténtalo de nuevo.')));

        RateLimiter::for('api-envios', fn(Request $request) => Limit::perMinute(10)
            ->by('envios|' . ($request->user()?->id ?: $request->ip()))
            ->response($demasiadas('Enviaste demasiadas solicitudes seguidas. Espera un minuto e inténtalo de nuevo.')));

        // Inicio público de la app (sin sesión): 60 por minuto por IP
        RateLimiter::for('api-publico', fn(Request $request) => Limit::perMinute(60)
            ->by('publico|' . $request->ip())
            ->response($demasiadas('Demasiadas consultas seguidas. Espera un momento e inténtalo de nuevo.')));
    }
}
