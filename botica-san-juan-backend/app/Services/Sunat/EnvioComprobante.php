<?php

namespace App\Services\Sunat;

use App\Models\ComprobanteElectronico;
use App\Services\SunatClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envía un comprobante a la SUNAT una sola vez.
 * ---------------------------------------------------------------------------
 * EL DOBLE CLIC QUE MANDO TRES BOLETAS
 *
 * La B001-12 salió tres veces hacia la SUNAT: dos peticiones en el mismo
 * milisegundo y una tercera dos segundos después. El controlador leía el
 * comprobante, llamaba al microservicio y escribía el resultado sin bloquear
 * nada, de modo que cada clic era un envío. El estado final fue el correcto
 * solo porque la última respuesta en escribirse fue una aceptación.
 *
 * Ahora el envío tiene tres tiempos:
 *
 *  1. RESERVA, en una transacción corta con `lockForUpdate()`: si ya está
 *     aceptado u observado, se corta; si otro envío está en vuelo, también.
 *     Si no, se marca `envio_en_curso_desde` y se suelta el bloqueo.
 *  2. ENVIO, fuera de toda transacción: la llamada tarda segundos y no debe
 *     retener una fila (ni una conexión) mientras tanto.
 *  3. REGISTRO, de nuevo bajo bloqueo: se escribe el resultado y se borra la
 *     marca.
 *
 * La marca caduca: si el proceso muere a mitad de envío, no deja el
 * comprobante bloqueado para siempre. Caduca después del timeout del cliente
 * HTTP con holgura, de modo que nunca caduca con un envío aún vivo.
 *
 * Lo usan el endpoint síncrono y el trabajo en cola: una sola regla.
 */
class EnvioComprobante
{
    public const ENVIADO = 'enviado';
    public const YA_RESUELTO = 'ya_resuelto';
    public const EN_CURSO = 'en_curso';

    /** Estados que la SUNAT ya tiene: reenviarlos duplica. */
    public const ESTADOS_FINALES = ['aceptada', 'observada'];

    private const ESTADOS = ['aceptada', 'observada', 'rechazada', 'pendiente'];

    public function __construct(
        private readonly SunatClient $cliente,
        private readonly PayloadComprobante $payloadComprobante,
        private readonly ConstanciaRecepcion $constancias,
        private readonly RespaldoComprobante $respaldo,
    ) {
    }

    /**
     * @return array{0: string, 1: ComprobanteElectronico} Acción y comprobante.
     */
    public function enviar(int|string $id, ?string $forzarEstado = null): array
    {
        [$accion, $doc] = DB::transaction(function () use ($id) {
            $doc = ComprobanteElectronico::query()->lockForUpdate()->findOrFail($id);

            if (in_array($doc->estado_sunat, self::ESTADOS_FINALES, true)) {
                return [self::YA_RESUELTO, $doc];
            }

            if ($doc->envio_en_curso_desde !== null
                && $doc->envio_en_curso_desde->gt(now()->subSeconds($this->vigenciaReserva()))) {
                return [self::EN_CURSO, $doc];
            }

            $doc->forceFill(['envio_en_curso_desde' => now()])->save();

            return [self::ENVIADO, $doc];
        });

        if ($accion !== self::ENVIADO) {
            Log::info('sunat.envio.omitido', ['comprobante_id' => $doc->id, 'motivo' => $accion]);

            return [$accion, $doc];
        }

        try {
            $payload = $this->payloadComprobante->desde($doc);

            if (in_array($forzarEstado, ['aceptada', 'rechazada'], true)) {
                $payload['__force_status'] = $forzarEstado;
            }

            $resultado = $this->cliente->send($payload);
        } catch (Throwable $e) {
            $this->liberar($doc->id);
            throw $e;
        }

        $doc = DB::transaction(function () use ($doc, $payload, $resultado) {
            $fila = ComprobanteElectronico::query()->lockForUpdate()->findOrFail($doc->id);
            $this->registrar($fila, $payload, $resultado);

            return $fila;
        });

        Log::info('sunat.envio.resuelto', [
            'comprobante_id' => $doc->id,
            'estado' => $doc->estado_sunat,
            'codigo' => $doc->codigo_respuesta_sunat,
            'xml_firmado' => $doc->xml_firmado_sha256 !== null,
            'cdr' => $doc->cdr_zip_base64 !== null,
        ]);

        return [self::ENVIADO, $doc];
    }

