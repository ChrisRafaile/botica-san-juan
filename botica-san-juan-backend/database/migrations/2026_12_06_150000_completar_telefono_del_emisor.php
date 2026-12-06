<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Teléfono del local en `datos_fiscales`.
 * ---------------------------------------------------------------------------
 * Es el que imprime el ticket del sistema anterior (ITICKET_FAC1). Como las
 * migraciones anteriores del emisor, solo completa el campo si está vacío: si
 * el dueño ya escribió otro número desde Configuración, se respeta.
 */
return new class extends Migration
{
    private const CLAVE = 'datos_fiscales';

    private const TELEFONO = '963341343';

    public function up(): void
    {
        $fila = DB::table('configuraciones')->where('clave', self::CLAVE)->first();
        if (! $fila) {
            return;
        }

        $valor = json_decode((string) $fila->valor, true) ?: [];
        if (trim((string) ($valor['telefono'] ?? '')) !== '') {
            return;
        }

        $valor['telefono'] = self::TELEFONO;
        DB::table('configuraciones')->where('clave', self::CLAVE)->update([
            'valor'      => json_encode($valor, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    /** No se deshace: para entonces el dueño pudo haber editado la fila. */
    public function down(): void
    {
    }
};
