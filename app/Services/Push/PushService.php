<?php

namespace App\Services\Push;

use App\Jobs\EnviarNotificacionPushJob;
use App\Models\DispositivoPush;
use App\Models\Notificacion;
use App\Models\NotificacionDestinatario;
use App\Models\PublicacionSitio;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Notificaciones push de la app (una sola puerta para todas):
 *  - crear(): guarda la notificación. Si es para ahora, arma la bandeja (una fila por estudiante)
 *    y la envía por la cola; si está programada, espera a su hora (liberarProgramadas, cada
 *    minuto) y recién ahí calcula a quién le llega, con los datos de ese momento;
 *  - enviar(): entrega por Firebase a los celulares registrados; borra los que ya no existen y
 *    deja el resumen (intentados, aceptados por Google). Tocadas y leídas las avisa la app;
 *  - las novedades públicas van al tema "novedades" (llegan a todo el que tiene la app, con o sin
 *    sesión), salen 7 días en el carrusel del inicio (máximo 3) y quedan en la bandeja de los
 *    estudiantes con la app;
 *  - la bandeja guarda 30 días; el resumen de cada notificación se conserva.
 */
class PushService
{
    /** Tema de Firebase al que se suscribe toda instalación de la app (información pública). */
    public const TEMA_NOVEDADES = 'novedades';

    public const DIAS_BANDEJA = 30;

    /** Días que una novedad sale en el carrusel del inicio de la app. */
    public const DIAS_NOVEDAD = 7;

    /** Novedades a la vez en el carrusel (al publicar una cuarta, sale la más vieja). */
    public const MAX_CARRUSEL = 3;

    /** Una noticia del sitio que se publicó hace más de esto ya no se avisa (no llega vieja). */
    public const HORAS_NOTICIA_RECIENTE = 48;

    /** Máximo de celulares por estudiante (se quitan los más viejos). */
    public const MAX_DISPOSITIVOS = 5;

    /** Largo del texto que se ve en la barra del celular. */
    public const LARGO_CUERPO = 180;

    public const CACHE_CARRUSEL = 'push.carrusel_novedades';

    /** Más de esto "enviando" o "en cola" es que el proceso se cortó (ver recuperarAtascadas). */
    public const MINUTOS_ENVIANDO = 10;
    public const MINUTOS_EN_COLA  = 30;

    // =========================================================================
    // CREAR, PROGRAMAR Y ENVIAR
    // =========================================================================

    /**
     * @param array{tipo: string, titulo: string, cuerpo?: ?string, detalle?: ?string, imagen_path?: ?string,
     *              audiencia?: ?array, destino?: ?array, tema?: ?string, origen_tipo?: ?string, origen_id?: ?int,
     *              creada_por?: ?int, programada_para?: mixed} $datos
     * @param iterable<int>|null $userIds estudiantes que la reciben; null = se calculan de la audiencia
     */
    public static function crear(array $datos, ?iterable $userIds = null): Notificacion
    {
        $programada   = ! empty($datos['programada_para']) ? Carbon::parse($datos['programada_para']) : null;
        $esProgramada = $programada && $programada->isFuture();

        $detalle = ! empty($datos['detalle']) ? self::textoPlano($datos['detalle'], 5000, true) : null;
        $cuerpo  = self::textoPlano((string) ($datos['cuerpo'] ?? ''), self::LARGO_CUERPO)
            ?: self::textoPlano((string) $detalle, self::LARGO_CUERPO);

        $notificacion = DB::transaction(function () use ($datos, $userIds, $detalle, $cuerpo, $esProgramada, $programada) {
            $n = Notificacion::create([
                'tipo'            => $datos['tipo'],
                'titulo'          => self::textoPlano($datos['titulo'], 150),
                'cuerpo'          => $cuerpo,
                'detalle'         => $detalle ?: null,
                'imagen_path'     => $datos['imagen_path'] ?? null,
                'audiencia'       => $datos['audiencia'] ?? null,
                'destino'         => $datos['destino'] ?? null,
                'tema'            => $datos['tema'] ?? null,
                'origen_tipo'     => $datos['origen_tipo'] ?? null,
                'origen_id'       => $datos['origen_id'] ?? null,
                'creada_por'      => $datos['creada_por'] ?? null,
                'estado'          => $esProgramada ? Notificacion::ESTADO_PROGRAMADA : Notificacion::ESTADO_PENDIENTE,
                'programada_para' => $esProgramada ? $programada : null,
            ]);

            if (! $esProgramada) self::publicar($n, $userIds);

            return $n;
        });

        // Se envía por la cola cuando la transacción de quien la crea se confirme
        if (! $esProgramada) EnviarNotificacionPushJob::dispatch($notificacion->id)->afterCommit();

        return $notificacion;
    }

