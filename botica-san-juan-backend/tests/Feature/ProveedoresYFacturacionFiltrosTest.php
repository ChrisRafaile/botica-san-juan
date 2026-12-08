<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Pedido;
use App\Models\Proveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ProveedoresYFacturacionFiltrosTest extends TestCase
{
    use RefreshDatabase;

    private function tokenAdmin(): string
    {
        return $this->crearAdministrador()->createToken('admin')->plainTextToken;
    }

    public function test_proveedores_filtra_por_estado_condicion_credito_busqueda_y_paginacion(): void
    {
        $token = $this->tokenAdmin();

        Proveedor::create([
            'nombre' => 'Drogueria Alfa SAC',
            'ruc' => '20111111111',
            'contacto' => 'Carlos Perez',
            'dias_credito' => 30,
            'activo' => true,
        ]);
        Proveedor::create([
            'nombre' => 'Distribuidora Beta EIRL',
            'ruc' => '20222222222',
            'contacto' => 'Ana Torres',
            'dias_credito' => 0,
            'activo' => true,
        ]);
        Proveedor::create([
            'nombre' => 'Laboratorio Gamma SA',
            'ruc' => '20333333333',
            'contacto' => 'Luis Diaz',
            'dias_credito' => 45,
            'activo' => false,
        ]);

        // Estado activos + con_credito
        $activosCredito = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/proveedores?estado=activos&condicion_credito=con_credito&page=1&per_page=10');
        $activosCredito->assertSuccessful();
        $this->assertSame(1, $activosCredito->json('total'));
        $this->assertSame('Drogueria Alfa SAC', $activosCredito->json('data.0.nombre'));

        // Estado inactivos
        $inactivos = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/proveedores?estado=inactivos&page=1&per_page=10');
        $inactivos->assertSuccessful();
        $this->assertSame(1, $inactivos->json('total'));
        $this->assertSame('Laboratorio Gamma SA', $inactivos->json('data.0.nombre'));

        // Sin credito
        $sinCredito = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/proveedores?estado=todos&condicion_credito=sin_credito&page=1&per_page=10');
        $sinCredito->assertSuccessful();
        $this->assertSame(1, $sinCredito->json('total'));
        $this->assertSame('Distribuidora Beta EIRL', $sinCredito->json('data.0.nombre'));

        // Busqueda insensible a mayusculas por contacto
        $busqueda = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/proveedores?q=ana+torres&page=1&per_page=25');
        $busqueda->assertSuccessful();
        $this->assertSame(1, $busqueda->json('total'));
        $this->assertSame(25, $busqueda->json('per_page'));
    }

    public function test_comprobantes_filtra_por_rango_de_fechas_pagina_y_devuelve_resumen_global(): void
    {
        $token = $this->tokenAdmin();

        $fechas = [
            ['2026-10-15 10:00:00', 'aceptada', 'boleta', 1],
            ['2026-11-01 00:30:00', 'pendiente', 'boleta', 2],
            ['2026-11-15 14:20:00', 'aceptada', 'factura', 3],
            ['2026-11-30 23:45:00', 'rechazada', 'boleta', 4],
            ['2026-12-02 09:00:00', 'aceptada', 'boleta', 5],
        ];

        foreach ($fechas as [$fechaLima, $estado, $tipo, $num]) {
            $cliente = $this->crearCliente([
                'dni' => str_pad((string) (40000000 + $num), 8, '0', STR_PAD_LEFT),
                'email' => "cli{$num}@botica.test",
            ]);
            $emision = Carbon::createFromFormat('Y-m-d H:i:s', $fechaLima, 'America/Lima');
            $pedido = Pedido::create([
                'usuario_id' => $cliente->id,
                'total' => 50.00,
                'fecha' => $emision,
            ]);
            ComprobanteElectronico::create([
                'pedido_id' => $pedido->id,
                'tipo_comprobante' => $tipo,
                'serie' => $tipo === 'factura' ? 'F001' : 'B001',
                'numero' => $num,
                'cliente_nombre' => "Cliente {$num}",
                'cliente_documento' => str_pad((string) (70000000 + $num), 8, '0', STR_PAD_LEFT),
                'total' => 50.00,
                'estado_sunat' => $estado,
                'fecha_emision' => $emision,
            ]);
        }

        // Rango noviembre completo, paginado de 2 en 2 (hay 3 en noviembre)
        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/facturacion/documentos?desde=2026-11-01&hasta=2026-11-30&page=1&per_page=2');

        $res->assertSuccessful();
        $this->assertCount(2, $res->json('data'));
        $this->assertSame(3, $res->json('total'));
        $this->assertSame(2, $res->json('last_page'));
        $this->assertSame(3, $res->json('resumen.total'));
        $this->assertSame(1, $res->json('resumen.aceptadas'));
        $this->assertSame(1, $res->json('resumen.pendientes'));
        $this->assertSame(1, $res->json('resumen.rechazadas'));

        // Validacion de formato invalido
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/facturacion/documentos?desde=11/01/2026&page=1&per_page=10')
            ->assertStatus(422);
    }
}
