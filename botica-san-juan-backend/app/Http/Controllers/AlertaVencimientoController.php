<?php

namespace App\Http\Controllers;

use App\Services\AlertaVencimientoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Alertas de vencimiento por lote para el panel administrativo.
 */
class AlertaVencimientoController extends Controller
{
    public function __construct(
        private readonly AlertaVencimientoService $alertas,
    ) {
    }

    /**
     * GET /api/inventario/vencimientos?bucket=<=30&q=...&page=1&per_page=25
     */
    public function index(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'bucket'   => ['nullable', 'string', Rule::in(AlertaVencimientoService::BUCKETS_VALIDOS)],
            'q'        => ['nullable', 'string', 'max:120'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(
            $this->alertas->obtenerAlertas(
                bucket: $datos['bucket'] ?? null,
                busqueda: $datos['q'] ?? null,
                page: isset($datos['page']) ? (int) $datos['page'] : null,
                perPage: isset($datos['per_page']) ? (int) $datos['per_page'] : null,
            )
        );
    }
}
