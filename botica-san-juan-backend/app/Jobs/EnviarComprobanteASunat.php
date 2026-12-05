<?php

namespace App\Jobs;

use App\Services\Sunat\EnvioComprobante;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Envio asincrono del comprobante electronico al operador de servicios
 * electronicos.
 *
 * El envio sincrono ata la respuesta al usuario a la latencia de un proveedor
 * externo sobre el que la botica no tiene control: si el OSE tarda treinta
 * segundos, el cajero queda bloqueado y la peticion puede agotar su tiempo de
 * espera con la venta ya registrada. Encolar el envio desacopla ambos ritmos.
 *
 * ShouldBeUnique impide que dos ejecuciones simultaneas del mismo comprobante
 * lleguen al proveedor: la clave de unicidad es el identificador del documento.
 */
class EnviarComprobanteASunat implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    /** Reintentos con espera creciente ante indisponibilidad del proveedor. */
    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    /** Ventana durante la cual no se admite otra instancia del mismo documento. */
    public int $uniqueFor = 900;

    public function __construct(
        public readonly string $comprobanteId,
        public readonly ?string $forzarEstado = null,
    ) {
    }

    public function uniqueId(): string
    {
        return 'comprobante:' . $this->comprobanteId;
    }

    public function handle(EnvioComprobante $envio): void
    {
        /* La reserva, la idempotencia y el registro del resultado viven en
           EnvioComprobante, la misma regla que usa el endpoint sincrono: si
           este trabajo y un clic en el panel coinciden, solo uno envia. */
        try {
            [$accion, $doc] = $envio->enviar($this->comprobanteId, $this->forzarEstado);
        } catch (ModelNotFoundException) {
            Log::warning('sunat.envio.comprobante_inexistente', ['id' => $this->comprobanteId]);

            return;
        }

        // La bitacora nunca registra la carga util completa: solo el resultado.
        Log::info('sunat.envio.trabajo', [
            'comprobante_id' => $doc->id,
            'accion' => $accion,
            'estado' => $doc->estado_sunat,
            'codigo' => $doc->codigo_respuesta_sunat,
        ]);
    }
}
