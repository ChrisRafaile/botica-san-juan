<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos de Yape y Plin que llegan al celular de la botica.
 *
 * QUÉ RESUELVE
 * Al cobrar con billetera, el vendedor tenía que mirar el celular para saber
 * si el pago entró, y un cliente podía enseñar una captura vieja o editada.
 * MacroDroid reenvía la notificación real de la app al webhook, se guarda
 * aquí, y el POS la ofrece al cobrar para vincularla a la venta.
 *
 * POR QUÉ `hash_unico`
 * Android puede volver a publicar la misma notificación (al actualizarse o al
 * reiniciar la app) y MacroDroid la reenvía otra vez. El índice único impide
 * que un mismo pago aparezca dos veces y se use en dos ventas.
 *
 * POR QUÉ COLUMNAS NUEVAS EN `pedido_pagos`
 * El remitente y el código de seguridad son la prueba de que ese cobro fue
 * real; quedan en la línea de pago para el arqueo sin tener que cruzar tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notificaciones_pago_movil', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->string('billetera', 10)->comment('yape o plin');
            $tabla->decimal('monto', 10, 2);
            $tabla->string('remitente', 120)->nullable();
            $tabla->string('codigo_seguridad', 3)->nullable()
                ->comment('Los 3 dígitos que muestra Yape; Plin no los envía');
            $tabla->text('texto_crudo');
            $tabla->char('hash_unico', 64)->unique();
            $tabla->string('estado', 12)->default('pendiente')
                ->comment('pendiente, vinculado, descartado');
            $tabla->foreignId('pedido_id')->nullable()->constrained('pedidos')->nullOnDelete();
            $tabla->timestamp('recibido_en');
            $tabla->timestamps();

            $tabla->index(['estado', 'recibido_en']);
        });

        Schema::table('pedido_pagos', function (Blueprint $tabla) {
            $tabla->string('remitente', 120)->nullable()->after('referencia');
            $tabla->string('codigo_seguridad', 3)->nullable()->after('remitente');
            $tabla->foreignId('notificacion_pago_movil_id')->nullable()->after('codigo_seguridad')
                ->constrained('notificaciones_pago_movil')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pedido_pagos', function (Blueprint $tabla) {
            $tabla->dropConstrainedForeignId('notificacion_pago_movil_id');
            $tabla->dropColumn(['remitente', 'codigo_seguridad']);
        });

        Schema::dropIfExists('notificaciones_pago_movil');
    }
};
