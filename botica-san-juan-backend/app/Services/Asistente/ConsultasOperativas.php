<?php

namespace App\Services\Asistente;

use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\Pedido;
use App\Models\PedidoPago;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\AlertaVencimientoService;
use App\Services\CajaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Preguntas operativas que el asistente responde SIN modelo de lenguaje.
 * ---------------------------------------------------------------------------
 * POR QUÉ LOCAL
 *
 * «¿Qué boletas rechazó SUNAT?» o «¿cuánto entró por Yape en el turno?» tienen
 * una única respuesta correcta y está en la base. Pasarlas por un LLM gratuito
 * es pagar latencia y arriesgar que redondee, invente o se quede sin cuota a
 * media mañana. Aquí se detecta la intención por palabras clave (sin tildes ni
 * mayúsculas), se consulta en vivo y se devuelve texto más bloques
 * estructurados (lista, tabla, enlaces) que el panel pinta tal cual.
 *
 * Solo lectura, y solo para el personal: un cliente nunca recibe cifras de
 * ventas, lotes ni comprobantes ajenos. Para él este resolutor devuelve null y
 * la conversación sigue como siempre, por el agente con herramientas públicas.
 *
 * Lo que no se reconoce también devuelve null: el mensaje libre sigue su
 * camino normal.
 */
class ConsultasOperativas
{
    public const AVISO = 'Soy un asistente de apoyo: no reemplazo al químico farmacéutico ni emito diagnósticos ni recetas.';

    private const ROLES_PERSONAL = ['administrador', 'farmaceutico'];

    private const LIMITE_FILAS = 20;

    public function __construct(
        private readonly CajaService $caja,
    ) {}

    public static function esPersonal(?Usuario $usuario): bool
    {
        return $usuario !== null && in_array($usuario->rol, self::ROLES_PERSONAL, true);
    }

    /** Minúsculas, sin tildes y sin signos: «¿Cuánto vendí?» → «cuanto vendi». */
    public static function normalizar(string $texto): string
    {
        $plano = Str::lower(Str::ascii($texto));
        $plano = (string) preg_replace('/[^a-z0-9]+/', ' ', $plano);

        return trim((string) preg_replace('/\s+/', ' ', $plano));
    }

    /**
     * Detecta la intención. El orden importa: «cómo cierro la caja» es una
     * guía y no un resumen de caja, y «más vendidos» no es «ventas del día».
     */
    public function detectar(string $mensaje): ?string
    {
        $n = self::normalizar($mensaje);

        $pideGuia = preg_match('/\b(como|pasos|guia|ayuda|instrucciones|tutorial|explicame)\b/', $n) === 1;

        if ($pideGuia && preg_match('/\b(cerr\w*|cierre)\b/', $n) && preg_match('/\b(caja|turno)\b/', $n)) {
            return 'guia_cierre';
        }
        if (preg_match('/\b(monto|fondo) (inicial|de apertura)\b/', $n)
            && ($pideGuia || preg_match('/\b(editar|edito|corregir|corrijo|cambiar|cambio|modificar)\b/', $n))) {
            return 'guia_monto_inicial';
        }
        if ($pideGuia && preg_match('/\b(escane\w*|camara|codigos? de barras?|lector)\b/', $n)) {
            return 'guia_escaner';
        }

        if (preg_match('/\bsunat\b/', $n)
            || (preg_match('/\b(comprobantes?|boletas?|facturas?)\b/', $n)
                && preg_match('/\b(rechaz\w*|pendientes?|envios?|enviad\w*|observad\w*)\b/', $n))) {
            return 'sunat';
        }

        if (preg_match('/\b(venc\w*|caduc\w*)\b/', $n)) {
            return 'vencimientos';
        }

        if (preg_match('/\b(agotad\w*|sin stock|stock (bajo|minimo|critico)|bajo (el )?stock|por reponer|reponer|quiebre)\b/', $n)) {
            return 'stock';
        }

        if (preg_match('/\b(mas vendid\w*|vendidos|top|mas se vend\w*|mejores ventas|mas salida|productos estrella)\b/', $n)) {
            return 'top';
        }

        /* «¿Es de venta libre?» o «venta bajo receta» preguntan por la
           condición de venta de un medicamento, no por las ventas del día:
           esas siguen al agente. */
        $n = trim((string) preg_replace('/\bventa (libre|bajo receta|con receta)\b/', ' ', $n));

        if (preg_match('/\b(ventas?|vendimos|vendi|vendio|vendido|turno|arqueo|cuadre|medios? de pago|recaudad\w*|caja)\b/', $n)) {
            return 'ventas';
        }

        return null;
    }

