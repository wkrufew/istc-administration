<?php

namespace App\Livewire\Administration;

use App\Models\AsignacionDocente;
use App\Models\Carrera;
use App\Models\Notificacion;
use App\Models\NotificacionDestinatario;
use App\Models\Periodo;
use App\Models\User;
use App\Services\Push\AudienciaPush;
use App\Services\Push\PushAutomatico;
use App\Services\Push\PushService;
use App\Support\ImagenNovedad;
use App\Support\PerfilUsuario;
use App\Traits\WithAuthorization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Notificaciones push de la app (permiso "enviar_notificaciones_push"):
 *  - Enviar: novedad pública (carrusel del inicio, 7 días, máximo 3) o notificación dirigida
 *    (todos, carrera, período, curso o un estudiante); con imagen; ahora o programada;
 *  - Historial: todo lo enviado (también lo automático) con sus indicadores;
 *  - Envíos automáticos: un switch por tipo.
 */
class NotificacionesPush extends Component
{
    use WithAuthorization, WithFileUploads, WithPagination;

    public const PERMISO = 'enviar_notificaciones_push';
    public const MAX_TITULO  = 65;
    public const MAX_DETALLE = 2000;
    public const MAX_DIAS_PROGRAMAR = 90;
    public const CACHE_RESUMEN = 'push.resumen_admin';

    /** Historial por defecto: lo enviado a mano (lo automático se ve con el filtro). */
    public const TIPOS_MANUALES = [Notificacion::TIPO_NOVEDAD, Notificacion::TIPO_DIRIGIDA];

    /** Campos que cambian a quién le llega (al cambiarlos se recalcula el alcance). */
    private const CAMPOS_AUDIENCIA = ['tipo', 'audiencia', 'carrera_id', 'periodo_id', 'asignacion_id', 'estudiante_id', 'filtro_carrera_curso'];

    #[Url(as: 'ver')]
    public string $pestana = 'enviar';

    // ── Formulario ───────────────────────────────────────────
    public ?int $editandoId = null;
    public string $tipo = Notificacion::TIPO_NOVEDAD;      // novedad | dirigida
    public string $audiencia = 'todos';
    public string|int $carrera_id = '';
    public string|int $periodo_id = '';
    public string|int $filtro_carrera_curso = '';
    public string|int $asignacion_id = '';
    public ?int $estudiante_id = null;
    public string $buscarEstudiante = '';
    public string $titulo = '';
    public string $detalle = '';
    public $imagen = null;
    public ?string $imagenActual = null;
    public string $cuando = 'ahora';                       // ahora | programar
    public string $programada_para = '';

    /** A cuántos llega y cuántos tienen la app: se calcula solo al cambiar la audiencia. */
    #[Locked]
    public ?array $alcance = null;

    // ── Historial ────────────────────────────────────────────
    public string $filtroTipo = '';
    public string $filtroEstado = '';
    public string $buscar = '';
    public ?int $verId = null;

    public function mount(): void
    {
        $this->requierePermiso(self::PERMISO);
        $this->periodo_id = Periodo::periodoActivoGlobal()?->id ?? '';
        if (! in_array($this->pestana, ['enviar', 'historial', 'automaticos'], true)) $this->pestana = 'enviar';
        $this->recalcularAlcance();
    }

    // =========================================================
    // ENVIAR / PROGRAMAR
    // =========================================================
    public function enviar(): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $this->validate($this->reglas(), $this->mensajes());

        $audiencia = $this->armarAudiencia();
        if (! $audiencia) return;

        $editando = $this->editandoId ? Notificacion::find($this->editandoId) : null;
        if ($this->editandoId && (! $editando || ! $editando->es_programada)) {
            $this->toast('error', 'Esa notificación ya salió o fue cancelada: no se puede editar.');
            $this->limpiarFormulario();
            return;
        }

