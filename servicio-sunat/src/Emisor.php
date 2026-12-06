<?php

declare(strict_types=1);

namespace App;

use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use InvalidArgumentException;
use RuntimeException;

/**
 * El emisor del comprobante: de dónde sale el RUC que se firma.
 * ---------------------------------------------------------------------------
 * EL PROBLEMA QUE RESUELVE
 *
 * El backend imprime el PDF, el QR y el ticket con los datos fiscales que el
 * dueño guarda en Configuración. Si este servicio firmara con otro RUC (el de
 * su COMPANY_RUC), el papel diría un contribuyente y el XML declarado otro: un
 * QR que la app de la SUNAT no encuentra. Por eso el backend manda `emisor`
 * en cada payload y aquí se decide con una sola regla:
 *
 *   - RUC, razón social, nombre comercial y dirección: los del payload; lo que
 *     falte, del entorno (COMPANY_*). Un backend antiguo que no manda `emisor`
 *     sigue funcionando igual que antes.
 *
 *   - En PRODUCCION el RUC firmado tiene que ser COMPANY_RUC, porque el usuario
 *     SOL (SUNAT_SOL_USUARIO / SUNAT_SOL_CLAVE) pertenece a ese RUC y la SUNAT
 *     rechaza un XML de un RUC enviado con credenciales de otro. Si el payload
 *     trae un RUC distinto no se firma: es un error de configuración del
 *     firmante (500, `pendiente`), no del comprobante, y se reintenta en
 *     cuanto alguien actualice las variables.
 *
 *   - En BETA el usuario de homologación (MODDATOS) vale para cualquier RUC,
 *     así que se firma con el del payload y el sobre usa ese mismo RUC.
 *
 * En los dos casos el RUC del XML y el del usuario SOL del sobre son el mismo:
 * `EnvioSunat` lo toma del documento ya construido, no de otra variable.
 */
final class Emisor
{
    /** Prefijos de contribuyente válidos: 10 persona natural, 20 jurídica… */
    public const PREFIJOS = ['10', '15', '16', '17', '20'];

    /** @param array<string,mixed> $payload */
    public static function resolver(Config $config, array $payload): Company
    {
        $delPayload = is_array($payload['emisor'] ?? null) ? $payload['emisor'] : [];
        $texto = static fn (string $clave): string => trim((string) ($delPayload[$clave] ?? ''));

        $rucEntorno = trim((string) $config->get('COMPANY_RUC', ''));
        $rucPayload = $texto('ruc');
        $ruc = $rucPayload !== '' ? $rucPayload : $rucEntorno;

        if ($ruc === '') {
            throw new RuntimeException('Falta el RUC del emisor: ni el payload ni COMPANY_RUC lo traen.');
        }

        if (! self::rucValido($ruc)) {
            // El dato vino mal del backend: 422, que se corrija allí.
            throw new InvalidArgumentException(
                "El RUC del emisor «{$ruc}» no es válido: 11 dígitos que empiecen por ".implode(', ', self::PREFIJOS).'.'
            );
        }

        if ($config->ambiente() === 'produccion' && $rucEntorno !== '' && $ruc !== $rucEntorno) {
            throw new EmisorIncoherente(
                "El RUC del comprobante ({$ruc}) no coincide con COMPANY_RUC del firmante ({$rucEntorno}), "
                .'al que pertenece el usuario SOL. Actualiza COMPANY_RUC, SUNAT_SOL_USUARIO, SUNAT_SOL_CLAVE '
                .'y el certificado del firmante con los del nuevo RUC. No se firmó nada.'
            );
        }

        $razonSocial = $texto('razon_social') ?: (string) $config->obligatorio('COMPANY_RAZON_SOCIAL');
        $nombreComercial = $texto('nombre_comercial') ?: (string) $config->get('COMPANY_NOMBRE_COMERCIAL', $razonSocial);
        $direccionTexto = $texto('direccion') ?: (string) $config->obligatorio('COMPANY_DIRECCION');

        $direccion = (new Address())
            ->setUbigueo($config->get('COMPANY_UBIGEO', '150101'))
            ->setDepartamento($config->get('COMPANY_DEPARTAMENTO', 'LIMA'))
            ->setProvincia($config->get('COMPANY_PROVINCIA', 'LIMA'))
            ->setDistrito($config->get('COMPANY_DISTRITO', 'LIMA'))
            ->setUrbanizacion($config->get('COMPANY_URBANIZACION', '-'))
            ->setDireccion($direccionTexto)
            ->setCodLocal($config->get('COMPANY_COD_LOCAL', '0000'));

        return (new Company())
            ->setRuc($ruc)
            ->setRazonSocial($razonSocial)
            ->setNombreComercial($nombreComercial)
            ->setAddress($direccion);
    }

    public static function rucValido(string $ruc): bool
    {
        return preg_match('/^\d{11}$/', $ruc) === 1 && in_array(substr($ruc, 0, 2), self::PREFIJOS, true);
    }
}
