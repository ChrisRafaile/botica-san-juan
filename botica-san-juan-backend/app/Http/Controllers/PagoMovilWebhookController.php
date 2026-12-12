<?php

namespace App\Http\Controllers;

use App\Models\NotificacionPagoMovil;
use App\Services\PagosMoviles\LectorNotificacionPagoMovil;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Recibe los avisos de Yape y Plin que reenvía el celular de la botica.
 *
 * AUTENTICACIÓN
 * Es una ruta pública por necesidad (MacroDroid no inicia sesión), así que la
 * única barrera es el secreto compartido de la cabecera X-Webhook-Token. Se
 * compara con `hash_equals` para no filtrar por tiempo de respuesta cuántos
 * caracteres coinciden. Sin secreto configurado la ruta rechaza todo: un
 * despliegue que olvidó la variable no puede quedar abierto.
 *
 * QUÉ SE GUARDA
 * Solo los avisos que se reconocen como un pago recibido. Lo demás (promos,
 * pagos enviados, avisos de la app) se contesta con 200 y no se guarda: no
 * tiene utilidad en caja y el texto puede llevar datos personales.
 */
class PagoMovilWebhookController extends Controller
{
    public function __construct(private readonly LectorNotificacionPagoMovil $lector)
    {
    }

    public function recibir(Request $request): JsonResponse
    {
        $secreto = (string) config('services.pagos_moviles.webhook_secret', '');
        $token   = (string) $request->header('X-Webhook-Token', '');

        if ($secreto === '' || $token === '' || ! hash_equals($secreto, $token)) {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        $datos = $request->validate([
            'app'         => ['nullable', 'string', 'max:150'],
            'titulo'      => ['nullable', 'string', 'max:300'],
            'texto'       => ['required', 'string', 'max:1000'],
            /* Texto ampliado ({not_text_big} en MacroDroid). Algunas apps
               recortan el texto corto y dejan el código de seguridad solo
               en el ampliado. */
            'texto_largo' => ['nullable', 'string', 'max:2000'],
            'recibido_en' => ['nullable'],
        ]);

        $datos['texto'] = $this->textoUtil($datos['texto'], $datos['texto_largo'] ?? null);

        $lectura = $this->lector->leer($datos['app'] ?? null, $datos['titulo'] ?? null, $datos['texto']);

        if ($lectura === null) {
            return response()->json([
                'guardado' => false,
                'motivo'   => 'No es un pago recibido de Yape o Plin.',
            ]);
        }

        $recibidoEn = $this->fechaDeRecepcion($datos['recibido_en'] ?? null);
        $textoCrudo = trim(($datos['titulo'] ?? '')."\n".$datos['texto']);
        $hash       = $this->huella($lectura, $datos, $recibidoEn);

        $existente = NotificacionPagoMovil::where('hash_unico', $hash)->first();
        if ($existente !== null) {
            return response()->json(['guardado' => false, 'duplicado' => true, 'id' => $existente->id]);
        }

        try {
            $notificacion = NotificacionPagoMovil::create([
                'billetera'        => $lectura['billetera'],
                'monto'            => $lectura['monto'],
                'remitente'        => $lectura['remitente'],
                'codigo_seguridad' => $lectura['codigo_seguridad'],
                'texto_crudo'      => mb_substr($textoCrudo, 0, 1300),
                'hash_unico'       => $hash,
                'estado'           => NotificacionPagoMovil::PENDIENTE,
                'recibido_en'      => $recibidoEn,
            ]);
        } catch (QueryException $e) {
            /* Dos reenvíos simultáneos del mismo aviso: el índice único deja
               pasar uno y el otro cae aquí. Es el caso esperado, no un fallo. */
            if (($e->errorInfo[0] ?? null) === '23505') {
                return response()->json(['guardado' => false, 'duplicado' => true]);
            }

            throw $e;
        }

        Log::info('Pago móvil recibido', [
            'id'        => $notificacion->id,
            'billetera' => $notificacion->billetera,
            'monto'     => (float) $notificacion->monto,
        ]);

        return response()->json([
            'guardado'  => true,
            'id'        => $notificacion->id,
            'billetera' => $notificacion->billetera,
            'monto'     => (float) $notificacion->monto,
        ], 201);
    }

    /**
     * El texto más completo de los dos. MacroDroid deja el marcador literal
     * (p. ej. «{not_text_big}») cuando la app no rellena ese campo.
     */
    private function textoUtil(string $texto, ?string $largo): string
    {
        $largo = trim((string) $largo);

        if ($largo === '' || preg_match('/^\{[a-z_]+\}$/', $largo) || mb_strlen($largo) <= mb_strlen(trim($texto))) {
            return $texto;
        }

        return mb_substr($largo, 0, 1000);
    }

    /**
     * La hora que manda el celular, si es creíble; si no, la del servidor.
     *
     * Acepta ISO 8601 o época en segundos o milisegundos. Una hora del futuro
     * o de hace más de dos días se ignora: un reloj mal puesto en el celular
     * no debe sacar el pago de la ventana del POS ni meterlo en ella.
     */
    private function fechaDeRecepcion(mixed $valor): CarbonImmutable
    {
        $ahora = CarbonImmutable::now();

        if ($valor === null || $valor === '') {
            return $ahora;
        }

        try {
            if (is_numeric($valor)) {
                $numero = (int) $valor;
                $fecha  = CarbonImmutable::createFromTimestamp($numero > 9999999999 ? intdiv($numero, 1000) : $numero);
            } else {
                $fecha = CarbonImmutable::parse((string) $valor);
            }
        } catch (\Throwable) {
            return $ahora;
        }

        $fecha = $fecha->setTimezone(config('app.timezone'));

        if ($fecha->greaterThan($ahora->addMinutes(5)) || $fecha->lessThan($ahora->subDays(2))) {
            return $ahora;
        }

        return $fecha;
    }

    /**
     * Huella para reconocer el mismo aviso reenviado.
     *
     * Con código de seguridad, el pago queda identificado por billetera, monto,
     * remitente, código y día: Android puede republicar la notificación minutos
     * después y sigue siendo el mismo pago. Sin código (Plin) solo queda el
     * texto y el minuto en que llegó.
     *
     * @param  array{billetera:string, monto:float, remitente:?string, codigo_seguridad:?string}  $lectura
     */
    private function huella(array $lectura, array $datos, CarbonImmutable $recibidoEn): string
    {
        if ($lectura['codigo_seguridad'] !== null) {
            $partes = [
                $lectura['billetera'],
                number_format($lectura['monto'], 2, '.', ''),
                mb_strtolower((string) $lectura['remitente']),
                $lectura['codigo_seguridad'],
                $recibidoEn->format('Y-m-d'),
            ];
        } else {
            $partes = [
                mb_strtolower(trim((string) ($datos['app'] ?? ''))),
                mb_strtolower(trim((string) ($datos['titulo'] ?? ''))),
                mb_strtolower(trim($datos['texto'])),
                $recibidoEn->format('Y-m-d H:i'),
            ];
        }

        return hash('sha256', implode('|', $partes));
    }
}
