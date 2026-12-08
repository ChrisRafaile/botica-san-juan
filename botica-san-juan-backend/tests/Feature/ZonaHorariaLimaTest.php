<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\Producto;
use App\Services\Sunat\PayloadComprobante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * La hora de emisión es la de Lima: en tickets, notas de venta, el payload
 * que arma el XML (IssueDate/IssueTime) y las ventas que llegan sin conexión.
 * Antes la aplicación corría en UTC y todo salía cinco horas adelantado.
 */
class ZonaHorariaLimaTest extends TestCase
{
    use RefreshDatabase;

    /** 23:44 UTC del 7 de diciembre = 18:44 en Lima. */
    private const INSTANTE_UTC = '2026-12-07 23:44:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::INSTANTE_UTC, 'UTC'));
    }

    private function producto(): Producto
    {
        $p = Producto::create([
            'nombre' => 'Prod '.Str::random(5), 'concentracion' => '', 'laboratorio' => 'Lab',
            'presentacion' => 'Caja', 'tipo' => 'UNIDAD', 'categoria' => 'General', 'precio' => 2.00, 'stock' => 10,
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'L1', 'cantidad_inicial' => 10, 'cantidad_actual' => 10,
            'fecha_vencimiento' => '2028-01-31', 'estado' => 'activo',
        ]);

        return $p;
    }

    public function test_la_aplicacion_y_la_sesion_de_postgres_estan_en_hora_de_lima(): void
    {
        $this->assertSame('America/Lima', config('app.timezone'));
        $this->assertSame('18:44', now()->format('H:i'));
        $this->assertSame('-05:00', now()->format('P'));

        $sesion = DB::selectOne("SELECT current_setting('TimeZone') AS zona, to_char(LOCALTIMESTAMP, 'HH24:MI') AS hora");
        $this->assertSame('America/Lima', $sesion->zona);
    }

    public function test_el_payload_del_xml_lleva_la_hora_de_lima_con_su_desfase(): void
    {
        $token = $this->crearAdministrador()->createToken('panel')->plainTextToken;
        $p = $this->producto();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/caja/abrir', ['monto_inicial' => 50])->assertCreated();
        $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'boleta',
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'efectivo', 'monto_recibido' => 5]],
        ])->assertCreated();

        $comprobante = ComprobanteElectronico::latest('id')->firstOrFail();
        $this->assertSame('2026-12-07 18:44', $comprobante->fecha_emision->format('Y-m-d H:i'));

        $payload = app(PayloadComprobante::class)->desde($comprobante);
        $this->assertSame('2026-12-07T18:44:00-05:00', $payload['fecha_emision']);
    }

    public function test_la_nota_de_venta_imprime_la_hora_de_lima(): void
    {
        $token = $this->crearAdministrador()->createToken('panel')->plainTextToken;
        $p = $this->producto();
        $api = $this->withHeader('Authorization', "Bearer {$token}");

        $api->postJson('/api/caja/abrir', ['monto_inicial' => 50])->assertCreated();
        $id = $api->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'efectivo', 'monto_recibido' => 5]],
        ])->assertCreated()->json('data.id');

        $api->getJson("/api/pos/ventas/{$id}/nota-venta/ticket")
            ->assertOk()
            ->assertJsonPath('comprobante.fecha_emision', '07/12/2026')
            ->assertJsonPath('comprobante.hora_emision', '18:44');
    }

    public function test_la_migracion_pasa_a_lima_una_fecha_guardada_en_utc(): void
    {
        $migracion = require database_path('migrations/2026_12_08_120000_fechas_guardadas_en_hora_de_lima.php');

        $p = $this->producto();
        // Como quedaban las fechas antes: la hora UTC sin zona.
        DB::table('productos')->where('id', $p->id)->update(['created_at' => self::INSTANTE_UTC]);

        $migracion->up();
        $this->assertSame('2026-12-07 18:44:00', (string) DB::table('productos')->where('id', $p->id)->value('created_at'));

        $migracion->down();
        $this->assertSame(self::INSTANTE_UTC, (string) DB::table('productos')->where('id', $p->id)->value('created_at'));
    }
}
