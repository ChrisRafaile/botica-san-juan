<?php

namespace App\Http\Controllers;

use App\Services\Contabilidad\PaqueteContable;
use App\Services\Contabilidad\RegistroVentasService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Registro de ventas y paquete contable para el contador.
 *
 * Todas las rutas aceptan el mismo periodo: `mes=AAAA-MM`, o `desde` y
 * `hasta`. Sin parámetros se toma el mes anterior completo, que es cuando el
 * contador lo pide. `incluir_notas_venta=1` agrega las ventas de mostrador
 * sin comprobante electrónico.
 */
class ReporteContableController extends Controller
{
    public function __construct(
        private readonly RegistroVentasService $registro,
        private readonly PaqueteContable $paquete,
    ) {
    }

    /** GET /api/reportes/registro-ventas */
    public function index(Request $peticion): JsonResponse
    {
        [$desde, $hasta, $notas] = $this->periodo($peticion);
        $resultado = $this->registro->generar($desde, $hasta, $notas);

        return response()->json([
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()],
            'columnas' => RegistroVentasService::COLUMNAS,
            'resumen' => $resultado['resumen'],
            'avisos' => $resultado['avisos'],
            'data' => $resultado['filas'],
        ]);
    }

    /** GET /api/reportes/registro-ventas/csv */
    public function csv(Request $peticion): StreamedResponse
    {
        [$desde, $hasta, $notas] = $this->periodo($peticion);
        $filas = $this->registro->generar($desde, $hasta, $notas)['filas'];

        return response()->streamDownload(
            function () use ($filas) {
                echo $this->registro->aCsv($filas);
            },
            $this->nombre('registro-ventas', $desde, $hasta, 'csv'),
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /** GET /api/reportes/registro-ventas/xlsx */
    public function xlsx(Request $peticion): StreamedResponse
    {
        [$desde, $hasta, $notas] = $this->periodo($peticion);
        $contenido = $this->registro->aXlsx($this->registro->generar($desde, $hasta, $notas)['filas'], 'Registro de ventas');

        return response()->streamDownload(
            function () use ($contenido) {
                echo $contenido;
            },
            $this->nombre('registro-ventas', $desde, $hasta, 'xlsx'),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /** GET /api/reportes/registro-ventas/paquete: Excel + XML firmados + CDR en un ZIP. */
    public function paquete(Request $peticion): BinaryFileResponse
    {
        [$desde, $hasta, $notas] = $this->periodo($peticion);
        $paquete = $this->paquete->generar($desde, $hasta, $notas);

        return response()->download($paquete['ruta'], $paquete['nombre'], [
            'Content-Type' => 'application/zip',
            'X-Paquete-Xml' => (string) $paquete['xml'],
            'X-Paquete-Cdr' => (string) $paquete['cdr'],
        ])->deleteFileAfterSend();
    }

    /** @return array{0: Carbon, 1: Carbon, 2: bool} */
    private function periodo(Request $peticion): array
    {
        $datos = $peticion->validate([
            'mes' => ['nullable', 'date_format:Y-m'],
            'desde' => ['nullable', 'date', 'required_with:hasta'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'incluir_notas_venta' => ['nullable', 'boolean'],
        ]);
        $notas = $peticion->boolean('incluir_notas_venta');

        if (! empty($datos['mes'])) {
            $inicio = Carbon::createFromFormat('Y-m-d', $datos['mes'].'-01')->startOfDay();

            return [$inicio, $inicio->copy()->endOfMonth(), $notas];
        }
        if (empty($datos['desde'])) {
            $mesAnterior = Carbon::now()->subMonthNoOverflow();

            return [$mesAnterior->copy()->startOfMonth(), $mesAnterior->copy()->endOfMonth(), $notas];
        }

        $desde = Carbon::parse($datos['desde']);
        $hasta = isset($datos['hasta']) ? Carbon::parse($datos['hasta']) : $desde->copy()->endOfMonth();

        return [$desde, $hasta, $notas];
    }

    private function nombre(string $base, Carbon $desde, Carbon $hasta, string $extension): string
    {
        return sprintf('%s-%s-al-%s.%s', $base, $desde->format('Y-m-d'), $hasta->format('Y-m-d'), $extension);
    }
}
