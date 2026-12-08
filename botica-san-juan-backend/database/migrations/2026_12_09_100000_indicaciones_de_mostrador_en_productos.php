<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indicaciones o dosis rápida del producto.
 * ---------------------------------------------------------------------------
 * Lo que el boticario le dice al cliente en el mostrador ("1 tableta cada
 * 8 horas, después de comer") y que el POS muestra al buscar el producto.
 * Nullable: ningún producto existente lo necesita para seguir vendiéndose.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->string('indicaciones', 500)->nullable()->after('principio_activo');
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropColumn('indicaciones');
        });
    }
};