    /**
     * @return array{respuesta: string, bloques: array<int, array<string, mixed>>, sugerencias: array<int, string>}|null
     */
    public function resolver(Usuario $usuario, string $mensaje): ?array
    {
        if (! self::esPersonal($usuario)) {
            return null;
        }

        $intencion = $this->detectar($mensaje);

        $resultado = match ($intencion) {
            'guia_cierre' => $this->guiaCierre(),
            'guia_monto_inicial' => $this->guiaMontoInicial(),
            'guia_escaner' => $this->guiaEscaner(),
            'sunat' => $this->estadoSunat(),
            'vencimientos' => $this->vencimientos($this->diasPedidos($mensaje)),
            'stock' => $this->stockBajo(),
            'top' => $this->topVendidos($this->esSemanal($mensaje) ? 7 : 1),
            'ventas' => $this->ventas($usuario),
            default => null,
        };

        if ($resultado === null) {
            return null;
        }

        $resultado['respuesta'] = trim($resultado['respuesta'])."\n\n_".self::AVISO.'_';

        return $resultado;
    }

    /**
     * Atajos para el panel del asistente (GET /asistente/estado).
     *
     * @return array<int, array{etiqueta: string, consulta: string}>
     */
    public function chips(?Usuario $usuario): array
    {
        if (! self::esPersonal($usuario)) {
            return [
                ['etiqueta' => 'Buscar un medicamento', 'consulta' => '¿Tienen paracetamol 500 mg disponible?'],
                ['etiqueta' => 'Mis pedidos', 'consulta' => '¿Cómo veo el estado de mi pedido?'],
            ];
        }

        return [
            ['etiqueta' => 'Envíos SUNAT', 'consulta' => '¿Cómo están los envíos a SUNAT?'],
            ['etiqueta' => 'Stock bajo', 'consulta' => '¿Qué productos están agotados o bajo stock mínimo?'],
            ['etiqueta' => 'Por vencer', 'consulta' => '¿Qué lotes vencen en los próximos 30 días?'],
            ['etiqueta' => 'Ventas de hoy', 'consulta' => 'Resumen de ventas de hoy por medio de pago'],
            ['etiqueta' => 'Más vendidos', 'consulta' => 'Top productos más vendidos en 7 días'],
            ['etiqueta' => 'Cerrar caja', 'consulta' => '¿Cómo hago el cierre de caja?'],
        ];
    }

    /* ------------------------------------------------------------------
     | Intenciones con datos en vivo
     */

