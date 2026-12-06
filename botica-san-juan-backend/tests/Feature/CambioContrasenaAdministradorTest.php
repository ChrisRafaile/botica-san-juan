<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Mi Perfil del panel: un administrador cambia su propia contraseña con la
 * vigente, y desde entonces entra con la nueva (web y app de escritorio usan
 * el mismo POST /login).
 */
class CambioContrasenaAdministradorTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_administrador_cambia_su_contrasena_y_entra_con_la_nueva(): void
    {
        $admin = $this->crearAdministrador();
        $admin->password = Hash::make('Clave-Vieja-1');
        $admin->save();
        $token = $admin->createToken('panel')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/perfil/contrasena', [
                'contrasena_actual' => 'Clave-Vieja-1',
                'contrasena' => 'Clave-Nueva-2',
                'contrasena_confirmation' => 'Clave-Nueva-2',
            ])->assertOk();

        $this->assertTrue(Hash::check('Clave-Nueva-2', $admin->fresh()->password));
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['dni' => $admin->dni, 'password' => 'Clave-Nueva-2'])->assertOk();
        $this->postJson('/api/login', ['dni' => $admin->dni, 'password' => 'Clave-Vieja-1'])->assertUnauthorized();
    }

    public function test_rechaza_menos_de_8_caracteres_y_la_actual_equivocada(): void
    {
        $admin = $this->crearAdministrador();
        $admin->password = Hash::make('Clave-Vieja-1');
        $admin->save();
        $token = $admin->createToken('panel')->plainTextToken;
        $peticion = fn (array $datos) => $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/perfil/contrasena', $datos);

        $peticion(['contrasena_actual' => 'Clave-Vieja-1', 'contrasena' => 'corta', 'contrasena_confirmation' => 'corta'])
            ->assertStatus(422)->assertJsonValidationErrors('contrasena');
        $peticion(['contrasena_actual' => 'otra', 'contrasena' => 'Clave-Nueva-2', 'contrasena_confirmation' => 'Clave-Nueva-2'])
            ->assertStatus(422)->assertJsonValidationErrors('contrasena_actual');
        $this->assertTrue(Hash::check('Clave-Vieja-1', $admin->fresh()->password));
    }
}