    /**
     * Suelta las programadas cuya hora llegó (el cron corre cada minuto). Cada una se toma con
     * bloqueo, así dos corridas a la vez no la envían dos veces.
     */
    public static function liberarProgramadas(): int
    {
        $liberadas = 0;

        $ids = Notificacion::where('estado', Notificacion::ESTADO_PROGRAMADA)
            ->where('programada_para', '<=', now())
            ->orderBy('programada_para')
            ->limit(50)
            ->pluck('id');

        foreach ($ids as $id) {
            $tomada = DB::transaction(function () use ($id) {
                $n = Notificacion::whereKey($id)->lockForUpdate()->first();
                if (! $n || $n->estado !== Notificacion::ESTADO_PROGRAMADA) return false;

                $n->estado = Notificacion::ESTADO_PENDIENTE;
                self::publicar($n, null);

                return true;
            });

            if ($tomada) {
                EnviarNotificacionPushJob::dispatch($id)->afterCommit();
                $liberadas++;
            }
        }

        return $liberadas;
    }

    /** Cancela una programada (solo antes de su hora). Su imagen se borra. */
    public static function cancelar(Notificacion $n): bool
    {
        $cambio = Notificacion::whereKey($n->id)
            ->where('estado', Notificacion::ESTADO_PROGRAMADA)
            ->update(['estado' => Notificacion::ESTADO_CANCELADA, 'updated_at' => now()]);

        if ($cambio && $n->imagen_path) {
            Storage::disk('public')->delete($n->imagen_path);
        }

        return (bool) $cambio;
    }

    /** Saca una novedad del carrusel antes de sus 7 días (queda en el historial y la bandeja). */
    public static function quitarDelCarrusel(Notificacion $n): bool
    {
        if ($n->tipo !== Notificacion::TIPO_NOVEDAD || ! $n->mostrar_hasta?->isFuture()) return false;

        $n->update(['mostrar_hasta' => now()]);
        self::olvidarCarrusel();

        return true;
    }

    /**
     * Vuelve a intentar una fallida. Solo se reenvía a quienes Google todavía no aceptó, así
     * nadie la recibe dos veces.
     */
    public static function reintentar(Notificacion $n): bool
    {
        $cambio = Notificacion::whereKey($n->id)
            ->where('estado', Notificacion::ESTADO_FALLIDA)
            ->update(['estado' => Notificacion::ESTADO_PENDIENTE, 'error' => null, 'updated_at' => now()]);

        if ($cambio) EnviarNotificacionPushJob::dispatch($n->id);

        return (bool) $cambio;
    }

    /** Ya se avisó algo con este origen (evita repetir la misma notificación). */
    public static function yaExiste(string $origenTipo, int $origenId): bool
    {
        return Notificacion::where('origen_tipo', $origenTipo)->where('origen_id', $origenId)->exists();
    }

