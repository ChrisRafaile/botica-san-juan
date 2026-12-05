<?php

namespace App\Http\Controllers;

use App\Services\AlertaVencimientoService;
use App\Services\ReporteInventarioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reporte de inventario por producto (stock cruzado con lotes).
 *
 * La regla de estados está documentada en ReporteInventarioService; aquí sólo
 * se validan filtros, se pagina y se da formato.
 */
class ReporteInventarioController extends Controller
{
    /** Tope de filas por página: suficiente para revisar, sin volcar el catálogo. */
    private const MAX_POR_PAGINA = 100;

    public function __construct(
        private readonly ReporteInventarioService $reporte,
    ) {
    }

    /**
     * GET /api/reportes/inventario?q=&estado=todos&page=1&per_page=25
     */
    public function index(Request $request): JsonResponse
    {
        [$busqueda, $estado] = $this->filtros($request);
        $paginacion = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_POR_PAGINA],
            'page'     => ['nullable', 'integer', 'min:1'],
        ]);
        $porPagina = (int) ($paginacion['per_page'] ?? 25);

        $pagina = $this->reporte->filtrada($busqueda, $estado)->paginate($porPagina);

        return response()->json([
            'data'         => collect($pagina->items())->map(fn ($fila) => $this->reporte->fila($fila))->values(),
            'current_page' => $pagina->currentPage(),
            'last_page'    => $pagina->lastPage(),
            'per_page'     => $pagina->perPage(),
            'total'        => $pagina->total(),
            'from'         => $pagina->firstItem(),
            'to'           => $pagina->lastItem(),
            'conteos'      => $this->reporte->conteos($busqueda),
            'filtros'      => ['q' => $busqueda ?? '', 'estado' => $estado],
            'umbral_dias_por_vencer' => AlertaVencimientoService::DIAS_POR_VENCER,
            'fecha_corte'  => now()->toDateString(),
        ]);
    }

    /**
     * GET /api/reportes/inventario/exportar?q=&estado=
     *
     * Todas las filas que cumplen los filtros, no sólo la página visible: el
     * CSV es justamente para trabajar fuera de la pantalla. Se transmite con
     * cursor para no cargar el catálogo en memoria.
     *
     * Punto y coma y BOM UTF-8, igual que el registro de ventas: el destino es
     * Excel en español, que con coma mete toda la fila en una celda y sin BOM
     * rompe las tildes.
     */
    public function exportar(Request $request): StreamedResponse
    {
        [$busqueda, $estado] = $this->filtros($request);
        $consulta = $this->reporte->filtrada($busqueda, $estado);

        $nombre = sprintf(
            'reporte-inventario-%s%s.csv',
            $estado === 'todos' ? '' : str_replace('_', '-', $estado).'-',
            now()->format('Ymd-His'),
        );

        return response()->streamDownload(function () use ($consulta) {
            $salida = fopen('php://output', 'wb');
            fwrite($salida, "\u{FEFF}");

            fputcsv($salida, [
                'id', 'producto', 'concentracion', 'presentacion', 'laboratorio', 'categoria',
                'codigo_barras', 'codigo_digemid', 'stock', 'stock_minimo', 'estado',
                'proximo_vencimiento', 'cantidad_por_vencer', 'cantidad_vencida', 'valor_costo',
            ], ';', '"', '\\', "\r\n");

            foreach ($consulta->cursor() as $registro) {
                $fila = $this->reporte->fila($registro);
                $fila['valor_costo'] = number_format($fila['valor_costo'], 2, '.', '');

                fputcsv($salida, array_map([$this, 'celdaSegura'], array_values($fila)), ';', '"', '\\', "\r\n");
            }

            fclose($salida);
        }, $nombre, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function filtros(Request $request): array
    {
        $datos = $request->validate([
            'q'      => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', 'string', Rule::in(['todos', ...ReporteInventarioService::ESTADOS])],
        ]);

        $busqueda = isset($datos['q']) ? trim($datos['q']) : null;

        return [$busqueda === '' ? null : $busqueda, $datos['estado'] ?? 'todos'];
    }

    /**
     * Neutraliza la inyección de fórmulas: Excel ejecuta una celda que empieza
     * por =, +, - o @. Un nombre de producto importado no debería poder
     * convertirse en una fórmula al abrir el archivo. Sólo afecta a texto; los
     * números negativos se dejan tal cual.
     */
    private function celdaSegura(mixed $valor): string
    {
        if ($valor === null) {
            return '';
        }

        if (is_string($valor) && $valor !== '' && !is_numeric($valor) && in_array($valor[0], ['=', '+', '-', '@'], true)) {
            return "'".$valor;
        }

        return (string) $valor;
    }
}
