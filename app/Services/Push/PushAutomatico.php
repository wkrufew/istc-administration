<?php

namespace App\Services\Push;

use App\Models\Aviso;
use App\Models\Calificacion;
use App\Models\DetalleMatricula;
use App\Models\DiaNoLectivo;
use App\Models\Horario;
use App\Models\Setting;
use App\Services\DiasNoLectivosEstudianteService;
use App\Services\SettingService;
use Illuminate\Support\Carbon;

/**
 * Notificaciones que Ohana manda sola cuando pasa algo, cada una con su switch en la pantalla
 * Notificaciones → Envíos automáticos. Lo que ocurre con el switch apagado no se envía, ni
 * después al encenderlo. Un fallo aquí nunca impide guardar el aviso, la nota o el feriado.
 *
 *  - aviso del docente → estudiantes de esa materia y paralelo; abre Avisos;
 *  - nota publicada → ese estudiante, una sola vez (al pasar de borrador a publicada); el
 *    mensaje no lleva la nota porque se ve en la pantalla bloqueada; abre Calificaciones;
 *  - feriado o suspensión → afectados al registrarlo, y recordatorio a las 18:00 del día
 *    anterior (si se registró para hoy, o para mañana después de las 18:00, va uno solo);
 *  - pagos → aprobado (comprobante del estudiante) o registrado en caja, avisando si con eso
 *    la matrícula quedó habilitada; rechazado con el motivo (abre Finanzas para volver a enviar).
 */
class PushAutomatico
{
    public const AVISOS      = 'push.auto_avisos';
    public const NOTAS       = 'push.auto_notas';
    public const NO_LECTIVOS = 'push.auto_no_lectivos';
    public const NOTICIAS    = 'push.auto_noticias';
    public const PAGOS       = 'push.auto_pagos';

    public const SWITCHES = [
        self::AVISOS      => ['Avisos de docentes', 'Al crear un aviso, llega a los estudiantes de esa materia y paralelo.'],
        self::NOTAS       => ['Notas publicadas', 'Cuando el docente publica la nota, le llega al estudiante (sin mostrar la nota).'],
        self::NO_LECTIVOS => ['Feriados y suspensiones', 'Al registrar un día sin clases (si falta una semana o menos) y recordatorio a las 18:00 del día anterior.'],
        self::NOTICIAS    => ['Noticias del sitio', 'Lo marcado "Enviar notificación" en el sitio informativo, para todos los que tienen la app.'],
        self::PAGOS       => ['Pagos', 'Pago aprobado o registrado en caja (y matrícula habilitada) y comprobante rechazado con su motivo.'],
    ];

    /** Hora del recordatorio de días sin clases (la tarde anterior). */
    public const HORA_RECORDATORIO = 18;

    /**
     * Un día sin clases se avisa al registrarlo solo si falta una semana o menos: si cargan los
     * feriados del semestre de una vez, no llegan todos juntos (cada uno tendrá su recordatorio).
     */
    public const DIAS_AVISO_AL_REGISTRAR = 7;

    public static function activo(string $clave): bool
    {
        return (string) SettingService::get($clave, '1') === '1';
    }

    public static function cambiar(string $clave, bool $activo): void
    {
        if (! array_key_exists($clave, self::SWITCHES)) return;

        Setting::updateOrCreate(['key' => $clave], [
            'group' => 'push', 'value' => $activo ? '1' : '0', 'type' => Setting::TYPE_BOOLEAN,
            'label' => self::SWITCHES[$clave][0], 'description' => self::SWITCHES[$clave][1],
        ]);
        SettingService::flush();
    }

    // =========================================================================
    // AVISO DEL DOCENTE
    // =========================================================================

    public static function avisoCreado(Aviso $aviso): void
    {
        self::seguro(function () use ($aviso) {
            if (! self::activo(self::AVISOS) || PushService::yaExiste('aviso', $aviso->id)) return;

            $asig = $aviso->asignacionDocente()->with(['materia:id,name', 'paralelo:id,name'])->first();
            if (! $asig) return;

            $ids = AudienciaPush::usuarios(['tipo' => 'curso', 'id' => $asig->id]);
            if ($ids->isEmpty()) return;

            $curso = trim(($asig->materia?->name ?? 'Materia') . ' — ' . ($asig->paralelo?->name ?? ''), ' —');

            PushService::crear([
                'tipo'        => 'aviso_docente',
                'titulo'      => ($asig->materia?->name ?? 'Nuevo aviso') . ': ' . $aviso->titulo,
                'cuerpo'      => $aviso->descripcion,
                'audiencia'   => ['tipo' => 'curso', 'id' => $asig->id, 'etiqueta' => AudienciaPush::etiqueta('curso', $curso)],
                'destino'     => ['pantalla' => 'avisos', 'id' => $aviso->id],
                'origen_tipo' => 'aviso',
                'origen_id'   => $aviso->id,
                'creada_por'  => $asig->docente_id,
            ], $ids);
        });
    }

