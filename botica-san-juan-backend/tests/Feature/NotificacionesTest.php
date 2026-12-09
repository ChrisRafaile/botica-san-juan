<?php

namespace Tests\Feature;

use App\Jobs\EnviarComprobanteASunat;
use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\Notificacion;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\Notificaciones\Notificador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Bandeja interna de avisos (campanita).
 *
 * Lo que se protege: que cada disparador real genere su aviso, que cada aviso
 * llegue SOLO a quien corresponde (el cliente no ve los del personal, el
 * personal no ve los de un cliente, SUNAT y caja solo a administración) y que
 * el consolidado diario no se duplique.
 */
class NotificacionesTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $admin;

    private Usuario $cliente;

    private Usuario $otroCliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->admin = $this->crearAdministrador();
        $this->cliente = $this->crearCliente();
        $this->otroCliente = $this->crearCliente([
            'email' => 'otro.cliente@boticasanjuan.pe',
            'dni' => '20000099',
        ]);
    }

    private function producto(array $atributos = []): Producto
    {
        $producto = Producto::create(array_merge([
            'nombre' => 'Paracetamol 500 mg',
            'concentracion' => '500 mg',
            'presentacion' => 'Caja x 100',
            'laboratorio' => 'Lab Prueba',
            'tipo' => 'TABLETA',
            'stock' => 40,
            'stock_minimo' => 5,
            'precio' => 2.50,
        ], $atributos));

        Lote::create([
            'producto_id' => $producto->id,
            'codigo_lote' => 'LOTE-'.$producto->id,
            'cantidad_inicial' => $producto->stock,
            'cantidad_actual' => $producto->stock,
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'activo',
        ]);

        return $producto;
    }

    private function pedidoWeb(Usuario $cliente, bool $bajoReceta = false): Pedido
    {
        $pedido = Pedido::create([
            'usuario_id' => $cliente->id,
            'origen' => Pedido::ORIGEN_WEB,
            'estado' => Pedido::ESTADO_PENDIENTE,
            'total' => 10,
            'fecha' => now(),
        ]);

        PedidoDetalle::create([
            'pedido_id' => $pedido->id,
            'producto_id' => $this->producto(['requiere_receta' => $bajoReceta, 'nombre' => 'Producto '.uniqid()])->id,
            'cantidad' => 1,
            'precio' => 10,
            'subtotal' => 10,
        ]);

        return $pedido;
    }

    private function tiposDe(Usuario $usuario): array
    {
        return Notificacion::where('usuario_id', $usuario->id)->pluck('tipo')->all();
    }

    // ------------------------------------------------------------ disparadores

    public function test_pedido_web_avisa_al_personal_y_el_comprobante_al_cliente(): void
    {
        $producto = $this->producto();
        Sanctum::actingAs($this->cliente);

        $pedidoId = $this->postJson('/api/pedidos/confirmar', [
            'items' => [['producto_id' => $producto->id, 'cantidad' => 2]],
            'modalidad_entrega' => 'recojo',
            'tipo_comprobante' => 'boleta',
        ])->assertCreated()->json('pedido.id');

        $aviso = Notificacion::where('usuario_id', $this->admin->id)->where('tipo', 'pedido_nuevo')->first();
        $this->assertNotNull($aviso);
        $this->assertSame('/admin/orders', $aviso->enlace);
        $this->assertSame("pedido_nuevo:{$pedidoId}", $aviso->clave_unica);

        $this->assertSame(['comprobante_emitido'], $this->tiposDe($this->cliente));
        $this->assertSame('/client/comprobantes', Notificacion::where('usuario_id', $this->cliente->id)->value('enlace'));

        // El cliente no recibe el aviso del personal ni el otro cliente nada.
        $this->assertNotContains('pedido_nuevo', $this->tiposDe($this->cliente));
        $this->assertSame([], $this->tiposDe($this->otroCliente));
    }

    public function test_receta_subida_por_el_cliente_avisa_al_personal_y_la_revision_al_cliente(): void
    {
        $pedido = $this->pedidoWeb($this->cliente, bajoReceta: true);

        Sanctum::actingAs($this->cliente);
        $this->post("/api/pedidos/{$pedido->id}/receta", [
            'archivo' => UploadedFile::fake()->image('receta.jpg', 900, 1200),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertContains('receta_pendiente', $this->tiposDe($this->admin));
        $this->assertNotContains('receta_pendiente', $this->tiposDe($this->cliente));

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/pedidos/{$pedido->id}/receta/revision", [
            'estado' => 'rechazada',
            'motivo_rechazo' => 'La receta está ilegible.',
        ])->assertOk();

        $aviso = Notificacion::where('usuario_id', $this->cliente->id)->where('tipo', 'receta_revisada')->first();
        $this->assertNotNull($aviso);
        $this->assertSame('aviso', $aviso->nivel);
        $this->assertStringContainsString('ilegible', $aviso->mensaje);
        $this->assertSame([], $this->tiposDe($this->otroCliente));
    }

    public function test_cambio_de_estado_del_pedido_avisa_solo_a_su_cliente(): void
    {
        $pedido = $this->pedidoWeb($this->cliente);

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/pedidos/{$pedido->id}", ['estado' => 'confirmado'])->assertOk();
        $this->putJson("/api/pedidos/{$pedido->id}", ['estado' => 'completado'])->assertOk();
        // Repetir el mismo estado no genera un segundo aviso.
        $this->putJson("/api/pedidos/{$pedido->id}", ['estado' => 'completado'])->assertOk();

        $avisos = Notificacion::where('usuario_id', $this->cliente->id)->where('tipo', 'pedido_estado')->orderBy('id')->get();
        $this->assertCount(2, $avisos);
        $this->assertStringContainsString('confirmado', $avisos[0]->titulo);
        $this->assertStringContainsString('entregado', $avisos[1]->titulo);
        $this->assertSame('/client/pedidos', $avisos[0]->enlace);

        $this->assertNotContains('pedido_estado', $this->tiposDe($this->admin));
        $this->assertSame([], $this->tiposDe($this->otroCliente));
    }

    public function test_cancelacion_por_la_botica_avisa_al_cliente(): void
    {
        $producto = $this->producto();
        Sanctum::actingAs($this->cliente);
        $pedidoId = $this->postJson('/api/pedidos/confirmar', [
            'items' => [['producto_id' => $producto->id, 'cantidad' => 1]],
            'modalidad_entrega' => 'recojo',
            'tipo_comprobante' => 'boleta',
        ])->assertCreated()->json('pedido.id');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/pedidos/{$pedidoId}/cancelar")->assertOk();

        $aviso = Notificacion::where('usuario_id', $this->cliente->id)->where('tipo', 'pedido_estado')->first();
        $this->assertNotNull($aviso);
        $this->assertStringContainsString('cancelado', $aviso->titulo);
    }

    public function test_rechazo_de_sunat_avisa_solo_a_administracion_como_critico(): void
    {
        $pedido = Pedido::create([
            'usuario_id' => $this->cliente->id,
            'fecha_pedido' => now(),
            'total' => 50,
            'estado' => 'confirmado',
        ]);
        $doc = ComprobanteElectronico::create([
            'pedido_id' => $pedido->id,
            'tipo_comprobante' => 'boleta',
            'serie' => 'B001',
            'numero' => 7,
            'cliente_nombre' => $this->cliente->nombre,
            'cliente_documento' => $this->cliente->dni,
            'total' => 50,
            'estado_sunat' => 'pendiente',
            'fecha_emision' => now(),
        ]);

        (new EnviarComprobanteASunat($doc->id, 'rechazada'))->handle(app(\App\Services\Sunat\EnvioComprobante::class));

        $aviso = Notificacion::where('usuario_id', $this->admin->id)->where('tipo', 'sunat_rechazo')->first();
        $this->assertNotNull($aviso);
        $this->assertSame('critico', $aviso->nivel);
        $this->assertSame('/admin/billing/sunat', $aviso->enlace);
        $this->assertStringContainsString('B001-00000007', $aviso->titulo);

        $this->assertNotContains('sunat_rechazo', $this->tiposDe($this->cliente));
    }

    public function test_cierre_con_diferencia_avisa_solo_a_administracion(): void
    {
        Sanctum::actingAs($this->admin);
        $id = $this->postJson('/api/caja/abrir', ['monto_inicial' => 100])->assertCreated()->json('sesion.id');

        $this->postJson("/api/caja/{$id}/cerrar", ['monto_contado' => 90])->assertOk();

        $aviso = Notificacion::where('usuario_id', $this->admin->id)->where('tipo', 'caja_diferencia')->first();
        $this->assertNotNull($aviso);
        $this->assertStringContainsString('faltante', $aviso->titulo);
        $this->assertSame([], $this->tiposDe($this->cliente));
    }

    public function test_cierre_cuadrado_no_genera_aviso(): void
    {
        Sanctum::actingAs($this->admin);
        $id = $this->postJson('/api/caja/abrir', ['monto_inicial' => 100])->assertCreated()->json('sesion.id');

        $this->postJson("/api/caja/{$id}/cerrar", ['monto_contado' => 100])->assertOk();

        $this->assertSame(0, Notificacion::where('tipo', 'caja_diferencia')->count());
    }

    public function test_consolidado_diario_de_inventario_se_genera_una_vez_por_dia(): void
    {
        $this->producto(['nombre' => 'Agotado', 'stock' => 0, 'stock_minimo' => 5]);
        $this->producto(['nombre' => 'Sobrado', 'stock' => 100, 'stock_minimo' => 5]);

        $this->artisan('notificaciones:alertas-inventario')->assertSuccessful();
        $this->artisan('notificaciones:alertas-inventario')->assertSuccessful();

        $avisos = Notificacion::where('tipo', 'stock_critico')->get();
        $this->assertCount(1, $avisos, 'Un aviso por persona del personal, no uno por ejecución.');
        $this->assertSame($this->admin->id, $avisos[0]->usuario_id);
        $this->assertSame('stock_critico:'.now()->toDateString(), $avisos[0]->clave_unica);
        $this->assertSame('/admin/inventory/alerts', $avisos[0]->enlace);
        $this->assertSame(1, $avisos[0]->datos['stock_critico']);
        $this->assertSame([], $this->tiposDe($this->cliente));
    }

    public function test_consolidado_actualiza_sus_cifras_sin_volver_a_marcarse_no_leido(): void
    {
        $agotado = $this->producto(['nombre' => 'Agotado', 'stock' => 0, 'stock_minimo' => 5]);
        $this->artisan('notificaciones:alertas-inventario')->assertSuccessful();

        $aviso = Notificacion::where('tipo', 'stock_critico')->sole();
        $aviso->forceFill(['leida_en' => now()])->save();
        $creado = $aviso->created_at->toIso8601String();

        // Llega mercadería del agotado y otro producto cae bajo su mínimo.
        $agotado->update(['stock' => 3]);
        $this->producto(['nombre' => 'Bajo', 'stock' => 2, 'stock_minimo' => 5]);
        $this->artisan('notificaciones:alertas-inventario')->assertSuccessful();

        $aviso->refresh();
        $this->assertSame(1, Notificacion::where('tipo', 'stock_critico')->count());
        $this->assertSame(2, $aviso->datos['stock_critico']);
        $this->assertSame(0, $aviso->datos['agotados']);
        $this->assertSame('aviso', $aviso->nivel, 'Sin agotados ni vencidos deja de ser crítico.');
        $this->assertStringContainsString('Corte de las', $aviso->mensaje);
        $this->assertNotNull($aviso->leida_en, 'Actualizar cifras no lo vuelve a poner como no leído.');
        $this->assertSame($creado, $aviso->created_at->toIso8601String());
    }

    public function test_el_consolidado_de_hoy_archiva_el_del_dia_anterior(): void
    {
        $this->producto(['nombre' => 'Agotado', 'stock' => 0, 'stock_minimo' => 5]);
        $ayer = now()->subDay()->toDateString();
        Notificacion::create([
            'usuario_id' => $this->admin->id,
            'tipo' => 'stock_critico',
            'titulo' => 'Alertas de inventario del día',
            'mensaje' => 'Cifras de ayer.',
            'nivel' => 'critico',
            'clave_unica' => 'stock_critico:'.$ayer,
        ]);
        $otroAviso = Notificacion::create([
            'usuario_id' => $this->admin->id,
            'tipo' => 'caja_monto_inicial',
            'titulo' => 'Monto inicial corregido',
            'mensaje' => 'No se toca.',
            'nivel' => 'aviso',
        ]);

        $this->artisan('notificaciones:alertas-inventario')->assertSuccessful();

        $this->assertNotNull(Notificacion::where('clave_unica', 'stock_critico:'.$ayer)->value('leida_en'));
        $this->assertNull(Notificacion::where('clave_unica', 'stock_critico:'.now()->toDateString())->value('leida_en'));
        $this->assertNull($otroAviso->fresh()->leida_en);
    }

    public function test_consolidado_incluye_lotes_por_vencer(): void
    {
        $producto = $this->producto(['nombre' => 'Por vencer', 'stock' => 50, 'stock_minimo' => 5]);
        Lote::where('producto_id', $producto->id)->update(['fecha_vencimiento' => now()->addDays(10)->toDateString()]);

        $this->artisan('notificaciones:alertas-inventario')->assertSuccessful();

        $aviso = Notificacion::where('tipo', 'stock_critico')->first();
        $this->assertNotNull($aviso);
        $this->assertSame(1, $aviso->datos['por_vencer']);
    }

    public function test_sin_alertas_de_inventario_no_se_genera_aviso(): void
    {
        $this->producto(['stock' => 100, 'stock_minimo' => 5]);

        $this->artisan('notificaciones:alertas-inventario')->assertSuccessful();

        $this->assertSame(0, Notificacion::count());
    }

    public function test_el_aviso_no_sale_si_la_transaccion_se_revierte(): void
    {
        try {
            DB::transaction(function () {
                app(Notificador::class)->aUsuario($this->cliente, 'pedido_estado', 'X', 'Y');
                throw new \RuntimeException('revertir');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, Notificacion::count());
    }

    // ------------------------------------------------------------ endpoints

    public function test_endpoints_exigen_sesion(): void
    {
        $this->getJson('/api/notificaciones')->assertUnauthorized();
        $this->getJson('/api/notificaciones/no-leidas')->assertUnauthorized();
        $this->postJson('/api/notificaciones/leer-todas')->assertUnauthorized();
    }

    public function test_listado_con_la_forma_del_contrato_y_solo_las_propias(): void
    {
        $notificador = app(Notificador::class);
        $notificador->aUsuario($this->cliente, 'pedido_estado', 'Primero', 'Mensaje 1', '/client/pedidos');
        $notificador->aUsuario($this->cliente, 'comprobante_emitido', 'Segundo', 'Mensaje 2', null, 'aviso');
        $notificador->aUsuario($this->otroCliente, 'pedido_estado', 'Ajeno', 'No debe verse');
        $notificador->aPersonal('pedido_nuevo', 'Del personal', 'No debe verse');

        Sanctum::actingAs($this->cliente);

        $respuesta = $this->getJson('/api/notificaciones?limite=20')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('no_leidas', 2)
            ->assertJsonStructure(['data' => [['id', 'tipo', 'titulo', 'mensaje', 'enlace', 'nivel', 'leida', 'creada_en']], 'no_leidas']);

        // Más recientes primero.
        $this->assertSame('Segundo', $respuesta->json('data.0.titulo'));
        $this->assertFalse($respuesta->json('data.0.leida'));
        $this->assertSame('aviso', $respuesta->json('data.0.nivel'));

        $this->getJson('/api/notificaciones?limite=51')->assertUnprocessable();
        $this->getJson('/api/notificaciones?limite=1')->assertJsonCount(1, 'data');
        $this->getJson('/api/notificaciones/no-leidas')->assertExactJson(['no_leidas' => 2]);
    }

    public function test_marcar_una_y_todas_como_leidas(): void
    {
        $notificador = app(Notificador::class);
        $notificador->aUsuario($this->cliente, 'pedido_estado', 'A', 'a');
        $notificador->aUsuario($this->cliente, 'pedido_estado', 'B', 'b');
        $notificador->aUsuario($this->cliente, 'pedido_estado', 'C', 'c');
        $notificador->aUsuario($this->otroCliente, 'pedido_estado', 'Ajena', 'x');

        $propia = Notificacion::where('usuario_id', $this->cliente->id)->first();
        $ajena = Notificacion::where('usuario_id', $this->otroCliente->id)->first();

        Sanctum::actingAs($this->cliente);

        $this->patchJson("/api/notificaciones/{$propia->id}/leida")
            ->assertOk()
            ->assertExactJson(['ok' => true, 'no_leidas' => 2]);

        $this->patchJson("/api/notificaciones/{$ajena->id}/leida")->assertNotFound();
        $this->assertNull($ajena->fresh()->leida_en);

        $this->postJson('/api/notificaciones/leer-todas')
            ->assertOk()
            ->assertExactJson(['ok' => true, 'no_leidas' => 0]);

        $this->assertSame(0, Notificacion::where('usuario_id', $this->cliente->id)->whereNull('leida_en')->count());
        $this->assertNull($ajena->fresh()->leida_en, 'Leer todas no toca las de otra cuenta.');
    }

    public function test_la_clave_unica_deduplica_por_destinatario(): void
    {
        $notificador = app(Notificador::class);
        $notificador->aPersonal('stock_critico', 'Hoy', 'x', null, 'aviso', [], 'stock_critico:2026-12-07');
        $notificador->aPersonal('stock_critico', 'Hoy', 'x', null, 'aviso', [], 'stock_critico:2026-12-07');

        $this->assertSame(1, Notificacion::where('usuario_id', $this->admin->id)->count());
    }
}
