<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Lote;
use App\Models\Producto;
use App\Services\AlertaVencimientoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reporte de inventario por producto: clasificación de estados cruzando stock
 * con lotes, búsqueda, paginación real, conteos para los chips y CSV.
 */
class ReporteInventarioTest extends TestCase
{
    use RefreshDatabase;

    private int $secuenciaLote = 0;

    private function producto(string $nombre, int $stock, array $extra = []): Producto
    {
        return Producto::create(array_merge([
            'nombre'        => $nombre,
            'concentracion' => '500 mg',
            'laboratorio'   => 'Lab',
            'presentacion'  => 'Caja',
            'tipo'          => 'medicamento',
            'precio'        => 10,
            'stock'         => $stock,
        ], $extra));
    }

    private function lote(Producto $producto, ?int $diasParaVencer, int $cantidad, array $extra = []): Lote
    {
        return Lote::create(array_merge([
            'producto_id'       => $producto->id,
            'codigo_lote'       => 'L-'.(++$this->secuenciaLote),
            'fecha_vencimiento' => $diasParaVencer === null ? null : now()->startOfDay()->addDays($diasParaVencer),
            'cantidad_inicial'  => $cantidad,
            'cantidad_actual'   => $cantidad,
            'costo_unitario'    => 2.5,
            'estado'            => 'activo',
        ], $extra));
    }

    /**
     * Un producto por estado, más casos de borde que no deben cambiarlo.
     *
     * @return array<string, Producto>
     */
    private function escenario(): array
    {
        $vigente = $this->producto('Paracetamol', 30);
        $this->lote($vigente, AlertaVencimientoService::DIAS_POR_VENCER + 1, 20);
        $this->lote($vigente, null, 10); // sin fecha: cuenta como vigente

        $porVencer = $this->producto('Ibuprofeno', 15);
        $this->lote($porVencer, AlertaVencimientoService::DIAS_POR_VENCER, 5); // límite inclusive
        $this->lote($porVencer, 200, 10);

        // Vencido gana a por vencer: es la peor situación del producto.
        $vencido = $this->producto('Amoxicilina', 12);
        $this->lote($vencido, -1, 4);
        $this->lote($vencido, 10, 8);

        // Un lote vencido ya dado de baja (cantidad 0, agotado) no cuenta.
        $agotado = $this->producto('Loratadina', 0);
        $this->lote($agotado, -30, 0, ['cantidad_inicial' => 6, 'estado' => 'agotado']);

        // Un lote retirado con unidades tampoco cuenta: ya salió del anaquel.
        $retirado = $this->producto('Omeprazol', 40);
        $this->lote($retirado, -5, 3, ['estado' => 'retirado']);
        $this->lote($retirado, 365, 40);

        return compact('vigente', 'porVencer', 'vencido', 'agotado', 'retirado');
    }

    private function comoAdministrador(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
    }

    public function test_clasifica_cada_producto_en_un_solo_estado(): void
    {
        $this->comoAdministrador();
        $p = $this->escenario();

        $respuesta = $this->getJson('/api/reportes/inventario?per_page=100')->assertOk();

        $estados = collect($respuesta->json('data'))->pluck('estado', 'id');

        $this->assertSame('vigente', $estados[$p['vigente']->id]);
        $this->assertSame('por_vencer', $estados[$p['porVencer']->id]);
        $this->assertSame('vencido', $estados[$p['vencido']->id]);
        $this->assertSame('agotado', $estados[$p['agotado']->id]);
        $this->assertSame('vigente', $estados[$p['retirado']->id]);

        $respuesta->assertJsonPath('umbral_dias_por_vencer', AlertaVencimientoService::DIAS_POR_VENCER)
            ->assertJsonPath('conteos', [
                'todos' => 5, 'vigente' => 2, 'por_vencer' => 1, 'vencido' => 1, 'agotado' => 1,
            ]);

        // El orden pone primero lo que exige actuar.
        $this->assertSame(
            ['vencido', 'por_vencer', 'agotado', 'vigente', 'vigente'],
            collect($respuesta->json('data'))->pluck('estado')->all()
        );
    }

