<?php

namespace App\Services;

use App\Models\DetalleMatricula;
use App\Models\DiaNoLectivo;
use App\Models\Horario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Días no lectivos que afectan a un estudiante (para la app; misma regla que el horario web):
 *  - feriado o suspensión global del período: no hay clases ese día;
 *  - suspensión de un horario: solo esa clase suya no se dicta.
 * Se cargan en Administración → Días no lectivos (y el docente marca "clase no dictada").
 */
class DiasNoLectivosEstudianteService
{
    public const DIAS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];

    /** Clases (horarios) del estudiante en el período, con su materia y paralelo. */
    public static function horarios(int $userId, int $periodoId): Collection
    {
        $detalles = DetalleMatricula::query()
            ->whereHas('matricula', fn($q) => $q->where('user_id', $userId)->where('periodo_id', $periodoId))
            ->where('estado', 'Inscrito')
            ->get(['id', 'materia_id', 'paralelo_id']);
        if ($detalles->isEmpty()) return collect();

        return Horario::with(['materia:id,name,code', 'paralelo:id,name'])
            ->where('periodo_id', $periodoId)
            ->where(function ($q) use ($detalles) {
                foreach ($detalles as $d) {
                    $q->orWhere(fn($sub) => $sub->where('materia_id', $d->materia_id)->where('paralelo_id', $d->paralelo_id));
                }
            })
            ->orderBy('hora_inicio')
            ->get();
    }

    /**
     * Días no lectivos de hoy a $dias días que afectan al estudiante, en orden de fecha.
     *
     * @return Collection<int, array{fecha: string, fecha_texto: string, dia: string, es_hoy: bool, nombre: string, tipo: string, alcance: string, mensaje: string, clases: list<array>}>
     */
    public static function proximos(int $userId, int $periodoId, ?Collection $horarios = null, int $dias = 14): Collection
    {
        $horarios ??= self::horarios($userId, $periodoId);
        $hoy   = Carbon::today();
        $hasta = $hoy->copy()->addDays($dias);

        return DiaNoLectivo::whereBetween('fecha', [$hoy->toDateString(), $hasta->toDateString()])
            ->where(fn($q) => $q
                ->where(fn($g) => $g->where('alcance', 'global')->where('periodo_id', $periodoId))
                ->orWhere(fn($s) => $s->where('alcance', 'horario')->whereIn('horario_id', $horarios->pluck('id'))))
            ->orderBy('fecha')
            ->orderBy('id')
            ->get(['id', 'fecha', 'nombre', 'tipo', 'alcance', 'horario_id'])
            ->map(function (DiaNoLectivo $d) use ($horarios, $hoy) {
                $dia = self::DIAS[$d->fecha->dayOfWeekIso - 1];

                // Global: todas sus clases de ese día de la semana; de horario: solo esa clase
                $clases = $d->alcance === 'global'
                    ? $horarios->where('dia_semana', $dia)
                    : $horarios->where('id', $d->horario_id);
                $clases = $clases->values()->map(fn(Horario $h) => [
                    'horario_id'  => $h->id,
                    'materia'     => $h->materia?->name ?? 'Sin materia',
                    'hora_inicio' => self::hora($h->hora_inicio),
                    'hora_fin'    => self::hora($h->hora_fin),
                ])->all();

                return [
                    'fecha'       => $d->fecha->toDateString(),
                    'fecha_texto' => $d->fecha->format('d/m/Y'),
                    'dia'         => $dia,
                    'es_hoy'      => $d->fecha->isSameDay($hoy),
                    'nombre'      => $d->nombre,
                    'tipo'        => $d->tipo,      // feriado | suspension
                    'alcance'     => $d->alcance,   // global | horario
                    'mensaje'     => self::mensaje($d, $clases, $d->fecha->isSameDay($hoy)),
                    'clases'      => $clases,
                ];
            })
            ->values();
    }

    /**
     * Resumen de hoy para el inicio de la app: si no hay clases en todo el día o qué clases suyas
     * no se dictan. null si hoy es un día normal.
     */
    public static function hoy(Collection $proximos): ?array
    {
        $deHoy = $proximos->where('es_hoy', true)->values();
        if ($deHoy->isEmpty()) return null;

        $global = $deHoy->firstWhere('alcance', 'global');

        return [
            'fecha'              => Carbon::today()->toDateString(),
            'dia'                => self::DIAS[Carbon::today()->dayOfWeekIso - 1],
            'sin_clases'         => (bool) $global,
            'mensaje'            => $global ? $global['mensaje'] : ($deHoy->count() === 1
                ? $deHoy->first()['mensaje']
                : 'Hoy no se dictan ' . $deHoy->count() . ' de tus clases.'),
            'clases_suspendidas' => $deHoy->flatMap(fn($d) => array_column($d['clases'], 'horario_id'))->unique()->values()->all(),
            'detalle'            => $deHoy->all(),
        ];
    }

    /**
     * Hora de clase como "HH:mm" (hora local). El modelo la convierte en fecha y, enviada así,
     * llegaba como "2026-11-13T12:00:00Z" (UTC) y la app tenía que restarle 5 horas.
     */
    public static function hora(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') return null;
        if ($valor instanceof \DateTimeInterface) return $valor->format('H:i');

        return preg_match('/(\d{1,2}):(\d{2})/', (string) $valor, $m) ? str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2] : (string) $valor;
    }

    private static function mensaje(DiaNoLectivo $d, array $clases, bool $esHoy): string
    {
        $cuando = $esHoy ? 'Hoy' : 'El ' . mb_strtolower(self::DIAS[$d->fecha->dayOfWeekIso - 1]) . ' ' . $d->fecha->format('d/m');

        if ($d->alcance === 'global') {
            return $cuando . ' no hay clases: ' . $d->nombre . '.';
        }

        $clase = $clases[0] ?? null;
        return $cuando . ' no se dicta tu clase de ' . ($clase['materia'] ?? 'una materia')
            . ($clase && $clase['hora_inicio'] ? ' (' . $clase['hora_inicio'] . ')' : '')
            . ($d->nombre ? ': ' . $d->nombre : '') . '.';
    }
}
