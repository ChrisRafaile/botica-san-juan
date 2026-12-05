<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediosPagoQrTest extends TestCase
{
    use RefreshDatabase;

    private const CDN = 'https://pub-prueba.r2.dev';

    private ?string $token = null;

    private function token(): string
    {
        return $this->token ??= $this->crearAdministrador()->createToken('prueba')->plainTextToken;
    }

    private function conToken()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->withHeader('Accept', 'application/json');
    }

    public function test_sin_configurar_devuelve_yape_y_plin_vacios(): void
    {
        $this->conToken()->getJson('/api/configuracion/medios-qr')
            ->assertOk()
            ->assertExactJson([
                'yape' => ['imagen' => null, 'numero' => null, 'titular' => null],
                'plin' => ['imagen' => null, 'numero' => null, 'titular' => null],
            ]);
    }

    public function test_guarda_el_qr_de_yape_en_el_bucket_y_persiste(): void
    {
        config(['filesystems.disco_imagenes_productos' => 'productos_nube']);
        Storage::fake('productos_nube', ['url' => self::CDN]);

        $respuesta = $this->conToken()->post('/api/configuracion/medios-qr/yape', [
            'numero'  => '987654321',
            'titular' => ' Botica San Juan ',
            'imagen'  => UploadedFile::fake()->image('qr-yape.png', 300, 300),
        ])->assertOk();

        $imagen = $respuesta->json('yape.imagen');
        $this->assertStringStartsWith(self::CDN.'/pagos/yape-', $imagen);
        Storage::disk('productos_nube')->assertExists('pagos/'.basename($imagen));
        $this->assertSame('Botica San Juan', $respuesta->json('yape.titular'));

        /* Se lee de la base, no de la respuesta anterior. */
        $this->conToken()->getJson('/api/configuracion/medios-qr')
            ->assertJsonPath('yape.numero', '987654321')
            ->assertJsonPath('yape.imagen', $imagen)
            ->assertJsonPath('plin.imagen', null);
    }

    public function test_reemplazar_o_quitar_la_imagen_borra_la_anterior(): void
    {
        config(['filesystems.disco_imagenes_productos' => 'public']);
        Storage::fake('public');

        $primera = $this->conToken()->post('/api/configuracion/medios-qr/plin', [
            'imagen' => UploadedFile::fake()->image('a.png'),
        ])->json('plin.imagen');
        $this->assertStringStartsWith('storage/pagos/plin-', $primera);

        $segunda = $this->conToken()->post('/api/configuracion/medios-qr/plin', [
            'imagen' => UploadedFile::fake()->image('b.png'),
        ])->json('plin.imagen');
        Storage::disk('public')->assertMissing('pagos/'.basename($primera));
        Storage::disk('public')->assertExists('pagos/'.basename($segunda));

        $this->conToken()->post('/api/configuracion/medios-qr/plin', ['quitar_imagen' => '1'])
            ->assertOk()
            ->assertJsonPath('plin.imagen', null);
        Storage::disk('public')->assertMissing('pagos/'.basename($segunda));
    }

    public function test_valida_numero_y_formato_de_imagen(): void
    {
        $this->conToken()->post('/api/configuracion/medios-qr/yape', [
            'numero' => '12345',
            'imagen' => UploadedFile::fake()->create('qr.pdf', 10, 'application/pdf'),
        ])->assertStatus(422)->assertJsonValidationErrors(['numero', 'imagen']);
    }

    public function test_otro_medio_no_existe_y_un_cliente_no_entra(): void
    {
        $this->conToken()->post('/api/configuracion/medios-qr/tarjeta', ['numero' => '987654321'])
            ->assertNotFound();

        $cliente = $this->crearCliente()->createToken('c')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$cliente)
            ->getJson('/api/configuracion/medios-qr')
            ->assertForbidden();
    }
}
