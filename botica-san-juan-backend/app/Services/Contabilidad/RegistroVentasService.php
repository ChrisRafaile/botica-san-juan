<?php

namespace App\Services\Contabilidad;

use App\Models\ComprobanteElectronico;
use App\Models\Pedido;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Registro de ventas para el contador, leído de los comprobantes emitidos.
 * ---------------------------------------------------------------------------
 * La versión anterior armaba el registro desde los pedidos y numeraba con el
 * id del pedido: el contador no podía cruzarlo con lo declarado ante la SUNAT.
 * Aquí cada fila es un comprobante real (`comprobantes_electronicos`), con su
 * tipo del catálogo 01, serie, número, documento del cliente y estado SUNAT.
 *
 * Los importes salen del pedido del comprobante (base gravada, exonerado,
 * inafecto e IGV ya calculados al vender). Las notas de crédito restan, como
 * en el Registro de Ventas e Ingresos. Un comprobante anulado se deja en la
 * lista con importes en cero: quitarlo abriría un hueco en la numeración.
 *
 * Las notas de venta del mostrador no son comprobantes de pago; solo entran si
 * se piden (`incluir_notas_venta`), con tipo «NV» y sin estado SUNAT.
 */
class RegistroVentasService
{
    /** Cabecera de cada columna, en el orden del archivo. */
    public const COLUMNAS = [
        'fecha_emision' => 'Fecha emisión',
        'tipo_comprobante' => 'Tipo comprobante',
        'serie' => 'Serie',
        'numero' => 'Número',
        'tipo_documento_cliente' => 'Tipo doc. cliente',
        'numero_documento_cliente' => 'N° doc. cliente',
        'cliente' => 'Razón social / Nombre',
        'base_gravada' => 'Base imponible gravada',
        'exonerado' => 'Exonerado',
        'inafecto' => 'Inafecto',
        'igv' => 'IGV',
        'total' => 'Total',
        'estado_sunat' => 'Estado SUNAT',
    ];

    public const COLUMNAS_IMPORTE = ['base_gravada', 'exonerado', 'inafecto', 'igv', 'total'];

    /**
     * Periodo para el nombre de los archivos: `AAAA-MM` si es un mes
     * calendario completo (lo normal, el contador pide el mes), o
     * `AAAA-MM-DD_al_AAAA-MM-DD` para un rango. El frontend arma el mismo
     * nombre en `registroVentas.ts`: cambiar uno obliga a cambiar el otro.
     */
    public static function etiquetaPeriodo(CarbonInterface $desde, CarbonInterface $hasta): string
    {
        $mesCompleto = $desde->day === 1
            && $desde->format('Y-m') === $hasta->format('Y-m')
            && $hasta->day === $hasta->daysInMonth;

        return $mesCompleto
            ? $desde->format('Y-m')
            : $desde->format('Y-m-d').'_al_'.$hasta->format('Y-m-d');
    }

    /**
     * `Registro_Ventas_2026-11.xlsx` es el oficial para el contador; con
     * notas de venta es `Registro_Ventas_Interno_2026-11.xlsx`, el control
     * propio de la botica, para que nunca se confundan al mandarlos.
     */
    public static function nombreArchivo(CarbonInterface $desde, CarbonInterface $hasta, bool $incluirNotasVenta, string $extension): string
    {
        $base = $incluirNotasVenta ? 'Registro_Ventas_Interno_' : 'Registro_Ventas_';

        return $base.self::etiquetaPeriodo($desde, $hasta).'.'.$extension;
    }

    /** Catálogo 01: el sistema guarda el nombre; acepta también el código. */
    private const TIPOS = [
        'factura' => '01', '01' => '01',
        'boleta' => '03', '03' => '03',
        'nota_credito' => '07', '07' => '07',
        'nota_debito' => '08', '08' => '08',
    ];

    private const DOCUMENTOS = ['dni' => 'DNI', 'ruc' => 'RUC', 'ce' => 'CE'];

    /**
     * @return array{filas: Collection<int, array<string, mixed>>, resumen: array<string, mixed>, avisos: list<string>, comprobantes: Collection<int, ComprobanteElectronico>}
     */
    public function generar(CarbonInterface $desde, CarbonInterface $hasta, bool $incluirNotasVenta = false): array
    {
        $comprobantes = ComprobanteElectronico::query()
            ->with('pedido')
            ->whereBetween('fecha_emision', [$desde->copy()->startOfDay(), $hasta->copy()->endOfDay()])
            ->orderBy('fecha_emision')
            ->orderBy('serie')
            ->orderBy('numero')
            ->get();

        $filas = $comprobantes->map(fn (ComprobanteElectronico $c) => $this->filaComprobante($c))->values();

        if ($incluirNotasVenta) {
            $notas = Pedido::query()
                ->whereBetween('fecha', [$desde->copy()->startOfDay(), $hasta->copy()->endOfDay()])
                ->where('estado', '!=', 'anulado')
                ->where('origen', 'pos')
                ->whereDoesntHave('comprobanteElectronico')
                ->orderBy('fecha')
                ->orderBy('id')
                ->get()
                ->map(fn (Pedido $p) => $this->filaNotaVenta($p));
            $filas = $filas->concat($notas)
                ->sortBy(fn (array $f) => $f['_orden'])
                ->values();
        }

        $filas = $filas->map(function (array $f) {
            unset($f['_orden']);

            return $f;
        });

        return [
            'filas' => $filas,
            'resumen' => $this->resumir($filas),
            'avisos' => $this->avisos($filas),
            'comprobantes' => $comprobantes,
        ];
    }

