<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * El panel guarda los productos con foto como multipart/form-data, donde los
 * booleanos llegan como texto. Antes "true"/"false" daban 422 y "false" se
 * guardaba como verdadero.
 */
class ProductoMultipartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disco_imagenes_productos' => 'public']);
        Storage::fake('public');
    }

    private ?string $token = null;

    private function token(): string
    {
        return $this->token ??= $this->crearAdministrador()->createToken('prueba')->plainTextToken;
    }

    private function producto(array $extra = []): Producto
    {
        return Producto::create(array_merge([
            'nombre' => 'Paracetamol 500 mg',
            'concentracion' => '500 mg',
            'laboratorio' => 'Medifarma',
            'presentacion' => 'Caja x 100 tabletas',
            'tipo' => 'Medicamento',
            'stock' => 120,
            'precio' => 0.50,
            'requiere_receta' => true,
            'venta_fraccionada' => true,
            'unidades_por_blister' => 10,
        ], $extra));
    }

    private function actualizar(Producto $producto, array $campos)
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->withHeader('Accept', 'application/json')
            ->post("/api/productos/{$producto->id}", array_merge(['_method' => 'PUT'], $campos));
    }

    public function test_acepta_true_y_false_como_texto_con_una_foto_adjunta(): void
    {
        $producto = $this->producto();

        $this->actualizar($producto, [
            'nombre' => 'Paracetamol 500 mg tabletas',
            'requiere_receta' => 'false',
            'venta_fraccionada' => 'false',
            'imagen' => UploadedFile::fake()->image('caja.jpg', 400, 400),
        ])->assertOk();

        $producto->refresh();
        $this->assertSame('Paracetamol 500 mg tabletas', $producto->nombre);
        $this->assertFalse((bool) $producto->requiere_receta);
        /* "false" ya no se lee como verdadero: los precios fraccionados se limpian. */
        $this->assertFalse((bool) $producto->venta_fraccionada);
        $this->assertNull($producto->unidades_por_blister);
        $this->assertStringStartsWith('storage/productos/', $producto->imagen);
    }

    public function test_acepta_uno_cero_on_y_vacio(): void
    {
        $producto = $this->producto(['requiere_receta' => false, 'venta_fraccionada' => false, 'unidades_por_blister' => null]);

        $this->actualizar($producto, ['requiere_receta' => 'on', 'venta_fraccionada' => '1', 'unidades_por_blister' => '10'])->assertOk();
        $producto->refresh();
        $this->assertTrue((bool) $producto->requiere_receta);
        $this->assertTrue((bool) $producto->venta_fraccionada);

        $this->actualizar($producto, ['requiere_receta' => '', 'venta_fraccionada' => '0'])->assertOk();
        $producto->refresh();
        $this->assertFalse((bool) $producto->requiere_receta);
        $this->assertFalse((bool) $producto->venta_fraccionada);
    }

    public function test_un_valor_que_no_es_booleano_sigue_dando_422(): void
    {
        $this->actualizar($this->producto(), ['requiere_receta' => 'quizas'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('requiere_receta');
    }

    public function test_crear_con_formdata_tambien_normaliza(): void
    {
        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->withHeader('Accept', 'application/json')
            ->post('/api/productos', [
                'nombre' => 'Ibuprofeno 400 mg',
                'concentracion' => '400 mg',
                'laboratorio' => 'Portugal',
                'presentacion' => 'Caja x 100 tabletas',
                'tipo' => 'Medicamento',
                'stock' => '10',
                'precio' => '0.30',
                'requiere_receta' => 'false',
                'venta_fraccionada' => 'false',
                'imagen' => UploadedFile::fake()->image('ibu.jpg', 400, 400),
            ])->assertCreated();

        $creado = Producto::where('nombre', 'Ibuprofeno 400 mg')->firstOrFail();
        $this->assertFalse((bool) $creado->requiere_receta);
        $this->assertFalse((bool) $creado->venta_fraccionada);
    }

    /**
     * Regresión del 9-dic-2026 (producto 4555, Bonagermin): con venta por
     * fracción marcada y «Precio por blister» y «Precio por caja» vacíos, el
     * modal manda esos campos como texto vacío. La pila global no convierte
     * "" en null, `nullable|numeric` deja pasar "" y el cast decimal:2
     * reventaba con un 500 («Unable to cast value to a decimal»).
     */
    public function test_editar_con_fraccion_y_precios_de_blister_y_caja_vacios(): void
    {
        $producto = $this->producto([
            'nombre' => 'Bonagermin 2000MILLONES X10 AMP.BEBIBLE',
            'concentracion' => '',
            'precio' => 3.00,
            'unidades_por_blister' => 1,
            'blisters_por_caja' => 10,
        ]);

        /* El mismo formulario que mandó el POS: sin categoría (no se envía),
           concentración vacía y los dos precios fraccionados vacíos. */
        $this->actualizar($producto, [
            'nombre' => 'Bonagermin 2000 millones x10 amp. bebible',
            'concentracion' => '',
            'adicional' => '',
            'laboratorio' => 'Medifarma',
            'presentacion' => 'Caja x 100 tabletas',
            'tipo' => 'MEDICAMENTO',
            'codigo_digemid' => '',
            'codigo_barras' => '',
            'principio_activo' => '',
            'indicaciones' => '',
            'requiere_receta' => '0',
            'laboratorio_fabricante' => '',
            'tipo_afectacion_igv' => '10',
            'base_legal_exoneracion' => '',
            'unidad_base' => 'unidad',
            'venta_fraccionada' => '1',
            'unidades_por_blister' => '1',
            'blisters_por_caja' => '10',
            'precio_blister' => '',
            'precio_caja' => '',
            'stock' => '120',
            'precio' => '3.00',
        ])->assertOk();

        $producto->refresh();
        $this->assertSame('Bonagermin 2000 millones x10 amp. bebible', $producto->nombre);
        $this->assertSame('3.00', $producto->precio);
        $this->assertNull($producto->precio_blister);
        $this->assertNull($producto->precio_caja);
        $this->assertSame(1, $producto->unidades_por_blister);
        $this->assertSame(10, $producto->blisters_por_caja);
    }

    public function test_crear_con_fraccion_y_precios_de_blister_y_caja_vacios(): void
    {
        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->withHeader('Accept', 'application/json')
            ->post('/api/productos', [
                'nombre' => 'Bonagermin 2000 millones x10',
                'concentracion' => '',
                'laboratorio' => 'Sanofi',
                'presentacion' => 'Caja x 10 ampollas',
                'tipo' => 'MEDICAMENTO',
                'stock' => '0',
                'precio' => '3.00',
                'venta_fraccionada' => '1',
                'unidades_por_blister' => '1',
                'blisters_por_caja' => '10',
                'precio_blister' => '',
                'precio_caja' => '',
            ])->assertCreated();

        $creado = Producto::where('nombre', 'Bonagermin 2000 millones x10')->firstOrFail();
        $this->assertNull($creado->precio_blister);
        $this->assertNull($creado->precio_caja);
    }

    public function test_un_precio_de_blister_que_no_es_numero_sigue_dando_422(): void
    {
        $this->actualizar($this->producto(), ['venta_fraccionada' => '1', 'precio_blister' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('precio_blister');
    }

    public function test_unidad_base_y_afectacion_vacias_conservan_valores_validos(): void
    {
        $producto = $this->producto(['unidad_base' => 'blister', 'stock_minimo' => 5, 'stock_reposicion' => 12]);

        $this->actualizar($producto, [
            'nombre' => '  Paracetamol 500 mg  ',
            'unidad_base' => '',
            'tipo_afectacion_igv' => '',
            'stock_minimo' => '',
            'stock_reposicion' => '',
        ])->assertOk();

        $producto->refresh();
        /* TrimStrings recorta; ConvertEmptyStringsToNull vuelve null lo vacío. */
        $this->assertSame('Paracetamol 500 mg', $producto->nombre);
        $this->assertSame('blister', $producto->unidad_base);
        $this->assertSame('10', $producto->tipo_afectacion_igv);
        $this->assertSame(5, $producto->stock_minimo);
        $this->assertSame(12, $producto->stock_reposicion);
    }
}