    private function estadoSunat(): array
    {
        $conteo = ComprobanteElectronico::query()
            ->whereIn('estado_sunat', ['pendiente', 'rechazada'])
            ->selectRaw('estado_sunat, COUNT(*) AS total')
            ->groupBy('estado_sunat')
            ->pluck('total', 'estado_sunat');

        $pendientes = (int) ($conteo['pendiente'] ?? 0);
        $rechazados = (int) ($conteo['rechazada'] ?? 0);

        $filas = ComprobanteElectronico::query()
            ->whereIn('estado_sunat', ['pendiente', 'rechazada'])
            ->orderByRaw("CASE WHEN estado_sunat = 'rechazada' THEN 0 ELSE 1 END")
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->limit(self::LIMITE_FILAS)
            ->get()
            ->map(fn (ComprobanteElectronico $c) => [
                $c->serie.'-'.str_pad((string) $c->numero, 8, '0', STR_PAD_LEFT),
                $c->estado_sunat === 'rechazada' ? 'Rechazado' : 'Pendiente',
                $this->soles((float) $c->total),
                $c->fecha_emision ? $c->fecha_emision->format('d/m/Y H:i') : '—',
                $c->estado_sunat === 'rechazada'
                    ? trim(($c->codigo_respuesta_sunat ?? '').' '.mb_substr((string) $c->mensaje_sunat, 0, 80))
                    : 'Sin enviar o en espera',
            ])->all();

        if ($pendientes === 0 && $rechazados === 0) {
            return [
                'respuesta' => 'Todos los comprobantes están informados a SUNAT: no hay pendientes ni rechazados.',
                'bloques' => [['tipo' => 'enlaces', 'items' => [['texto' => 'Abrir facturación SUNAT', 'ruta' => '/admin/billing/sunat']]]],
                'sugerencias' => ['Resumen de ventas de hoy por medio de pago', '¿Qué productos están agotados o bajo stock mínimo?'],
            ];
        }

        return [
            'respuesta' => "Hay {$rechazados} comprobante(s) rechazado(s) y {$pendientes} pendiente(s) de envío a SUNAT."
                .($rechazados > 0 ? ' Los rechazados no tienen validez hasta corregirlos y reenviarlos.' : ''),
            'bloques' => [
                [
                    'tipo' => 'tabla',
                    'titulo' => 'Comprobantes por atender',
                    'columnas' => ['Comprobante', 'Estado', 'Total', 'Emitido', 'Detalle'],
                    'filas' => $filas,
                ],
                ['tipo' => 'enlaces', 'items' => [['texto' => 'Abrir facturación SUNAT', 'ruta' => '/admin/billing/sunat']]],
            ],
            'sugerencias' => ['Resumen de ventas de hoy por medio de pago', 'Top productos más vendidos hoy'],
        ];
    }

    private function stockBajo(): array
    {
        $consulta = Producto::query()->whereColumn('stock', '<=', 'stock_minimo');

        $total = (clone $consulta)->count();
        $agotados = (clone $consulta)->where('stock', '<=', 0)->count();

        $filas = $consulta
            ->orderBy('stock')
            ->orderBy('nombre')
            ->limit(self::LIMITE_FILAS)
            ->get(['id', 'nombre', 'concentracion', 'stock', 'stock_minimo'])
            ->map(fn (Producto $p) => [
                trim($p->nombre.' '.($p->concentracion ?? '')),
                (string) (int) $p->stock,
                (string) (int) $p->stock_minimo,
                (int) $p->stock <= 0 ? 'Agotado' : 'Bajo mínimo',
            ])->all();

        if ($total === 0) {
            return [
                'respuesta' => 'Ningún producto está agotado ni por debajo de su stock mínimo.',
                'bloques' => [['tipo' => 'enlaces', 'items' => [['texto' => 'Ver inventario', 'ruta' => '/admin/inventory/stock']]]],
                'sugerencias' => ['¿Qué lotes vencen en los próximos 30 días?'],
            ];
        }

        return [
            'respuesta' => "{$total} producto(s) están en o por debajo de su stock mínimo; {$agotados} de ellos agotado(s).",
            'bloques' => [
                [
                    'tipo' => 'tabla',
                    'titulo' => $total > self::LIMITE_FILAS ? 'Los '.self::LIMITE_FILAS.' más urgentes' : 'Productos por reponer',
                    'columnas' => ['Producto', 'Stock', 'Mínimo', 'Situación'],
                    'filas' => $filas,
                ],
                ['tipo' => 'enlaces', 'items' => [
                    ['texto' => 'Ver inventario', 'ruta' => '/admin/inventory/stock'],
                    ['texto' => 'Registrar compra', 'ruta' => '/admin/supply/purchases'],
                ]],
            ],
            'sugerencias' => ['¿Qué lotes vencen en los próximos 30 días?', 'Top productos más vendidos en 7 días'],
        ];
    }

