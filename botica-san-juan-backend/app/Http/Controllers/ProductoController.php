<?php

namespace App\Http\Controllers;

use App\Models\DigemidCatalogo;
use App\Models\Producto;
use App\Services\Catalogo\AlmacenImagenesProductos;
use App\Services\InventarioService;
use Illuminate\Support\Facades\DB;
use App\Services\Catalogo\SugeridorDatosCodigoBarras;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;

class ProductoController extends Controller
{
    /**
     * Valores disponibles para los filtros del catálogo, con su recuento.
     *
     * GET /api/productos/facetas (público)
     *
     * POR QUÉ UN ENDPOINT Y NO DEDUCIRLOS DE LA PÁGINA
     *
     * La pantalla pública construía sus desplegables con los tipos y
     * laboratorios que venían en la página cargada. Con 48 productos de 3 361
     * eso significa que el desplegable ofrecía un puñado de valores y el resto
     * del catálogo era inalcanzable: filtrar por un laboratorio que no hubiera
     * salido en esa página era imposible, y nada en la interfaz lo decía.
     *
     * Es el mismo error que ya apareció en el tablero y en inventario: contar
     * o listar sobre lo cargado en vez de preguntárselo a quien tiene todos los
     * datos. Aquí son tres agregaciones en SQL sobre la tabla entera.
     *
     * El recuento no es decorativo: es lo que permite no ofrecer un filtro que
     * sólo puede devolver una lista vacía.
     */
    public function facetas()
    {
        $tipos = Producto::query()
            ->selectRaw('tipo AS valor, COUNT(*) AS total')
            ->whereNotNull('tipo')->where('tipo', '!=', '')
            ->groupBy('tipo')->orderByDesc('total')
            ->get();

        $laboratorios = Producto::query()
            ->selectRaw('laboratorio AS valor, COUNT(*) AS total')
            ->whereNotNull('laboratorio')->where('laboratorio', '!=', '')
            ->groupBy('laboratorio')->orderBy('laboratorio')
            ->get();

        $categorias = Producto::query()
            ->selectRaw('productos.categoria_id AS valor, categorias.nombre AS etiqueta, COUNT(*) AS total')
            ->join('categorias', 'categorias.id', '=', 'productos.categoria_id')
            ->groupBy('productos.categoria_id', 'categorias.nombre')
            ->orderByDesc('total')
            ->get();

        return response()->json([
            'tipos'         => $tipos,
            'laboratorios'  => $laboratorios,
            'categorias'    => $categorias,
            'total'         => Producto::count(),
            'sin_stock'     => Producto::where('stock', '<=', 0)->count(),
        ]);
    }

    /**
     * Sugerencia de nombre y marca para un código de barras nuevo, tomada de
     * bases públicas (Open Food/Beauty/Products Facts, UPCitemdb). El panel la
     * pide sin bloquear el formulario y deja todo editable antes de guardar.
     */
    public function sugerenciaCodigo(string $codigo, SugeridorDatosCodigoBarras $sugeridor)
    {
        return response()->json($sugeridor->sugerir($codigo));
    }

    /**
     * Resumen de productos por estado de stock sobre todo el catálogo.
     *
     * GET /api/productos/resumen
     *
     * Cuenta en la base de datos la cantidad global de productos en cada estado
     * de stock (crítico, bajo, normal, sin stock) e identifica si los umbrales
     * configurados resultan sospechosos o inconsistentes.
     */
    public function resumen(\App\Services\ResumenInventarioService $inventario)
    {
        $resumen = $inventario->porEstadoDeStock();

        return response()->json([
            'data'                 => $resumen,
            'umbrales_sospechosos' => $inventario->umbralesSonSospechosos($resumen),
        ]);
    }

