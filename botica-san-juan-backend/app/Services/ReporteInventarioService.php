<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\Producto;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Reporte de inventario por producto, cruzando el stock con sus lotes.
 *
 * POR QUÉ EXISTE
 *
 * La pantalla anterior pedía `/productos?per_page=200` y clasificaba en el
 * navegador: veía 200 de más de 1.200 productos, no miraba vencimientos y el
 * CSV sólo traía esas filas. Un reporte que omite el 80 % del catálogo da una
 * sensación de control que no corresponde con el anaquel.
 *
 * Aquí todo se resuelve en SQL: un agregado de lotes por producto, un CASE que
 * decide el estado y la paginación sobre ese resultado. Ningún paso carga el
 * catálogo entero en memoria, ni siquiera la exportación, que recorre con
 * cursor.
 *
 * REGLA DE ESTADO (una sola por producto, la peor que aplique)
 *
 * Se consideran sólo los lotes con existencias: `cantidad_actual > 0` y estado
 * `activo` o `vencido` (los mismos que lee AlertaVencimientoService). Sobre
 * ellos, y con la fecha de hoy como corte:
 *
 *   1. `vencido`    — al menos un lote con existencias está vencido: su fecha
 *                     es anterior a hoy o su estado ya es `vencido`. Es lo
 *                     primero porque implica retirar mercadería del anaquel.
 *   2. `por_vencer` — ninguno vencido, pero al menos uno vence entre hoy y
 *                     hoy + AlertaVencimientoService::DIAS_POR_VENCER (90 días),
 *                     ambos inclusive. Es la misma ventana del panel de
 *                     alertas: si aquí fuera otra, los dos números no cuadrarían.
 *   3. `agotado`    — sin lotes con existencias y `productos.stock <= 0`.
 *   4. `vigente`    — el resto: tiene existencias y nada vence en la ventana.
 *                     Incluye los lotes sin fecha y el stock heredado de antes
 *                     de los lotes (stock > 0 sin ningún lote registrado).
 */
class ReporteInventarioService
{
    public const ESTADOS = ['vigente', 'por_vencer', 'vencido', 'agotado'];

    /** Orden de gravedad: el reporte muestra primero lo que exige actuar. */
    private const ORDEN_GRAVEDAD = ['vencido' => 1, 'por_vencer' => 2, 'agotado' => 3, 'vigente' => 4];

    /**
     * Columnas en las que busca `q`. Calificadas con la tabla porque la
     * consulta une `categorias`, que también tiene `nombre`.
     */
    private const COLUMNAS_BUSQUEDA = [
        'productos.nombre',
        'productos.principio_activo',
        'productos.codigo_barras',
        'productos.codigo_digemid',
    ];

