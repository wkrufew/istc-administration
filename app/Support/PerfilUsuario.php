<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * Quién es cada persona en el sistema y qué se puede hacer con su cuenta.
 *
 * El menú se organiza por perfil: Estudiantes, Docentes y Usuarios (todas las cuentas).
 * Deciden los permisos:
 *  - Super Admin es la cuenta técnica: no aparece como estudiante ni como docente.
 *  - Docentes: quien tenga el permiso de docencia, también el personal administrativo
 *    (Administrador, Rector, Vicerrectora…), sin crear otra cuenta.
 *  - Estudiantes: quien tenga el permiso estudiantil. El Administrador lo tiene por tener todos
 *    los permisos, así que aparece solo si de verdad se matriculó en alguna carrera.
 */
class PerfilUsuario
{
    /** Roles que reciben todos los permisos, incluidos los de los portales. */
    const ROLES_SISTEMA = ['Super Admin', 'Administrador'];

    const SUPER_ADMIN   = 'Super Admin';
    const ADMINISTRADOR = 'Administrador';

    const ESTUDIANTE = 'estudiante';
    const DOCENTE    = 'docente';
    const ASPIRANTE  = 'aspirante';
    const CUENTA     = 'cuenta';

    // ── Listados ──────────────────────────────────────────────────────────────

    public static function estudiantes(): Builder
    {
        return User::permission('acceso_estudiantil')
            ->whereDoesntHave('roles', fn($q) => $q->where('name', self::SUPER_ADMIN))
            ->where(fn($q) => $q
                ->whereDoesntHave('roles', fn($r) => $r->whereIn('name', self::ROLES_SISTEMA))
                ->orWhereHas('matriculas'));
    }

    /** Todo el que tenga el permiso de docencia: docentes y autoridades o administrativos que dictan clases. */
    public static function docentes(): Builder
    {
        return User::permission('acceso_docencia')
            ->whereDoesntHave('roles', fn($q) => $q->where('name', self::SUPER_ADMIN));
    }

    // ── Una persona ───────────────────────────────────────────────────────────

    public static function esEstudiante(User $user): bool
    {
        if (self::esSuperAdmin($user) || ! $user->hasPermissionTo('acceso_estudiantil')) return false;

        if (! $user->hasAnyRole(self::ROLES_SISTEMA)) return true;

        // En listados se carga con withExists('matriculas') para no consultar fila por fila
        return (bool) ($user->matriculas_exists ?? $user->matriculas()->exists());
    }

    public static function esDocente(User $user): bool
    {
        return ! self::esSuperAdmin($user) && $user->hasPermissionTo('acceso_docencia');
    }

    public static function esSuperAdmin(?User $user): bool
    {
        return (bool) $user?->hasRole(self::SUPER_ADMIN);
    }

    /** Qué ficha de datos personales tiene la persona (null = solo cuenta, p. ej. Super Admin). */
    public static function tipoFicha(User $user): ?string
    {
        return match (true) {
            self::esEstudiante($user)                                       => self::ESTUDIANTE,
            self::esDocente($user)                                          => self::DOCENTE,
            $user->checkPermissionTo('acceso_admision') && (bool) $user->cedula => self::ASPIRANTE,
            default                                                         => null,
        };
    }

    /**
     * Dónde se editan los datos personales de la persona (su ficha), si tiene una y quien
     * consulta tiene permiso para verla. La ficha vive en su sección (Estudiantes, Docentes o
     * Aspirantes); en Usuarios solo se maneja la cuenta y el lápiz es un atajo a esa ficha.
     */
    public static function rutaFicha(User $user, ?User $quienConsulta = null): ?string
    {
        $quienConsulta ??= auth()->user();

        return match (self::tipoFicha($user)) {
            self::ESTUDIANTE => $quienConsulta?->can('gestionar_estudiantes')
                ? route('administracion.administrativa.estudiantes.edit', $user) : null,
            self::DOCENTE    => $quienConsulta?->can('gestionar_docentes')
                ? route('administracion.administrativa.docentes.edit', $user) : null,
            self::ASPIRANTE  => $quienConsulta?->can('gestionar_aspirantes')
                ? route('administracion.administrativa.aspirantes.index', ['q' => $user->cedula]) : null,
            default          => null,
        };
    }