    /**
     * Listado paginado de productos con filtros avanzados y búsqueda sin tildes.
     *
     * Permite consultar y filtrar el catálogo completo de productos.
     *
     * Parámetros de consulta (query):
     * - `q` o `search` (string): Término de búsqueda insensible a mayúsculas y sin tildes (utiliza la función PostgreSQL `f_unaccent`) sobre los campos `nombre`, `principio_activo`, `laboratorio`, `laboratorio_fabricante`, `codigo_barras`, `codigo_digemid`, `tipo` y `presentacion`.
     * - `orden` (string): Criterio de ordenación. Valores aceptados: `recientes` (por omisión), `destacados`, `nombre`, `precio_asc`, `precio_desc`.
     * - `tipo` (string): Filtro por forma o tipo de producto farmacéutico (ej. `TABLETA`, `JARABE`).
     * - `laboratorio` (string): Filtro exacto por laboratorio fabricante.
     * - `categoria_id` (integer): Identificador numérico de la categoría.
     * - `subcategoria_id` (integer): Identificador numérico de la subcategoría.
     * - `requiere_receta` (boolean): Filtro según requiera o no receta médica obligatoria.
     * - `digemid_status` (string): `with_code` (con código DIGEMID) o `without_code` (sin código DIGEMID).
     * - `stock_status` (string): Filtro por estado de stock (`critical`, `low`, `in_stock`, `out_of_stock`, `normal`).
     * - `per_page` (integer): Cantidad de elementos por página (1 a 100, por omisión 10).
     * - `page` (integer): Número de página solicitada.
     */
    public function index(Request $request)
    {
        $perPage = (int) $request->get('per_page', 10);
        $query = Producto::query()
            ->with(['categoria:id,nombre', 'subcategoria:id,nombre', 'digemidCatalogo:id,codigo_digemid,nombre_producto,precio_maximo_regulado']);

        /**
         * Orden.
         *
         * Por omision sigue siendo el mas reciente primero, que es lo que
         * quiere el administrador al volver a una pantalla que acaba de
         * editar. Para el catalogo publico eso no significa nada —nadie busca
         * "lo ultimo que toco el almacenero"— y por eso la pantalla publica
         * pide `nombre`.
         *
         * El valor llega del navegador, asi que se compara contra una lista
         * cerrada en vez de interpolarlo: un `orderByRaw` con texto de fuera
         * es una inyeccion esperando a ocurrir.
         */
        match ((string) $request->input('orden', 'recientes')) {
            'destacados' => $query->ordenDestacado(),
            'nombre' => $query->orderBy('nombre'),
            'precio_asc' => $query->orderBy('precio'),
            'precio_desc' => $query->orderByDesc('precio'),
            default => $query->orderByDesc('updated_at'),
        };

        $search = trim((string) $request->input('q', $request->input('search', '')));
        if ($search !== '') {
            $query->buscar($search, [
                'nombre',
                'codigo_barras',
                'codigo_digemid',
                'principio_activo',
                'tipo',
                'laboratorio',
                'laboratorio_fabricante',
                'presentacion',
            ]);
        }

        if ($request->filled('tipo') && $request->input('tipo') !== 'all') {
            $query->where('tipo', $request->input('tipo'));
        }

        /**
         * Laboratorio.
         *
         * Faltaba, y su ausencia no se notaba desde fuera: la pantalla publica
         * ofrecia un desplegable de laboratorios, el navegador enviaba el
         * parametro y el servidor lo IGNORABA en silencio. El resultado era un
         * filtro que parecia funcionar —la lista cambiaba, porque cambiaba la
         * pagina— pero que no filtraba nada. Hay 83 laboratorios distintos en
         * el catalogo, asi que el criterio es util de verdad.
         */
        if ($request->filled('laboratorio') && $request->input('laboratorio') !== 'all') {
            $query->where('laboratorio', $request->input('laboratorio'));
        }

        if ($request->filled('categoria_id')) {
            $query->where('categoria_id', (int) $request->input('categoria_id'));
        }

        if ($request->filled('subcategoria_id')) {
            $query->where('subcategoria_id', (int) $request->input('subcategoria_id'));
        }

        if ($request->filled('requiere_receta')) {
            $query->where('requiere_receta', $request->boolean('requiere_receta'));
        }

        if ($request->filled('digemid_status')) {
            $digemidStatus = (string) $request->input('digemid_status');
            if ($digemidStatus === 'with_code') {
                $query->whereNotNull('codigo_digemid')->where('codigo_digemid', '!=', '');
            }
            if ($digemidStatus === 'without_code') {
                $query->where(function ($inner) {
                    $inner->whereNull('codigo_digemid')->orWhere('codigo_digemid', '');
                });
            }
        }

        if ($request->filled('stock_status') && $request->input('stock_status') !== 'all') {
            $stockStatus = (string) $request->input('stock_status');

            if ($stockStatus === 'critical') {
                $query->whereColumn('stock', '<=', 'stock_minimo');
            } elseif ($stockStatus === 'low' || $stockStatus === 'low_stock') {
                $query->whereColumn('stock', '>', 'stock_minimo')
                    ->whereColumn('stock', '<=', 'stock_reposicion');
            } elseif ($stockStatus === 'in_stock') {
                $query->where('stock', '>', 0);
            } elseif ($stockStatus === 'out_of_stock') {
                $query->where('stock', '=', 0);
            } elseif ($stockStatus === 'normal') {
                $query->whereColumn('stock', '>', 'stock_reposicion');
            }
        }

        $pagina = $query->paginate(max(1, min($perPage, 100)));

        /* Stock realmente vendible, separado del contable.
           `productos.stock` incluye lo vencido, porque fisicamente esta en el
           anaquel; pero mostrarlo como disponible lleva a prometer lo que no
           se puede entregar. Se calcula en una sola consulta agrupada para
           los productos de esta pagina, no una por producto. */
        $idsPagina = collect($pagina->items())->pluck('id');

        $disponibles = \App\Models\Lote::query()
            ->selectRaw('producto_id, SUM(cantidad_actual) AS total')
            ->whereIn('producto_id', $idsPagina)
            ->disponible()
            ->groupBy('producto_id')
            ->pluck('total', 'producto_id');

        $pagina->getCollection()->transform(function ($producto) use ($disponibles) {
            $producto->stock_disponible = (int) ($disponibles[$producto->id] ?? 0);
            $producto->stock_no_vendible = max(0, (int) $producto->stock - $producto->stock_disponible);

            return $producto;
        });

        return $pagina;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->normalizarBooleanos($request);
        $request->validate([
            'nombre' => 'required|string|max:255',
            /* Opcional: un tercio del catálogo (jabones, pañales, cremas) no
               tiene concentración, y exigirla impedía editar esos productos. */
            'concentracion' => 'nullable|string|max:255',
            'adicional' => 'nullable|string|max:255',
            'laboratorio' => 'required|string|max:255',
            'presentacion' => 'required|string|max:255',
            'unidad_base' => 'nullable|in:unidad,blister,caja',
            'venta_fraccionada' => 'nullable|boolean',
            'unidades_por_blister' => 'nullable|integer|min:1',
            'blisters_por_caja' => 'nullable|integer|min:1',
            'tipo' => 'required|string|max:255',
            'categoria_id' => 'nullable|integer|exists:categorias,id',
            'subcategoria_id' => 'nullable|integer|exists:subcategorias,id',
            'stock' => 'required|integer|min:0',
            'stock_minimo' => 'nullable|integer|min:0',
            'stock_reposicion' => 'nullable|integer|min:0',
            'precio' => 'required|numeric|min:0',
            'precio_blister' => 'nullable|numeric|min:0',
            'precio_caja' => 'nullable|numeric|min:0',
            'codigo_barras' => 'nullable|string|max:64|unique:productos,codigo_barras',
            'codigo_digemid' => 'nullable|string|max:64',
            'principio_activo' => 'nullable|string|max:255',
            'indicaciones' => 'nullable|string|max:500',
            'requiere_receta' => 'nullable|boolean',
            'laboratorio_fabricante' => 'nullable|string|max:255',
            /* Afectación IGV (catálogo 07): 10 gravado, 20 exonerado, 30
               inafecto. El modelo mantiene afecto_igv en espejo. */
            'tipo_afectacion_igv' => 'nullable|in:10,20,30',
            'base_legal_exoneracion' => ['nullable', 'string', Rule::in(array_keys(Producto::BASES_LEGALES))],
            'afecto_igv' => 'prohibited',
            'imagen' => $this->reglasImagen(),
            'quitar_imagen' => 'nullable|boolean',
            /* Lote del stock inicial: sin él, el stock del producto nuevo no
               cuadraba con ningún lote ni tenía vencimiento. */
            'lote_inicial_codigo' => 'nullable|string|max:60',
            'lote_inicial_vencimiento' => 'nullable|date',
            'lote_inicial_costo' => 'nullable|numeric|min:0',
            /* Nombres alternativos para integraciones; los del formulario mandan. */
            'lote_numero' => 'nullable|string|max:60',
            'fecha_vencimiento' => 'nullable|date',
            'costo_unitario' => 'nullable|numeric|min:0',
        ]);

        $data = $request->except(['imagen', 'quitar_imagen', '_method', 'lote_inicial_codigo', 'lote_inicial_vencimiento', 'lote_inicial_costo', 'lote_numero', 'fecha_vencimiento', 'costo_unitario']);
        $data['concentracion'] = trim((string) ($data['concentracion'] ?? ''));
        $data['unidad_base'] = $data['unidad_base'] ?? 'unidad';
        $data['venta_fraccionada'] = (bool) ($data['venta_fraccionada'] ?? false);
        $data = $this->sinNulosEnColumnasObligatorias($data);

        if (!$data['venta_fraccionada']) {
            $data['unidades_por_blister'] = null;
            $data['blisters_por_caja'] = null;
            $data['precio_blister'] = null;
            $data['precio_caja'] = null;
        }

        $this->validateDigemidCompliance($data);

        if ($request->hasFile('imagen')) {
            $data['imagen'] = $this->guardarImagenSubida($request);
        }

        $producto = DB::transaction(function () use ($data, $request) {
            return $this->crearConLoteInicial($data, [
                'codigo' => $request->filled('lote_inicial_codigo') ? $request->input('lote_inicial_codigo') : $request->input('lote_numero'),
                'vencimiento' => $request->filled('lote_inicial_vencimiento') ? $request->input('lote_inicial_vencimiento') : $request->input('fecha_vencimiento'),
                'costo' => $request->filled('lote_inicial_costo') ? $request->input('lote_inicial_costo') : $request->input('costo_unitario'),
            ], $request->user()?->id);
        });

        return response()->json($producto->load(['categoria:id,nombre', 'subcategoria:id,nombre', 'digemidCatalogo:id,codigo_digemid,nombre_producto,precio_maximo_regulado']), 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $producto = Producto::with(['categoria:id,nombre', 'subcategoria:id,nombre', 'digemidCatalogo:id,codigo_digemid,nombre_producto,precio_maximo_regulado'])->findOrFail($id);

        /* Costo de referencia para calcular la utilidad en la ficha: el del
           último lote que entró con costo. Un producto sin compras no tiene. */
        $producto->setAttribute('costo_referencia', \App\Models\Lote::query()
            ->where('producto_id', $producto->id)
            ->whereNotNull('costo_unitario')
            ->where('costo_unitario', '>', 0)
            ->orderByDesc('id')
            ->value('costo_unitario'));

        return response()->json($producto);
    }

    /**
     * Principios activos ya usados en el catálogo, para autocompletar.
     *
     * GET /api/productos-principios-activos?q=para
     */
    public function principiosActivos(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $nombres = Producto::query()
            ->whereNotNull('principio_activo')
            ->where('principio_activo', '<>', '')
            ->when($q !== '', fn ($c) => $c->where('principio_activo', 'ilike', '%'.$q.'%'))
            ->distinct()
            ->orderBy('principio_activo')
            ->limit(500)
            ->pluck('principio_activo');

        return response()->json(['data' => $nombres->values()]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $producto = Producto::findOrFail($id);

        $this->normalizarBooleanos($request);
        $request->validate([
            'nombre' => 'sometimes|required|string|max:255',
            'concentracion' => 'nullable|string|max:255',
            'adicional' => 'nullable|string|max:255',
            'laboratorio' => 'sometimes|required|string|max:255',
            'presentacion' => 'sometimes|required|string|max:255',
            'unidad_base' => 'nullable|in:unidad,blister,caja',
            'venta_fraccionada' => 'nullable|boolean',
            'unidades_por_blister' => 'nullable|integer|min:1',
            'blisters_por_caja' => 'nullable|integer|min:1',
            'tipo' => 'sometimes|required|string|max:255',
            'categoria_id' => 'nullable|integer|exists:categorias,id',
            'subcategoria_id' => 'nullable|integer|exists:subcategorias,id',
            'stock' => 'sometimes|required|integer|min:0',
            'stock_minimo' => 'nullable|integer|min:0',
            'stock_reposicion' => 'nullable|integer|min:0',
            'precio' => 'sometimes|required|numeric|min:0',
            'precio_blister' => 'nullable|numeric|min:0',
            'precio_caja' => 'nullable|numeric|min:0',
            'codigo_barras' => 'nullable|string|max:64|unique:productos,codigo_barras,' . $id,
            'codigo_digemid' => 'nullable|string|max:64',
            'principio_activo' => 'nullable|string|max:255',
            'indicaciones' => 'nullable|string|max:500',
            'requiere_receta' => 'nullable|boolean',
            'laboratorio_fabricante' => 'nullable|string|max:255',
            /* Afectación IGV (catálogo 07): 10 gravado, 20 exonerado, 30
               inafecto. El modelo mantiene afecto_igv en espejo. */
            'tipo_afectacion_igv' => 'nullable|in:10,20,30',
            'base_legal_exoneracion' => ['nullable', 'string', Rule::in(array_keys(Producto::BASES_LEGALES))],
            'afecto_igv' => 'prohibited',
            'imagen' => $this->reglasImagen(),
            'quitar_imagen' => 'nullable|boolean',
        ]);

        /* El stock de un producto con lotes es la suma de sus lotes: cambiarlo
           aquí lo descuadraba sin dejar movimiento. Se ajusta por
           POST /inventario/productos/{id}/ajustar. Reenviar el mismo valor
           (lo hace el formulario de edición) sigue permitido. */
        if ($request->has('stock') && (int) $request->input('stock') !== (int) $producto->stock
            && $producto->lotes()->exists()) {
            throw ValidationException::withMessages([
                'stock' => 'Este producto tiene lotes: ajusta su stock desde Inventario para que quede registrado por lote.',
            ]);
        }

        $data = $request->except(['imagen', 'quitar_imagen', '_method']);
        /* La columna no admite NULL: "sin concentración" se guarda vacío. */
        if (array_key_exists('concentracion', $data)) {
            $data['concentracion'] = trim((string) ($data['concentracion'] ?? ''));
        }
        $data = $this->sinNulosEnColumnasObligatorias($data);
        if (array_key_exists('venta_fraccionada', $data) && !$data['venta_fraccionada']) {
            $data['unidades_por_blister'] = null;
            $data['blisters_por_caja'] = null;
            $data['precio_blister'] = null;
            $data['precio_caja'] = null;
        }

        $this->validateDigemidCompliance($data, $producto);

        if ($request->hasFile('imagen')) {
            $this->eliminarImagenHuerfana($producto->imagen, $producto->id);
            $data['imagen'] = $this->guardarImagenSubida($request);
        } elseif ($request->boolean('quitar_imagen')) {
            $this->eliminarImagenHuerfana($producto->imagen, $producto->id);
            $data['imagen'] = 'images/default_image.png';
        }

        $producto->update($data);

        return response()->json($producto->load(['categoria:id,nombre', 'subcategoria:id,nombre', 'digemidCatalogo:id,codigo_digemid,nombre_producto,precio_maximo_regulado']));
    }

    /**
     * Baja de un producto del catálogo.
     *
     * POR QUÉ SE COMPRUEBA ANTES DE BORRAR
     *
     * `lotes.producto_id` es CASCADE: borrar el producto arrastra sus lotes. Y
     * desde que `movimientos_stock.lote_id` es RESTRICT, ese arrastre falla si
     * alguno de esos lotes tiene movimientos registrados.
     *
     * Eso es lo correcto —un producto que se ha vendido no puede desaparecer y
     * llevarse por delante su trazabilidad—, pero sin esta comprobación el
     * usuario recibiría un 500 con una violación de clave foránea, que no le
     * dice qué hacer. Aquí se le dice: cuántos movimientos y cuántas ventas lo
     * sostienen, y que lo que procede es desactivarlo, no borrarlo.
     */
    public function destroy(string $id)
    {
        $producto = Producto::findOrFail($id);

        $movimientos = \App\Models\MovimientoStock::where('producto_id', $producto->id)->count();
        $ventas      = \App\Models\PedidoDetalle::where('producto_id', $producto->id)->count();

        if ($movimientos > 0 || $ventas > 0) {
            return response()->json([
                'message' => 'Este producto tiene historial y no se puede eliminar.',
                'motivo'  => sprintf(
                    'Tiene %d movimiento(s) de stock y %d línea(s) de venta. Borrarlo destruiría la '
                    .'trazabilidad de los lotes vendidos, que es lo que permite saber a quién se le '
                    .'vendió un lote ante una alerta sanitaria.',
                    $movimientos,
                    $ventas
                ),
                'alternativa' => 'Desactívalo o déjalo sin stock en lugar de eliminarlo.',
                'movimientos' => $movimientos,
                'ventas'      => $ventas,
            ], 409);
        }

        $producto->delete();

        return response()->json(['message' => 'Producto eliminado.']);
    }

    /**
     * Store multiple products in bulk.
     */
    public function bulkStore(Request $request)
    {
        $request->validate([
            'productos' => 'required|array',
            'productos.*.nombre' => 'required|string|max:255',
            'productos.*.concentracion' => 'nullable|string|max:255',
            'productos.*.adicional' => 'nullable|string|max:255',
            'productos.*.laboratorio' => 'required|string|max:255',
            'productos.*.presentacion' => 'required|string|max:255',
            'productos.*.tipo' => 'required|string|max:255',
            'productos.*.codigo_digemid' => 'nullable|string|max:64',
            'productos.*.principio_activo' => 'nullable|string|max:255',
            'productos.*.requiere_receta' => 'nullable|boolean',
            'productos.*.laboratorio_fabricante' => 'nullable|string|max:255',
            'productos.*.stock' => 'required|integer|min:0',
            'productos.*.precio' => 'required|numeric|min:0',
            'productos.*.imagen' => 'nullable|string|max:255',
        ]);

        $productos = [];
        $errors = [];

        foreach ($request->productos as $index => $productoData) {
            try {
                $productoData['concentracion'] = trim((string) ($productoData['concentracion'] ?? ''));
                $this->validateDigemidCompliance($productoData);
                $producto = DB::transaction(fn () => $this->crearConLoteInicial($productoData, [], $request->user()?->id));
                $productos[] = $producto;
            } catch (\Exception $e) {
                $errors[] = [
                    'index' => $index,
                    'data' => $productoData,
                    'error' => $e->getMessage()
                ];
            }
        }

        return response()->json([
            'message' => 'Bulk upload completed',
            'created_count' => count($productos),
            'error_count' => count($errors),
            'productos' => $productos,
            'errors' => $errors
        ], count($errors) > 0 ? 207 : 201); // 207 Multi-Status for partial success
    }

    private function validateDigemidCompliance(array &$data, ?Producto $existingProduct = null): void
    {
        $codigoDigemid = trim((string) ($data['codigo_digemid'] ?? $existingProduct?->codigo_digemid ?? ''));
        if ($codigoDigemid === '') {
            return;
        }

        $catalogo = DigemidCatalogo::where('codigo_digemid', $codigoDigemid)->where('activo', true)->first();
        if (!$catalogo) {
            throw ValidationException::withMessages([
                'codigo_digemid' => ['El codigo DIGEMID no existe o no esta activo en el catalogo local.'],
            ]);
        }

        $precio = array_key_exists('precio', $data) ? (float) $data['precio'] : (float) ($existingProduct?->precio ?? 0);
        $precioMaximo = $catalogo->precio_maximo_regulado !== null ? (float) $catalogo->precio_maximo_regulado : null;
        if ($precioMaximo !== null && $precio > $precioMaximo) {
            throw ValidationException::withMessages([
                'precio' => ["El precio excede el maximo regulado DIGEMID (S/ {$catalogo->precio_maximo_regulado})."],
            ]);
        }

        $data['codigo_digemid'] = $codigoDigemid;
        if (empty($data['principio_activo']) && !empty($catalogo->principio_activo)) {
            $data['principio_activo'] = $catalogo->principio_activo;
        }
        if (!array_key_exists('requiere_receta', $data)) {
            $data['requiere_receta'] = $catalogo->requiere_receta;
        }
        if (empty($data['laboratorio_fabricante']) && !empty($catalogo->laboratorio_fabricante)) {
            $data['laboratorio_fabricante'] = $catalogo->laboratorio_fabricante;
        }
    }

    /**
     * Reglas de validación compartidas entre alta y edición: formato seguro, ≤ 2 MB y ≤ 4000×4000 px.
     */
    /**
     * Crea el producto y, si trae stock, lo ingresa en su lote inicial con
     * InventarioService::ingresar(): así el stock siempre es la suma de sus
     * lotes y el ingreso queda en el historial de movimientos.
     *
     * @param  array<string, mixed>  $data
     * @param  array{codigo?: ?string, vencimiento?: ?string, costo?: mixed}  $lote
     */
    private function crearConLoteInicial(array $data, array $lote, ?int $usuarioId): Producto
    {
        $stock = (int) ($data['stock'] ?? 0);
        $data['stock'] = 0;
        $producto = Producto::create($data);

        if ($stock > 0) {
            $codigo = mb_strtoupper(trim((string) ($lote['codigo'] ?? ''))) ?: 'LOTE-INICIAL';
            app(InventarioService::class)->ingresar(
                producto: $producto,
                unidades: $stock,
                codigoLote: $codigo,
                fechaVencimiento: $lote['vencimiento'] ?? null ?: null,
                costoUnitario: isset($lote['costo']) && $lote['costo'] !== '' ? (float) $lote['costo'] : null,
                usuarioId: $usuarioId,
                tipoMovimiento: 'ajuste',
                motivo: 'Stock inicial al crear el producto',
                referenciaTipo: 'alta_producto',
                referenciaId: $producto->id,
            );
        }

        return $producto->fresh();
    }

    private function reglasImagen(): array
    {
        return [
            'nullable',
            File::image()
                ->types(['jpg', 'jpeg', 'png', 'webp'])
                ->max(2 * 1024)
                ->dimensions(Rule::dimensions()->maxWidth(4000)->maxHeight(4000)),
        ];
    }

    /**
     * Con bucket configurado devuelve la URL pública absoluta; sin él,
     * `storage/productos/...`. Ver AlmacenImagenesProductos.
     */
    /**
     * Un formulario con foto viaja como multipart/form-data, donde todo es
     * texto: "true", "false", "1", "0", "on" o "". La regla `boolean` de
     * Laravel rechaza "true"/"false" y `(bool) "false"` da true, así que se
     * traducen antes de validar. Un valor que no se reconoce se deja tal cual
     * para que la validación lo rechace con su 422.
     */
    private function normalizarBooleanos(Request $request): void
    {
        $verdaderos = ['1', 'true', 'on', 'yes', 'si', 'sí'];
        $falsos = ['0', 'false', 'off', 'no', ''];
        $normalizados = [];

        foreach (['venta_fraccionada', 'requiere_receta', 'quitar_imagen'] as $campo) {
            if (! $request->exists($campo)) {
                continue;
            }
            $valor = $request->input($campo);
            if ($valor === null || is_bool($valor)) {
                $normalizados[$campo] = (bool) $valor;

                continue;
            }
            $texto = mb_strtolower(trim((string) $valor));
            if (in_array($texto, $verdaderos, true)) {
                $normalizados[$campo] = true;
            } elseif (in_array($texto, $falsos, true)) {
                $normalizados[$campo] = false;
            }
        }

        if ($normalizados !== []) {
            $request->merge($normalizados);
        }
    }

    /**
     * Columnas NOT NULL con valor por defecto que el formulario puede mandar
     * vacías (null desde ConvertEmptyStringsToNull). No se escriben: al crear
     * toman el default de la tabla y al editar conservan el valor actual.
     */
    private function sinNulosEnColumnasObligatorias(array $data): array
    {
        foreach (['unidad_base', 'stock_minimo', 'stock_reposicion'] as $campo) {
            if (array_key_exists($campo, $data) && $data[$campo] === null) {
                unset($data[$campo]);
            }
        }

        return $data;
    }

    private function guardarImagenSubida(Request $request): string
    {
        return app(AlmacenImagenesProductos::class)->guardar($request->file('imagen'));
    }

    /**
     * Borra la foto anterior solo si es una subida propia que ningún otro
     * producto usa; nunca las WebP versionadas del catálogo ni URLs ajenas.
     */
    private function eliminarImagenHuerfana(?string $rutaActual, int $productoId): void
    {
        app(AlmacenImagenesProductos::class)->eliminarSiHuerfana($rutaActual, $productoId);
    }
}