    // =========================================================================
    // NOTA PUBLICADA
    // =========================================================================

    public static function notaPublicada(Calificacion $calificacion): void
    {
        self::seguro(function () use ($calificacion) {
            if (! self::activo(self::NOTAS) || $calificacion->es_borrador || PushService::yaExiste('calificacion', $calificacion->id)) return;

            $detalle = DetalleMatricula::with(['materia:id,name', 'matricula:id,periodo_id'])->find($calificacion->detalle_matricula_id);
            if (! $detalle?->user_id) return;

            $materia = $detalle->materia?->name ?? 'tu materia';

            PushService::crear([
                'tipo'        => 'nota',
                'titulo'      => 'Nota publicada',
                'cuerpo'      => "Ya puedes ver tu nota de {$materia}.",
                'audiencia'   => ['tipo' => 'estudiante', 'id' => $detalle->user_id, 'etiqueta' => 'Nota de ' . $materia],
                'destino'     => ['pantalla' => 'calificaciones', 'id' => $detalle->matricula?->periodo_id],
                'origen_tipo' => 'calificacion',
                'origen_id'   => $calificacion->id,
                'creada_por'  => $calificacion->docente_id,
            ], [$detalle->user_id]);
        });
    }

    // =========================================================================
    // PAGOS
    // =========================================================================