    /** Entrega una notificación (lo llama el trabajo de la cola). */
    public static function enviar(int $notificacionId, ?EmisorPush $emisor = null): void
    {
        // Se toma con bloqueo: si el trabajo llegara dos veces, solo uno la envía
        $n = DB::transaction(function () use ($notificacionId) {
            $n = Notificacion::whereKey($notificacionId)->lockForUpdate()->first();
            if (! $n || $n->estado !== Notificacion::ESTADO_PENDIENTE) return null;
            $n->update(['estado' => Notificacion::ESTADO_ENVIANDO]);

            return $n;
        });
        if (! $n) return;

        $mensaje = new MensajePush($n->titulo, $n->cuerpo, self::datos($n), self::imagenPublica($n));
        // Firebase se prepara solo si hay a quién enviar, y dentro del try: si la credencial falta
        // o está mal, la notificación queda "fallida" con el motivo (no atascada en "enviando")
        $obtenerEmisor = function () use (&$emisor): EmisorPush {
            return $emisor ??= app(EmisorPush::class);
        };

        try {
            [$intentados, $aceptados] = $n->tema
                ? self::enviarPorTema($n, $obtenerEmisor(), $mensaje)
                : self::enviarPorCelulares($n, $obtenerEmisor, $mensaje);

            $n->update([
                'estado'           => Notificacion::ESTADO_ENVIADA,
                'total_intentados' => $intentados,
                'total_aceptados'  => $aceptados,
                'enviada_at'       => now(),
                'error'            => null,
            ]);
        } catch (\Throwable $e) {
            report($e);
            self::marcarFallida($n->id, $e->getMessage());
        }
    }

    /** Deja una notificación como fallida (solo si estaba en cola o enviándose). */
    public static function marcarFallida(int $notificacionId, string $motivo): void
    {
        Notificacion::whereKey($notificacionId)
            ->whereIn('estado', [Notificacion::ESTADO_PENDIENTE, Notificacion::ESTADO_ENVIANDO])
            ->update(['estado' => Notificacion::ESTADO_FALLIDA, 'error' => Str::limit($motivo, 490), 'updated_at' => now()]);
    }

    /**
     * Rescata las que quedaron a medias (se cortó el proceso de la cola, por ejemplo al reiniciarlo
     * en un deploy): enviándose hace más de 10 minutos o en cola hace más de 30. Quedan "fallidas"
     * con el motivo y se pueden reintentar (solo a quien no la recibió). Corre cada minuto.
     */
    public static function recuperarAtascadas(): int
    {
        $enviando = Notificacion::where('estado', Notificacion::ESTADO_ENVIANDO)
            ->where('updated_at', '<', now()->subMinutes(self::MINUTOS_ENVIANDO))
            ->update(['estado' => Notificacion::ESTADO_FALLIDA, 'updated_at' => now(),
                'error' => 'El envío se interrumpió antes de terminar. Puedes reintentarlo: solo se enviará a quienes no la recibieron.']);

        $enCola = Notificacion::where('estado', Notificacion::ESTADO_PENDIENTE)
            ->where('updated_at', '<', now()->subMinutes(self::MINUTOS_EN_COLA))
            ->update(['estado' => Notificacion::ESTADO_FALLIDA, 'updated_at' => now(),
                'error' => 'No salió de la cola de envíos (¿está corriendo el proceso de la cola?). Puedes reintentarla.']);

        return $enviando + $enCola;
    }

    // =========================================================================
    // CARRUSEL DE NOVEDADES (inicio público de la app)
    // =========================================================================

    /** Las novedades vigentes (máximo 3, la más nueva primero), listas para la app. */
    public static function carrusel(): array
    {
        return Cache::remember(self::CACHE_CARRUSEL, 60, fn() => Notificacion::enCarrusel()
            ->orderByDesc('mostrar_hasta')
            ->orderByDesc('id')
            ->limit(self::MAX_CARRUSEL)
            ->get()
            ->map(fn(Notificacion $n) => self::novedadParaApp($n))
            ->all());
    }

    /** Una novedad pública (para abrirla al tocar la notificación). null si no existe o no salió. */
    public static function novedadPublica(int $id): ?array
    {
        $n = Notificacion::where('tipo', Notificacion::TIPO_NOVEDAD)
            ->whereNotIn('estado', [Notificacion::ESTADO_PROGRAMADA, Notificacion::ESTADO_CANCELADA])
            ->find($id);

        return $n ? self::novedadParaApp($n) : null;
    }

    public static function olvidarCarrusel(): void
    {
        Cache::forget(self::CACHE_CARRUSEL);
    }

    // =========================================================================
    // CELULARES
    // =========================================================================

