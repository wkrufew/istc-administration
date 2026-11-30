<?php

namespace App\Jobs;

use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Services\SettingService;
use App\Services\WhatsappService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class EnviarWhatsappMatricula implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int  $tries   = 2;
    public int  $timeout = 30;

    public function __construct(
        private readonly int  $matriculaId,
        private readonly bool $esPrimerMatricula
    ) {}

    public function handle(WhatsappService $whatsapp): void
    {
        if (SettingService::get('whatsapp.activo', '0') !== '1') return;
        if (SettingService::get('notificaciones.matricula_whatsapp', '0') !== '1') return;

        $matricula = Matricula::with([
            'estudiante',
            'carrera',
            'periodo',
            'obligacionesFinancieras' => fn($q) => $q
                ->whereIn('tipo', \App\Models\ObligacionesFinanciera::TIPOS_HABILITACION)
                ->where('estado', '!=', 'Invalidado'),
        ])->find($this->matriculaId);

        if (! $matricula) {
            Log::warning('WhatsApp Job: matrícula no encontrada', ['matricula_id' => $this->matriculaId]);
            return;
        }

        $estudiante = $matricula->estudiante;
        $telefono   = $estudiante->phone ?? null;

        if (! $telefono) {
            Log::warning('WhatsApp Job: estudiante sin teléfono', [
                'estudiante_id' => $estudiante->id,
                'matricula_id'  => $this->matriculaId,
            ]);
            return;
        }

        // Datos del estudiante
        $nombre          = $estudiante->name ?? '—';
        $cedula          = $estudiante->cedula ?? '—';
        $correo          = $estudiante->email ?? '—';
        $codigoMatricula = $matricula->code ?? '—';
        $carrera         = $matricula->carrera?->name ?? '—';
        $periodo         = $matricula->periodo?->code ?? '—';

        // Datos del instituto desde settings
        $nombreInstituto = SettingService::get('instituto.nombre_largo', config('app.name'));
        $urlPlataforma   = SettingService::get('instituto.web', '—');

        // Lo que falta del pago inmediato: matrícula + arrastres + reintegro + inscripción (los que
        // existan), menos lo ya pagado (p. ej. con el pago de admisión). La colegiatura va en cuotas.
        $obligacion  = $matricula->obligacionesFinancieras->firstWhere('tipo', 'MATRICULA');
        $porPagar    = round((float) $matricula->obligacionesFinancieras
            ->whereIn('tipo', [...ObligacionesFinanciera::TIPOS_HABILITACION, 'INSCRIPCION'])
            ->where('estado', '!=', 'Invalidado')
            ->sum(fn($ob) => max(0, (float) $ob->saldo)), 2);
        $monto       = match (true) {
            ! $obligacion  => '—',
            $porPagar <= 0 => '$0.00 (tu matrícula ya está pagada)',
            default        => '$' . number_format($porPagar, 2),
        };
        $fechaLimite = $obligacion?->fecha_vencimiento && $porPagar > 0
            ? Carbon::parse($obligacion->fecha_vencimiento)->format('d/m/Y')
            : '—';

        // La bienvenida con credenciales anuncia la cédula como contraseña: no al personal que se matricula
        if ($this->esPrimerMatricula && \App\Mail\MatriculaConfirmada::credencialesNuevas($matricula)) {
            $whatsapp->enviarBienvenidaConCredenciales(
                telefono:        $telefono,
                nombre:          $nombre,
                nombreInstituto: $nombreInstituto,
                codigoMatricula: $codigoMatricula,
                carrera:         $carrera,
                periodo:         $periodo,
                monto:           $monto,
                fechaLimite:     $fechaLimite,
                correo:          $correo,
                urlPlataforma:   $urlPlataforma,
            );
        } else {
            $whatsapp->enviarConfirmacionMatricula(
                telefono:        $telefono,
                nombre:          $nombre,
                nombreInstituto: $nombreInstituto,
                codigoMatricula: $codigoMatricula,
                carrera:         $carrera,
                periodo:         $periodo,
                cedula:          $cedula,
                monto:           $monto,
                fechaLimite:     $fechaLimite,
            );
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('WhatsApp Job matrícula falló definitivamente', [
            'matricula_id'        => $this->matriculaId,
            'es_primer_matricula' => $this->esPrimerMatricula,
            'error'               => $exception->getMessage(),
        ]);
    }
}