    /**
     * Activar o desactivar desde los listados de Docentes o Estudiantes. A quien tiene acceso
     * administrativo (autoridades, Administrador) se le aplica la misma regla que en Usuarios:
     * hace falta editar_usuarios. Y nadie se desactiva a sí mismo ni toca cuentas protegidas.
     */
    public static function motivoNoPuedeCambiarEstado(User $objetivo, ?User $quien = null): ?string
    {
        $quien ??= auth()->user();

        if ($objetivo->checkPermissionTo('acceso_administrativo') && ! $quien?->can('editar_usuarios')) {
            return 'Esta persona tiene acceso administrativo: su cuenta solo la activa o desactiva quien tiene permiso para editar usuarios.';
        }

        return self::motivoNoPuedeModificar($objetivo, $objetivo->is_active ? 'desactivar' : 'activar', $quien);
    }

    /**
     * El lápiz de una fila de Usuarios, calculado una sola vez: a dónde lleva o por qué está
     * desactivado.
     *
     * @return array{ruta: ?string, motivo: ?string}
     */
    public static function atajoFicha(User $user, ?User $quienConsulta = null): array
    {
        $ruta = self::rutaFicha($user, $quienConsulta);

        return ['ruta' => $ruta, 'motivo' => $ruta ? null : self::motivoSinFicha($user, $quienConsulta, false)];
    }

    /** Por qué no hay atajo a la ficha en Usuarios (para el lápiz desactivado). null = sí hay. */
    public static function motivoSinFicha(User $user, ?User $quienConsulta = null, bool $verificarRuta = true): ?string
    {
        $quienConsulta ??= auth()->user();
        if ($verificarRuta && self::rutaFicha($user, $quienConsulta)) return null;

        if (self::tipoFicha($user)) {
            return 'No tienes permiso para ver la ficha de esta persona.';
        }

        // Solo se menciona "Editar cuenta" a quien ve ese botón
        $veCuenta = $quienConsulta?->can('editar_usuarios') || $quienConsulta?->can('asignar_roles');

        return 'Esta cuenta no tiene ficha de datos personales (no es estudiante, docente ni aspirante).'
            . ($veCuenta ? ' Su nombre, cédula y correo se editan en "Editar cuenta".' : '');
    }

    // ── Roles ─────────────────────────────────────────────────────────────────

    /**
     * Roles que quien está conectado puede asignar. Al crear desde Estudiantes o Docentes solo
     * se ofrecen los de ese perfil; en Usuarios, los administrativos. Super Admin solo lo
     * asigna otro Super Admin.
     */
    public static function rolesAsignables(?string $perfil = null, ?User $quienAsigna = null): Collection
    {
        $quienAsigna ??= auth()->user();

        $roles = Role::with('permissions:id,name')->orderBy('name')->get()
            ->reject(fn(Role $r) => $r->name === self::SUPER_ADMIN && ! self::esSuperAdmin($quienAsigna));

        $tiene = fn(Role $r, string $permiso) => $r->permissions->contains('name', $permiso);

        $filtrados = match ($perfil) {
            self::ESTUDIANTE => $roles->filter(fn($r) => $tiene($r, 'acceso_estudiantil') && ! $tiene($r, 'acceso_administrativo')),
            self::DOCENTE    => $roles->filter(fn($r) => $tiene($r, 'acceso_docencia') && ! $tiene($r, 'acceso_administrativo')),
            self::CUENTA     => $roles->filter(fn($r) => $tiene($r, 'acceso_administrativo')),
            default          => $roles,
        };

        return $filtrados->values();
    }

    /**
     * Por qué quien está conectado no puede modificar la cuenta de $objetivo (null = sí puede).
     * Protege al Super Admin (solo otro Super Admin) y al Administrador (solo un Administrador o
     * un Super Admin: desactivarla, cambiar su correo o contraseña, reenviarle credenciales), y
     * evita que alguien se desactive o elimine a sí mismo. Sus datos personales sí se pueden
     * editar desde su ficha; la cuenta no.
     */
    public static function motivoNoPuedeModificar(User $objetivo, string $accion = 'modificar', ?User $quien = null): ?string
    {
        $quien ??= auth()->user();

        if (self::esSuperAdmin($objetivo) && ! self::esSuperAdmin($quien)) {
            return 'Solo un Super Admin puede ' . $accion . ' la cuenta de un Super Admin.';
        }
        if ($objetivo->hasRole(self::ADMINISTRADOR) && ! $quien?->hasAnyRole(self::ROLES_SISTEMA)) {
            return 'Solo un Administrador o un Super Admin puede ' . $accion . ' la cuenta de un Administrador.';
        }
        if (in_array($accion, ['desactivar', 'eliminar'], true) && $quien && $quien->id === $objetivo->id) {
            return 'No puedes ' . $accion . ' tu propia cuenta.';
        }

        return null;
    }
}