    /** @param array<string, mixed> $resultado */
    private function registrar(ComprobanteElectronico $doc, array $payload, array $resultado): void
    {
        $ok = (bool) ($resultado['ok'] ?? false);
        $estado = in_array($resultado['status'] ?? null, self::ESTADOS, true)
            ? (string) $resultado['status']
            : ($ok ? 'aceptada' : 'rechazada');
        $codigo = (string) ($resultado['code'] ?? ($ok ? '0' : '1032'));
        $mensaje = (string) ($resultado['message'] ?? ($ok ? 'Aceptado por SUNAT.' : 'Documento rechazado por SUNAT.'));

        $binarios = RespaldoComprobante::binariosDeRespuesta($resultado['response'] ?? null);

        if ($binarios['xml_firmado_base64'] !== null) {
            $xml = base64_decode($binarios['xml_firmado_base64'], true);

            if ($xml !== false && $xml !== '') {
                $this->respaldo->asignarXmlFirmado($doc, $xml, $binarios['xml_firmado_sha256']);
            } else {
                Log::warning('sunat.xml_firmado.ilegible', ['comprobante_id' => $doc->id]);
            }
        }

        if ($binarios['cdr_base64'] !== null) {
            $zip = base64_decode($binarios['cdr_base64'], true);

            if ($zip !== false && $zip !== '') {
                // La base guarda el ZIP aunque no se pueda leer: es la prueba.
                $doc->forceFill([
                    'cdr_zip_base64' => base64_encode($zip),
                    'cdr_hash' => hash('sha256', $zip),
                    'cdr_recibido_en' => now(),
                ]);

                try {
                    $lectura = $this->constancias->guardar($doc, $zip);
                    $doc->forceFill(['cdr_path' => $lectura['ruta']]);

                    /* El CDR lo firma la SUNAT: su código manda sobre el
                       resumen que trajo la respuesta HTTP. */
                    $estado = $lectura['estado'];
                    $codigo = $lectura['codigo'];
                    $mensaje = $lectura['descripcion'] !== '' ? $lectura['descripcion'] : $mensaje;
                } catch (Throwable $e) {
                    Log::warning('sunat.cdr.no_legible', ['comprobante_id' => $doc->id, 'error' => $e->getMessage()]);
                }
            }
        }

        $doc->forceFill([
            'estado_sunat' => $estado,
            'codigo_respuesta_sunat' => $codigo,
            'mensaje_sunat' => mb_substr($mensaje, 0, 250),
            'sunat_ticket' => $resultado['ticket'] ?? null,
            'sunat_payload' => $payload,
            'sunat_response' => RespaldoComprobante::sinBinarios($resultado['response'] ?? null),
            'fecha_envio_sunat' => now(),
            'envio_en_curso_desde' => null,
        ]);

        /* Sin XML firmado (modo simulado) no hay documento que resumir; se
           conserva la huella histórica para no dejar la columna vacía. */
        if ($doc->xml_firmado_sha256 === null) {
            $doc->hash_documento = hash('sha256', $doc->serie.'-'.$doc->numero.'-'.$doc->total.'-'.now()->timestamp);
        }

        $doc->save();
    }

    private function liberar(int|string $id): void
    {
        ComprobanteElectronico::query()->whereKey($id)->update(['envio_en_curso_desde' => null]);
    }

    private function vigenciaReserva(): int
    {
        return max(5, (int) config('services.sunat.timeout', 20)) + 60;
    }
}
