<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras con los datos que pide la cabecera de SYSVGES.
 * ---------------------------------------------------------------------------
 *  - tipo_documento: factura, liquidación, boleta o guía de remisión.
 *  - fecha_ingreso: el día que la mercadería llegó a la botica, que no
 *    siempre es la fecha de emisión de la factura.
 *  - descuento global (por % o en soles), percepción y flete: ajustan lo que
 *    se paga al proveedor sin tocar el cálculo de cada línea.
 *
 * Todo tiene valor por defecto: las compras ya registradas siguen igual
 * (factura, sin descuento, percepción ni flete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->string('tipo_documento', 20)->default('factura')->after('numero_compra');
            $table->date('fecha_ingreso')->nullable()->after('fecha_compra');
            $table->string('descuento_tipo', 10)->default('pct')->after('igv');
            $table->decimal('descuento_valor', 12, 2)->default(0)->after('descuento_tipo');
            $table->decimal('descuento_monto', 12, 2)->default(0)->after('descuento_valor');
            $table->decimal('percepcion_pct', 5, 2)->default(0)->after('descuento_monto');
            $table->decimal('percepcion_monto', 12, 2)->default(0)->after('percepcion_pct');
            $table->decimal('flete', 12, 2)->default(0)->after('percepcion_monto');
        });
    }

    public function down(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->dropColumn([
                'tipo_documento', 'fecha_ingreso', 'descuento_tipo', 'descuento_valor',
                'descuento_monto', 'percepcion_pct', 'percepcion_monto', 'flete',
            ]);
        });
    }
};
