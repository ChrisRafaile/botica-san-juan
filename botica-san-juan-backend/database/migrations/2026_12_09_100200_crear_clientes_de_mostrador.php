<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clientes de mostrador.
 * ---------------------------------------------------------------------------
 * Hasta ahora el cliente de una venta vivía solo dentro del pedido
 * (`pedidos.cliente_*`) y la tabla `usuarios` es para las cuentas de la
 * tienda web, que exigen correo y contraseña. Quien compra en el mostrador
 * con su DNI o el RUC de su empresa no tiene cuenta: esta tabla lo recuerda
 * para no volver a digitarlo, con la dirección que devuelve SUNAT.
 *
 * El documento es único por tipo: un mismo número no puede ser dos clientes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->string('tipo_documento', 10);
            $table->string('numero_documento', 15);
            $table->string('nombre', 255);
            $table->string('direccion', 255)->nullable();
            $table->string('distrito', 100)->nullable();
            $table->string('provincia', 100)->nullable();
            $table->string('departamento', 100)->nullable();
            $table->string('ubigeo', 6)->nullable();
            $table->string('telefono', 30)->nullable();
            $table->string('correo', 150)->nullable();
            /* Estado y condición del contribuyente según SUNAT (ACTIVO / HABIDO). */
            $table->string('estado_sunat', 30)->nullable();
            $table->string('condicion_sunat', 30)->nullable();
            $table->timestamps();

            $table->unique(['tipo_documento', 'numero_documento'], 'clientes_documento_unique');
            $table->index('nombre', 'clientes_nombre_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clientes');
    }
};