    /**
     * Consulta base: una fila por producto con su estado ya calculado.
     *
     * Se devuelve envuelta en un `FROM (subconsulta) inv` para poder filtrar y
     * agrupar por `estado`, que es una columna calculada y en PostgreSQL no se
     * puede usar en el WHERE del mismo nivel.
     */
    public function consulta(?string $busqueda = null): QueryBuilder
    {
        $hoy = now()->toDateString();
        $limite = now()->startOfDay()->addDays(AlertaVencimientoService::DIAS_POR_VENCER)->toDateString();

        $esVencido = "(lotes.estado = 'vencido' OR lotes.fecha_vencimiento < ?)";
        $esPorVencer = "(lotes.estado <> 'vencido' AND lotes.fecha_vencimiento BETWEEN ? AND ?)";

        // Agregado de lotes por producto. Un solo recorrido de la tabla de
        // lotes calcula todas las cantidades; luego se une por producto_id.
        $agregado = Lote::query()
            ->toBase()
            ->select('lotes.producto_id')
            ->selectRaw("SUM(lotes.cantidad_actual) AS unidades_lotes")
            ->selectRaw("SUM(CASE WHEN {$esVencido} THEN lotes.cantidad_actual ELSE 0 END) AS cantidad_vencida", [$hoy])
            ->selectRaw("SUM(CASE WHEN {$esPorVencer} THEN lotes.cantidad_actual ELSE 0 END) AS cantidad_por_vencer", [$hoy, $limite])
            // El próximo vencimiento es el de lo que todavía se puede vender:
            // un lote vencido no "vence pronto", ya venció, y se cuenta aparte.
            ->selectRaw("MIN(CASE WHEN NOT {$esVencido} THEN lotes.fecha_vencimiento END) AS proximo_vencimiento", [$hoy])
            ->selectRaw('SUM(lotes.cantidad_actual * lotes.costo_unitario) AS valor_costo')
            ->where('lotes.cantidad_actual', '>', 0)
            ->whereIn('lotes.estado', AlertaVencimientoService::ESTADOS_CON_EXISTENCIA)
            ->groupBy('lotes.producto_id');

        $estado = <<<'SQL'
            CASE
                WHEN COALESCE(agg.cantidad_vencida, 0) > 0 THEN 'vencido'
                WHEN COALESCE(agg.cantidad_por_vencer, 0) > 0 THEN 'por_vencer'
                WHEN COALESCE(agg.unidades_lotes, 0) = 0 AND COALESCE(productos.stock, 0) <= 0 THEN 'agotado'
                ELSE 'vigente'
            END
        SQL;

        $base = Producto::query()
            ->leftJoinSub($agregado, 'agg', 'agg.producto_id', '=', 'productos.id')
            ->leftJoin('categorias', 'categorias.id', '=', 'productos.categoria_id')
            ->select([
                'productos.id',
                'productos.nombre',
                'productos.concentracion',
                'productos.presentacion',
                'productos.laboratorio',
                'productos.codigo_barras',
                'productos.codigo_digemid',
                'productos.stock',
                'productos.stock_minimo',
                'categorias.nombre as categoria',
            ])
            ->selectRaw('COALESCE(agg.cantidad_vencida, 0) AS cantidad_vencida')
            ->selectRaw('COALESCE(agg.cantidad_por_vencer, 0) AS cantidad_por_vencer')
            ->selectRaw('agg.proximo_vencimiento')
            ->selectRaw('COALESCE(agg.valor_costo, 0) AS valor_costo')
            ->selectRaw("{$estado} AS estado");

        if ($busqueda !== null && trim($busqueda) !== '') {
            $base->buscar($busqueda, self::COLUMNAS_BUSQUEDA);
        }

        return DB::query()->fromSub($base->toBase(), 'inv');
    }

    /**
     * Aplica el filtro de estado y el orden del reporte.
     */
    public function filtrada(?string $busqueda, string $estado): QueryBuilder
    {
        $consulta = $this->consulta($busqueda);

        if ($estado !== 'todos') {
            $consulta->where('inv.estado', $estado);
        }

        $casos = collect(self::ORDEN_GRAVEDAD)
            ->map(fn (int $orden, string $nombre) => "WHEN '{$nombre}' THEN {$orden}")
            ->implode(' ');

        return $consulta
            ->orderByRaw("CASE inv.estado {$casos} ELSE 9 END")
            ->orderBy('inv.nombre')
            ->orderBy('inv.id');
    }

    /**
     * Totales por estado para la búsqueda actual, sin aplicar el filtro de
     * estado: los chips muestran cuántos hay en cada pestaña, no cuántos hay
     * en la pestaña ya elegida.
     *
     * @return array{todos: int, vigente: int, por_vencer: int, vencido: int, agotado: int}
     */
    public function conteos(?string $busqueda): array
    {
        $filas = $this->consulta($busqueda)
            ->select('inv.estado')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('inv.estado')
            ->pluck('total', 'estado');

        $conteos = ['todos' => 0];
        foreach (self::ESTADOS as $estado) {
            $conteos[$estado] = (int) ($filas[$estado] ?? 0);
            $conteos['todos'] += $conteos[$estado];
        }

        return $conteos;
    }

    /**
     * Normaliza una fila de la consulta al contrato JSON/CSV.
     *
     * @return array<string, mixed>
     */
    public function fila(object $fila): array
    {
        return [
            'id'                  => (int) $fila->id,
            'nombre'              => $fila->nombre,
            'concentracion'       => $fila->concentracion,
            'presentacion'        => $fila->presentacion,
            'laboratorio'         => $fila->laboratorio,
            'categoria'           => $fila->categoria,
            'codigo_barras'       => $fila->codigo_barras,
            'codigo_digemid'      => $fila->codigo_digemid,
            'stock'               => (int) $fila->stock,
            'stock_minimo'        => (int) $fila->stock_minimo,
            'estado'              => $fila->estado,
            'proximo_vencimiento' => $fila->proximo_vencimiento
                ? substr((string) $fila->proximo_vencimiento, 0, 10)
                : null,
            'cantidad_por_vencer' => (int) $fila->cantidad_por_vencer,
            'cantidad_vencida'    => (int) $fila->cantidad_vencida,
            'valor_costo'         => round((float) $fila->valor_costo, 2),
        ];
    }
}