    private function vencimientos(int $dias): array
    {
        $hoy = now()->startOfDay();

        $base = Lote::query()
            ->where('cantidad_actual', '>', 0)
            ->whereIn('estado', AlertaVencimientoService::ESTADOS_CON_EXISTENCIA)
            ->whereNotNull('fecha_vencimiento');

        $lotes60 = (clone $base)
            ->where('fecha_vencimiento', '<=', $hoy->copy()->addDays(max(60, $dias)))
            ->get(['id', 'fecha_vencimiento']);

        $contar = fn (int $limite) => $lotes60->filter(
            fn (Lote $l) => $l->fecha_vencimiento->gte($hoy) && $l->fecha_vencimiento->lte($hoy->copy()->addDays($limite))
        )->count();

        $vencidos = $lotes60->filter(fn (Lote $l) => $l->fecha_vencimiento->lt($hoy))->count();

        $filas = (clone $base)
            ->with('producto:id,nombre,concentracion')
            ->where('fecha_vencimiento', '<=', $hoy->copy()->addDays($dias))
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->limit(self::LIMITE_FILAS)
            ->get()
            ->map(function (Lote $l) use ($hoy) {
                $restan = (int) $hoy->diffInDays($l->fecha_vencimiento->copy()->startOfDay(), false);

                return [
                    trim(($l->producto?->nombre ?? 'Producto #'.$l->producto_id).' '.($l->producto?->concentracion ?? '')),
                    (string) $l->codigo_lote,
                    $l->fecha_vencimiento->format('d/m/Y'),
                    $restan < 0 ? 'Vencido' : (string) $restan,
                    (string) (int) $l->cantidad_actual,
                ];
            })->all();

        $enVentana = $vencidos + $contar($dias);

        return [
            'respuesta' => $enVentana === 0
                ? "No hay lotes vencidos ni que venzan en los próximos {$dias} días."
                : "Hay {$vencidos} lote(s) vencido(s) con existencias y ".$contar($dias)." que vencen en los próximos {$dias} días. Retira los vencidos del anaquel y prioriza la venta de los próximos (FEFO).",
            'bloques' => array_values(array_filter([
                [
                    'tipo' => 'lista',
                    'titulo' => 'Resumen de vencimientos',
                    'items' => [
                        "Vencidos con existencias: {$vencidos}",
                        'Vencen en 15 días o menos: '.$contar(15),
                        'Vencen en 30 días o menos: '.$contar(30),
                        'Vencen en 60 días o menos: '.$contar(60),
                    ],
                ],
                $filas === [] ? null : [
                    'tipo' => 'tabla',
                    'titulo' => "Lotes vencidos o que vencen en {$dias} días",
                    'columnas' => ['Producto', 'Lote', 'Vence', 'Días', 'Cantidad'],
                    'filas' => $filas,
                ],
                ['tipo' => 'enlaces', 'items' => [['texto' => 'Ver alertas de vencimiento', 'ruta' => '/admin/inventory/alerts']]],
            ])),
            'sugerencias' => array_values(array_filter([
                $dias !== 15 ? '¿Qué lotes vencen en 15 días?' : null,
                $dias !== 60 ? '¿Qué lotes vencen en 60 días?' : null,
                '¿Qué productos están agotados o bajo stock mínimo?',
            ])),
        ];
    }

