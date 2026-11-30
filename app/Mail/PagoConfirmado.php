<?php

namespace App\Mail;

use App\Models\Matricula;
use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Services\RepartoPagoService;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PagoConfirmado extends Mailable
{
    use Queueable, SerializesModels;

    public string $fechaPago;
    public string $montoFormateado;
    /** Cómo se aplicó el comprobante cuando cubrió más de una obligación (vacío si fue una sola). */
    public array $reparto = [];

    public function __construct(
        public readonly Pago      $pago,
        public readonly Matricula $matricula,
    ) {
        $detalle = RepartoPagoService::detalleComprobante($pago);

        $this->fechaPago       = Carbon::parse($pago->fecha_pago)->format('d/m/Y H:i');
        // El total recibido, aunque se haya repartido entre varias obligaciones
        $this->montoFormateado = '$' . number_format(max((float) $pago->monto, $detalle['total']), 2);
        // Se explica si cubrió varias obligaciones o si algo quedó como saldo a favor
        $this->reparto = count($detalle['lineas']) > 1 || collect($detalle['lineas'])->contains('concepto', 'Saldo a favor')
            ? $detalle['lineas']
            : [];
    }

    public function envelope(): Envelope
    {
        $nombreCorto = SettingService::get('instituto.nombre_corto', 'Instituto');

        return new Envelope(
            subject: "Confirmación de Pago — {$this->pago->numero_comprobante} | {$nombreCorto}",
        );
    }

    public function content(): Content
    {
        $logoPath = SettingService::get('instituto.logo_path');

        // Solo mostrar inscripción si el pago actual es de MATRICULA y la inscripción
        // fue liquidada en la misma sesión (±10 min), no para pagos de colegiatura/arrastre/etc.
        // (si el comprobante se repartió, la inscripción ya aparece en el detalle del reparto)
        $pagoInscripcion = null;
        if (! $this->reparto && $this->matricula?->id && $this->pago->obligacion?->tipo === 'MATRICULA') {
            $base = $this->pago->fecha_pago ?? now();
            $pagoInscripcion = Pago::whereHas('obligacion', fn ($q) =>
                $q->where('matricula_id', $this->matricula->id)
                  ->where('tipo', 'INSCRIPCION')
            )
            ->where('estado', Pago::ESTADO_APROBADO)
            ->whereBetween('fecha_pago', [
                $base->copy()->subMinutes(10),
                $base->copy()->addMinutes(10),
            ])
            ->latest('fecha_pago')
            ->first();
        }

        return new Content(
            view: 'emails.pago.confirmacion',
            with: [
                'instituto' => [
                    'nombre_largo' => SettingService::get('instituto.nombre_largo', 'Instituto Superior Tecnológico'),
                    'nombre_corto' => SettingService::get('instituto.nombre_corto', 'ISTC'),
                    'email'        => SettingService::get('instituto.email', ''),
                    'telefono'     => SettingService::get('instituto.telefono', ''),
                    'web'          => SettingService::get('instituto.web', ''),
                    'direccion'    => SettingService::get('instituto.direccion', ''),
                    'logo_url'     => $logoPath ? url('storage/' . $logoPath) : null,
                    'url_portal'   => url('/login'),
                ],
                'pagoInscripcion' => $pagoInscripcion,
                // Este pago (o una de sus partes) completó lo requerido para habilitar
                'matriculaHabilitada' => $this->completoHabilitacion(),
            ],
        );
    }

    private function completoHabilitacion(): bool
    {
        if ($this->matricula?->fresh()?->estado !== 'Habilitada') return false;

        return collect([$this->pago])->merge($this->pago->partes()->with('obligacion')->get())
            ->contains(fn(Pago $p) => in_array($p->obligacion?->tipo, ObligacionesFinanciera::TIPOS_HABILITACION, true)
                && (int) $p->obligacion->matricula_id === (int) $this->matricula->id
                && $p->obligacion->fresh()?->estado === 'Pagado');
    }
}
