<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductoImagenUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_resuelve_rutas_relativas_y_absolutas_para_web_y_tauri(): void
    {
        config(['app.url' => 'https://botica-san-juan-api.onrender.com']);

        $this->assertNull(Producto::resolverImagenUrl(null));
        $this->assertNull(Producto::resolverImagenUrl('   '));
        $this->assertSame(
            'https://botica-san-juan-api.onrender.com/storage/productos/amox.webp',
            Producto::resolverImagenUrl('storage/productos/amox.webp')
        );
        $this->assertSame(
            'https://botica-san-juan-api.onrender.com/storage/productos/amox.webp',
            Producto::resolverImagenUrl('/storage/productos/amox.webp')
        );
        $this->assertSame(
            'https://botica-san-juan-api.onrender.com/storage/productos/amox.webp',
            Producto::resolverImagenUrl('productos/amox.webp')
        );
        $this->assertSame(
            'https://botica-san-juan-api.onrender.com/images/default_image.png',
            Producto::resolverImagenUrl('images/default_image.png')
        );
        $this->assertSame(
            'https://fotos.boticasanjuan.pe/productos/amox.webp',
            Producto::resolverImagenUrl('https://fotos.boticasanjuan.pe/productos/amox.webp')
        );
    }

    public function test_api_productos_y_pos_exponen_imagen_url_resuelta(): void
    {
        config(['app.url' => 'https://botica-san-juan-api.onrender.com']);

        $producto = Producto::create([
            'nombre' => 'Amoxicilina 500mg',
            'concentracion' => '500mg',
            'laboratorio' => 'Portugal',
            'presentacion' => 'Caja x 100',
            'tipo' => 'CAPSULA',
            'stock' => 50,
            'precio' => 1.20,
            'imagen' => '/storage/productos/amox-500.webp',
        ]);

        $resCatalogo = $this->getJson("/api/productos/{$producto->id}");
        $resCatalogo->assertSuccessful();
        $this->assertSame('/storage/productos/amox-500.webp', $resCatalogo->json('imagen'));
        $this->assertSame(
            'https://botica-san-juan-api.onrender.com/storage/productos/amox-500.webp',
            $resCatalogo->json('imagen_url')
        );

        $token = $this->crearAdministrador()->createToken('admin')->plainTextToken;
        $resPos = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pos/productos?q=Amoxicilina');
        $resPos->assertSuccessful();
        $this->assertSame(
            'https://botica-san-juan-api.onrender.com/storage/productos/amox-500.webp',
            $resPos->json('data.0.imagen_url')
        );
    }
}
