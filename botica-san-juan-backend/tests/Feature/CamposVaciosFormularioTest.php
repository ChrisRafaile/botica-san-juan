<?php

namespace Tests\Feature;

use App\Models\Categoria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Desde el 9-dic-2026 la pila global incluye TrimStrings y
 * ConvertEmptyStringsToNull: un campo vacío llega como null. Estas pruebas
 * cubren columnas NOT NULL que antes recibían "" sin quejarse.
 */
class CamposVaciosFormularioTest extends TestCase
{
    use RefreshDatabase;

    public function test_editar_categoria_con_color_vacio_conserva_el_color(): void
    {
        $token = $this->crearAdministrador()->createToken('panel')->plainTextToken;
        $categoria = Categoria::create(['nombre' => 'Analgésicos', 'slug' => 'analgesicos', 'color' => 'green', 'activa' => true]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/categorias/{$categoria->id}", ['nombre' => '  Analgésicos  ', 'color' => ''])
            ->assertOk();

        $categoria->refresh();
        $this->assertSame('Analgésicos', $categoria->nombre);
        $this->assertSame('green', $categoria->color);
    }

    public function test_editar_proveedor_con_dias_de_credito_vacio_conserva_el_valor(): void
    {
        $token = $this->crearAdministrador()->createToken('panel')->plainTextToken;
        $proveedor = \App\Models\Proveedor::create(['nombre' => 'Droguería Lima', 'dias_credito' => 30, 'activo' => true]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/proveedores/{$proveedor->id}", ['nombre' => 'Droguería Lima', 'dias_credito' => '', 'telefono' => ''])
            ->assertOk();

        $proveedor->refresh();
        $this->assertSame(30, (int) $proveedor->dias_credito);
        $this->assertTrue((bool) $proveedor->activo);
        $this->assertNull($proveedor->telefono);
    }
}
