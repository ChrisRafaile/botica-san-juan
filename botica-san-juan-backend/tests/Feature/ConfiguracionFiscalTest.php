<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Configuracion;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Producto;
use App\Models\Usuario;
use App\Rules\RucSunat;
use App\Services\DatosFiscales;
use App\Services\NombreArchivoSunat;
use App\Services\Sunat\CredencialesSunat;
use App\Services\Sunat\PayloadComprobante;
use App\Services\Sunat\RepresentacionImpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Datos fiscales del emisor: persistencia, permisos, validación del RUC y su
 * uso en el PDF, el QR, el ticket térmico y el payload al firmante.
 * ---------------------------------------------------------------------------
 * La migración `registrar_datos_fiscales_del_emisor` deja en la base el RUC
 * real de la botica (persona natural, prefijo 10). Estas pruebas parten de
 * ahí: lo que se fija es que ese RUC —y no el de COMPANY_RUC— sea el que sale
 * en todo lo que el cliente o la SUNAT pueden leer.
 */
class ConfiguracionFiscalTest extends TestCase
{
    use RefreshDatabase;

    private const RUC_REAL = '10075148297';
    private const RAZON_REAL = 'RAFAILE ORUE RUTHERFORD LINCOLN';

    protected function setUp(): void
    {
        parent::setUp();

        /* El entorno dice otra cosa a propósito: si algo leyera COMPANY_RUC en
           vez de los datos fiscales, estas pruebas lo verían. */
        config([
            'company.ruc'              => '20123456789',
            'company.razon_social'     => 'BOTICA DEL ENTORNO SAC',
            'company.nombre_comercial' => 'Botica Entorno',
            'company.direccion'        => 'Jr. Del Entorno 456, Lima',
            'company.telefono'         => '01 555 0000',
            'company.email'            => 'entorno@botica.test',
            'company.logo_path'        => '',
        ]);

        File::ensureDirectoryExists(storage_path('framework/views'));
        config(['view.compiled' => storage_path('framework/views')]);
    }

    private ?string $tokenAdmin = null;

    private int $clientes = 0;