    public function test_cada_fila_trae_cantidades_vencimiento_y_valor(): void
    {
        $this->comoAdministrador();
        $categoria = Categoria::create(['nombre' => 'Antibióticos', 'slug' => 'antibioticos']);
        $producto = $this->producto('Amoxicilina', 12, [
            'categoria_id'  => $categoria->id,
            'codigo_barras' => '7750001112223',
            'stock_minimo'  => 8,
        ]);
        $this->lote($producto, -1, 4);
        $this->lote($producto, 10, 8);
        $this->lote($producto, 150, 3, ['costo_unitario' => 1]);

        $fila = $this->getJson('/api/reportes/inventario')->assertOk()->json('data.0');

        $this->assertSame($producto->id, $fila['id']);
        $this->assertSame('Antibióticos', $fila['categoria']);
        $this->assertSame('7750001112223', $fila['codigo_barras']);
        $this->assertSame(12, $fila['stock']);
        $this->assertSame(8, $fila['stock_minimo']);
        $this->assertSame('vencido', $fila['estado']);
        $this->assertSame(4, $fila['cantidad_vencida']);
        $this->assertSame(8, $fila['cantidad_por_vencer']);
        // El próximo vencimiento ignora el lote ya vencido.
        $this->assertSame(now()->startOfDay()->addDays(10)->toDateString(), $fila['proximo_vencimiento']);
        // 4*2.5 + 8*2.5 + 3*1 = 33
        $this->assertEquals(33.0, $fila['valor_costo']);
    }

    public function test_lote_marcado_vencido_cuenta_como_vencido_aunque_su_fecha_no_haya_pasado(): void
    {
        $this->comoAdministrador();
        $producto = $this->producto('Jarabe', 5);
        $this->lote($producto, 400, 5, ['estado' => 'vencido']);

        $this->getJson('/api/reportes/inventario')
            ->assertOk()
            ->assertJsonPath('data.0.estado', 'vencido')
            ->assertJsonPath('data.0.cantidad_vencida', 5);
    }

    public function test_producto_sin_lotes_con_stock_heredado_es_vigente(): void
    {
        $this->comoAdministrador();
        $this->producto('Alcohol', 10);

        $this->getJson('/api/reportes/inventario')
            ->assertOk()
            ->assertJsonPath('data.0.estado', 'vigente')
            ->assertJsonPath('data.0.proximo_vencimiento', null);
    }

    public function test_filtra_por_estado_y_los_conteos_no_dependen_del_filtro(): void
    {
        $this->comoAdministrador();
        $p = $this->escenario();

        $respuesta = $this->getJson('/api/reportes/inventario?estado=por_vencer')->assertOk();

        $this->assertSame([$p['porVencer']->id], collect($respuesta->json('data'))->pluck('id')->all());
        $respuesta->assertJsonPath('total', 1)
            ->assertJsonPath('filtros.estado', 'por_vencer')
            ->assertJsonPath('conteos.todos', 5)
            ->assertJsonPath('conteos.vigente', 2);
    }

    public function test_busca_sin_distinguir_mayusculas_ni_tildes_y_por_codigo(): void
    {
        $this->comoAdministrador();
        $this->producto('Ácido Fólico', 10, ['codigo_barras' => '7751234000011']);
        $this->producto('Paracetamol', 10, ['codigo_digemid' => 'DIG-998877']);
        $this->producto('Ibuprofeno', 0);

        $porNombre = $this->getJson('/api/reportes/inventario?q=acido folico')->assertOk();
        $this->assertSame(['Ácido Fólico'], collect($porNombre->json('data'))->pluck('nombre')->all());
        $porNombre->assertJsonPath('conteos.todos', 1);

        $porBarras = $this->getJson('/api/reportes/inventario?q=7751234')->assertOk();
        $this->assertSame(['Ácido Fólico'], collect($porBarras->json('data'))->pluck('nombre')->all());

        $porDigemid = $this->getJson('/api/reportes/inventario?q=dig-9988')->assertOk();
        $this->assertSame(['Paracetamol'], collect($porDigemid->json('data'))->pluck('nombre')->all());

        // Los conteos siguen a la búsqueda: sin coincidencias, todo en cero.
        $this->getJson('/api/reportes/inventario?q=inexistente')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('conteos', ['todos' => 0, 'vigente' => 0, 'por_vencer' => 0, 'vencido' => 0, 'agotado' => 0]);
    }