    /** Registra (o pasa a este estudiante) el celular. Se llama al iniciar sesión en la app. */
    public static function registrarDispositivo(User $user, string $token, ?string $plataforma = null, ?string $version = null): DispositivoPush
    {
        $dispositivo = DispositivoPush::updateOrCreate(['token' => $token], [
            'user_id'       => $user->id,
            'plataforma'    => $plataforma ?: 'android',
            'app_version'   => $version ? Str::limit($version, 27, '') : null,
            'ultimo_uso_at' => now(),
        ]);

        // Un estudiante no acumula celulares viejos
        DispositivoPush::where('user_id', $user->id)
            ->orderByDesc('ultimo_uso_at')
            ->skip(self::MAX_DISPOSITIVOS)
            ->take(100)
            ->pluck('id')
            ->whenNotEmpty(fn($viejos) => DispositivoPush::whereIn('id', $viejos)->delete());

        return $dispositivo;
    }

    /** Al cerrar sesión: ese celular deja de recibir sus notificaciones. */
    public static function quitarDispositivo(User $user, string $token): void
    {
        DispositivoPush::where('user_id', $user->id)->where('token', $token)->delete();
    }

    // =========================================================================
    // BANDEJA (lo marca la app)
    // =========================================================================

    /*
     * Los totales de tocadas y leídas suman 1 solo cuando la fila de verdad cambia (la marca se
     * pone únicamente si estaba vacía, en la misma consulta): sin recontar toda la notificación y
     * sin contar dos veces si la app avisa repetido.
     */

    public static function marcarLeida(User $user, int $notificacionId): bool
    {
        $fila = self::filaBandeja($user->id, $notificacionId);
        if (! $fila) return false;

        self::marcar($fila, 'leida_at', 'total_leidos');

        return true;
    }

    /** La tocó en el celular: abierta y leída. */
    public static function marcarTocada(User $user, int $notificacionId): bool
    {
        $fila = self::filaBandeja($user->id, $notificacionId);
        if (! $fila) return false;

        self::marcar($fila, 'tocada_at', 'total_tocados');
        self::marcar($fila, 'leida_at', 'total_leidos');

        return true;
    }

    public static function leerTodas(User $user): int
    {
        $leidas = 0;
        NotificacionDestinatario::where('user_id', $user->id)
            ->whereNull('leida_at')
            ->where('created_at', '>=', now()->subDays(self::DIAS_BANDEJA))
            ->select(['id', 'notificacion_id'])
            ->chunkById(100, function (Collection $filas) use (&$leidas) {
                foreach ($filas as $fila) $leidas += self::marcar($fila, 'leida_at', 'total_leidos');
            });

        return $leidas;
    }

    public static function sinLeer(int $userId): int
    {
        return NotificacionDestinatario::where('user_id', $userId)
            ->whereNull('leida_at')
            ->where('created_at', '>=', now()->subDays(self::DIAS_BANDEJA))
            ->count();
    }

    // =========================================================================
    // NOTICIAS DEL SITIO Y LIMPIEZA
    // =========================================================================

    /**
     * Avisa las noticias y cursos del sitio marcados "Enviar notificación" (después de cada
     * sincronización). Lo publicado hace más de 48 horas, o mientras el switch "Noticias del
     * sitio" está apagado, se da por avisado sin enviar (no llega después acumulado).
     */
    public static function avisarPublicacionesSitio(): int
    {
        $enviadas = 0;
        $activo   = PushAutomatico::activo(PushAutomatico::NOTICIAS);

        foreach (PublicacionSitio::porNotificar()->orderBy('publicado_en')->get() as $p) {
            $reciente = $p->publicado_en?->gte(now()->subHours(self::HORAS_NOTICIA_RECIENTE));

            if ($activo && $reciente && ! self::yaExiste('publicacion_sitio', $p->id)) {
                self::crear([
                    'tipo'        => 'noticia_sitio',
                    'titulo'      => self::tituloPublicacion($p),
                    'cuerpo'      => $p->resumen ?: $p->titulo,
                    'audiencia'   => ['tipo' => 'publico', 'etiqueta' => AudienciaPush::etiqueta('publico')],
                    'destino'     => ['pantalla' => 'noticia', 'id' => $p->clave, 'url' => $p->enlace_externo ?: $p->url],
                    'tema'        => self::TEMA_NOVEDADES,
                    'origen_tipo' => 'publicacion_sitio',
                    'origen_id'   => $p->id,
                ]);
                $enviadas++;
            }

            $p->update(['notificada_at' => now()]);
        }

        return $enviadas;
    }

