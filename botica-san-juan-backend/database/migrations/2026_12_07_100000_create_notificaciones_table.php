<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bandeja interna de avisos (la «campanita» del panel y del portal).
 *
 * Una fila POR DESTINATARIO, no una por aviso: así «leída» es un dato de cada
 * persona y no hay que cruzar tablas para saber qué le falta leer a quién.
 *
 * `clave_unica` sirve para no repetir el mismo aviso. El índice único es
 * compuesto con `usuario_id` y PostgreSQL deja pasar varios NULL, de modo que
 * los avisos que no necesitan deduplicarse simplemente no la llevan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notificaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->string('tipo', 40);
            $table->string('titulo', 150);
            $table->text('mensaje');
            $table->string('enlace', 255)->nullable();
            $table->string('nivel', 10)->default('info');
            $table->json('datos')->nullable();
            $table->string('clave_unica', 120)->nullable();
            $table->timestamp('leida_en')->nullable();
            $table->timestamps();

            $table->unique(['usuario_id', 'clave_unica']);
            $table->index(['usuario_id', 'leida_en']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificaciones');
    }
};
