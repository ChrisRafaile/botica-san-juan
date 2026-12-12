<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * BOTICA-BACKEND-1 y 2 en Sentry: un id de 20 cifras pasaba `whereNumber`,
 * desbordaba el bigint de PostgreSQL (SQLSTATE 22003) y la API respondía 500.
 * Ahora la ruta no casa y la respuesta es un 404 limpio.
 */
class IdsFueraDeRangoTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function rutasPublicas(): array
    {
        return [
            'producto'        => ['/api/productos/%s'],
            'catalogo'        => ['/api/catalogo/%s'],
            'categoria'       => ['/api/categorias/%s'],
            'subcategoria'    => ['/api/subcategorias/%s'],
            'digemid'         => ['/api/digemid-catalogo/%s'],
        ];
    }

    #[DataProvider('rutasPublicas')]
    public function test_un_id_de_veinte_cifras_da_404_y_no_500(string $ruta): void
    {
        $this->getJson(sprintf($ruta, '99999999999999999999'))->assertNotFound();
    }

    #[DataProvider('rutasPublicas')]
    public function test_un_id_con_texto_da_404_y_no_500(string $ruta): void
    {
        $this->getJson(sprintf($ruta, 'abc'))->assertNotFound();
    }

    #[DataProvider('rutasPublicas')]
    public function test_un_id_de_dieciocho_cifras_que_no_existe_tambien_da_404(string $ruta): void
    {
        $this->getJson(sprintf($ruta, '999999999999999999'))->assertNotFound();
    }

    public function test_un_id_normal_sigue_funcionando(): void
    {
        $p = Producto::create([
            'nombre' => 'IBUPROFENO', 'concentracion' => '400MG', 'laboratorio' => 'Lab',
            'presentacion' => 'Tableta', 'tipo' => 'UNIDAD', 'categoria' => 'General', 'precio' => 1.50, 'stock' => 10,
        ]);

        $this->getJson("/api/productos/{$p->id}")->assertOk()->assertJsonPath('id', $p->id);
    }

    public function test_la_escritura_tambien_rechaza_ids_enormes(): void
    {
        $token = $this->crearAdministrador()->createToken('t')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/categorias/99999999999999999999', ['nombre' => 'X'])
            ->assertNotFound();
    }
}
