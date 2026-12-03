<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correspondencia entre los registros de SYSVGES (base sysvfarm) y los nuestros.
 *
 * El catálogo actual no guarda el `num_art` de SYSVGES y no debe guardarlo: es
 * un dato de la migración, no del producto. Sin esta tabla, volver a ejecutar
 * `legado:importar-sysvfarm` (para el corte final, o tras corregir un
 * emparejamiento) tendría que adivinar otra vez qué producto es cuál, y podría
 * adivinar distinto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legado_sysvfarm_mapeo', function (Blueprint $table) {
            $table->id();
            /* articulo, proveedor o compra */
            $table->string('entidad', 20);
            $table->unsignedBigInteger('id_legado');
            $table->unsignedBigInteger('id_destino');
            /* Cómo se decidió: mapeo, codigo_barras, nombre, ruc, creado. Sirve
               para auditar y para deshacer solo lo dudoso. */
            $table->string('metodo', 20);
            $table->timestamps();

            $table->unique(['entidad', 'id_legado'], 'legado_sysvfarm_entidad_legado_unique');
            $table->index(['entidad', 'id_destino'], 'legado_sysvfarm_entidad_destino_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legado_sysvfarm_mapeo');
    }
};
