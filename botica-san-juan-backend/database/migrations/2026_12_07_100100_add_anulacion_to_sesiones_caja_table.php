<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación de una apertura de caja errónea.
 *
 * `estado` ya es un varchar libre, así que 'anulada' entra sin tocarlo. Lo que
 * falta es el rastro: cuándo y quién. La fila NO se borra nunca; una apertura
 * anulada sigue en el historial para que se vea que existió.
 *
 * El índice único parcial (una sesión 'abierta' por cajero) no cambia: al
 * pasar a 'anulada' la fila sale de él y el cajero puede volver a abrir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sesiones_caja', function (Blueprint $table) {
            $table->timestamp('anulada_en')->nullable()->after('cerrada_en');
            $table->foreignId('anulada_por')->nullable()->after('anulada_en')
                ->constrained('usuarios')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sesiones_caja', function (Blueprint $table) {
            $table->dropConstrainedForeignId('anulada_por');
            $table->dropColumn('anulada_en');
        });
    }
};
