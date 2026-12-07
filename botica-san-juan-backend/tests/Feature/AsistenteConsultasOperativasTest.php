<?php

namespace Tests\Feature;

use App\Ai\Agents\AsistenteBotica;
use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\Pedido;
use App\Models\Producto;
use App\Services\Asistente\ConsultasOperativas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Preguntas operativas que el asistente responde con datos en vivo y sin LLM.
 *
 * Se prueban SIN claves de proveedor: si la respuesta llega igual, es que se
 * resolvió en local. Cada intención debe traer bloques y el aviso de que el
 * asistente no reemplaza al químico farmacéutico.
 */
class AsistenteConsultasOperativasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai.providers.gemini.key', null);
        config()->set('ai.providers.groq.key', null);
        config()->set('ai.providers.openrouter.key', null);
    }

    private function producto(string $nombre, int $stock, int $minimo = 5, ?string $vence = null): Producto
    {
        $producto = Producto::create([
            'nombre' => $nombre,
            'concentracion' => '500 mg',
            'presentacion' => 'Tableta',
            'laboratorio' => 'Lab',
            'tipo' => 'Generico',
            'stock' => $stock,
            'stock_minimo' => $minimo,
            'precio' => 4,
            'afecto_igv' => true,
            'tipo_afectacion_igv' => 'gravado',
        ]);

        if ($stock > 0) {
            Lote::create([
                'producto_id' => $producto->id,
                'codigo_lote' => 'L-'.$producto->id,
                'fecha_vencimiento' => $vence ?? now()->addYear()->toDateString(),
                'cantidad_inicial' => $stock,
                'cantidad_actual' => $stock,
                'estado' => 'activo',
            ]);
        }

        return $producto;
    }

    private function preguntar(string $mensaje)
    {
        return $this->postJson('/api/asistente/mensajes', ['mensaje' => $mensaje]);
    }

    private function assertRespuestaLocal($respuesta, string $tipoBloque): void
    {
        $respuesta->assertOk()
            ->assertJsonStructure(['respuesta', 'bloques', 'sugerencias']);

        $this->assertStringContainsString('químico farmacéutico', $respuesta->json('respuesta'));
        $this->assertContains($tipoBloque, collect($respuesta->json('bloques'))->pluck('tipo')->all());
        $this->assertIsArray($respuesta->json('sugerencias'));
    }

    public function test_estado_trae_chips_segun_el_rol(): void
    {
        Sanctum::actingAs($this->crearAdministrador());

        $chips = $this->getJson('/api/asistente/estado')
            ->assertOk()
            ->assertJsonPath('habilitado', false)
            ->assertJsonStructure(['habilitado', 'rol', 'chips' => [['etiqueta', 'consulta']]])
            ->json('chips');

        // Cada atajo del personal se resuelve en local.
        $consultas = app(ConsultasOperativas::class);
        foreach ($chips as $chip) {
            $this->assertNotNull($consultas->detectar($chip['consulta']), "El atajo «{$chip['etiqueta']}» no se reconoce.");
        }
    }

    public function test_envios_sunat_lista_pendientes_y_rechazados_con_serie_y_numero(): void
    {
        $admin = $this->crearAdministrador();
        Sanctum::actingAs($admin);

        foreach ([[1, 'rechazada'], [2, 'pendiente'], [3, 'aceptada']] as [$numero, $estado]) {
            $pedido = Pedido::create(['total' => 10, 'estado' => 'completado', 'fecha' => now()]);
            ComprobanteElectronico::create([
                'pedido_id' => $pedido->id,
                'tipo_comprobante' => 'boleta',
                'serie' => 'B001',
                'numero' => $numero,
                'cliente_nombre' => 'Cliente',
                'total' => 10,
                'estado_sunat' => $estado,
                'codigo_respuesta_sunat' => $estado === 'rechazada' ? '2017' : null,
                'mensaje_sunat' => $estado === 'rechazada' ? 'El número de RUC no existe' : null,
                'fecha_emision' => now(),
            ]);
        }

        $respuesta = $this->preguntar('¿Cómo están los envíos a SUNAT?');

        $this->assertRespuestaLocal($respuesta, 'tabla');
        $this->assertStringContainsString('1 comprobante(s) rechazado(s) y 1 pendiente(s)', $respuesta->json('respuesta'));

        $tabla = collect($respuesta->json('bloques'))->firstWhere('tipo', 'tabla');
        $comprobantes = collect($tabla['filas'])->pluck(0)->all();
        $this->assertSame(['B001-00000001', 'B001-00000002'], $comprobantes);
        $this->assertContains('/admin/billing/sunat', collect($respuesta->json('bloques'))->firstWhere('tipo', 'enlaces')['items'][0]);
    }

    public function test_productos_agotados_o_bajo_stock_minimo(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $this->producto('Agotadol', 0, 5);
        $this->producto('Bajitol', 3, 5);
        $this->producto('Sobradol', 50, 5);

        $respuesta = $this->preguntar('¿Qué productos están agotados o bajo stock mínimo?');

        $this->assertRespuestaLocal($respuesta, 'tabla');
        $filas = collect($respuesta->json('bloques'))->firstWhere('tipo', 'tabla')['filas'];
        $nombres = collect($filas)->pluck(0)->implode(' | ');
        $this->assertStringContainsString('Agotadol', $nombres);
        $this->assertStringContainsString('Bajitol', $nombres);
        $this->assertStringNotContainsString('Sobradol', $nombres);
    }

    public function test_lotes_vencidos_y_por_vencer_segun_la_ventana_pedida(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $this->producto('Vencidol', 10, 1, now()->subDays(3)->toDateString());
        $this->producto('Prontol', 10, 1, now()->addDays(10)->toDateString());
        $this->producto('Mediol', 10, 1, now()->addDays(45)->toDateString());

        $a15 = $this->preguntar('¿Qué lotes vencen en 15 días?');
        $this->assertRespuestaLocal($a15, 'lista');
        $nombres15 = collect(collect($a15->json('bloques'))->firstWhere('tipo', 'tabla')['filas'])->pluck(0)->implode(' | ');
        $this->assertStringContainsString('Vencidol', $nombres15);
        $this->assertStringContainsString('Prontol', $nombres15);
        $this->assertStringNotContainsString('Mediol', $nombres15);

        $a60 = $this->preguntar('lotes por vencer a 60 dias');
        $nombres60 = collect(collect($a60->json('bloques'))->firstWhere('tipo', 'tabla')['filas'])->pluck(0)->implode(' | ');
        $this->assertStringContainsString('Mediol', $nombres60);

        $lista = collect($a60->json('bloques'))->firstWhere('tipo', 'lista')['items'];
        $this->assertContains('Vencidos con existencias: 1', $lista);
        $this->assertContains('Vencen en 15 días o menos: 1', $lista);
        $this->assertContains('Vencen en 60 días o menos: 2', $lista);
    }

    public function test_ventas_del_dia_y_del_turno_por_medio_de_pago(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $producto = $this->producto('Ventol', 20, 1);

        $this->postJson('/api/caja/abrir', ['monto_inicial' => 50])->assertCreated();
        $this->postJson('/api/pos/ventas', [
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 2]],
            'pagos' => [['medio' => 'efectivo', 'monto' => 8, 'monto_recibido' => 10]],
        ])->assertCreated();
        $this->postJson('/api/pos/ventas', [
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape', 'monto' => 4]],
        ])->assertCreated();

        $respuesta = $this->preguntar('Resumen de ventas de hoy por medio de pago');

        $this->assertRespuestaLocal($respuesta, 'tabla');
        $tablas = collect($respuesta->json('bloques'))->where('tipo', 'tabla')->values();
        $this->assertCount(2, $tablas, 'Una tabla del día y otra del turno abierto.');

        $delDia = collect($tablas[0]['filas'])->keyBy(0);
        $this->assertSame(['Efectivo', 'Yape', 'Plin', 'Tarjeta'], collect($tablas[0]['filas'])->pluck(0)->all());
        $this->assertSame('S/ 8.00', $delDia['Efectivo'][2]);
        $this->assertSame('S/ 4.00', $delDia['Yape'][2]);

        $this->assertStringContainsString('esperado en la gaveta es S/ 58.00', $respuesta->json('respuesta'));
    }

    public function test_top_productos_vendidos(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $mucho = $this->producto('Muchol', 50, 1);
        $poco = $this->producto('Pocol', 50, 1);

        foreach ([[$mucho, 5], [$poco, 1]] as [$p, $cantidad]) {
            $this->postJson('/api/pos/ventas', [
                'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => $cantidad]],
                'pagos' => [['medio' => 'tarjeta', 'monto' => 4 * $cantidad]],
            ])->assertCreated();
        }

        foreach (['Top productos más vendidos hoy', 'Top productos más vendidos en 7 días'] as $pregunta) {
            $respuesta = $this->preguntar($pregunta);
            $this->assertRespuestaLocal($respuesta, 'tabla');
            $filas = collect($respuesta->json('bloques'))->firstWhere('tipo', 'tabla')['filas'];
            $this->assertStringContainsString('Muchol', $filas[0][1]);
            $this->assertSame('5', $filas[0][2]);
        }
    }

    public function test_guias_paso_a_paso(): void
    {
        Sanctum::actingAs($this->crearAdministrador());

        foreach ([
            '¿Cómo hago el cierre de caja?' => 'Cierre de caja',
            '¿Cómo edito el monto inicial?' => 'monto inicial',
            '¿Cómo escaneo un código con la cámara?' => 'cámara',
        ] as $pregunta => $titulo) {
            $respuesta = $this->preguntar($pregunta);
            $this->assertRespuestaLocal($respuesta, 'lista');
            $this->assertStringContainsStringIgnoringCase(
                $titulo,
                collect($respuesta->json('bloques'))->firstWhere('tipo', 'lista')['titulo']
            );
            $this->assertSame('enlaces', collect($respuesta->json('bloques'))->last()['tipo']);
        }
    }

    public function test_un_cliente_no_recibe_datos_operativos(): void
    {
        Sanctum::actingAs($this->crearCliente());

        // Sin LLM configurado sigue el camino de siempre: 503 controlado.
        $this->preguntar('Resumen de ventas de hoy por medio de pago')->assertStatus(503);

        config()->set('ai.providers.gemini.key', 'clave-de-prueba');
        AsistenteBotica::fake(['Esa información es solo para el personal de la botica.']);

        $this->preguntar('¿Cómo están los envíos a SUNAT?')
            ->assertOk()
            ->assertJsonPath('respuesta', 'Esa información es solo para el personal de la botica.')
            ->assertJsonMissingPath('bloques');
    }

    public function test_mensaje_libre_sigue_yendo_al_agente(): void
    {
        config()->set('ai.providers.gemini.key', 'clave-de-prueba');
        AsistenteBotica::fake(['Sí, tenemos amoxicilina.']);
        Sanctum::actingAs($this->crearAdministrador());

        $this->preguntar('¿Hay amoxicilina?')
            ->assertOk()
            ->assertExactJson(['respuesta' => 'Sí, tenemos amoxicilina.']);
    }

    public function test_la_condicion_de_venta_de_un_medicamento_no_es_un_resumen_de_ventas(): void
    {
        $consultas = app(ConsultasOperativas::class);

        $this->assertNull($consultas->detectar('¿El ibuprofeno es de venta libre?'));
        $this->assertNull($consultas->detectar('¿La amoxicilina es de venta bajo receta?'));
        $this->assertSame('ventas', $consultas->detectar('Resumen de ventas de hoy por medio de pago'));
    }
}
