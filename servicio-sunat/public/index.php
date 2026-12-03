<?php

declare(strict_types=1);

/**
 * Entrada HTTP del microservicio.
 * ---------------------------------------------------------------------------
 * Contrato con el backend (SunatClient):
 *   POST /comprobantes   Authorization: Bearer <SERVICE_TOKEN>
 *   -> { ok, status, code, message, ticket, response }
 *
 *   GET  /salud          sin autenticación, para los chequeos de vida.
 *
 * El backend NUNCA habla SOAP ni toca el certificado: manda JSON aquí y este
 * servicio genera el UBL, firma, envía y devuelve el CDR.
 */

use App\Config;
use App\EnvioSunat;
use App\FabricaComprobante;

require dirname(__DIR__).'/vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');

$config = Config::cargar();

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ruta = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';

/** Responde JSON y termina. */
$responder = function (int $http, array $cuerpo): never {
    http_response_code($http);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};

if ($ruta === '/salud' && $metodo === 'GET') {
    $responder(200, ['ok' => true, 'ambiente' => $config->ambiente()]);
}

if ($ruta !== '/comprobantes' || $metodo !== 'POST') {
    $responder(404, ['ok' => false, 'status' => 'rechazada', 'code' => 'HTTP404', 'message' => 'Ruta no encontrada.']);
}

/* Autenticación: Bearer token, comparado en tiempo constante. */
$tokenEsperado = $config->get('SERVICE_TOKEN', '') ?? '';
$cabecera = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$tokenRecibido = str_starts_with($cabecera, 'Bearer ') ? substr($cabecera, 7) : '';

if ($tokenEsperado === '' || ! hash_equals($tokenEsperado, $tokenRecibido)) {
    $responder(401, ['ok' => false, 'status' => 'rechazada', 'code' => 'AUTH', 'message' => 'Token inválido o ausente.']);
}

$crudo = file_get_contents('php://input') ?: '';
$payload = json_decode($crudo, true);

if (! is_array($payload)) {
    $responder(422, ['ok' => false, 'status' => 'rechazada', 'code' => 'JSON', 'message' => 'Cuerpo JSON inválido.']);
}

try {
    $documento = (new FabricaComprobante($config))->crear($payload);
} catch (\InvalidArgumentException $e) {
    // Error del payload: el backend debe corregir lo que manda. 422, no reintento.
    $responder(422, ['ok' => false, 'status' => 'rechazada', 'code' => 'PAYLOAD', 'message' => $e->getMessage()]);
} catch (\Throwable $e) {
    $responder(500, ['ok' => false, 'status' => 'pendiente', 'code' => 'CFG', 'message' => 'Error de configuración del firmante: '.$e->getMessage()]);
}

/* El envío siempre responde 200 con un cuerpo interpretable: el backend
   distingue aceptada / observada / rechazada / pendiente por `status`, no por
   el código HTTP. Así un rechazo de la SUNAT no se confunde con un 500. */
$resultado = (new EnvioSunat($config))->enviar($documento);
$responder(200, $resultado);
