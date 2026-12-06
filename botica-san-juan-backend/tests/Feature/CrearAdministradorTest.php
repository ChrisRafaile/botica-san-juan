<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CrearAdministradorTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'Clave-De-Prueba-9';

    protected function tearDown(): void
    {
        putenv('ADMIN_PASSWORD');
        parent::tearDown();
    }

    private function correr(array $opciones = []): int
    {
        putenv('ADMIN_PASSWORD='.self::CLAVE);

        return $this->artisan('usuarios:administrador', $opciones + [
            '--dni'    => '12345678',
            '--nombre' => 'Dueño De Prueba',
            '--email'  => 'Duenio@Prueba.test',
            '--no-interaction' => true,
        ])->run();
    }

    public function test_crea_la_cuenta_con_la_contrasena_cifrada_y_puede_ingresar(): void
    {
        $this->assertSame(0, $this->correr());

        $usuario = Usuario::where('dni', '12345678')->firstOrFail();
        $this->assertSame('administrador', $usuario->rol);
        $this->assertSame('duenio@prueba.test', $usuario->email);
        $this->assertNotSame(self::CLAVE, $usuario->getRawOriginal('password'));
        $this->assertTrue(Hash::check(self::CLAVE, $usuario->password));

        $this->postJson('/api/login', ['dni' => '12345678', 'password' => self::CLAVE])->assertOk();
    }

    public function test_volver_a_correrlo_actualiza_sin_duplicar(): void
    {
        $this->correr();
        $this->assertSame(0, $this->correr(['--nombre' => 'Nombre Corregido']));

        $this->assertSame(1, Usuario::where('dni', '12345678')->count());
        $this->assertSame('Nombre Corregido', Usuario::where('dni', '12345678')->value('nombre'));
    }

    public function test_sin_contrasena_no_crea_nada(): void
    {
        $this->artisan('usuarios:administrador', [
            '--dni' => '12345678', '--nombre' => 'X', '--email' => 'x@prueba.test', '--no-interaction' => true,
        ])->assertFailed();

        $this->assertSame(0, Usuario::where('dni', '12345678')->count());
    }
}