    public function test_pagina_en_el_servidor(): void
    {
        $this->comoAdministrador();
        foreach (range(1, 7) as $i) {
            $this->producto(sprintf('Producto %02d', $i), 10);
        }

        $respuesta = $this->getJson('/api/reportes/inventario?per_page=3&page=3')->assertOk();

        $respuesta->assertJsonPath('total', 7)
            ->assertJsonPath('last_page', 3)
            ->assertJsonPath('current_page', 3)
            ->assertJsonPath('per_page', 3)
            ->assertJsonPath('from', 7)
            ->assertJsonPath('to', 7)
            ->assertJsonPath('conteos.todos', 7);
        $this->assertSame(['Producto 07'], collect($respuesta->json('data'))->pluck('nombre')->all());
    }

    public function test_valida_filtros(): void
    {
        $this->comoAdministrador();

        $this->getJson('/api/reportes/inventario?estado=otro')->assertUnprocessable();
        $this->getJson('/api/reportes/inventario?per_page=500')->assertUnprocessable();
        $this->getJson('/api/reportes/inventario/exportar?estado=otro')->assertUnprocessable();
    }

    public function test_exporta_csv_completo_respetando_filtros(): void
    {
        $this->comoAdministrador();
        $p = $this->escenario();
        // Más filas que una página, para comprobar que no se corta.
        foreach (range(1, 30) as $i) {
            $this->producto(sprintf('Vigente %02d', $i), 5);
        }
        $this->producto('=HYPERLINK("x")', 5);

        $respuesta = $this->get('/api/reportes/inventario/exportar?estado=vigente');
        $respuesta->assertOk();
        $this->assertStringStartsWith('text/csv', $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $respuesta->headers->get('Content-Disposition'));
        $this->assertStringContainsString('reporte-inventario-vigente-', $respuesta->headers->get('Content-Disposition'));

        $contenido = $respuesta->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}id;producto;", $contenido);

        $lineas = array_values(array_filter(explode("\r\n", $contenido)));
        // cabecera + 2 vigentes del escenario + 30 + el de la fórmula
        $this->assertCount(1 + 2 + 30 + 1, $lineas);
        $this->assertStringNotContainsString('Amoxicilina', $contenido);
        $this->assertStringNotContainsString('Loratadina', $contenido);
        // La fórmula llega neutralizada, nunca como fórmula ejecutable.
        $this->assertStringContainsString("'=HYPERLINK", $contenido);
        $this->assertDoesNotMatchRegularExpression('/;"?=HYPERLINK/', $contenido);

        $porBusqueda = $this->get('/api/reportes/inventario/exportar?q=amoxi')->streamedContent();
        $lineas = array_values(array_filter(explode("\r\n", $porBusqueda)));
        $this->assertCount(2, $lineas);
        $this->assertStringContainsString((string) $p['vencido']->id.';Amoxicilina;', $lineas[1]);
        $this->assertStringContainsString(';vencido;', $lineas[1]);
    }

    public function test_exige_autenticacion(): void
    {
        $this->getJson('/api/reportes/inventario')->assertUnauthorized();
        $this->getJson('/api/reportes/inventario/exportar')->assertUnauthorized();
    }

    public function test_rechaza_a_quien_no_es_administrador(): void
    {
        Sanctum::actingAs($this->crearCliente());

        $this->getJson('/api/reportes/inventario')->assertForbidden();
        $this->getJson('/api/reportes/inventario/exportar')->assertForbidden();
    }
}
