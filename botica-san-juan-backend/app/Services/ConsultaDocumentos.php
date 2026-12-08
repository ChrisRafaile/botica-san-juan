<?php

namespace App\Services;

use App\Exceptions\ConsultaDocumentoException;
use App\Models\Cliente;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Consulta de DNI (RENIEC) y RUC (SUNAT) para autocompletar clientes.
 * ---------------------------------------------------------------------------
 * ORDEN DE BÚSQUEDA
 *  1. La tabla `clientes`: quien ya compró antes no gasta una consulta.
 *  2. La caché (24 h): repetir el mismo número en el día tampoco.
 *  3. Decolecta (antes apis.net.pe), con el token de DECOLECTA_TOKEN.
 *
 * QUÉ DEVUELVE CADA FUENTE
 *  - DNI: solo nombres y apellidos. RENIEC no entrega la dirección.
 *  - RUC: razón social, dirección, distrito, provincia, departamento, ubigeo,
 *    estado (ACTIVO) y condición (HABIDO).
 *
 * El RUC se valida con su dígito verificador antes de consultar: un número mal
 * digitado no debe gastar cuota ni esperar la respuesta de un servicio externo.
 */
class ConsultaDocumentos
{
    /**
     * @return array{tipo_documento: string, numero_documento: string, nombre: string, direccion: ?string, distrito: ?string, provincia: ?string, departamento: ?string, ubigeo: ?string, estado_sunat: ?string, condicion_sunat: ?string, fuente: string, cliente_id: ?int}
     */
    public function consultar(string $tipo, string $numero): array
    {
        $numero = preg_replace('/\D/', '', $numero) ?? '';
        $this->validar($tipo, $numero);

        $registrado = Cliente::where('tipo_documento', $tipo)->where('numero_documento', $numero)->first();
        if ($registrado !== null) {
            return $this->desdeCliente($registrado);
        }

        return Cache::remember("consulta-documento:{$tipo}:{$numero}", now()->addDay(), fn () => $this->consultarServicio($tipo, $numero));
    }

    public static function rucValido(string $ruc): bool
    {
        if (! preg_match('/^(10|15|16|17|20)\d{9}$/', $ruc)) {
            return false;
        }
        $pesos = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $suma = 0;
        foreach ($pesos as $i => $peso) {
            $suma += (int) $ruc[$i] * $peso;
        }
        $digito = 11 - ($suma % 11);
        $digito = $digito === 10 ? 0 : ($digito === 11 ? 1 : $digito);

        return $digito === (int) $ruc[10];
    }

    private function validar(string $tipo, string $numero): void
    {
        if ($tipo === 'dni' && ! preg_match('/^\d{8}$/', $numero)) {
            throw new ConsultaDocumentoException('El DNI debe tener 8 dígitos.', 422);
        }
        if ($tipo === 'ruc' && ! self::rucValido($numero)) {
            throw new ConsultaDocumentoException('El RUC no es válido: revisa los 11 dígitos.', 422);
        }
        if (! in_array($tipo, ['dni', 'ruc'], true)) {
            throw new ConsultaDocumentoException('Solo se consultan DNI y RUC.', 422);
        }
    }

    private function consultarServicio(string $tipo, string $numero): array
    {
        $token = (string) config('services.decolecta.token');
        if ($token === '') {
            throw new ConsultaDocumentoException(
                'La consulta a RENIEC / SUNAT no está configurada (falta DECOLECTA_TOKEN). Digita los datos a mano.',
                503,
            );
        }

        $ruta = $tipo === 'dni' ? '/v1/reniec/dni' : '/v1/sunat/ruc';

        try {
            $respuesta = Http::baseUrl(rtrim((string) config('services.decolecta.url'), '/'))
                ->withToken($token)
                ->acceptJson()
                ->timeout((int) config('services.decolecta.timeout', 8))
                ->get($ruta, ['numero' => $numero]);
        } catch (ConnectionException) {
            throw new ConsultaDocumentoException('No se pudo conectar con el servicio de consulta. Intenta de nuevo o digita los datos.', 503);
        }

        if ($respuesta->status() === 401 || $respuesta->status() === 403) {
            throw new ConsultaDocumentoException('El token de consulta (DECOLECTA_TOKEN) fue rechazado.', 503);
        }
        if ($respuesta->status() === 404 || $respuesta->status() === 422) {
            throw new ConsultaDocumentoException($tipo === 'dni' ? 'RENIEC no encontró ese DNI.' : 'SUNAT no encontró ese RUC.', 404);
        }
        if ($respuesta->status() === 429) {
            throw new ConsultaDocumentoException('Se alcanzó el límite de consultas del servicio. Digita los datos a mano.', 503);
        }
        if (! $respuesta->successful()) {
            throw new ConsultaDocumentoException('El servicio de consulta no respondió bien. Digita los datos a mano.', 503);
        }

        $d = $respuesta->json() ?? [];
        $texto = fn (string $clave): ?string => ($v = trim((string) ($d[$clave] ?? ''))) !== '' && $v !== '-' ? $v : null;

        if ($tipo === 'dni') {
            $nombre = $texto('full_name')
                ?? trim(implode(' ', array_filter([$texto('first_last_name'), $texto('second_last_name'), $texto('first_name')])));

            return $this->resultado('dni', $numero, (string) $nombre, [], 'reniec');
        }

        return $this->resultado('ruc', $numero, (string) ($texto('razon_social') ?? ''), [
            'direccion' => $texto('direccion'),
            'distrito' => $texto('distrito'),
            'provincia' => $texto('provincia'),
            'departamento' => $texto('departamento'),
            'ubigeo' => $texto('ubigeo'),
            'estado_sunat' => $texto('estado'),
            'condicion_sunat' => $texto('condicion'),
        ], 'sunat');
    }

    private function desdeCliente(Cliente $c): array
    {
        return $this->resultado($c->tipo_documento, $c->numero_documento, $c->nombre, [
            'direccion' => $c->direccion,
            'distrito' => $c->distrito,
            'provincia' => $c->provincia,
            'departamento' => $c->departamento,
            'ubigeo' => $c->ubigeo,
            'estado_sunat' => $c->estado_sunat,
            'condicion_sunat' => $c->condicion_sunat,
        ], 'clientes', $c->id);
    }

    private function resultado(string $tipo, string $numero, string $nombre, array $extra, string $fuente, ?int $clienteId = null): array
    {
        return array_merge([
            'tipo_documento' => $tipo,
            'numero_documento' => $numero,
            'nombre' => $nombre,
            'direccion' => null,
            'distrito' => null,
            'provincia' => null,
            'departamento' => null,
            'ubigeo' => null,
            'estado_sunat' => null,
            'condicion_sunat' => null,
        ], $extra, ['fuente' => $fuente, 'cliente_id' => $clienteId]);
    }
}
