<?php

namespace App\Services;

use App\Models\Lote;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Diagnóstico de vencimientos por lote (regla FEFO y semáforo 30/60/90d).
 *
 * Centraliza los buckets de urgencia y el valor en riesgo para que la vista
 * de inventario, el POS y el asistente IA lean exactamente el mismo cálculo.
 */
class AlertaVencimientoService
{
    public const BUCKETS_VALIDOS = ['vencido', '<=30', '<=60', '<=90', 'vigente'];

    /**
     * Horizonte de "por vencer": el último bucket de riesgo (<=90). Se expone
     * como constante para que el reporte de inventario, que clasifica en SQL,
     * use exactamente la misma ventana que este panel y no una propia.
     */
    public const DIAS_POR_VENCER = 90;

    /**
     * Estados de lote que todavía representan existencias físicas. Los
     * agotados y retirados ya no están en el anaquel; los vencidos sí, y hay
     * que verlos para retirarlos.
     */
    public const ESTADOS_CON_EXISTENCIA = ['activo', 'vencido'];

    /**
     * Devuelve el resumen por bucket, el valor en riesgo a 90 días y los lotes
     * (filtrados opcionalmente por bucket).
     *
     * @return array{
     *   resumen: array{
     *     total: int,
     *     vencido: int,
     *     '<=30': int,
     *     '<=60': int,
     *     '<=90': int,
     *     vigente: int,
     *     valor_en_riesgo_90d: float,
     *     valor_vencido: float
     *   },
     *   lotes: array<int, array<string, mixed>>
     * }
     */
    public function obtenerAlertas(
        ?string $bucket = null,
        ?string $busqueda = null,
        ?int $page = null,
        ?int $perPage = null,
    ): array {
        // Se excluyen únicamente los lotes agotados o retirados; los vencidos
        // con stock físico remanente deben seguir visibles para su retiro.
        $lotes = Lote::query()
            ->with('producto:id,nombre,concentracion,presentacion,laboratorio,codigo_barras,codigo_digemid')
            ->where('cantidad_actual', '>', 0)
            ->whereIn('estado', self::ESTADOS_CON_EXISTENCIA)
            ->orderByRaw('fecha_vencimiento ASC NULLS LAST')
            ->orderBy('id')
            ->get();

        $conteos = [
            'total'   => 0,
            'vencido' => 0,
            '<=30'    => 0,
            '<=60'    => 0,
            '<=90'    => 0,
            'vigente' => 0,
        ];
        $valorEnRiesgo90d = 0.0;
        $valorVencido = 0.0;

        $transformados = $lotes->map(function (Lote $lote) use (&$conteos, &$valorEnRiesgo90d, &$valorVencido) {
            $dias = $lote->diasParaVencer();
            $bucketLote = $this->clasificarBucket($dias, $lote->estado);
            $valor = round($lote->cantidad_actual * (float) $lote->costo_unitario, 2);

            $conteos['total']++;
            $conteos[$bucketLote]++;

            if ($bucketLote === 'vencido') {
                $valorVencido += $valor;
            } elseif (in_array($bucketLote, ['<=30', '<=60', '<=90'], true)) {
                $valorEnRiesgo90d += $valor;
            }

            return [
                'id'                => $lote->id,
                'producto_id'       => $lote->producto_id,
                'codigo_lote'       => $lote->codigo_lote,
                'fecha_vencimiento' => $lote->fecha_vencimiento?->toDateString(),
                'dias_para_vencer'  => $dias,
                'bucket'            => $bucketLote,
                'nivel_vencimiento' => $bucketLote === 'vencido' ? 'vencido' : $lote->nivelVencimiento(),
                'cantidad_actual'   => (int) $lote->cantidad_actual,
                'costo_unitario'    => round((float) $lote->costo_unitario, 4),
                'valor_en_riesgo'   => $valor,
                'estado'            => $lote->estado,
                'producto'          => $lote->producto ? [
                    'id'             => $lote->producto->id,
                    'nombre'         => $lote->producto->nombre,
                    'concentracion'  => $lote->producto->concentracion,
                    'presentacion'   => $lote->producto->presentacion,
                    'laboratorio'    => $lote->producto->laboratorio,
                    'codigo_barras'  => $lote->producto->codigo_barras,
                    'codigo_digemid' => $lote->producto->codigo_digemid,
                ] : null,
            ];
        });

        $filtrados = $this->filtrarPorBucket($transformados, $bucket);
        $filtrados = $this->filtrarPorBusqueda($filtrados, $busqueda)->values();

        $totalFiltrados = $filtrados->count();
        $paginar = $page !== null || $perPage !== null;

        if ($paginar) {
            $porPagina = max(1, min((int) ($perPage ?? 25), 100));
            $ultimaPagina = max(1, (int) ceil($totalFiltrados / $porPagina));
            $paginaActual = max(1, min((int) ($page ?? 1), $ultimaPagina));
            $offset = ($paginaActual - 1) * $porPagina;
            $items = $filtrados->slice($offset, $porPagina)->values()->all();
            $from = $totalFiltrados > 0 ? $offset + 1 : null;
            $to = $totalFiltrados > 0 ? $offset + count($items) : null;
        } else {
            $porPagina = $totalFiltrados > 0 ? $totalFiltrados : 25;
            $ultimaPagina = 1;
            $paginaActual = 1;
            $items = $filtrados->all();
            $from = $totalFiltrados > 0 ? 1 : null;
            $to = $totalFiltrados > 0 ? $totalFiltrados : null;
        }

        return [
            'resumen' => [
                ...$conteos,
                'valor_en_riesgo_90d' => round($valorEnRiesgo90d, 2),
                'valor_vencido'       => round($valorVencido, 2),
            ],
            'lotes' => $items,
            'paginacion' => [
                'current_page' => $paginaActual,
                'last_page'    => $ultimaPagina,
                'per_page'     => $porPagina,
                'total'        => $totalFiltrados,
                'from'         => $from,
                'to'           => $to,
            ],
        ];
    }