    /** @return array<string, mixed> */
    private function filaComprobante(ComprobanteElectronico $c): array
    {
        $tipo = self::TIPOS[strtolower((string) $c->tipo_comprobante)] ?? (string) $c->tipo_comprobante;
        $estado = $this->estado((string) $c->estado_sunat);
        [$gravada, $exonerado, $inafecto, $igv] = $this->importes($c);
        $total = round((float) $c->total, 2);

        if ($estado === 'anulado') {
            $gravada = $exonerado = $inafecto = $igv = $total = 0.0;
        } elseif ($tipo === '07') {
            [$gravada, $exonerado, $inafecto, $igv, $total] = array_map(fn ($v) => -abs($v), [$gravada, $exonerado, $inafecto, $igv, $total]);
        }

        $documento = trim((string) $c->cliente_documento);

        return [
            'fecha_emision' => $c->fecha_emision?->format('d/m/Y'),
            'tipo_comprobante' => $tipo,
            'serie' => (string) $c->serie,
            'numero' => (int) $c->numero,
            'tipo_documento_cliente' => $this->tipoDocumento($c->pedido?->cliente_tipo_documento, $documento),
            'numero_documento_cliente' => $documento !== '' ? $documento : '-',
            'cliente' => trim((string) $c->cliente_nombre) ?: 'CLIENTES VARIOS',
            'base_gravada' => $gravada,
            'exonerado' => $exonerado,
            'inafecto' => $inafecto,
            'igv' => $igv,
            'total' => $total,
            'estado_sunat' => $estado,
            '_orden' => ($c->fecha_emision?->format('YmdHis') ?? '0').'-'.$c->serie.'-'.str_pad((string) $c->numero, 8, '0', STR_PAD_LEFT),
        ];
    }

    /** @return array<string, mixed> */
    private function filaNotaVenta(Pedido $p): array
    {
        $documento = trim((string) $p->cliente_documento);

        return [
            'fecha_emision' => $p->fecha?->format('d/m/Y'),
            'tipo_comprobante' => 'NV',
            /* Las ventas anteriores a la serie NV01 se listan con el número
               del pedido, que es lo único que tenían. */
            'serie' => $p->nota_venta_serie ?: '-',
            'numero' => (int) ($p->nota_venta_numero ?? $p->id),
            'tipo_documento_cliente' => $this->tipoDocumento($p->cliente_tipo_documento, $documento),
            'numero_documento_cliente' => $documento !== '' ? $documento : '-',
            'cliente' => trim((string) $p->cliente_nombre) ?: 'CLIENTES VARIOS',
            'base_gravada' => round((float) $p->subtotal_gravado, 2),
            'exonerado' => round((float) $p->subtotal_exonerado, 2),
            'inafecto' => round((float) $p->subtotal_inafecto, 2),
            'igv' => round((float) $p->igv, 2),
            'total' => round((float) $p->total, 2),
            'estado_sunat' => '-',
            '_orden' => ($p->fecha?->format('YmdHis') ?? '0').'-NV-'.str_pad((string) $p->id, 8, '0', STR_PAD_LEFT),
        ];
    }

    /**
     * Base gravada, exonerado, inafecto e IGV del comprobante.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function importes(ComprobanteElectronico $c): array
    {
        $p = $c->pedido;
        if ($p !== null && abs((float) $p->total - (float) $c->total) < 0.005) {
            return [
                round((float) $p->subtotal_gravado, 2),
                round((float) $p->subtotal_exonerado, 2),
                round((float) $p->subtotal_inafecto, 2),
                round((float) $p->igv, 2),
            ];
        }

        /* Sin pedido o con otro importe (una nota de crédito parcial): se
           reparte desde las líneas enviadas a la SUNAT, o se toma todo como
           gravado si no las hay. */
        $lineas = $c->sunat_payload['lineas'] ?? [];
        if ($lineas !== []) {
            $suma = ['10' => 0.0, '20' => 0.0, '30' => 0.0];
            foreach ($lineas as $l) {
                $afectacion = substr((string) ($l['afectacion'] ?? '10'), 0, 1).'0';
                $suma[$afectacion] = ($suma[$afectacion] ?? 0) + (float) ($l['valor_unitario'] ?? 0) * (int) ($l['cantidad'] ?? 0);
            }
            $gravada = round($suma['10'], 2);

            return [$gravada, round($suma['20'], 2), round($suma['30'], 2), round((float) $c->total - $gravada - $suma['20'] - $suma['30'], 2)];
        }

        $gravada = round((float) $c->total / 1.18, 2);