    /** Borra la bandeja de más de 30 días y los celulares sin uso en 90 días. El resumen queda. */
    public static function limpiar(): array
    {
        return [
            'bandeja'      => NotificacionDestinatario::where('created_at', '<', now()->subDays(self::DIAS_BANDEJA))->delete(),
            'dispositivos' => DispositivoPush::where('updated_at', '<', now()->subDays(90))->delete(),
        ];
    }

    /** Lo que se ve de una notificación en la app (bandeja y carrusel). */
    public static function paraApp(Notificacion $n): array
    {
        $destino = self::destino($n);

        return [
            'id'         => $n->id,
            'tipo'       => $n->tipo,
            'titulo'     => $n->titulo,
            'cuerpo'     => $n->cuerpo,
            'detalle'    => $n->detalle,
            'imagen_url' => self::imagenPublica($n),
            // Pantalla de la app que abre al tocarla (novedad, avisos, calificaciones, horario, noticia)
            'pantalla'   => $destino['pantalla'] ?? null,
            'destino_id' => isset($destino['id']) ? (string) $destino['id'] : null,
            'url'        => $destino['url'] ?? null,
            'fecha'      => ($n->enviada_at ?? $n->created_at)?->toIso8601String(),
        ];
    }

    // =========================================================================
    // INTERNOS
    // =========================================================================

    /**
     * Arma la bandeja (quién la recibe) en el momento de salir. Las novedades quedan 7 días en
     * el carrusel desde ese momento.
     */
    private static function publicar(Notificacion $n, ?iterable $userIds): void
    {
        $ids = collect($userIds ?? AudienciaPush::usuarios($n->audiencia))
            ->map(fn($id) => (int) $id)->filter()->unique()->values();

        $ahora = now();
        foreach ($ids->chunk(1000) as $lote) {
            NotificacionDestinatario::insertOrIgnore($lote->map(fn($id) => [
                'notificacion_id' => $n->id, 'user_id' => $id, 'created_at' => $ahora, 'updated_at' => $ahora,
            ])->values()->all());
        }

        $n->total_destinatarios = $ids->count();
        if ($n->tipo === Notificacion::TIPO_NOVEDAD) {
            $n->mostrar_hasta = $ahora->copy()->addDays(self::DIAS_NOVEDAD);
            self::olvidarCarrusel();
        }
        $n->save();
    }

    /**
     * @param \Closure(): EmisorPush $obtenerEmisor Firebase se prepara solo si hay celulares
     * @return array{0: int, 1: int} [intentados, aceptados]
     */
    private static function enviarPorCelulares(Notificacion $n, \Closure $obtenerEmisor, MensajePush $mensaje): array
    {
        // En un reintento no se repite a quien Google ya aceptó
        NotificacionDestinatario::where('notificacion_id', $n->id)
            ->whereNull('aceptada_at')
            ->select(['id', 'user_id'])
            ->chunkById(500, function (Collection $filas) use ($n, $obtenerEmisor, $mensaje) {
                $celulares = DispositivoPush::whereIn('user_id', $filas->pluck('user_id'))->get(['user_id', 'token']);
                if ($celulares->isEmpty()) return;

                $r = $obtenerEmisor()->enviarATokens($celulares->pluck('token')->all(), $mensaje);

                if ($r->invalidos) {
                    DispositivoPush::whereIn('token', $r->invalidos)->delete();
                }

                $conCelular = $celulares->pluck('user_id')->unique();
                $recibieron = $celulares->whereIn('token', $r->aceptados)->pluck('user_id')->unique();

                NotificacionDestinatario::where('notificacion_id', $n->id)->whereIn('user_id', $conCelular)->update(['intentado' => true]);
                NotificacionDestinatario::where('notificacion_id', $n->id)->whereIn('user_id', $recibieron)->update(['aceptada_at' => now()]);
            });

        // El resumen se cuenta de la bandeja (incluye lo aceptado en un intento anterior)
        return [
            NotificacionDestinatario::where('notificacion_id', $n->id)->where('intentado', true)->count(),
            NotificacionDestinatario::where('notificacion_id', $n->id)->whereNotNull('aceptada_at')->count(),
        ];
    }

