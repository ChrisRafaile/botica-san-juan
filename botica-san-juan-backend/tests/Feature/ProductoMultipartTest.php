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
}
