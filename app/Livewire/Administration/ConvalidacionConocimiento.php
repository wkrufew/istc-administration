<?php

namespace App\Livewire\Administration;

use App\Models\Calificacion;
use App\Models\Carrera;
use App\Models\Convalidacion;
use App\Models\ConvalidacionDetalle;
use App\Models\ConvalidacionDocumento;
use App\Services\ActaValidacionService;
use App\Traits\WithAuthorization;
use App\Models\DetalleMatricula;
use App\Models\Materia;
use App\Models\Matricula;
use App\Models\Periodo;
use App\Models\Semestre;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\Attributes\Layout;

class ConvalidacionConocimiento extends Component
{
    use WithFileUploads, WithAuthorization;

    public int $paso       = 1;
    public int $totalPasos = 3;

    public int $userId;

    // Paso 1
    public ?int  $carreraId    = null;
    public string $observaciones = '';
    /** Actas opcionales al registrar la validación: tipo => PDF (ver ConvalidacionDocumento::TIPOS) */
    public array $actasNuevas   = [];

    // Paso 2
    public array $seleccionadas = [];

    /** Actas que se suben o reemplazan desde el historial: [convalidacion_id][tipo] => PDF */
    public array $archivosActa  = [];

    public function mount(int $userId): void
    {
        // La ruta ya exige el permiso; se repite por si el componente se usa en otro lugar
        abort_unless(auth()->user()?->can('gestionar_matriculas'), 403);
        $this->userId    = $userId;
        $this->carreraId = $this->carreraDeAdmision();
    }

    /**
     * Carrera fijada por admisión (misma regla que Matriculacion::carreraDeAdmision): un aspirante
     * que aún no se matricula valida en la carrera de su postulación. Si se validara en otra,
     * Matriculación (que también usa la de admisión) no encontraría la validación y lo cobraría
     * como regular. Para cambiarla se edita antes en Aspirantes. null = se elige libremente.
     */
    public function carreraDeAdmision(): ?int
    {
        $aspirante = \App\Models\Aspirante::where('user_id', $this->userId)->first(['id', 'user_id', 'estado', 'carrera_id']);
        if (! $aspirante || $aspirante->estado === 'matriculado' || ! $aspirante->carrera_id) return null;

        $yaTieneMatricula = Matricula::where('user_id', $this->userId)->where('tipo', '!=', Matricula::TIPO_VALIDACION)->exists();

        return $yaTieneMatricula ? null : (int) $aspirante->carrera_id;
    }

    /** Verifica en el servidor que no se haya cambiado la carrera fijada por admisión. */
    private function carreraRespetaAdmision(): bool
    {
        $fijada = $this->carreraDeAdmision();
        if ($fijada && (int) $this->carreraId !== $fijada) {
            $this->carreraId = $fijada;
            $this->addError('carreraId', 'La carrera es la elegida en admisión. Para cambiarla, edítala primero en Aspirantes.');
            return false;
        }
        return true;
    }

    // ── Computed ──────────────────────────────────────────────────────────────

    #[Computed]
    public function estudiante(): ?User
    {
        return User::select('id', 'name', 'email', 'cedula', 'phone')->find($this->userId);
    }

    /** Carrera fijada por admisión (con su estado), para la vista. */
    #[Computed]
    public function carreraFijada(): ?Carrera
    {
        $id = $this->carreraDeAdmision();
        return $id ? Carrera::find($id, ['id', 'name', 'code', 'is_active']) : null;
    }

    #[Computed]
    public function carreras()
    {
        $carreras = Carrera::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']);

        // La de admisión aparece aunque esté desactivada (la vista avisa para revisarla)
        $fijada = $this->carreraFijada;
        if ($fijada && ! $carreras->contains('id', $fijada->id)) {
            $carreras->prepend($fijada);
        }

        return $carreras;
    }

    #[Computed]
    public function semestres()
    {
        if (! $this->carreraId) return collect();

        return Semestre::with([
            'materias' => fn($q) => $q->where('is_active', true)->orderBy('name'),
        ])
            ->where('carrera_id', $this->carreraId)
            ->where('is_active', true)
            ->orderBy('order')
            ->get();
    }

    #[Computed]
    public function historial()
    {
        return Convalidacion::with([
            'carrera:id,name',
            'periodo:id,code',
            'registradoPor:id,name',
            'documentos.subidoPor:id,name',
            'detalles' => fn($q) => $q->with([
                'materia' => fn($mq) => $mq->with('semestre:id,name,order'),
            ])->orderBy('estado'),
        ])
            ->where('user_id', $this->userId)
            ->orderByDesc('created_at')
            ->get();
    }