    /**
     * Novedades públicas: un solo envío al tema (llega a toda instalación de la app). Los
     * estudiantes con la app la tienen además en su bandeja (no se les envía dos veces).
     *
     * @return array{0: int, 1: int}
     */
    private static function enviarPorTema(Notificacion $n, EmisorPush $emisor, MensajePush $mensaje): array
    {
        $emisor->enviarATema($n->tema, $mensaje);

        $total = NotificacionDestinatario::where('notificacion_id', $n->id)
            ->update(['intentado' => true, 'aceptada_at' => now()]);

        return [$total, $total];
    }

    /** Datos para la app (todos como texto): qué notificación es y qué pantalla abrir. */
    private static function datos(Notificacion $n): array
    {
        $destino = self::destino($n);

        return array_map('strval', array_filter([
            'notificacion_id' => $n->id,
            'tipo'            => $n->tipo,
            'pantalla'        => $destino['pantalla'] ?? null,
            'id'              => $destino['id'] ?? null,
            'url'             => $destino['url'] ?? null,
        ], fn($v) => $v !== null && $v !== ''));
    }

    /** Qué pantalla abre en la app: la indicada, o el detalle de la propia notificación. */
    private static function destino(Notificacion $n): array
    {
        if (! empty($n->destino['pantalla'])) return $n->destino;

        return ['pantalla' => $n->tipo === Notificacion::TIPO_NOVEDAD ? 'novedad' : 'notificacion', 'id' => $n->id];
    }

    private static function novedadParaApp(Notificacion $n): array
    {
        return self::paraApp($n) + ['mostrar_hasta' => $n->mostrar_hasta?->toIso8601String()];
    }

    /** URL pública de la imagen (Firebase la descarga para mostrarla en la notificación). */
    private static function imagenPublica(Notificacion $n): ?string
    {
        return $n->imagen_path ? $n->imagen_url : null;
    }

    private static function filaBandeja(int $userId, int $notificacionId): ?NotificacionDestinatario
    {
        return NotificacionDestinatario::where('user_id', $userId)
            ->where('notificacion_id', $notificacionId)
            ->first(['id', 'notificacion_id']);
    }

    /** Pone la marca si estaba vacía y, solo entonces, suma 1 al total. Devuelve 1 si cambió. */
    private static function marcar(NotificacionDestinatario $fila, string $columna, string $total): int
    {
        $cambio = NotificacionDestinatario::whereKey($fila->id)->whereNull($columna)
            ->update([$columna => now(), 'updated_at' => now()]);

        if ($cambio) Notificacion::whereKey($fila->notificacion_id)->increment($total);

        return $cambio;
    }

    /** Texto sin HTML; con saltos de línea en el detalle, en una sola línea en lo demás. */
    public static function textoPlano(string $texto, int $largo, bool $conSaltos = false): string
    {
        $texto = str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", $texto);
        $texto = html_entity_decode(strip_tags($texto), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $texto = $conSaltos
            ? trim(preg_replace("/\n{3,}/", "\n\n", preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $texto))))
            : trim(preg_replace('/\s+/u', ' ', $texto));

        return Str::limit($texto, $largo - 1, '…');
    }

    private static function tituloPublicacion(PublicacionSitio $p): string
    {
        $prefijo = match (true) {
            $p->origen === 'curso'                             => 'Nueva oferta',
            str_starts_with((string) $p->tipo, 'Convocatoria') => 'Nueva convocatoria',
            str_starts_with((string) $p->tipo, 'Evento')       => 'Nuevo evento',
            default                                            => 'Novedad',
        };

        return $prefijo . ': ' . $p->titulo;
    }
}
