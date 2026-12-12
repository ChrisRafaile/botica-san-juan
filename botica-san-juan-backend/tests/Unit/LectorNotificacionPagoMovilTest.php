<?php

namespace Tests\Unit;

use App\Services\PagosMoviles\LectorNotificacionPagoMovil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Textos con la forma de las notificaciones de Yape y Plin. Ninguna app
 * publica su formato, así que se cubren las variantes de redacción conocidas
 * y, sobre todo, los casos que NO deben aceptarse (pagos enviados, promos).
 */
class LectorNotificacionPagoMovilTest extends TestCase
{
    private LectorNotificacionPagoMovil $lector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lector = new LectorNotificacionPagoMovil();
    }

    public function test_yape_con_codigo_de_seguridad_de_diez_centimos(): void
    {
        $r = $this->lector->leer(
            'com.bcp.innovacxion.yapeapp',
            'Confirmación de Pago',
            'Yape! JUAN CARLOS PEREZ te envió un pago por S/ 0.10. El cód. de seguridad es: 427',
        );

        $this->assertSame([
            'billetera'        => 'yape',
            'monto'            => 0.10,
            'remitente'        => 'JUAN CARLOS PEREZ',
            'codigo_seguridad' => '427',
        ], $r);
    }

    public function test_yape_sin_codigo_y_con_nombre_abreviado(): void
    {
        $r = $this->lector->leer('com.bcp.innovacxion.yapeapp', 'Yape', 'Maria L. Quispe te envió un pago por S/ 5.50');

        $this->assertSame('yape', $r['billetera']);
        $this->assertSame(5.50, $r['monto']);
        $this->assertSame('Maria L. Quispe', $r['remitente']);
        $this->assertNull($r['codigo_seguridad']);
    }

    public function test_plin_en_la_app_de_un_banco(): void
    {
        $r = $this->lector->leer('pe.com.interbank.mobilebanking', 'Plin', 'LUIS ALBERTO RAMOS te ha plineado S/ 9.90');

        $this->assertSame(['plin', 9.90, 'LUIS ALBERTO RAMOS', null], array_values($r));
    }

    public function test_plin_con_el_remitente_al_final(): void
    {
        $r = $this->lector->leer('com.bbva.nxt_peru', 'Recibiste un Plin', 'Recibiste un Plin de S/ 2.00 de ANA TORRES.');

        $this->assertSame('plin', $r['billetera']);
        $this->assertSame(2.00, $r['monto']);
        $this->assertSame('ANA TORRES', $r['remitente']);
    }

    /** @return array<string, array{string, float}> */
    public static function montos(): array
    {
        return [
            'céntimos'           => ['S/ 0.10', 0.10],
            'sin decimales'      => ['S/ 8', 8.00],
            'con punto final'    => ['S/ 3.50.', 3.50],
            'S/. antiguo'        => ['S/. 7.20', 7.20],
            'coma decimal'       => ['S/ 12,50', 12.50],
            'miles con coma'     => ['S/ 1,250.00', 1250.00],
            'espacio duro'       => ["S/\u{00A0}4.00", 4.00],
            'pegado'             => ['S/6.30', 6.30],
        ];
    }

    #[DataProvider('montos')]
    public function test_lee_el_monto_en_sus_variantes(string $monto, float $esperado): void
    {
        $r = $this->lector->leer('com.bcp.innovacxion.yapeapp', null, "Pedro te envió un pago por {$monto}");

        $this->assertSame($esperado, $r['monto']);
    }

    public function test_un_pago_enviado_no_es_un_cobro(): void
    {
        $this->assertNull($this->lector->leer('com.bcp.innovacxion.yapeapp', 'Yape', 'Yapeaste S/ 3.00 a Rosa M.'));
    }

    public function test_una_promocion_con_monto_no_es_un_cobro(): void
    {
        $this->assertNull($this->lector->leer('com.bcp.innovacxion.yapeapp', 'Yape', 'Gana hasta S/ 50 en tu próxima recarga'));
    }

    public function test_un_aviso_de_otra_app_no_es_un_cobro(): void
    {
        $this->assertNull($this->lector->leer('com.whatsapp', 'Juan', 'Te envié S/ 5 por Yape, revisa'));
    }

    public function test_sin_monto_no_hay_cobro(): void
    {
        $this->assertNull($this->lector->leer('com.bcp.innovacxion.yapeapp', 'Yape', 'Juan te envió un pago'));
    }
}