        // La imagen nueva se guarda primero; la anterior se borra solo cuando el cambio quedó
        // aplicado (si la programada salió justo mientras se editaba, conserva su imagen)
        try {
            $imagenNueva = $this->imagen ? ImagenNovedad::guardar($this->imagen) : null;
        } catch (\RuntimeException $e) {
            $this->addError('imagen', $e->getMessage());
            return;
        }
        $imagenPath = $imagenNueva ?? $this->imagenActual;

        $programada = $this->cuando === 'programar' ? Carbon::parse($this->programada_para) : null;
        $esNovedad  = $this->tipo === Notificacion::TIPO_NOVEDAD;

        if ($editando) {
            // Solo se edita mientras sigue programada (con bloqueo, por si el cron la toma)
            $actualizada = Notificacion::whereKey($editando->id)->where('estado', Notificacion::ESTADO_PROGRAMADA)->update([
                'tipo'            => $this->tipo,
                'titulo'          => PushService::textoPlano($this->titulo, 150),
                'cuerpo'          => PushService::textoPlano($this->detalle, PushService::LARGO_CUERPO),
                'detalle'         => PushService::textoPlano($this->detalle, 5000, true),
                'imagen_path'     => $imagenPath,
                'audiencia'       => json_encode($audiencia),
                'tema'            => $esNovedad ? PushService::TEMA_NOVEDADES : null,
                'programada_para' => $programada ?? now(),
                'updated_at'      => now(),
            ]);
            if (! $actualizada) {
                ImagenNovedad::borrar($imagenNueva);
                $this->toast('error', 'Esa notificación ya salió mientras la editabas.');
                $this->limpiarFormulario();
                return;
            }
            if ($editando->imagen_path && $editando->imagen_path !== $imagenPath) {
                ImagenNovedad::borrar($editando->imagen_path);
            }
            if (! $programada) PushService::liberarProgramadas();
            $mensaje = $programada ? 'Notificación programada actualizada.' : 'Notificación enviada.';
        } else {
            PushService::crear([
                'tipo'            => $this->tipo,
                'titulo'          => $this->titulo,
                'detalle'         => $this->detalle,
                'imagen_path'     => $imagenPath,
                'audiencia'       => $audiencia,
                'tema'            => $esNovedad ? PushService::TEMA_NOVEDADES : null,
                'creada_por'      => Auth::id(),
                'programada_para' => $programada,
            ]);
            $mensaje = match (true) {
                (bool) $programada => 'Programada para el ' . $programada->format('d/m/Y \a \l\a\s H:i') . '.',
                $esNovedad         => 'Novedad publicada: ya está en el inicio de la app y se está enviando.',
                default            => 'Notificación enviada.',
            };
        }

