<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use App\Models\Lote;
use App\Services\CompraService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Compras a proveedores (Abastecimiento → Órdenes de compra).
 * Los cálculos y la recepción en inventario viven en CompraService.
 */
class CompraController extends Controller
{
    public const POR_PAGINA = [10, 25, 50];

    public function __construct(private readonly CompraService $compras)
    {
    }

    /**
     * GET /api/compras?page=1&per_page=25&proveedor_id=&estado=&desde=&hasta=&q=
     *
     * `q` busca en el N° de orden, el N° de factura, la guía de remisión, las
     * observaciones (ahí está el documento de las compras de SYSVGES) y el
     * proveedor. Sin `page` ni `per_page` devuelve la lista completa, como antes.
     */
    public function index(Request $request)
    {
        $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'estado' => ['nullable', Rule::in(Compra::ESTADOS)],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'proveedor_id' => ['nullable', 'integer'],
        ]);

        $query = Compra::query()
            ->with('proveedor:id,nombre,ruc')
            ->withCount(['detalles', 'lotes'])
            ->orderByDesc('fecha_compra')
            ->orderByDesc('id');

        if ($request->filled('proveedor_id')) {
            $query->where('proveedor_id', (int) $request->input('proveedor_id'));
        }
        if ($request->filled('estado')) {
            $query->where('estado', (string) $request->input('estado'));
        }
        if ($request->filled('desde')) {
            $query->whereDate('fecha_compra', '>=', $request->date('desde'));
        }
        if ($request->filled('hasta')) {
            $query->whereDate('fecha_compra', '<=', $request->date('hasta'));
        }
        if ($request->filled('q')) {
            $buscar = '%'.mb_strtolower(trim((string) $request->input('q'))).'%';
            $query->where(function ($inner) use ($buscar) {
                foreach (['numero_compra', 'numero_factura', 'guia_remision', 'observaciones'] as $campo) {
                    $inner->orWhereRaw("LOWER(COALESCE({$campo}, '')) LIKE ?", [$buscar]);
                }
                $inner->orWhereHas('proveedor', function ($p) use ($buscar) {
                    $p->whereRaw('LOWER(nombre) LIKE ?', [$buscar])->orWhere('ruc', 'like', $buscar);
                });
            });
        }

        $paginar = $request->has('page') || $request->has('per_page') || $request->boolean('paginate');
        if ($paginar) {
            return $query->paginate((int) $request->input('per_page', 10));
        }

        return $query->get();
    }

    /** GET /api/compras/{id}: cabecera, ítems y, si no tiene ítems, sus lotes. */
    public function show(string $id): JsonResponse
    {
        $compra = Compra::with([
            'proveedor:id,nombre,ruc',
            'usuario:id,nombre',
            'detalles.producto:id,nombre,concentracion,presentacion,codigo_barras,precio,tipo_afectacion_igv',
        ])->findOrFail($id);

        $datos = $compra->toArray();
        $datos['editable'] = $compra->editable();

        /* Las compras importadas de SYSVGES no tienen ítems: lo que trajeron
           está en los lotes que se crearon con ellas. */
        $datos['lotes'] = Lote::query()
            ->where('compra_id', $compra->id)
            ->with('producto:id,nombre,concentracion,presentacion,codigo_barras')
            ->orderBy('id')
            ->get(['id', 'producto_id', 'codigo_lote', 'fecha_vencimiento', 'cantidad_inicial', 'cantidad_actual', 'costo_unitario'])
            ->map(fn (Lote $l) => [
                'id' => $l->id,
                'producto' => $l->producto,
                'codigo_lote' => $l->codigo_lote,
                'fecha_vencimiento' => $l->fecha_vencimiento?->toDateString(),
                'cantidad_inicial' => $l->cantidad_inicial,
                'cantidad_actual' => $l->cantidad_actual,
                'costo_unitario' => $l->costo_unitario !== null ? (float) $l->costo_unitario : null,
            ]);

        return response()->json($datos);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglas());
        $compra = $this->compras->guardar($datos, null, $request->user()?->id);

        return response()->json($compra, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $compra = Compra::findOrFail($id);
        $datos = $request->validate($this->reglas($compra));

        return response()->json($this->compras->guardar($datos, $compra, $request->user()?->id));
    }

    /** POST /api/compras/{id}/recibir: ingresa los ítems al inventario. */
    public function recibir(Request $request, string $id): JsonResponse
    {
        $compra = $this->compras->recibir(Compra::findOrFail($id), $request->user()?->id);

        return response()->json($compra->fresh(['proveedor:id,nombre,ruc', 'detalles.producto']));
    }

    public function destroy(string $id): JsonResponse
    {
        $compra = Compra::withCount('lotes')->findOrFail($id);

        /* Lo recibido ya está en el inventario: borrar la compra dejaría lotes
           sin su origen. Se anula si fue un error, antes de recibirla. */
        if ($compra->estado === 'recibida' || $compra->lotes_count > 0) {
            return response()->json([
                'message' => 'Esta compra ya ingresó al inventario y no se puede eliminar.',
            ], 409);
        }

        $compra->delete();

        return response()->json(['message' => 'Compra eliminada correctamente']);
    }

    /** @return array<string, mixed> */
    private function reglas(?Compra $compra = null): array
    {
        $parcial = $compra !== null ? 'sometimes' : 'required';

        return [
            'proveedor_id' => [$parcial, 'integer', 'exists:proveedores,id'],
            'numero_compra' => ['nullable', 'string', 'max:32', Rule::unique('compras', 'numero_compra')->ignore($compra?->id)],
            'tipo_documento' => ['nullable', Rule::in(Compra::TIPOS_DOCUMENTO)],
            'numero_factura' => ['nullable', 'string', 'max:30'],
            'guia_remision' => ['nullable', 'string', 'max:30'],
            'fecha_compra' => [$parcial, 'date'],
            'fecha_ingreso' => ['nullable', 'date', 'after_or_equal:fecha_compra'],
            'fecha_vencimiento_pago' => ['nullable', 'date', 'after_or_equal:fecha_compra'],
            'descuento_tipo' => ['nullable', Rule::in(['pct', 'monto'])],
            'descuento_valor' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'percepcion_pct' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'flete' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'condicion_pago' => ['nullable', Rule::in(Compra::CONDICIONES_PAGO)],
            'precios_incluyen_igv' => ['nullable', 'boolean'],
            'estado' => ['nullable', Rule::in(Compra::ESTADOS)],
            /* Sin ítems (como las compras de antes) el total se digita. */
            'total' => ['nullable', 'numeric', 'min:0'],
            'observaciones' => ['nullable', 'string', 'max:1000'],

            'items' => ['nullable', 'array', 'max:200'],
            'items.*.producto_id' => ['required', 'integer', 'exists:productos,id'],
            'items.*.cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.factor' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'items.*.codigo_lote' => ['nullable', 'string', 'max:60'],
            'items.*.fecha_vencimiento' => ['nullable', 'date'],
            'items.*.costo_unitario' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'items.*.descuento_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.precio_venta' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ];
    }
}
