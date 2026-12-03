<?php

declare(strict_types=1);

namespace App;

use DateTime;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\SaleDetail;
use InvalidArgumentException;

/**
 * Convierte el payload que manda el backend en un Invoice UBL de Greenter.
 * ---------------------------------------------------------------------------
 * QUIEN CALCULA LOS TOTALES
 *
 * El microservicio, no el backend. Las bases, el IGV y el total a pagar se
 * recalculan aquí a partir de las líneas: si el backend y la SUNAT suman
 * distinto, el comprobante se rechaza, y la única forma de que no pase es que
 * los sume una sola pieza. El backend dice QUÉ se vende; el firmante dice
 * CUÁNTO suma y lo declara.
 *
 * LA AFECTACION ES POR LINEA
 *
 * Cada línea trae su `afectacion` del catálogo 07 (10 gravado, 20 exonerado,
 * 30 inafecto), que en el sistema es `producto.tipo_afectacion_igv`. Un IGV
 * del 18 % solo se aplica a las gravadas; a las demás, cero. Mezclarlo es el
 * error que este diseño evita.
 */
final class FabricaComprobante
{
    private const IGV_TASA = 0.18;

    public function __construct(private readonly Config $config)
    {
    }

    /** @param array<string,mixed> $payload */
    public function crear(array $payload): Invoice
    {
        $tipo = strtolower((string) ($payload['tipo_comprobante'] ?? ''));
        $tipoDoc = match ($tipo) {
            'factura' => '01',
            'boleta' => '03',
            default => throw new InvalidArgumentException("tipo_comprobante inválido: '{$tipo}' (boleta|factura)."),
        };

        $moneda = strtoupper((string) ($payload['moneda'] ?? 'PEN'));
        $detalles = $this->detalles($payload);

        $gravadas = $exoneradas = $inafectas = $igv = 0.0;
        foreach ($detalles as $d) {
            $igv += (float) $d->getIgv();
            match ($d->getTipAfeIgv()) {
                '10' => $gravadas += (float) $d->getMtoValorVenta(),
                '20' => $exoneradas += (float) $d->getMtoValorVenta(),
                default => $inafectas += (float) $d->getMtoValorVenta(),
            };
        }

        $gravadas = round($gravadas, 2);
        $exoneradas = round($exoneradas, 2);
        $inafectas = round($inafectas, 2);
        $igv = round($igv, 2);
        $valorVenta = round($gravadas + $exoneradas + $inafectas, 2);
        $totalImpuestos = $igv;
        $importeTotal = round($valorVenta + $totalImpuestos, 2);

        $invoice = (new Invoice())
            ->setUblVersion('2.1')
            ->setTipoOperacion('0101') // venta interna
            ->setTipoDoc($tipoDoc)
            ->setSerie($this->serie($payload, $tipoDoc))
            ->setCorrelativo((string) (int) ($payload['numero'] ?? throw new InvalidArgumentException('Falta numero.')))
            ->setFechaEmision($this->fecha($payload))
            ->setTipoMoneda($moneda)
            ->setCompany($this->empresa())
            ->setClient($this->cliente($payload, $tipoDoc))
            ->setMtoOperGravadas($gravadas)
            ->setMtoOperExoneradas($exoneradas)
            ->setMtoOperInafectas($inafectas)
            ->setMtoIGV($igv)
            ->setTotalImpuestos($totalImpuestos)
            ->setValorVenta($valorVenta)
            ->setSubTotal($importeTotal)
            ->setMtoImpVenta($importeTotal)
            ->setDetails($detalles)
            ->setLegends([
                (new Legend())->setCode('1000')->setValue(MontoEnLetras::convertir($importeTotal, $this->nombreMoneda($moneda))),
            ]);

        return $invoice;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return list<SaleDetail>
     */
    private function detalles(array $payload): array
    {
        $lineas = $payload['lineas'] ?? null;

        if (! is_array($lineas) || $lineas === []) {
            // Degradación controlada: sin líneas (el payload delgado de hoy) se
            // arma UNA línea gravada a partir del total, suficiente para probar
            // el empaquetado y la firma contra beta. Para un comprobante real
            // el backend debe enviar `lineas`.
            $total = (float) ($payload['total'] ?? 0);
            if ($total <= 0) {
                throw new InvalidArgumentException('Sin `lineas` ni `total`: no hay nada que facturar.');
            }
            $valorUnitario = round($total / (1 + self::IGV_TASA), 2);
            $lineas = [[
                'codigo' => 'VARIOS',
                'descripcion' => 'VENTA SEGUN COMPROBANTE',
                'cantidad' => 1,
                'valor_unitario' => $valorUnitario,
                'afectacion' => '10',
            ]];
        }

        $detalles = [];
        foreach ($lineas as $i => $l) {
            $detalles[] = $this->detalle($l, $i);
        }

        return $detalles;
    }

    /** @param array<string,mixed> $l */
    private function detalle(array $l, int $i): SaleDetail
    {
        $cantidad = (float) ($l['cantidad'] ?? throw new InvalidArgumentException("Línea {$i}: falta cantidad."));
        $valorUnitario = (float) ($l['valor_unitario'] ?? throw new InvalidArgumentException("Línea {$i}: falta valor_unitario."));
        $afect = (string) ($l['afectacion'] ?? '10');

        if (! in_array($afect, ['10', '20', '30'], true)) {
            throw new InvalidArgumentException("Línea {$i}: afectacion '{$afect}' no es 10, 20 ni 30.");
        }

        $base = round($cantidad * $valorUnitario, 2);
        $gravado = $afect === '10';
        $igv = $gravado ? round($base * self::IGV_TASA, 2) : 0.0;
        $porcentaje = $gravado ? 18.0 : 0.0;
        $precioUnitario = $gravado ? round($valorUnitario * (1 + self::IGV_TASA), 2) : $valorUnitario;

        return (new SaleDetail())
            ->setCodProducto((string) ($l['codigo'] ?? ''))
            ->setUnidad((string) ($l['unidad'] ?? 'NIU'))
            ->setDescripcion(trim((string) ($l['descripcion'] ?? 'PRODUCTO')))
            ->setCantidad($cantidad)
            ->setMtoValorUnitario($valorUnitario)
            ->setMtoValorVenta($base)
            ->setMtoBaseIgv($base)
            ->setPorcentajeIgv($porcentaje)
            ->setIgv($igv)
            ->setTipAfeIgv($afect)
            ->setTotalImpuestos($igv)
            ->setMtoPrecioUnitario($precioUnitario);
    }

    private function empresa(): Company
    {
        $direccion = (new Address())
            ->setUbigueo($this->config->get('COMPANY_UBIGEO', '150101'))
            ->setDepartamento($this->config->get('COMPANY_DEPARTAMENTO', 'LIMA'))
            ->setProvincia($this->config->get('COMPANY_PROVINCIA', 'LIMA'))
            ->setDistrito($this->config->get('COMPANY_DISTRITO', 'LIMA'))
            ->setUrbanizacion($this->config->get('COMPANY_URBANIZACION', '-'))
            ->setDireccion($this->config->obligatorio('COMPANY_DIRECCION'))
            ->setCodLocal($this->config->get('COMPANY_COD_LOCAL', '0000'));

        return (new Company())
            ->setRuc($this->config->obligatorio('COMPANY_RUC'))
            ->setRazonSocial($this->config->obligatorio('COMPANY_RAZON_SOCIAL'))
            ->setNombreComercial($this->config->get('COMPANY_NOMBRE_COMERCIAL', $this->config->obligatorio('COMPANY_RAZON_SOCIAL')))
            ->setAddress($direccion);
    }

    /** @param array<string,mixed> $payload */
    private function cliente(array $payload, string $tipoDoc): Client
    {
        // Admite tanto {cliente:{tipo_doc,num_doc,nombre}} como el formato plano
        // del backend actual (cliente_documento, cliente_nombre).
        $c = is_array($payload['cliente'] ?? null) ? $payload['cliente'] : [];
        $numDoc = trim((string) ($c['num_doc'] ?? $payload['cliente_documento'] ?? ''));
        $nombre = trim((string) ($c['nombre'] ?? $payload['cliente_nombre'] ?? '')) ?: 'CLIENTE VARIOS';

        $tipoDocCliente = (string) ($c['tipo_doc'] ?? '');
        if ($tipoDocCliente === '') {
            $tipoDocCliente = match (true) {
                $tipoDoc === '01' => '6',               // factura exige RUC
                strlen($numDoc) === 11 => '6',          // RUC
                strlen($numDoc) === 8 => '1',           // DNI
                default => '1',                          // boleta a consumidor
            };
        }

        if ($numDoc === '') {
            $numDoc = $tipoDocCliente === '6' ? '00000000000' : '00000000';
        }

        return (new Client())
            ->setTipoDoc($tipoDocCliente)
            ->setNumDoc($numDoc)
            ->setRznSocial($nombre);
    }

    /** @param array<string,mixed> $payload */
    private function serie(array $payload, string $tipoDoc): string
    {
        $serie = strtoupper(trim((string) ($payload['serie'] ?? '')));
        if ($serie === '') {
            throw new InvalidArgumentException('Falta serie.');
        }

        // La letra de la serie debe corresponder al tipo: F para factura, B para
        // boleta. La SUNAT lo valida en producción; aquí se avisa cuanto antes.
        $esperada = $tipoDoc === '01' ? 'F' : 'B';
        if (! str_starts_with($serie, $esperada)) {
            throw new InvalidArgumentException(
                "La serie '{$serie}' no corresponde al tipo: una ".($tipoDoc === '01' ? 'factura' : 'boleta')." debe empezar por '{$esperada}'."
            );
        }

        return $serie;
    }

    /** @param array<string,mixed> $payload */
    private function fecha(array $payload): DateTime
    {
        $cruda = (string) ($payload['fecha_emision'] ?? 'now');

        try {
            return new DateTime($cruda);
        } catch (\Throwable) {
            throw new InvalidArgumentException("fecha_emision no se pudo interpretar: '{$cruda}'.");
        }
    }

    private function nombreMoneda(string $moneda): string
    {
        return match ($moneda) {
            'PEN' => 'SOLES',
            'USD' => 'DOLARES AMERICANOS',
            default => $moneda,
        };
    }
}