    #[Computed]
    public function materiasAprobadas(): array
    {
        return DetalleMatricula::where('user_id', $this->userId)
            ->whereHas('calificaciones', fn($q) => $q->where('estado_final', 'Aprobado'))
            ->pluck('materia_id')
            ->map(fn($id) => (string) $id)
            ->toArray();
    }

    // ── Watchers ──────────────────────────────────────────────────────────────

    public function updatedCarreraId(): void
    {
        // El selector está bloqueado; si aun así llega otro valor, vuelve a la de admisión
        $this->carreraRespetaAdmision();

        $this->seleccionadas = [];
        unset($this->semestres, $this->materiasAprobadas);
    }

    // ── Helpers para la vista ─────────────────────────────────────────────────

    public function toggleMateria(int $materiaId): void
    {
        $key = (string) $materiaId;
        if (isset($this->seleccionadas[$key])) {
            unset($this->seleccionadas[$key]);
        } else {
            $this->seleccionadas[$key] = ['nota' => ''];
        }
    }

    public function estadoMateria(int $materiaId, float $notaMinima): string
    {
        $nota = floatval($this->seleccionadas[(string) $materiaId]['nota'] ?? 0);
        if ($nota <= 0) return 'Pendiente';
        return $nota >= $notaMinima ? 'Aprobado' : 'Reprobado';
    }

    public function semestreCompleto(Semestre $semestre): bool
    {
        if ($semestre->materias->isEmpty()) return false;

        foreach ($semestre->materias as $materia) {
            $key = (string) $materia->id;
            if (! isset($this->seleccionadas[$key])) return false;
            $nota = floatval($this->seleccionadas[$key]['nota'] ?? 0);
            if ($nota <= 0 || $nota < floatval($materia->nota_minima_aprobacion ?? 7.00)) return false;
        }
        return true;
    }

    public function resumen(): array
    {
        $aprobadas  = 0;
        $reprobadas = 0;

        foreach ($this->seleccionadas as $materiaId => $datos) {
            $materia = Materia::find((int) $materiaId);
            $nota    = floatval($datos['nota'] ?? 0);
            $notaMin = floatval($materia?->nota_minima_aprobacion ?? 7.00);
            $nota >= $notaMin ? $aprobadas++ : $reprobadas++;
        }

        return [
            'total'      => count($this->seleccionadas),
            'aprobadas'  => $aprobadas,
            'reprobadas' => $reprobadas,
        ];
    }

    public function semestresExonerados(): int
    {
        return $this->semestres->filter(fn($s) => $this->semestreCompleto($s))->count();
    }

    // ── Navegación entre pasos ────────────────────────────────────────────────

    public function siguientePaso(): void
    {
        if ($this->paso === 1) {
            $this->validate(
                ['carreraId' => 'required|exists:carreras,id', 'actasNuevas.*' => 'nullable|file|mimes:pdf|max:' . ConvalidacionDocumento::MAX_KB],
                ['carreraId.required' => 'Debes seleccionar una carrera.', 'actasNuevas.*.mimes' => 'Cada acta debe ser un PDF.',
                 'actasNuevas.*.max' => 'Cada acta puede pesar máximo 5 MB.']
            );
            if (! $this->carreraRespetaAdmision()) return;
        }

        if ($this->paso === 2) {
            if (empty($this->seleccionadas)) {
                $this->addError('seleccionadas', 'Debes seleccionar al menos una materia.');
                return;
            }
            foreach ($this->seleccionadas as $datos) {
                $nota = $datos['nota'] ?? '';
                if ($nota === '' || $nota === null) {
                    $this->addError('seleccionadas', 'Todas las materias seleccionadas deben tener nota.');
                    return;
                }
                if (floatval($nota) < 0 || floatval($nota) > 10) {
                    $this->addError('seleccionadas', 'Las notas deben estar entre 0 y 10.');
                    return;
                }
            }
        }

        $this->paso++;
    }

    public function anteriorPaso(): void
    {
        $this->paso = max(1, $this->paso - 1);
    }

    // ── Confirmación ──────────────────────────────────────────────────────────

