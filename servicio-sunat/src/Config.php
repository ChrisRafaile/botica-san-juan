<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Configuración del microservicio, leída del entorno (o de un .env propio).
 * ---------------------------------------------------------------------------
 * El microservicio NO comparte el .env del backend: tiene el suyo, porque es
 * quien custodia el certificado y la clave SOL. Separarlos limita el daño de
 * una fuga y deja claro quién firma.
 *
 * Los datos del emisor (RUC, razón social, ubigeo, dirección) viven aquí y no
 * viajan en cada petición: son del negocio, no del comprobante, y repetirlos
 * en cada envío solo multiplica las formas de equivocarse.
 */
final class Config
{
    /** @var array<string,string> */
    private array $valores;

    /** @param array<string,string> $valores */
    private function __construct(array $valores)
    {
        $this->valores = $valores;
    }

    public static function cargar(?string $rutaEnv = null): self
    {
        $valores = [];

        $rutaEnv ??= dirname(__DIR__).'/.env';
        if (is_file($rutaEnv)) {
            foreach (file($rutaEnv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linea) {
                $linea = trim($linea);
                if ($linea === '' || str_starts_with($linea, '#') || ! str_contains($linea, '=')) {
                    continue;
                }
                [$clave, $valor] = explode('=', $linea, 2);
                $valores[trim($clave)] = trim($valor, " \t\"'");
            }
        }

        // El entorno real del proceso siempre gana sobre el archivo.
        foreach (array_keys($valores) as $clave) {
            $delProceso = getenv($clave);
            if ($delProceso !== false) {
                $valores[$clave] = $delProceso;
            }
        }

        return new self($valores);
    }

    public function get(string $clave, ?string $porDefecto = null): ?string
    {
        $valor = $this->valores[$clave] ?? getenv($clave);

        return $valor === false ? $porDefecto : ($valor === null ? $porDefecto : (string) $valor);
    }

    public function obligatorio(string $clave): string
    {
        $valor = $this->get($clave);
        if ($valor === null || $valor === '') {
            throw new RuntimeException("Falta la variable de entorno obligatoria: {$clave}");
        }

        return $valor;
    }

    public function ambiente(): string
    {
        $env = strtolower((string) $this->get('SUNAT_ENV', 'beta'));

        if (! in_array($env, ['beta', 'produccion'], true)) {
            throw new RuntimeException("SUNAT_ENV debe ser 'beta' o 'produccion', no '{$env}'.");
        }

        return $env;
    }
}