    /* Cada petición con su propio token: se olvidan los guardias para que el
       usuario de la petición anterior no se quede pegado. */
    private function con(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token)->withHeader('Accept', 'application/json');
    }

    private function comoAdmin()
    {
        $this->tokenAdmin ??= $this->crearAdministrador()->createToken('prueba')->plainTextToken;

        return $this->con($this->tokenAdmin);
    }

    private function nuevoCliente(): Usuario
    {
        $n = ++$this->clientes;

        return $this->crearCliente([
            'email'    => "cliente{$n}.fiscal@boticasanjuan.pe",
            'dni'      => (string) (30000000 + $n),
            'telefono' => (string) (987100000 + $n),
        ]);
    }

    private function comoCliente(?Usuario $cliente = null)
    {
        return $this->con(($cliente ?? $this->nuevoCliente())->createToken('prueba')->plainTextToken);
    }

    /* ------------------------------------------------------------------ */
    /* GET / PUT y permisos                                                */
    /* ------------------------------------------------------------------ */

    public function test_la_migracion_deja_los_datos_oficiales_y_el_resto_cae_al_entorno(): void
    {
        $this->comoAdmin()->getJson('/api/configuracion/fiscal')
            ->assertOk()
            ->assertJsonPath('ruc', self::RUC_REAL)
            ->assertJsonPath('razon_social', self::RAZON_REAL)
            ->assertJsonPath('nombre_comercial', 'BOTICAS SAN JUAN')
            ->assertJsonPath('ancho_ticket', '80mm')
            ->assertJsonPath('igv', 18)
            ->assertJsonPath('direccion', 'AV. SANTA ROSA 103 URB. LOS PINOS S.J.L. LIMA LIMA')
            ->assertJsonPath('impresora_termica', 'F_ELECT METRITO')
            /* No se inventan: vienen de COMPANY_* hasta que el dueño los escriba. */
            ->assertJsonPath('telefono', '963341343')
            ->assertJsonPath('correo', 'boticassanjuan16@gmail.com')
            ->assertJsonPath('horario', '');
    }

    public function test_completar_direccion_e_impresora_no_pisa_lo_que_el_duenio_escribio(): void
    {
        $migracion = require database_path('migrations/2026_12_06_120000_completar_direccion_e_impresora_del_emisor.php');

        Configuracion::guardar(DatosFiscales::CLAVE, array_merge(
            Configuracion::leer(DatosFiscales::CLAVE),
            ['direccion' => 'Av. Propia 1', 'impresora_termica' => null],
        ));
        $migracion->up();

        $guardado = Configuracion::leer(DatosFiscales::CLAVE);
        $this->assertSame('Av. Propia 1', $guardado['direccion']);
        $this->assertSame('F_ELECT METRITO', $guardado['impresora_termica']);
        $this->assertSame(self::RUC_REAL, $guardado['ruc']);
    }

    public function test_sin_sesion_no_hay_acceso(): void
    {
        $this->withHeader('Accept', 'application/json')->getJson('/api/configuracion/fiscal')->assertUnauthorized();
        $this->putJson('/api/configuracion/fiscal', ['ruc' => self::RUC_REAL])->assertUnauthorized();
    }

    public function test_un_cliente_no_puede_ver_ni_cambiar_los_datos_fiscales(): void
    {
        $this->comoCliente()->getJson('/api/configuracion/fiscal')->assertForbidden();
        $this->comoCliente()->putJson('/api/configuracion/fiscal', ['ruc' => '20000000001'])->assertForbidden();

        $this->assertSame(self::RUC_REAL, Configuracion::leer(DatosFiscales::CLAVE)['ruc']);
    }

    public function test_el_admin_guarda_y_se_lee_de_la_base(): void
    {
        $this->comoAdmin()->putJson('/api/configuracion/fiscal', [
            'ruc'               => self::RUC_REAL,
            'direccion'         => '  Av. San Juan 100, Lima  ',
            'telefono'          => '987654321',
            'correo'            => 'boticas@sanjuan.pe',
            'horario'           => 'Lun a Dom 8:00 - 22:00',
            'igv'               => 18,
            'ancho_ticket'      => '58mm',
            'impresora_termica' => 'TICKET METRITO',
        ])->assertOk()
            ->assertJsonPath('direccion', 'Av. San Juan 100, Lima')
            ->assertJsonPath('ancho_ticket', '58mm');

        $guardado = Configuracion::leer(DatosFiscales::CLAVE);
        $this->assertSame('TICKET METRITO', $guardado['impresora_termica']);
        $this->assertSame(self::RAZON_REAL, $guardado['razon_social'], 'lo que no se envía no se toca');

        $this->app->forgetInstance(DatosFiscales::class);
        $this->comoAdmin()->getJson('/api/configuracion/fiscal')
            ->assertJsonPath('horario', 'Lun a Dom 8:00 - 22:00')
            ->assertJsonPath('impresora_termica', 'TICKET METRITO');
    }

    public function test_vaciar_un_campo_opcional_lo_devuelve_al_entorno(): void
    {
        $this->comoAdmin()->putJson('/api/configuracion/fiscal', ['direccion' => 'Av. Propia 1'])
            ->assertJsonPath('direccion', 'Av. Propia 1');

        $this->comoAdmin()->putJson('/api/configuracion/fiscal', ['direccion' => ''])
            ->assertOk()
            ->assertJsonPath('direccion', 'Jr. Del Entorno 456, Lima');
    }

    public function test_el_ruc_de_persona_natural_con_digito_correcto_es_valido(): void
    {
        $this->assertTrue(RucSunat::esValido(self::RUC_REAL));
        $this->assertTrue(RucSunat::esValido('20000000001'), 'emisor de homologación de la SUNAT');

        $this->comoAdmin()->putJson('/api/configuracion/fiscal', ['ruc' => self::RUC_REAL])
            ->assertOk()
            ->assertJsonPath('ruc', self::RUC_REAL);
    }

    public function test_un_ruc_con_digito_verificador_incorrecto_se_rechaza(): void
    {
        $this->assertFalse(RucSunat::esValido('10075148296'));

        $this->comoAdmin()->putJson('/api/configuracion/fiscal', ['ruc' => '10075148296'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ruc']);

        $this->assertSame(self::RUC_REAL, Configuracion::leer(DatosFiscales::CLAVE)['ruc']);
    }

    public function test_validaciones_de_forma(): void
    {
        $admin = $this->comoAdmin();

        foreach ([
            ['ruc' => '1007514829'],            // 10 dígitos
            ['ruc' => '30075148297'],           // prefijo inexistente
            ['ruc' => 'ABCDEFGHIJK'],
            ['razon_social' => ''],
            ['razon_social' => str_repeat('X', 151)],
            ['correo' => 'no-es-correo'],
            ['igv' => -1],
            ['igv' => 101],
            ['igv' => 'dieciocho'],
            ['ancho_ticket' => '70mm'],
            ['impresora_termica' => str_repeat('I', 121)],
        ] as $cuerpo) {
            $admin->putJson('/api/configuracion/fiscal', $cuerpo)
                ->assertUnprocessable()
                ->assertJsonValidationErrors([array_key_first($cuerpo)]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Migración idempotente                                               */
    /* ------------------------------------------------------------------ */

    public function test_la_migracion_es_idempotente_y_no_pisa_lo_editado(): void
    {
        $migracion = require database_path('migrations/2026_12_05_130000_registrar_datos_fiscales_del_emisor.php');

        Configuracion::query()->where('clave', DatosFiscales::CLAVE)->delete();
        $migracion->up();
        $this->assertSame(self::RUC_REAL, Configuracion::leer(DatosFiscales::CLAVE)['ruc']);

        /* El dueño cambia algo desde el panel; un nuevo despliegue no lo deshace. */
        $editado = Configuracion::leer(DatosFiscales::CLAVE);
        $editado['direccion'] = 'Av. Editada 9';
        Configuracion::guardar(DatosFiscales::CLAVE, $editado);

        $migracion->up();
        $migracion->up();

        $this->assertSame(1, Configuracion::query()->where('clave', DatosFiscales::CLAVE)->count());
        $this->assertSame('Av. Editada 9', Configuracion::leer(DatosFiscales::CLAVE)['direccion']);
    }

    /* ------------------------------------------------------------------ */
    /* PDF, QR, ticket y payload con el RUC real                           */
    /* ------------------------------------------------------------------ */

    public function test_pdf_y_qr_llevan_el_ruc_y_la_razon_social_reales(): void
    {
        $comprobante = $this->comprobante();
        $representacion = app(RepresentacionImpresa::class);

        $datos = $representacion->datos($comprobante);
        $this->assertSame(self::RUC_REAL, $datos['emisor']['ruc']);
        $this->assertSame(self::RAZON_REAL, $datos['emisor']['razon_social']);
        $this->assertStringStartsWith(self::RUC_REAL.'|03|B001|00000007|', $datos['qr']['cadena']);

        $html = view('pdf.comprobante', $datos)->render();
        $this->assertStringContainsString('RUC '.self::RUC_REAL, $html);
        $this->assertStringContainsString(self::RAZON_REAL, $html);
        $this->assertStringContainsString('IGV 18 %', $html);
        $this->assertStringNotContainsString('20123456789', $html);

        $this->comoAdmin()->getJson("/api/facturacion/documentos/{$comprobante->id}/qr")
            ->assertOk()
            ->assertJsonPath('campos.ruc', self::RUC_REAL);

        /* El nombre de los archivos y el sobre SOAP usan el mismo RUC. */
        $this->assertStringStartsWith(self::RUC_REAL.'-03-B001-', app(NombreArchivoSunat::class)->base($comprobante));
        config(['services.sunat.sol_usuario' => 'MODDATOS', 'services.sunat.sol_clave' => 'moddatos']);
        $this->assertSame(self::RUC_REAL.'MODDATOS', CredencialesSunat::desdeConfiguracion()->usuarioCompleto());
    }

    public function test_el_igv_configurado_es_el_que_se_imprime(): void
    {
        $this->comoAdmin()->putJson('/api/configuracion/fiscal', ['igv' => 10])->assertOk();
        $this->app->forgetInstance(DatosFiscales::class);

        $datos = app(RepresentacionImpresa::class)->datos($this->comprobante());

        $this->assertSame(10.0, $datos['totales']['porcentaje_igv']);
        $this->assertStringContainsString('IGV 10 %', view('pdf.comprobante', $datos)->render());
    }

    public function test_el_payload_al_firmante_lleva_el_emisor_de_los_datos_fiscales(): void
    {
        $payload = app(PayloadComprobante::class)->desde($this->comprobante());

        $this->assertSame([
            'ruc'              => self::RUC_REAL,
            'razon_social'     => self::RAZON_REAL,
            'nombre_comercial' => 'BOTICAS SAN JUAN',
            'direccion'        => 'AV. SANTA ROSA 103 URB. LOS PINOS S.J.L. LIMA LIMA',
        ], $payload['emisor']);
    }

    public function test_el_ticket_devuelve_lo_necesario_para_imprimir(): void
    {
        $this->comoAdmin()->putJson('/api/configuracion/fiscal', [
            'ancho_ticket'      => '58mm',
            'impresora_termica' => 'TICKET METRITO',
        ])->assertOk();
        $comprobante = $this->comprobante();

        $respuesta = $this->comoAdmin()->getJson("/api/facturacion/documentos/{$comprobante->id}/ticket")
            ->assertOk()
            ->assertJsonPath('emisor.ruc', self::RUC_REAL)
            ->assertJsonPath('emisor.razon_social', self::RAZON_REAL)
            ->assertJsonPath('emisor.nombre_comercial', 'BOTICAS SAN JUAN')
            ->assertJsonPath('comprobante.denominacion', 'BOLETA DE VENTA ELECTRÓNICA')
            ->assertJsonPath('comprobante.identificador', 'B001-00000007')
            ->assertJsonPath('comprobante.medio_pago', 'Efectivo')
            ->assertJsonPath('cliente.numero_documento', '45678912')
            ->assertJsonPath('items.0.cantidad', 2)
            ->assertJsonPath('items.0.importe', 23.6)
            ->assertJsonPath('totales.total', 31.6)
            ->assertJsonPath('totales.exonerada', 8)
            ->assertJsonPath('totales.porcentaje_igv', 18)
            ->assertJsonPath('importe_en_letras', 'SON: TREINTA Y UNO CON 60/100 SOLES')
            ->assertJsonPath('qr.campos.ruc', self::RUC_REAL)
            ->assertJsonPath('ancho_ticket', '58mm')
            ->assertJsonPath('impresora_termica', 'TICKET METRITO')
            ->assertJsonStructure([
                'emisor' => ['ruc', 'razon_social', 'nombre_comercial', 'direccion', 'telefono', 'email', 'horario'],
                'comprobante' => ['denominacion', 'serie', 'numero', 'identificador', 'fecha_emision', 'hora_emision', 'medio_pago'],
                'cliente' => ['tipo_documento', 'etiqueta_documento', 'numero_documento', 'nombre'],
                'items' => [['descripcion', 'cantidad', 'unidad', 'precio_unitario', 'importe']],
                'totales' => ['gravada', 'exonerada', 'inafecta', 'igv', 'porcentaje_igv', 'total'],
                'importe_en_letras', 'qr' => ['campos', 'cadena'], 'leyenda', 'consulta',
                'ancho_ticket', 'impresora_termica',
            ]);

        $this->assertStringStartsWith(self::RUC_REAL.'|03|B001|00000007|', $respuesta->json('qr.cadena'));
        $this->assertArrayNotHasKey('imagen', $respuesta->json('qr'), 'el ticket dibuja su propio QR');
    }

    public function test_el_ticket_sigue_la_misma_regla_de_propiedad_que_el_pdf(): void
    {
        $duenyo = $this->nuevoCliente();
        $comprobante = $this->comprobante($duenyo);

        $this->getJson("/api/facturacion/documentos/{$comprobante->id}/ticket")->assertUnauthorized();
        $this->comoCliente()->getJson("/api/facturacion/documentos/{$comprobante->id}/ticket")->assertForbidden();
        $this->comoCliente($duenyo)->getJson("/api/facturacion/documentos/{$comprobante->id}/ticket")
            ->assertOk()
            ->assertJsonPath('emisor.ruc', self::RUC_REAL);
    }

    /* ------------------------------------------------------------------ */

    /**
     * Boleta B001-7 por S/ 31.60: dos paracetamoles gravados a 11.80 y una
     * insulina exonerada a 8.00, cobrada en efectivo a un cliente con DNI.
     */
    private function comprobante(?Usuario $cliente = null): ComprobanteElectronico
    {
        $cliente ??= $this->nuevoCliente();

        $pedido = Pedido::create([
            'usuario_id'               => $cliente->id,
            'fecha_pedido'             => now(),
            'total'                    => 31.60,
            'subtotal_gravado'         => 20.00,
            'igv'                      => 3.60,
            'subtotal_exonerado'       => 8.00,
            'subtotal_inafecto'        => 0,
            'tasa_igv'                 => 0.18,
            'medio_pago'               => 'efectivo',
            'cliente_tipo_documento'   => 'dni',
            'estado'                   => 'confirmado',
        ]);

        $this->linea($pedido, $this->producto('PARACETAMOL', '10', '7750101'), 2, 11.80, '10');
        $this->linea($pedido, $this->producto('INSULINA', '20', '7750102'), 1, 8.00, '20');

        return ComprobanteElectronico::create([
            'pedido_id'         => $pedido->id,
            'tipo_comprobante'  => 'boleta',
            'serie'             => 'B001',
            'numero'            => 7,
            'cliente_nombre'    => 'Juana Pérez',
            'cliente_documento' => '45678912',
            'total'             => 31.60,
            'estado_sunat'      => 'pendiente',
            'fecha_emision'     => now(),
        ]);
    }

    private function producto(string $nombre, string $afectacion, string $codigoBarras): Producto
    {
        return Producto::create([
            'nombre'              => $nombre,
            'concentracion'       => '500 mg',
            'laboratorio'         => 'Lab',
            'presentacion'        => 'Caja',
            'tipo'                => 'medicamento',
            'categoria'           => 'General',
            'precio'              => 10,
            'stock'               => 100,
            'codigo_barras'       => $codigoBarras,
            'tipo_afectacion_igv' => $afectacion,
        ]);
    }

    private function linea(Pedido $pedido, Producto $producto, int $cantidad, float $precio, string $afectacion): void
    {
        PedidoDetalle::create([
            'pedido_id'           => $pedido->id,
            'producto_id'         => $producto->id,
            'unidad_venta'        => 'unidad',
            'factor_unidades'     => 1,
            'cantidad'            => $cantidad,
            'cantidad_unidades'   => $cantidad,
            'precio_unitario'     => $precio,
            'precio'              => $precio,
            'subtotal'            => round($precio * $cantidad, 2),
            'tipo_afectacion_igv' => $afectacion,
        ]);
    }
}
