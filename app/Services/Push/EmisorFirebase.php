<?php

namespace App\Services\Push;

use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;

/**
 * Envío real por Firebase Cloud Messaging (API V1). La credencial la lee el paquete
 * kreait/laravel-firebase desde FIREBASE_CREDENTIALS (archivo fuera del proyecto).
 */
class EmisorFirebase implements EmisorPush
{
    /** Firebase acepta hasta 500 celulares por envío múltiple. */
    private const LOTE = 500;

    /** Canal de notificaciones de Android (la app lo crea con este mismo nombre). */
    public const CANAL_ANDROID = 'istc_avisos';

    public function __construct(private readonly Messaging $messaging) {}

    public function enviarATokens(array $tokens, MensajePush $mensaje): ResultadoEnvio
    {
        $aceptados = [];
        $invalidos = [];
        $fallidos  = 0;

        foreach (array_chunk(array_values(array_unique($tokens)), self::LOTE) as $lote) {
            $reporte = $this->messaging->sendMulticast($this->mensaje($mensaje), $lote);

            $aceptados = [...$aceptados, ...$reporte->validTokens()];
            $invalidos = [...$invalidos, ...$reporte->unknownTokens(), ...$reporte->invalidTokens()];
            $fallidos += count($lote) - count($reporte->validTokens());
        }

        return new ResultadoEnvio($aceptados, array_values(array_unique($invalidos)), $fallidos);
    }

    public function enviarATema(string $tema, MensajePush $mensaje): bool
    {
        $this->messaging->send($this->mensaje($mensaje)->toTopic($tema));

        return true;
    }

    private function mensaje(MensajePush $m): CloudMessage
    {
        $notificacion = ['title' => $m->titulo, 'body' => $m->cuerpo];
        if ($m->imagen) $notificacion['image'] = $m->imagen;

        return CloudMessage::new()
            ->withNotification($notificacion)
            ->withData($m->datos)
            ->withAndroidConfig([
                'priority'     => 'high',
                'notification' => ['channel_id' => self::CANAL_ANDROID, 'sound' => 'default'],
            ]);
    }
}
