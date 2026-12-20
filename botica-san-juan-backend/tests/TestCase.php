<?php

namespace Tests;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    // La limitacion de intentos se apoya en la cache. En pruebas, phpunit.xml
    // fija CACHE_STORE=array, por lo que cada caso arranca con la cache vacia
    // y no hace falta limpiarla manualmente.

    /**
     * Ninguna prueba sale a la nube. config/filesystems.php elige el disco de
     * las fotos de producto según R2_BUCKET y R2_PUBLIC_URL, y un .env local
     * con esas variables mandaba las subidas al bucket R2 real (y fallaba sin
     * certificados CA). Las fotos van al disco `public`, que cada prueba
     * falsea con Storage::fake('public'), y `productos_nube` queda falseado
     * por si alguna lo pide. La prueba que necesite la nube la configura y la
     * falsea ella misma (ver AlmacenImagenesProductosTest).
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disco_imagenes_productos' => 'public']);
        Storage::fake('productos_nube');
    }

    /**
     * Crea un usuario administrador listo para autenticarse.
     */
    protected function crearAdministrador(array $atributos = []): Usuario
    {
        return Usuario::create(array_merge([
            'nombre' => 'Administrador de Prueba',
            'email' => 'admin.prueba@boticasanjuan.pe',
            'password' => 'Clave#Segura2026',
            'dni' => '10000001',
            'telefono' => '987000001',
            'rol' => 'administrador',
            'mfa_enabled' => false,
        ], $atributos));
    }

    /**
     * Crea un usuario con rol cliente.
     */
    protected function crearCliente(array $atributos = []): Usuario
    {
        return Usuario::create(array_merge([
            'nombre' => 'Cliente de Prueba',
            'email' => 'cliente.prueba@boticasanjuan.pe',
            'password' => 'Clave#Segura2026',
            'dni' => '20000002',
            'telefono' => '987000002',
            'rol' => 'cliente',
            'mfa_enabled' => false,
        ], $atributos));
    }
}