    public function confirmar(): void
    {
        if ($this->sinPermiso('gestionar_matriculas')) return;
        if (empty($this->seleccionadas)) return;

        // Red de seguridad: la carrera de admisión también se verifica al confirmar
        if (! $this->carreraRespetaAdmision()) {
            $this->seleccionadas = [];
            $this->paso = 1;
            unset($this->semestres, $this->materiasAprobadas);
            return;
        }

        // Guard: ninguna materia debe tener ya una calificación aprobada
        $materiasIds = array_map('intval', array_keys($this->seleccionadas));
        $conflicto   = DetalleMatricula::where('user_id', $this->userId)
            ->whereIn('materia_id', $materiasIds)
            ->whereHas('calificaciones', fn($q) => $q->where('estado_final', 'Aprobado'))
            ->exists();

        if ($conflicto) {
            $this->dispatch('swal', [
                'icon'  => 'error',
                'title' => 'Conflicto de calificaciones',
                'text'  => 'Una o más materias seleccionadas ya tienen calificaciones aprobadas registradas para este estudiante.',
            ]);
            return;
        }

        $periodo = Periodo::periodoActivoGlobal();
        if (! $periodo) {
            $this->dispatch('swal', [
                'icon'  => 'error',
                'title' => 'Sin período activo',
                'text'  => 'No hay un período académico activo. Activa uno antes de continuar.',
            ]);
            return;
        }

        DB::beginTransaction();
        try {

            // 1 — Convalidacion (las actas se suben al final, cuando ya quedó guardada)
            $convalidacion = Convalidacion::create([
                'user_id'        => $this->userId,
                'carrera_id'     => $this->carreraId,
                'periodo_id'     => $periodo->id,
                'registrado_por' => Auth::id(),
                'observaciones'  => $this->observaciones ?: null,
                'estado'         => 'Confirmada',
            ]);

            // 2 — Matrícula tipo Validacion (estado Completada: no interfiere con el dashboard del estudiante)
            $ultimaId      = Matricula::max('id') ?? 0;
            $matriculaCode = 'ISTC-VAL-' . str_pad($ultimaId + 1, 5, '0', STR_PAD_LEFT);

            $matricula = Matricula::create([
                'code'            => $matriculaCode,
                'tipo'            => Matricula::TIPO_VALIDACION,
                'estado'          => 'Completada',
                'fecha_matricula' => now()->toDateString(),
                'periodo_id'      => $periodo->id,
                'carrera_id'      => $this->carreraId,
                'user_id'         => $this->userId,
                'observaciones'   => 'Generada automáticamente — Validación de Conocimientos.',
            ]);

            // 3 — DetalleMatricula + Calificacion + ConvalidacionDetalle por materia
            foreach ($this->seleccionadas as $materiaId => $datos) {
                $materia = Materia::find((int) $materiaId);
                if (! $materia) continue;

                $nota    = round(floatval($datos['nota'] ?? 0), 2);
                $notaMin = floatval($materia->nota_minima_aprobacion ?? 7.00);
                $estado  = $nota >= $notaMin ? 'Aprobado' : 'Reprobado';

                $detalle = DetalleMatricula::create([
                    'code'          => $matriculaCode . '-' . ($materia->code ?? $materiaId),
                    'tipo'          => 'Validacion',
                    'estado'        => 'Finalizado',
                    'costo_materia' => 0,
                    'es_repeticion' => false,
                    'matricula_id'  => $matricula->id,
                    'materia_id'    => (int) $materiaId,
                    'paralelo_id'   => null,
                    'user_id'       => $this->userId,
                ]);

                Calificacion::create([
                    'nota_final'           => $nota,
                    'estado_final'         => $estado,
                    'docente_id'           => Auth::id(),
                    'detalle_matricula_id' => $detalle->id,
                    'es_borrador'          => false,
                    'es_arrastre'          => false,
                    'numero_intento'       => 1,
                ]);

                ConvalidacionDetalle::create([
                    'convalidacion_id'     => $convalidacion->id,
                    'materia_id'           => (int) $materiaId,
                    'nota'                 => $nota,
                    'estado'               => $estado,
                    'detalle_matricula_id' => $detalle->id,
                ]);
            }

            // 4 — Vincular matrícula a la convalidación
            $convalidacion->update(['matricula_id' => $matricula->id]);

            DB::commit();

            // Actas elegidas en el paso 1. Si alguna falla, la validación ya está guardada: se avisa
            // y se puede subir después desde el historial.
            $actasFallidas = [];
            foreach ($this->actasNuevas as $tipo => $archivo) {
                if (! $archivo) continue;
                try {
                    ActaValidacionService::subir($convalidacion, (string) $tipo, $archivo);
                } catch (\Throwable $e) {
                    $actasFallidas[] = ConvalidacionDocumento::TIPOS[$tipo] ?? $tipo;
                    Log::warning('Acta de validación no subida', ['convalidacion_id' => $convalidacion->id, 'tipo' => $tipo, 'error' => $e->getMessage()]);
                }
            }

            unset($this->semestres, $this->historial, $this->materiasAprobadas);

            $this->dispatch('swal', [
                'icon'             => $actasFallidas ? 'warning' : 'success',
                'title'            => '¡Validación registrada!',
                'text'             => 'Las calificaciones y la matrícula de validación han sido generadas. Procede a matricular al estudiante en el módulo de Matriculación para generar las obligaciones financieras.'
                    . ($actasFallidas ? ' No se pudo subir: ' . implode(', ', $actasFallidas) . '. Súbelas desde el detalle de la validación.' : ''),
                'timer'            => 6000,
                'timerProgressBar' => true,
            ]);

            $this->finalizarWizard();

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('ConvalidacionConocimiento::confirmar — ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            $this->dispatch('swal', [
                'icon'  => 'error',
                'title' => 'Error al confirmar',
                'text'  => 'Ocurrió un error inesperado. Revisa el log del sistema.',
            ]);
        }
    }

    private function finalizarWizard(): void
    {
        $this->paso          = 1;
        $this->carreraId     = $this->carreraDeAdmision();
        $this->seleccionadas = [];
        $this->observaciones = '';
        $this->actasNuevas   = [];
        unset($this->semestres, $this->historial, $this->materiasAprobadas);
    }

    // ── Actas de la validación (desde el historial) ───────────────────────────

    /** Al elegir un PDF en el historial se sube (o reemplaza) en el momento. Clave: "{convalidacion}.{tipo}". */
    public function updatedArchivosActa($archivo, string $clave): void
    {
        [$convalidacionId, $tipo] = array_pad(explode('.', $clave, 2), 2, null);
        $limpiar = function () use ($convalidacionId, $tipo) {
            unset($this->archivosActa[$convalidacionId][$tipo]);
        };

        if ($this->sinPermiso('gestionar_matriculas')) { $limpiar(); return; }

        $this->validate(
            ["archivosActa.{$convalidacionId}.{$tipo}" => 'required|file|mimes:pdf|max:' . ConvalidacionDocumento::MAX_KB],
            ["archivosActa.{$convalidacionId}.{$tipo}.mimes" => 'El acta debe ser un PDF.',
             "archivosActa.{$convalidacionId}.{$tipo}.max"   => 'El acta puede pesar máximo 5 MB.']
        );

        $convalidacion = $this->convalidacionDelEstudiante((int) $convalidacionId);
        if (! $convalidacion) { $limpiar(); return; }

        try {
            $reemplazo = $convalidacion->documentos()->where('tipo', $tipo)->exists();
            ActaValidacionService::subir($convalidacion, (string) $tipo, $archivo);
            $this->dispatch('swal', ['icon' => 'success', 'title' => $reemplazo ? 'Acta reemplazada' : 'Acta subida', 'timer' => 2000]);
        } catch (\DomainException $e) {
            $this->addError("archivosActa.{$convalidacionId}.{$tipo}", $e->getMessage());
        }

        $limpiar();
        unset($this->historial);
    }

    public function eliminarActa(int $convalidacionId, string $tipo): void
    {
        if ($this->sinPermiso('gestionar_matriculas')) return;

        $convalidacion = $this->convalidacionDelEstudiante($convalidacionId);
        if (! $convalidacion) return;

        try {
            ActaValidacionService::eliminar($convalidacion, $tipo);
            $this->dispatch('swal', ['icon' => 'success', 'title' => 'Acta eliminada', 'timer' => 2000]);
        } catch (\DomainException $e) {
            $this->dispatch('swal', ['icon' => 'info', 'title' => $e->getMessage()]);
        }

        unset($this->historial);
    }

    /** Solo validaciones de este estudiante: no se confía en el id que llega del navegador. */
    private function convalidacionDelEstudiante(int $id): ?Convalidacion
    {
        return Convalidacion::where('user_id', $this->userId)->find($id);
    }

    #[Layout('layouts.admin')]
    public function render()
    {
        return view('livewire.administration.convalidacion-conocimiento');
    }
}
