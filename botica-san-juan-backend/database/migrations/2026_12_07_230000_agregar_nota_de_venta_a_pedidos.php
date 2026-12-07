<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nota de venta del mostrador: serie y número propios en el pedido.
 * ---------------------------------------------------------------------------
 * La nota de venta no es un comprobante de pago: no va a la SUNAT, no tiene
 * XML ni CDR, y por eso no vive en `comprobantes_electronicos`. Su número
 * (NV01-0000001) se guarda en el mismo pedido. El contador de la serie es una
 * fila más de `series_comprobante`, bloqueada igual que la B001, para que dos
 * cajas cobrando a la vez nunca repitan un número.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('nota_venta_serie', 4)->nullable()->after('nota_contingencia');
            $table->unsignedInteger('nota_venta_numero')->nullable()->after('nota_venta_serie');
            $table->unique(['nota_venta_serie', 'nota_venta_numero'], 'pedidos_nota_venta_unique');
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropUnique('pedidos_nota_venta_unique');
            $table->dropColumn(['nota_venta_serie', 'nota_venta_numero']);
        });
    }
};