    /** Matrículas del estudiante que esperan pago (antes de aprobar, para saber si se habilitó). */
    public static function matriculasPorHabilitar(int $userId): array
    {
        try {
            return \App\Models\Matricula::where('user_id', $userId)->where('estado', 'Pendiente_Pago')->pluck('id')->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Pago aprobado (comprobante del estudiante) o registrado en caja. Si con eso una matrícula
     * que esperaba pago quedó habilitada, se avisa en el mismo mensaje.
     *
     * @param array<int> $porHabilitar matrículas en Pendiente_Pago antes de aprobar
     */
    public static function pagoAprobado(int $userId, \App\Models\Pago $pago, float $monto, array $porHabilitar, bool $enCaja): void
    {
        self::seguro(function () use ($userId, $pago, $monto, $porHabilitar, $enCaja) {
            if (! self::activo(self::PAGOS) || PushService::yaExiste('pago_aprobado', $pago->id)) return;

            $habilitada = $porHabilitar
                && \App\Models\Matricula::whereIn('id', $porHabilitar)->where('estado', 'Habilitada')->exists();
            $usd = '$' . number_format($monto, 2);

            $titulo = match (true) {
                $habilitada => 'Tu matrícula quedó habilitada',
                $enCaja     => 'Pago registrado',
                default     => 'Pago aprobado',
            };
            $cuerpo = ($enCaja ? "Registramos tu pago de {$usd} en secretaría." : "Tu pago de {$usd} fue aprobado.")
                . ($habilitada ? ' Tu matrícula quedó habilitada.' : '');

            PushService::crear([
                'tipo'        => 'pago',
                'titulo'      => $titulo,
                'cuerpo'      => $cuerpo,
                'audiencia'   => ['tipo' => 'estudiante', 'id' => $userId, 'etiqueta' => 'Pago ' . $pago->numero_comprobante],
                'destino'     => ['pantalla' => 'finanzas', 'id' => $pago->obligacion_id],
                'origen_tipo' => 'pago_aprobado',
                'origen_id'   => $pago->id,
                'creada_por'  => auth()->id(),
            ], [$userId]);
        });
    }

    /** Comprobante rechazado: el motivo y "toca para volver a enviarlo". */
    public static function pagoRechazado(\App\Models\Pago $pago, string $motivo): void
    {
        self::seguro(function () use ($pago, $motivo) {
            if (! self::activo(self::PAGOS) || PushService::yaExiste('pago_rechazado', $pago->id)) return;

            $userId = (int) $pago->obligacion()->value('user_id');
            if (! $userId) return;

            PushService::crear([
                'tipo'        => 'pago',
                'titulo'      => 'Comprobante rechazado',
                'cuerpo'      => 'Tu comprobante de $' . number_format((float) $pago->monto, 2) . ' fue rechazado: '
                    . rtrim(trim($motivo), '.') . '. Toca para volver a enviarlo.',
                'audiencia'   => ['tipo' => 'estudiante', 'id' => $userId, 'etiqueta' => 'Pago ' . $pago->numero_comprobante],
                'destino'     => ['pantalla' => 'finanzas', 'id' => $pago->obligacion_id],
                'origen_tipo' => 'pago_rechazado',
                'origen_id'   => $pago->id,
                'creada_por'  => auth()->id(),
            ], [$userId]);
        });
    }

    // =========================================================================
    // FERIADOS Y SUSPENSIONES
    // =========================================================================

    public static function diaNoLectivoCreado(DiaNoLectivo $dia): void
    {
        self::seguro(function () use ($dia) {
            if (! self::activo(self::NO_LECTIVOS) || $dia->fecha->lt(Carbon::today())) return;
            // Lejano: solo llegará el recordatorio de la tarde anterior
            if ($dia->fecha->gt(Carbon::today()->addDays(self::DIAS_AVISO_AL_REGISTRAR))) return;
            if (PushService::yaExiste('dia_no_lectivo', $dia->id)) return;

            self::avisarDia($dia, 'dia_no_lectivo', false);
        });
    }

    /**
     * Recordatorio de las 18:00: días sin clases de mañana que se registraron antes de hoy (lo
     * registrado hoy ya tuvo su aviso al crearlo).
     */
    public static function recordarManana(): int
    {
        if (! self::activo(self::NO_LECTIVOS)) return 0;

        $enviados = 0;
        DiaNoLectivo::whereDate('fecha', Carbon::tomorrow()->toDateString())
            ->where('created_at', '<', Carbon::today())
            ->get()
            ->each(function (DiaNoLectivo $dia) use (&$enviados) {
                if (PushService::yaExiste('dia_no_lectivo_recordatorio', $dia->id)) return;
                self::seguro(function () use ($dia, &$enviados) {
                    if (self::avisarDia($dia, 'dia_no_lectivo_recordatorio', true)) $enviados++;
                });
            });

        return $enviados;
    }

    private static function avisarDia(DiaNoLectivo $dia, string $origen, bool $recordatorio): bool
    {
        $global = $dia->alcance === 'global';
        // Misma regla que el aviso "hoy no hay clases" de la app: estudiantes con materias inscritas
        $ids    = AudienciaPush::usuarios($global
            ? ['tipo' => 'periodo_con_clases', 'id' => $dia->periodo_id]
            : ['tipo' => 'horario', 'id' => $dia->horario_id]);
        if ($ids->isEmpty()) return false;

        $esManana = $dia->fecha->isSameDay(Carbon::tomorrow());
        $esHoy    = $dia->fecha->isSameDay(Carbon::today());
        $cuando   = match (true) {
            $esHoy    => 'Hoy',
            $esManana => 'Mañana',
            default   => 'El ' . mb_strtolower(DiasNoLectivosEstudianteService::DIAS[$dia->fecha->dayOfWeekIso - 1]) . ' ' . $dia->fecha->format('d/m'),
        };

        if ($global) {
            $titulo = $cuando . ' no hay clases';
            $cuerpo = $dia->nombre;
            $etiqueta = 'Período completo';
        } else {
            $h = Horario::with(['materia:id,name', 'paralelo:id,name'])->find($dia->horario_id);
            $materia = $h?->materia?->name ?? 'una materia';
            $hora    = DiasNoLectivosEstudianteService::hora($h?->hora_inicio);
            $titulo  = $cuando . ' no se dicta ' . $materia;
            $cuerpo  = 'Tu clase de ' . $materia . ($hora ? " ({$hora})" : '') . ' no se dicta' . ($dia->nombre ? ': ' . $dia->nombre : '.');
            $etiqueta = 'Clase: ' . $materia . ($h?->paralelo?->name ? ' — ' . $h->paralelo->name : '');
            // Se guarda la asignación docente (lo que "curso" significa en todo el sistema)
            $audiencia = $h?->asignacion_docente_id
                ? ['tipo' => 'curso', 'id' => $h->asignacion_docente_id, 'etiqueta' => $etiqueta]
                : ['tipo' => 'horario', 'id' => $dia->horario_id, 'etiqueta' => $etiqueta];
        }

        PushService::crear([
            'tipo'        => 'dia_no_lectivo',
            'titulo'      => ($recordatorio ? 'Recordatorio: ' : '') . $titulo,
            'cuerpo'      => $cuerpo,
            'audiencia'   => $global ? ['tipo' => 'periodo', 'id' => $dia->periodo_id, 'etiqueta' => $etiqueta] : $audiencia,
            'destino'     => ['pantalla' => 'horario', 'id' => $dia->fecha->toDateString()],
            'origen_tipo' => $origen,
            'origen_id'   => $dia->id,
            'creada_por'  => $dia->creado_por_id,
        ], $ids);

        return true;
    }

    /** Un problema al avisar nunca debe impedir guardar el aviso, la nota o el día. */
    private static function seguro(\Closure $accion): void
    {
        try {
            $accion();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