        $this->limpiarFormulario();
        $this->toast('success', $mensaje);
    }

    public function editar(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $n = Notificacion::find($id);
        if (! $n || ! $n->es_programada) {
            $this->toast('warning', 'Solo se pueden editar las notificaciones programadas que aún no salen.');
            return;
        }

        $this->limpiarFormulario();
        $a = $n->audiencia ?? [];
        $this->editandoId   = $n->id;
        $this->tipo         = $n->tipo;
        $this->audiencia    = in_array($a['tipo'] ?? '', array_keys(AudienciaPush::TIPOS), true) ? $a['tipo'] : 'todos';
        $this->titulo       = $n->titulo;
        $this->detalle      = (string) ($n->detalle ?? $n->cuerpo);
        $this->imagenActual = $n->imagen_path;
        $this->cuando       = 'programar';
        $this->programada_para = $n->programada_para?->format('Y-m-d\TH:i') ?? '';

        match ($this->audiencia) {
            'carrera'    => $this->carrera_id = $a['id'] ?? '',
            'periodo'    => $this->periodo_id = $a['id'] ?? '',
            'curso'      => $this->asignacion_id = $a['id'] ?? '',
            'estudiante' => $this->estudiante_id = $a['id'] ?? null,
            default      => null,
        };
        if ($this->audiencia === 'curso' && $this->asignacion_id) {
            $this->periodo_id = AsignacionDocente::whereKey($this->asignacion_id)->value('periodo_id') ?? $this->periodo_id;
        }

        $this->pestana = 'enviar';
        $this->recalcularAlcance();
    }

    public function cancelarEdicion(): void
    {
        $this->limpiarFormulario();
    }

    /** Se valida apenas se sube: si no es una imagen válida se descarta (no llega a la vista previa). */
    public function updatedImagen(): void
    {
        $this->resetErrorBag('imagen');
        $v = Validator::make(['imagen' => $this->imagen], ['imagen' => $this->reglaImagen()], $this->mensajes());
        if ($v->fails()) {
            $this->imagen = null;
            $this->addError('imagen', $v->errors()->first('imagen'));
        }
    }

    public function quitarImagen(): void
    {
        $this->imagen = null;
        $this->imagenActual = null;
    }

    public function cancelar(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $n = Notificacion::find($id);
        if ($n && PushService::cancelar($n)) {
            if ($this->editandoId === $id) $this->limpiarFormulario();
            $this->toast('success', 'Notificación programada cancelada.');
        } else {
            $this->toast('warning', 'Ya no se puede cancelar: salió o ya estaba cancelada.');
        }
    }

    public function quitarDelCarrusel(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $n = Notificacion::find($id);
        $n && PushService::quitarDelCarrusel($n)
            ? $this->toast('success', 'La novedad ya no se muestra en el inicio de la app.')
            : $this->toast('warning', 'Esa novedad ya no estaba en el inicio.');
    }

    public function reintentar(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $n = Notificacion::find($id);
        $n && PushService::reintentar($n)
            ? $this->toast('success', 'Se está volviendo a enviar (solo a quienes no la recibieron).')
            : $this->toast('warning', 'Solo se pueden reintentar las fallidas.');
    }

    // =========================================================
    // ENVÍOS AUTOMÁTICOS
    // =========================================================
    public function cambiarSwitch(string $clave): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;
        if (! array_key_exists($clave, PushAutomatico::SWITCHES)) return;

        $activo = ! PushAutomatico::activo($clave);
        PushAutomatico::cambiar($clave, $activo);
        $this->toast('success', PushAutomatico::SWITCHES[$clave][0] . ($activo ? ': encendido.' : ': apagado.'));
    }

    // =========================================================
    // HISTORIAL
    // =========================================================
    public function verFallidas(): void
    {
        $this->filtroTipo = 'todos';
        $this->filtroEstado = 'fallida';
        $this->resetPage();
    }

    public function verDetalle(int $id): void
    {
        if ($this->sinPermiso(self::PERMISO)) return;

        $this->verId = $id;
        $this->resetPage('destinatarios');
    }

    public function cerrarDetalle(): void
    {
        $this->verId = null;
    }

    public function updated(string $prop): void
    {
        if (in_array($prop, ['filtroTipo', 'filtroEstado', 'buscar'], true)) $this->resetPage();
        if ($prop === 'audiencia') {
            $this->resetValidation(['carrera_id', 'periodo_id', 'asignacion_id', 'estudiante_id']);
        }
        if (in_array($prop, ['periodo_id', 'filtro_carrera_curso'], true)) $this->asignacion_id = '';
        if ($prop === 'tipo' && $this->tipo === Notificacion::TIPO_NOVEDAD) $this->audiencia = 'todos';
        if (in_array($prop, self::CAMPOS_AUDIENCIA, true)) $this->recalcularAlcance();
    }

    public function elegirEstudiante(int $id): void
    {
        $this->estudiante_id = $id;
        $this->buscarEstudiante = '';
        $this->resetValidation('estudiante_id');
        $this->recalcularAlcance();
    }

    // =========================================================
    // DATOS
    // =========================================================
    #[Computed]
    public function historial()
    {
        return Notificacion::with('creadaPor:id,name,first_name,last_name')
            ->when($this->filtroTipo === '', fn($q) => $q->whereIn('tipo', self::TIPOS_MANUALES))
            ->when($this->filtroTipo !== '' && $this->filtroTipo !== 'todos', fn($q) => $q->where('tipo', $this->filtroTipo))
            ->when($this->filtroEstado, fn($q) => $q->where('estado', $this->filtroEstado))
            ->when(trim($this->buscar) !== '', fn($q) => $q->where('titulo', 'like', '%' . trim($this->buscar) . '%'))
            ->orderByRaw("CASE WHEN estado = 'programada' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate(15);
    }

    /**
     * Indicadores del encabezado (envíos manuales de los últimos 30 días; porcentajes sobre los
     * aceptados por Google, igual que en la tabla). Se guardan 1 minuto: no se recalculan en cada clic.
     */
    #[Computed]
    public function resumen(): array
    {
        return Cache::remember(self::CACHE_RESUMEN, 60, function () {
            $desde = now()->subDays(30);
            $t = Notificacion::where('estado', Notificacion::ESTADO_ENVIADA)
                ->where('enviada_at', '>=', $desde)
                ->whereIn('tipo', self::TIPOS_MANUALES)
                ->selectRaw('COUNT(*) AS enviadas, COALESCE(SUM(total_aceptados), 0) AS aceptados')
                ->selectRaw('COALESCE(SUM(total_tocados), 0) AS tocados, COALESCE(SUM(total_leidos), 0) AS leidos')
                ->first();
            $aceptados = (int) $t->aceptados;

            return [
                'enviadas'    => (int) $t->enviadas,
                'programadas' => Notificacion::where('estado', Notificacion::ESTADO_PROGRAMADA)->count(),
                // Fallidas de todo tipo (también automáticas): hay que verlas
                'fallidas'    => Notificacion::where('estado', Notificacion::ESTADO_FALLIDA)->where('created_at', '>=', $desde)->count(),
                'con_app'     => AudienciaPush::contar(['tipo' => 'todos'])['con_app'],
                'tocadas'     => $aceptados ? (int) round($t->tocados * 100 / $aceptados) : null,
                'leidas'      => $aceptados ? (int) round($t->leidos * 100 / $aceptados) : null,
            ];
        });
    }

    /** Vista previa de la imagen (la recién subida o la que ya tenía). */
    #[Computed]
    public function vistaPrevia(): ?string
    {
        try {
            if ($this->imagen) return $this->imagen->temporaryUrl();
        } catch (\Throwable) {
            return null;
        }

        return $this->imagenActual ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->imagenActual) : null;
    }

    #[Computed]
    public function detalleVisto(): ?Notificacion
    {
        return $this->verId ? Notificacion::with('creadaPor:id,name,first_name,last_name')->find($this->verId) : null;
    }

    #[Computed]
    public function destinatariosVistos()
    {
        if (! $this->verId) return null;

        return NotificacionDestinatario::with('user:id,name,first_name,last_name,cedula')
            ->where('notificacion_id', $this->verId)
            ->orderByRaw('CASE WHEN tocada_at IS NOT NULL THEN 0 WHEN leida_at IS NOT NULL THEN 1 WHEN aceptada_at IS NOT NULL THEN 2 ELSE 3 END')
            ->orderBy('id')
            ->paginate(20, pageName: 'destinatarios');
    }

    #[Computed]
    public function carrusel()
    {
        return Notificacion::enCarrusel()->orderByDesc('mostrar_hasta')->orderByDesc('id')->limit(PushService::MAX_CARRUSEL)->get();
    }

    #[Computed]
    public function programadas()
    {
        return Notificacion::where('estado', Notificacion::ESTADO_PROGRAMADA)->orderBy('programada_para')->limit(20)->get();
    }

    #[Computed]
    public function carreras()
    {
        return Carrera::where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function periodos()
    {
        return Periodo::orderByDesc('fecha_inicio')->limit(12)->get(['id', 'code', 'description']);
    }

    #[Computed]
    public function asignaciones()
    {
        if (! $this->periodo_id) return collect();

        return AsignacionDocente::with(['materia:id,name,semestre_id', 'materia.semestre:id,carrera_id', 'paralelo:id,name', 'docente:id,name,first_name,last_name'])
            ->where('periodo_id', $this->periodo_id)
            ->when($this->filtro_carrera_curso, fn($q) => $q->whereHas('materia.semestre', fn($s) => $s->where('carrera_id', $this->filtro_carrera_curso)))
            ->get()
            ->sortBy(fn($a) => ($a->materia?->name ?? '') . ' ' . ($a->paralelo?->name ?? ''))
            ->values();
    }

    #[Computed]
    public function estudiantesEncontrados()
    {
        $texto = trim($this->buscarEstudiante);
        if (mb_strlen($texto) < 3) return collect();

        return User::role('Estudiante')
            ->where('is_active', true)
            ->where(fn($q) => $q->where('cedula', 'like', $texto . '%')
                ->orWhere('name', 'like', '%' . $texto . '%')
                ->orWhere('first_name', 'like', '%' . $texto . '%')
                ->orWhere('last_name', 'like', '%' . $texto . '%'))
            ->orderBy('last_name')
            ->limit(8)
            ->get(['id', 'name', 'first_name', 'last_name', 'cedula']);
    }

    #[Computed]
    public function estudianteElegido(): ?User
    {
        return $this->estudiante_id ? User::find($this->estudiante_id, ['id', 'name', 'first_name', 'last_name', 'cedula']) : null;
    }

    /** Cuántos la recibirían y cuántos tienen la app (contado en la base, sin traer los ids). */
    private function recalcularAlcance(): void
    {
        $audiencia = $this->tipo === Notificacion::TIPO_NOVEDAD ? ['tipo' => 'publico'] : $this->audienciaActual();
        $this->alcance = $audiencia ? AudienciaPush::contar($audiencia) : null;
    }

    // =========================================================
    // HELPERS
    // =========================================================
    private function reglas(): array
    {
        $reglas = [
            'tipo'    => 'required|in:novedad,dirigida',
            'titulo'  => 'required|string|min:3|max:' . self::MAX_TITULO,
            'detalle' => 'required|string|min:3|max:' . self::MAX_DETALLE,
            'imagen'  => $this->reglaImagen(),
            'cuando'  => 'required|in:ahora,programar',
        ];

        if ($this->cuando === 'programar') {
            $reglas['programada_para'] = 'required|date|after:' . now()->addMinute()->format('Y-m-d H:i')
                . '|before:' . now()->addDays(self::MAX_DIAS_PROGRAMAR)->format('Y-m-d');
        }

        if ($this->tipo === Notificacion::TIPO_DIRIGIDA) {
            $reglas['audiencia'] = 'required|in:' . implode(',', array_keys(AudienciaPush::TIPOS));
            $reglas += match ($this->audiencia) {
                'carrera'    => ['carrera_id' => 'required|exists:carreras,id'],
                'periodo'    => ['periodo_id' => 'required|exists:periodos,id'],
                'curso'      => ['asignacion_id' => 'required|exists:asignacion_docentes,id'],
                'estudiante' => ['estudiante_id' => 'required|exists:users,id'],
                default      => [],
            };
        }

        return $reglas;
    }

    private function reglaImagen(): string
    {
        return 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:min_width=' . ImagenNovedad::MIN_ANCHO
            . ',max_width=' . ImagenNovedad::MAX_LADO . ',max_height=' . ImagenNovedad::MAX_LADO;
    }

    private function mensajes(): array
    {
        return [
            'programada_para.after'  => 'La fecha y hora deben ser futuras.',
            'programada_para.before' => 'Se puede programar hasta ' . self::MAX_DIAS_PROGRAMAR . ' días adelante.',
            'imagen.image'           => 'El archivo debe ser una imagen.',
            'imagen.mimes'           => 'La imagen debe ser JPG, PNG o WebP.',
            'imagen.max'             => 'La imagen pesa más de 5 MB.',
            'imagen.dimensions'      => 'La imagen debe medir entre ' . ImagenNovedad::MIN_ANCHO . ' píxeles de ancho y '
                . ImagenNovedad::MAX_LADO . ' píxeles por lado.',
        ];
    }

    /** Audiencia validada, con su etiqueta para el historial. */
    private function armarAudiencia(): ?array
    {
        if ($this->tipo === Notificacion::TIPO_NOVEDAD) {
            return ['tipo' => 'publico', 'etiqueta' => AudienciaPush::etiqueta('publico')];
        }

        $a = $this->audienciaActual();
        if ($a && $a['tipo'] === 'estudiante') {
            $u = User::find($a['id']);
            if (! $u || ! PerfilUsuario::esEstudiante($u)) {
                $this->addError('estudiante_id', 'Elige un estudiante de la lista.');
                return null;
            }
        }

        return $a;
    }

    private function audienciaActual(): ?array
    {
        return match ($this->audiencia) {
            'todos'   => ['tipo' => 'todos', 'etiqueta' => AudienciaPush::etiqueta('todos')],
            'carrera' => ($c = $this->carrera_id ? Carrera::find($this->carrera_id) : null)
                ? ['tipo' => 'carrera', 'id' => $c->id, 'etiqueta' => AudienciaPush::etiqueta('carrera', $c->name)] : null,
            'periodo' => ($p = $this->periodo_id ? Periodo::find($this->periodo_id) : null)
                ? ['tipo' => 'periodo', 'id' => $p->id, 'etiqueta' => AudienciaPush::etiqueta('periodo', trim($p->code . ' ' . $p->description))] : null,
            'curso'   => ($s = $this->asignacion_id ? AsignacionDocente::with(['materia:id,name', 'paralelo:id,name'])->find($this->asignacion_id) : null)
                ? ['tipo' => 'curso', 'id' => $s->id, 'etiqueta' => AudienciaPush::etiqueta('curso', trim(($s->materia?->name ?? '') . ' — ' . ($s->paralelo?->name ?? ''), ' —'))] : null,
            'estudiante' => ($e = $this->estudianteElegido)
                ? ['tipo' => 'estudiante', 'id' => $e->id, 'etiqueta' => AudienciaPush::etiqueta('estudiante', $e->nombre_completo)] : null,
            default   => null,
        };
    }

    private function limpiarFormulario(): void
    {
        $this->reset(['editandoId', 'titulo', 'detalle', 'imagen', 'imagenActual', 'programada_para', 'estudiante_id', 'buscarEstudiante', 'asignacion_id', 'carrera_id', 'filtro_carrera_curso']);
        $this->tipo = Notificacion::TIPO_NOVEDAD;
        $this->audiencia = 'todos';
        $this->cuando = 'ahora';
        $this->periodo_id = Periodo::periodoActivoGlobal()?->id ?? '';
        $this->resetValidation();
        Cache::forget(self::CACHE_RESUMEN);
        unset($this->carrusel, $this->programadas, $this->historial, $this->resumen, $this->vistaPrevia);
        $this->recalcularAlcance();
    }

    private function toast(string $icono, string $texto): void
    {
        $this->dispatch('swal', ['toast' => true, 'icon' => $icono, 'title' => $texto, 'timer' => 3500]);
    }

    #[Layout('layouts.admin')]
    public function render()
    {
        return view('livewire.administration.notificaciones-push');
    }
}