    private function filtrarPorBusqueda(Collection $lotes, ?string $busqueda): Collection
    {
        $termino = trim((string) $busqueda);
        if ($termino === '') {
            return $lotes;
        }

        $needle = mb_strtolower(Str::ascii($termino));

        return $lotes->filter(function (array $lote) use ($needle, $termino) {
            $campos = [
                $lote['codigo_lote'] ?? '',
                $lote['producto']['nombre'] ?? '',
                $lote['producto']['codigo_barras'] ?? '',
                $lote['producto']['codigo_digemid'] ?? '',
                $lote['producto']['laboratorio'] ?? '',
            ];

            foreach ($campos as $campo) {
                if ($campo !== '' && str_contains(mb_strtolower(Str::ascii((string) $campo)), $needle)) {
                    return true;
                }
            }

            if (ctype_digit($termino) && (int) $termino === (int) ($lote['producto_id'] ?? 0)) {
                return true;
            }

            return false;
        });
    }

    private function clasificarBucket(?int $dias, string $estado): string
    {
        if ($estado === 'vencido' || ($dias !== null && $dias < 0)) {
            return 'vencido';
        }
        if ($dias === null || $dias > self::DIAS_POR_VENCER) {
            return 'vigente';
        }
        if ($dias <= 30) {
            return '<=30';
        }
        if ($dias <= 60) {
            return '<=60';
        }

        return '<=90';
    }

    private function filtrarPorBucket(Collection $lotes, ?string $bucket): Collection
    {
        if ($bucket === null || $bucket === '' || !in_array($bucket, self::BUCKETS_VALIDOS, true)) {
            return $lotes;
        }

        return $lotes->where('bucket', $bucket);
    }
}