        return [$gravada, 0.0, 0.0, round((float) $c->total - $gravada, 2)];
    }

    private function estado(string $estado): string
    {
        return match ($estado) {
            'aceptada', 'observada' => 'aceptado',
            'rechazada' => 'rechazado',
            'anulada' => 'anulado',
            default => 'pendiente',
        };
    }

    private function tipoDocumento(?string $tipo, string $documento): string
    {
        if ($tipo !== null && isset(self::DOCUMENTOS[$tipo])) {
            return self::DOCUMENTOS[$tipo];
        }
        if (preg_match('/^\d{11}$/', $documento) && $documento !== '99999999999') {
            return 'RUC';
        }
        if (preg_match('/^\d{8}$/', $documento) && $documento !== '00000000') {
            return 'DNI';
        }

        return '-';
    }

    /** @param  Collection<int, array<string, mixed>>  $filas */
    private function resumir(Collection $filas): array
    {
        $suma = fn (string $col) => round($filas->sum($col), 2);

        return [
            'comprobantes' => $filas->count(),
            'base_gravada' => $suma('base_gravada'),
            'exonerado' => $suma('exonerado'),
            'inafecto' => $suma('inafecto'),
            'igv' => $suma('igv'),
            'total' => $suma('total'),
            'por_tipo' => $filas->groupBy('tipo_comprobante')->map(fn (Collection $g) => [
                'comprobantes' => $g->count(),
                'total' => round($g->sum('total'), 2),
            ]),
            'por_estado' => $filas->countBy('estado_sunat'),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $filas
     * @return list<string>
     */
    private function avisos(Collection $filas): array
    {
        $avisos = [];
        $lista = fn (Collection $g) => $g->take(5)->map(fn ($f) => "{$f['serie']}-{$f['numero']}")->implode(', ');

        /* Se comprueba fila a fila: dos descuadres de signo contrario se
           cancelarían en el total y nadie los vería. */
        $descuadradas = $filas->filter(fn (array $f) => abs(round($f['base_gravada'] + $f['exonerado'] + $f['inafecto'] + $f['igv'], 2) - $f['total']) > 0.005);
        if ($descuadradas->isNotEmpty()) {
            $avisos[] = "{$descuadradas->count()} comprobantes no cuadran (gravada + exonerado + inafecto + IGV ≠ total): {$lista($descuadradas)}";
        }

        foreach (['pendiente' => 'siguen pendientes de envío a la SUNAT', 'rechazado' => 'fueron rechazados por la SUNAT'] as $estado => $texto) {
            $g = $filas->where('estado_sunat', $estado);
            if ($g->isNotEmpty()) {
                $avisos[] = "{$g->count()} comprobantes {$texto}: {$lista($g)}";
            }
        }

        $facturasSinRuc = $filas->filter(fn (array $f) => $f['tipo_comprobante'] === '01' && $f['tipo_documento_cliente'] !== 'RUC');
        if ($facturasSinRuc->isNotEmpty()) {
            $avisos[] = "{$facturasSinRuc->count()} facturas sin RUC del cliente: {$lista($facturasSinRuc)}";
        }

        $boletasSinDocumento = $filas->filter(fn (array $f) => $f['tipo_comprobante'] === '03' && $f['total'] >= 700 && $f['tipo_documento_cliente'] === '-');
        if ($boletasSinDocumento->isNotEmpty()) {
            $avisos[] = "{$boletasSinDocumento->count()} boletas de S/ 700 o más sin documento del cliente: {$lista($boletasSinDocumento)}";
        }

        return $avisos;
    }

    /** @param  Collection<int, array<string, mixed>>  $filas */
    public function aCsv(Collection $filas): string
    {
        $salida = "\u{FEFF}".implode(';', self::COLUMNAS)."\r\n";
        foreach ($filas as $f) {
            $salida .= implode(';', array_map(function (string $col) use ($f) {
                $v = $f[$col];
                if (in_array($col, self::COLUMNAS_IMPORTE, true)) {
                    return number_format((float) $v, 2, '.', '');
                }
                $v = (string) $v;

                return preg_match('/[;"\r\n]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v;
            }, array_keys(self::COLUMNAS)))."\r\n";
        }

        return $salida;
    }

    /** @param  Collection<int, array<string, mixed>>  $filas */
    public function aXlsx(Collection $filas, string $titulo): string
    {
        $tabla = [array_values(self::COLUMNAS)];
        foreach ($filas as $f) {
            $tabla[] = array_map(fn (string $col) => in_array($col, self::COLUMNAS_IMPORTE, true) ? (float) $f[$col] : (string) $f[$col],
                array_keys(self::COLUMNAS));
        }
        $totales = array_fill(0, count(self::COLUMNAS), '');
        $totales[0] = 'TOTAL';
        foreach (array_keys(self::COLUMNAS) as $i => $col) {
            if (in_array($col, self::COLUMNAS_IMPORTE, true)) {
                $totales[$i] = round($filas->sum($col), 2);
            }
        }
        $tabla[] = $totales;

        return (new HojaXlsx)->generar($titulo, $tabla);
    }
}