    private function topVendidos(int $dias): array
    {
        $desde = now()->startOfDay()->subDays($dias - 1);
        $periodo = $dias === 1 ? 'hoy' : "los últimos {$dias} días";

        $filas = DB::table('pedido_detalles')
            ->join('pedidos', 'pedidos.id', '=', 'pedido_detalles.pedido_id')
            ->join('productos', 'productos.id', '=', 'pedido_detalles.producto_id')
            ->where('pedidos.estado', '!=', Pedido::ESTADO_ANULADO)
            ->where('pedidos.created_at', '>=', $desde)
            ->groupBy('productos.id', 'productos.nombre', 'productos.concentracion')
            ->selectRaw('
                productos.nombre,
                productos.concentracion,
                SUM(CASE WHEN pedido_detalles.cantidad_unidades > 0 THEN pedido_detalles.cantidad_unidades ELSE pedido_detalles.cantidad END) AS unidades,
                SUM(COALESCE(pedido_detalles.subtotal, pedido_detalles.cantidad * COALESCE(pedido_detalles.precio_unitario, pedido_detalles.precio, 0))) AS importe
            ')
            ->orderByDesc('unidades')
            ->orderByDesc('importe')
            ->limit(10)
            ->get();

        if ($filas->isEmpty()) {
            return [
                'respuesta' => "No hay ventas registradas {$periodo}.",
                'bloques' => [['tipo' => 'enlaces', 'items' => [['texto' => 'Ver reporte de ventas', 'ruta' => '/admin/reports/sales']]]],
                'sugerencias' => $dias === 1 ? ['Top productos más vendidos en 7 días'] : ['Resumen de ventas de hoy por medio de pago'],
            ];
        }

        return [
            'respuesta' => "Estos son los productos más vendidos {$periodo}.",
            'bloques' => [
                [
                    'tipo' => 'tabla',
                    'titulo' => 'Más vendidos '.$periodo,
                    'columnas' => ['#', 'Producto', 'Unidades', 'Importe'],
                    'filas' => $filas->values()->map(fn ($f, $i) => [
                        (string) ($i + 1),
                        trim($f->nombre.' '.($f->concentracion ?? '')),
                        (string) (int) $f->unidades,
                        $this->soles((float) $f->importe),
                    ])->all(),
                ],
                ['tipo' => 'enlaces', 'items' => [['texto' => 'Ver reporte de ventas', 'ruta' => '/admin/reports/sales']]],
            ],
            'sugerencias' => [
                $dias === 1 ? 'Top productos más vendidos en 7 días' : 'Top productos más vendidos hoy',
                'Resumen de ventas de hoy por medio de pago',
            ],
        ];
    }

    private function ventas(Usuario $usuario): array
    {
        $desde = now()->startOfDay();
        $hasta = now();

        $delDia = Pedido::query()
            ->where('estado', '!=', Pedido::ESTADO_ANULADO)
            ->whereBetween('created_at', [$desde, $hasta]);

        $resumen = (clone $delDia)->selectRaw('COUNT(*) AS cantidad, COALESCE(SUM(total), 0) AS total')->first();
        $mediosDia = $this->porMedio((clone $delDia)->pluck('id')->all(), $delDia);

        $bloques = [[
            'tipo' => 'tabla',
            'titulo' => 'Ventas de hoy por medio de pago',
            'columnas' => ['Medio', 'Ventas', 'Monto'],
            'filas' => array_map(fn (array $m) => [$m['etiqueta'], (string) $m['ventas'], $this->soles($m['monto'])], $mediosDia),
        ]];

        $texto = 'Hoy van '.(int) ($resumen->cantidad ?? 0).' venta(s) por '.$this->soles((float) ($resumen->total ?? 0)).'.';

        $sesion = $this->caja->sesionAbierta($usuario->id);

        if ($sesion !== null) {
            $turno = $this->caja->resumenCierre($sesion);
            $arqueo = $turno['arqueo'];

            $texto .= " En tu turno de caja abierto llevas {$turno['ventas']['cantidad']} venta(s) por "
                .$this->soles((float) $turno['ventas']['total']).'; el efectivo esperado en la gaveta es '
                .$this->soles((float) $arqueo['monto_esperado']).'.';

            $bloques[] = [
                'tipo' => 'tabla',
                'titulo' => "Turno de caja #{$sesion->id} por medio de pago",
                'columnas' => ['Medio', 'Ventas', 'Monto'],
                'filas' => array_map(fn (array $m) => [$m['etiqueta'], (string) $m['ventas'], $this->soles((float) $m['monto'])], $turno['medios']),
            ];
            $bloques[] = [
                'tipo' => 'lista',
                'titulo' => 'Arqueo del turno',
                'items' => [
                    'Monto inicial: '.$this->soles((float) $arqueo['monto_inicial']),
                    'Ventas en efectivo: '.$this->soles((float) $arqueo['ventas_efectivo']),
                    'Ingresos: '.$this->soles((float) $arqueo['ingresos']),
                    'Egresos: '.$this->soles((float) $arqueo['egresos']),
                    'Efectivo esperado: '.$this->soles((float) $arqueo['monto_esperado']),
                ],
            ];
        } else {
            $texto .= ' No tienes un turno de caja abierto.';
        }

        $bloques[] = ['tipo' => 'enlaces', 'items' => [
            ['texto' => 'Ir a caja', 'ruta' => '/admin/caja'],
            ['texto' => 'Ver reporte de ventas', 'ruta' => '/admin/reports/sales'],
        ]];

        return [
            'respuesta' => $texto,
            'bloques' => $bloques,
            'sugerencias' => ['Top productos más vendidos hoy', '¿Cómo hago el cierre de caja?', '¿Cómo están los envíos a SUNAT?'],
        ];
    }

    /**
     * Cobros por medio con los cuatro de siempre aunque estén en cero. Una
     * venta sin filas de pago (anterior al cobro desglosado) cuenta con el
     * medio que guardó el pedido, igual que en el ticket de cierre.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array{medio: string, etiqueta: string, ventas: int, monto: float}>
     */
    private function porMedio(array $ids, $consultaPedidos): array
    {
        $porMedio = PedidoPago::query()
            ->whereIn('pedido_id', $ids)
            ->selectRaw('medio, COUNT(DISTINCT pedido_id) AS ventas, COALESCE(SUM(monto), 0) AS monto')
            ->groupBy('medio')
            ->get()
            ->mapWithKeys(fn ($p) => [strtolower((string) $p->medio) => ['ventas' => (int) $p->ventas, 'monto' => (float) $p->monto]])
            ->all();

        $sinDesglose = (clone $consultaPedidos)->whereDoesntHave('pagos')
            ->selectRaw('medio_pago, COUNT(*) AS ventas, COALESCE(SUM(total), 0) AS monto')
            ->groupBy('medio_pago')
            ->get();

        foreach ($sinDesglose as $p) {
            $medio = strtolower(trim((string) $p->medio_pago)) ?: 'no_registrado';
            $porMedio[$medio] ??= ['ventas' => 0, 'monto' => 0.0];
            $porMedio[$medio]['ventas'] += (int) $p->ventas;
            $porMedio[$medio]['monto'] += (float) $p->monto;
        }

        $medios = [];
        foreach (CajaService::MEDIOS_CIERRE + array_fill_keys(array_keys($porMedio), null) as $medio => $etiqueta) {
            $medios[] = [
                'medio' => $medio,
                'etiqueta' => $etiqueta ?? ($medio === 'no_registrado' ? 'Sin registrar' : ucfirst($medio)),
                'ventas' => $porMedio[$medio]['ventas'] ?? 0,
                'monto' => round((float) ($porMedio[$medio]['monto'] ?? 0), 2),
            ];
        }

        return $medios;
    }

    /* ------------------------------------------------------------------
     | Guías paso a paso
     */

    private function guiaCierre(): array
    {
        return [
            'respuesta' => 'Así se cierra el turno de caja:',
            'bloques' => [
                ['tipo' => 'lista', 'titulo' => 'Cierre de caja paso a paso', 'items' => [
                    '1. Entra a Caja desde el menú del panel.',
                    '2. Revisa el arqueo: monto inicial, ventas en efectivo, ingresos y egresos dan el efectivo esperado.',
                    '3. Cuenta el efectivo de la gaveta (solo efectivo: Yape, Plin y tarjeta no entran a la gaveta).',
                    '4. Pulsa «Cerrar caja», escribe el monto contado y, si hay diferencia, una observación.',
                    '5. Imprime el ticket de cierre y guárdalo con el efectivo.',
                    '6. Si el cierre tiene faltante o sobrante, administración recibe un aviso.',
                ]],
                ['tipo' => 'enlaces', 'items' => [['texto' => 'Ir a caja', 'ruta' => '/admin/caja']]],
            ],
            'sugerencias' => ['Resumen de ventas de hoy por medio de pago', '¿Cómo edito el monto inicial?'],
        ];
    }

    private function guiaMontoInicial(): array
    {
        return [
            'respuesta' => 'Si abriste la caja con un monto inicial equivocado, puedes corregirlo mientras siga abierta:',
            'bloques' => [
                ['tipo' => 'lista', 'titulo' => 'Corregir el monto inicial', 'items' => [
                    '1. Entra a Caja con la sesión todavía abierta.',
                    '2. Elige la opción para editar el monto inicial.',
                    '3. Escribe el monto correcto y el motivo de la corrección (mínimo 5 caracteres).',
                    '4. Guarda: el efectivo esperado se recalcula al instante.',
                    '5. Solo un administrador puede hacerlo; queda en la bitácora con el valor anterior, el nuevo y el motivo.',
                    'Si la apertura fue un error y aún no hay ventas ni movimientos, también puedes anularla y abrir de nuevo.',
                ]],
                ['tipo' => 'enlaces', 'items' => [['texto' => 'Ir a caja', 'ruta' => '/admin/caja']]],
            ],
            'sugerencias' => ['¿Cómo hago el cierre de caja?'],
        ];
    }

    private function guiaEscaner(): array
    {
        return [
            'respuesta' => 'Puedes leer códigos de barras con la cámara del equipo o del celular:',
            'bloques' => [
                ['tipo' => 'lista', 'titulo' => 'Escanear con la cámara', 'items' => [
                    '1. En el punto de venta o en el formulario del producto, pulsa el botón de la cámara.',
                    '2. Acepta el permiso de cámara del navegador la primera vez.',
                    '3. Apunta al código de barras con buena luz, a unos 15 cm, y mantenlo quieto.',
                    '4. Al leerlo, el sistema busca el producto o completa el campo del código.',
                    '5. Si no lo lee, acerca o aleja el producto, o escribe el código a mano.',
                ]],
                ['tipo' => 'enlaces', 'items' => [
                    ['texto' => 'Punto de venta', 'ruta' => '/admin/pos'],
                    ['texto' => 'Productos', 'ruta' => '/admin/products'],
                ]],
            ],
            'sugerencias' => ['¿Qué productos están agotados o bajo stock mínimo?'],
        ];
    }

    /* ------------------------------------------------------------------
     | Utilidades
     */

    private function diasPedidos(string $mensaje): int
    {
        if (preg_match('/\b(15|30|60|90)\b/', self::normalizar($mensaje), $m)) {
            return (int) $m[1];
        }

        return 30;
    }

    private function esSemanal(string $mensaje): bool
    {
        return preg_match('/\b(7 dias|siete dias|semana\w*)\b/', self::normalizar($mensaje)) === 1;
    }

    private function soles(float $monto): string
    {
        return 'S/ '.number_format($monto, 2, '.', ',');
    }
}
