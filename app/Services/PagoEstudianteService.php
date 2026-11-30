<?php

namespace App\Services;

use App\Models\ObligacionesFinanciera;
use App\Models\Pago;
use App\Models\User;
use App\Support\ArchivoSeguro;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Pagos que el propio estudiante envía con su comprobante (portal web y app móvil).
 *
 * Una sola regla para los dos (RepartoPagoService): puede enviar más que la obligación elegida
 * para adelantar cuotas; el máximo es lo que debe (la elegida + lo que cubre el orden fijo) menos
 * lo que ya tiene en revisión. El reparto se hace cuando secretaría aprueba el comprobante.
 * Sus obligaciones se bloquean mientras se registra para que dos envíos simultáneos no se crucen.
 */
class PagoEstudianteService
{
    const ESTADOS_NO_PAGABLES = ['Pagado', 'Invalidado'];

    const METODOS = ['Efectivo', 'Tarjeta', 'Transferencia', 'Deposito', 'Payphone'];

    /**
     * Los que el estudiante elige al enviar un comprobante (web y app): son los únicos que se
     * muestran y los únicos que el servidor acepta. Tarjeta y Payphone quedan para más adelante:
     * para ofrecerlos basta agregarlos aquí (la web y la app los toman de esta lista).
     */
    const METODOS_ESTUDIANTE = ['Transferencia', 'Deposito', 'Efectivo'];

    const MENSAJE_INSCRIPCION = 'La inscripción se paga junto con la matrícula: al pagar la matrícula se cubre sola.';

    /**
     * Por qué el estudiante no puede elegir esta obligación para pagar (null = sí puede). La
     * inscripción no se elige mientras su matrícula siga abierta: se cubre con el pago de la
     * matrícula (orden de RepartoPagoService). Si la matrícula ya se pagó, la inscripción sí.
     */
    public static function motivoNoPagable(ObligacionesFinanciera $obligacion): ?string
    {
        if (in_array($obligacion->estado, self::ESTADOS_NO_PAGABLES, true)) {
            return 'Esta obligación no está disponible para pago.';
        }

        if ($obligacion->tipo === 'INSCRIPCION' && $obligacion->matricula_id
            && ObligacionesFinanciera::where('matricula_id', $obligacion->matricula_id)
                ->where('tipo', 'MATRICULA')
                ->whereIn('estado', RepartoPagoService::ESTADOS_ABIERTOS)
                ->exists()) {
            return self::MENSAJE_INSCRIPCION;
        }

        return null;
    }

    /**
     * Máximo, lo que está en revisión y cómo se repartiría $monto, eligiendo esta obligación.
     * Ver RepartoPagoService::simularEstudiante.
     */
    public static function limites(ObligacionesFinanciera $obligacion, ?float $monto = null): array
    {
        return RepartoPagoService::simularEstudiante((int) $obligacion->user_id, (int) $obligacion->id, $monto);
    }

    /** Lo que el estudiante todavía puede enviar eligiendo esta obligación. */
    public static function disponibleParaEnviar(ObligacionesFinanciera $obligacion): float
    {
        return self::limites($obligacion)['maximo'];
    }

    /**
     * Registra el pago en revisión. Devuelve el pago creado.
     *
     * @param  array{monto: float|string, metodo_pago: string, referencia?: ?string, descripcion?: ?string}  $datos
     * @throws ValidationException si la obligación no es del estudiante, no se puede pagar o el monto excede
     */
    public static function registrar(User $estudiante, int $obligacionId, array $datos, UploadedFile $comprobante): Pago
    {
        // El archivo se guarda antes de la transacción (no se bloquean filas mientras se escribe en disco)
        $ruta = ArchivoSeguro::guardar($comprobante, 'pagos/comprobantes', \App\Support\ArchivoPrivado::DISCO, 'comprobante', 'comprobante');

        try {
            return DB::transaction(function () use ($estudiante, $obligacionId, $datos, $ruta) {
                // Primero se bloquean todas sus obligaciones abiertas, siempre en el mismo orden (por id):
                // dos envíos simultáneos esperan su turno en vez de cruzarse
                $limite = RepartoPagoService::simularEstudiante($estudiante->id, $obligacionId, null, bloquear: true);

                $obligacion = ObligacionesFinanciera::where('user_id', $estudiante->id)->find($obligacionId);

                if (! $obligacion || ($motivo = self::motivoNoPagable($obligacion))) {
                    throw ValidationException::withMessages([
                        'obligacion' => $motivo ?? 'Esta obligación no está disponible para pago.',
                    ]);
                }

                $monto = round((float) $datos['monto'], 2);

                if ($monto > $limite['maximo'] + RepartoPagoService::CENTAVO) {
                    throw ValidationException::withMessages(['monto' => self::mensajeTope($limite)]);
                }

                $numeroCuota = Pago::where('obligacion_id', $obligacion->id)
                    ->whereIn('estado', [Pago::ESTADO_APROBADO, Pago::ESTADO_PENDIENTE])
                    ->count() + 1;

                $pago = Pago::create([
                    'numero_comprobante' => Pago::numeroProvisional(),
                    'codigo_referencia'  => ($datos['referencia'] ?? null) ?: null,
                    'obligacion_id'      => $obligacion->id,
                    'monto'              => $monto,
                    'metodo_pago'        => $datos['metodo_pago'],
                    'estado'             => Pago::ESTADO_PENDIENTE, // secretaría verifica y reparte
                    'numero_cuota'       => $numeroCuota,
                    'fecha_pago'         => now(),
                    'descripcion'        => ($datos['descripcion'] ?? null)
                        ?: 'Cuota ' . $numeroCuota . ' — ' . $obligacion->tipo,
                    'comprobante_path'   => $ruta,
                    // Clave del envío desde la app (única): si reintenta el mismo envío no se duplica
                    'clave_envio'        => ($datos['clave_envio'] ?? null) ?: null,
                ]);

                $pago->update([
                    'numero_comprobante' => 'ISTC-CP-' . $obligacion->tipo . '-' . now()->year . '-' . str_pad($pago->id, 5, '0', STR_PAD_LEFT),
                ]);

                if ($obligacion->estado === 'Pendiente') {
                    $obligacion->update(['estado' => 'Parcial']);
                }

                return $pago;
            });
        } catch (\Throwable $e) {
            \App\Support\ArchivoPrivado::borrar($ruta);
            throw $e;
        }
    }

    /** Mensaje cuando el monto pasa del máximo (el mismo en la web y en la app). */
    public static function mensajeTope(array $limite): string
    {
        $maximo = number_format($limite['maximo'], 2);

        if ($limite['maximo'] <= 0) {
            return 'Ya enviaste comprobantes por todo lo que debes. Secretaría los está revisando.';
        }

        return $limite['en_revision'] > 0
            ? sprintf('Ya tienes $%s en revisión. Como máximo puedes enviar $%s.', number_format($limite['en_revision'], 2), $maximo)
            : sprintf('El monto no puede superar lo que debes ($%s). %s', $maximo, RepartoPagoService::MENSAJE_LIMITE);
    }
}
