<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras con los datos de la factura del proveedor.
 * ---------------------------------------------------------------------------
 * Hasta ahora una compra era solo cabecera (número, fecha, total). Para
 * registrar una factura real hace falta su número, la guía de remisión, la
 * condición de pago y, sobre todo, sus ítems: cuántas cajas de qué producto,
 * cuántas unidades trae cada caja, el lote y el vencimiento. Al recibir la
 * compra, cada ítem entra al inventario en su lote.
 *
 * Todo lo nuevo es nullable o tiene valor por defecto: las 469 compras
 * históricas importadas de SYSVGES siguen válidas sin tocarlas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->string('numero_factura', 30)->nullable()->after('numero_compra');
            $table->string('guia_remision', 30)->nullable()->after('numero_factura');
            $table->date('fecha_vencimiento_pago')->nullable()->after('fecha_compra');
            $table->string('condicion_pago', 20)->default('contado')->after('fecha_vencimiento_pago');
            /* Si los costos de los ítems se digitaron con IGV (como vienen en
               la columna "precio" de la factura) o sin él (valor de venta). */
            $table->boolean('precios_incluyen_igv')->default(true)->after('condicion_pago');
            $table->decimal('subtotal', 12, 2)->nullable()->after('precios_incluyen_igv');
            $table->decimal('igv', 12, 2)->nullable()->after('subtotal');
            $table->timestamp('recibida_en')->nullable()->after('estado');
            $table->foreignId('usuario_id')->nullable()->after('recibida_en')->constrained('usuarios')->nullOnDelete();

            $table->index('numero_factura', 'compras_numero_factura_index');
            $table->index(['estado', 'fecha_compra'], 'compras_estado_fecha_index');
        });

        Schema::create('compra_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('compras')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();

            /* Lo que dice la factura: 1 caja; y cuántas unidades base trae
               cada una: 28. Al inventario entran cantidad × factor = 28. */
            $table->unsignedInteger('cantidad');
            $table->unsignedInteger('factor')->default(1);
            $table->unsignedInteger('unidades');

            $table->string('codigo_lote', 60)->nullable();
            $table->date('fecha_vencimiento')->nullable();

            /* Costo por presentación tal como se digitó (con o sin IGV según
               la cabecera) y el descuento de la línea. */
            $table->decimal('costo_unitario', 12, 4);
            $table->decimal('descuento_pct', 5, 2)->default(0);
            /* Valor de la línea sin IGV, su IGV y el importe con IGV. */
            $table->decimal('valor', 12, 2);
            $table->decimal('igv', 12, 2)->default(0);
            $table->decimal('importe', 12, 2);
            /* Lo que cuesta cada unidad base, con IGV: es lo que se guarda en
               el lote para el margen y la valorización. */
            $table->decimal('costo_unitario_base', 12, 4);

            /* Precio de venta al público nuevo, si cambió con esta compra. */
            $table->decimal('precio_venta', 10, 2)->nullable();

            $table->foreignId('lote_id')->nullable()->constrained('lotes')->nullOnDelete();
            $table->timestamps();

            $table->index(['producto_id', 'compra_id'], 'compra_detalles_producto_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compra_detalles');

        Schema::table('compras', function (Blueprint $table) {
            $table->dropIndex('compras_numero_factura_index');
            $table->dropIndex('compras_estado_fecha_index');
            $table->dropConstrainedForeignId('usuario_id');
            $table->dropColumn([
                'numero_factura', 'guia_remision', 'fecha_vencimiento_pago', 'condicion_pago',
                'precios_incluyen_igv', 'subtotal', 'igv', 'recibida_en',
            ]);
        });
    }
};
