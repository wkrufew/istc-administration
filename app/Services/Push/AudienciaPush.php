<?php

namespace App\Services\Push;

use App\Models\AsignacionDocente;
use App\Models\DispositivoPush;
use App\Models\Horario;
use App\Models\Matricula;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A qué estudiantes le llega una notificación. Siempre estudiantes activos; en carrera, período y
 * curso, con matrícula vigente (no retirada, cancelada ni en borrador).
 *
 * Audiencia guardada en la notificación: ['tipo' => ..., 'id' => ..., 'etiqueta' => ...]
 *  - publico:    todos los que tienen la app (novedades; bandeja de los estudiantes con la app)
 *  - todos:      todos los estudiantes con la app
 *  - carrera:    estudiantes de la carrera en su período actual
 *  - periodo:    estudiantes con matrícula vigente en el período
 *  - curso:      estudiantes de la materia y paralelo del docente (asignación docente), sin los
 *                que se retiraron de la materia
 *  - horario:    estudiantes inscritos en esa clase (suspensión de un horario sin asignación)
 *  - estudiante: uno solo
 *
 * consulta() arma la consulta de ids sin traerlos; contar() cuenta en la base (para la pantalla)
 * y usuarios() trae los ids solo al enviar.
 */
class AudienciaPush
{
    public const TIPOS = [
        'todos'      => 'Todos los estudiantes con la app',
        'carrera'    => 'Una carrera (período actual)',
        'periodo'    => 'Un período',
        'curso'      => 'Un curso (materia y paralelo)',
        'estudiante' => 'Un estudiante',
    ];

    /** @return Collection<int, int> ids de usuario */
    public static function usuarios(?array $audiencia): Collection
    {
        $q = self::consulta($audiencia);

        return $q ? $q->distinct()->pluck('user_id')->map(fn($id) => (int) $id) : collect();
    }

    /** @return array{estudiantes: int, con_app: int} */
    public static function contar(?array $audiencia): array
    {
        $q = self::consulta($audiencia);
        if (! $q) return ['estudiantes' => 0, 'con_app' => 0];

        return [
            'estudiantes' => DB::query()->fromSub((clone $q)->distinct(), 'a')->count(),
            'con_app'     => DispositivoPush::whereIn('user_id', $q)->distinct()->count('user_id'),
        ];
    }

    /** Consulta que devuelve la columna user_id de la audiencia (null si está incompleta). */
    public static function consulta(?array $audiencia): ?Builder
    {
        $id = (int) ($audiencia['id'] ?? 0);

        return match ($audiencia['tipo'] ?? null) {
            'publico', 'todos' => self::conApp(),
            'carrera'    => $id ? self::deCarrera($id) : null,
            'periodo'    => $id ? self::dePeriodo($id) : null,
            // Feriados: solo quienes tienen materias inscritas (regla del horario de la app)
            'periodo_con_clases' => $id ? self::conClasesEnPeriodo($id) : null,
            'curso'      => $id ? self::deAsignacion($id) : null,
            'horario'    => $id ? self::deHorario($id) : null,
            'estudiante' => $id ? self::estudiante($id) : null,
            default      => null,
        };
    }

    /** Estudiantes con al menos un celular registrado. */
    public static function conApp(): Builder
    {
        return DB::table('dispositivos_push')
            ->join('users', 'users.id', '=', 'dispositivos_push.user_id')
            ->where('users.is_active', true)
            ->select('dispositivos_push.user_id');
    }

    /** Estudiantes de la carrera en el período actual de esa carrera (no egresados de antes). */
    public static function deCarrera(int $carreraId): Builder
    {
        return self::matriculados(fn($q) => $q
            ->where('matriculas.carrera_id', $carreraId)
            ->whereIn('matriculas.periodo_id', fn($p) => $p->select('periodo_id')->from('carrera_periodo')
                ->where('carrera_id', $carreraId)->where('is_current', true)));
    }

    public static function dePeriodo(int $periodoId): Builder
    {
        return self::matriculados(fn($q) => $q->where('matriculas.periodo_id', $periodoId));
    }

    /**
     * Afectados por un feriado del período: misma regla que el aviso "hoy no hay clases" de la
     * app (estudiantes con materias inscritas en el período).
     */
    public static function conClasesEnPeriodo(int $periodoId): Builder
    {
        return self::matriculados(fn($q) => $q
            ->where('matriculas.periodo_id', $periodoId)
            ->whereExists(fn($d) => $d->select(DB::raw(1))->from('detalle_matriculas')
                ->whereColumn('detalle_matriculas.matricula_id', 'matriculas.id')
                ->where('detalle_matriculas.estado', 'Inscrito')));
    }

    /** Estudiantes del curso del docente (materia + paralelo en el período de la asignación). */
    public static function deAsignacion(int $asignacionId): ?Builder
    {
        $a = AsignacionDocente::find($asignacionId, ['id', 'materia_id', 'paralelo_id', 'periodo_id']);

        return $a ? self::deMateriaParalelo($a->periodo_id, $a->materia_id, $a->paralelo_id) : null;
    }

    /** Inscritos en una clase del horario (suspensión): misma regla que el horario de la app. */
    public static function deHorario(int $horarioId): ?Builder
    {
        $h = Horario::find($horarioId, ['id', 'materia_id', 'paralelo_id', 'periodo_id']);

        return $h ? self::deMateriaParalelo($h->periodo_id, $h->materia_id, $h->paralelo_id, soloInscritos: true) : null;
    }

    public static function deMateriaParalelo(int $periodoId, int $materiaId, int $paraleloId, bool $soloInscritos = false): Builder
    {
        return self::matriculados(fn($q) => $q
            ->where('matriculas.periodo_id', $periodoId)
            ->whereExists(fn($d) => $d->select(DB::raw(1))
                ->from('detalle_matriculas')
                ->whereColumn('detalle_matriculas.matricula_id', 'matriculas.id')
                ->where('detalle_matriculas.materia_id', $materiaId)
                ->where('detalle_matriculas.paralelo_id', $paraleloId)
                ->when($soloInscritos,
                    fn($w) => $w->where('detalle_matriculas.estado', 'Inscrito'),
                    fn($w) => $w->where('detalle_matriculas.estado', '!=', 'Retirado'))));
    }

    public static function estudiante(int $userId): Builder
    {
        return DB::table('users')->where('id', $userId)->where('is_active', true)->select('id as user_id');
    }

    /** Texto para el historial: "Carrera: Agropecuaria", "Curso: Contabilidad I — A"… */
    public static function etiqueta(string $tipo, ?string $nombre = null): string
    {
        return match ($tipo) {
            'publico'    => 'Todos los que tienen la app',
            'todos'      => 'Todos los estudiantes con la app',
            'carrera'    => 'Carrera: ' . $nombre,
            'periodo'    => 'Período: ' . $nombre,
            'curso'      => 'Curso: ' . $nombre,
            'horario'    => 'Clase: ' . $nombre,
            'estudiante' => 'Estudiante: ' . $nombre,
            default      => (string) $nombre,
        };
    }

    private static function matriculados(\Closure $filtro): Builder
    {
        $q = DB::table('matriculas')
            ->join('users', 'users.id', '=', 'matriculas.user_id')
            ->where('users.is_active', true)
            ->whereNotIn('matriculas.estado', Matricula::ESTADOS_NO_VIGENTES)
            ->select('matriculas.user_id');
        $filtro($q);

        return $q;
    }
}
