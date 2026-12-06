<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dirección del local e impresora de comprobantes en `datos_fiscales`.
 * ---------------------------------------------------------------------------
 * La migración que registró al emisor dejó ambos campos nulos porque aún no se
 * conocían. Ya se conocen: el local está en Av. Santa Rosa 103 y la POS-80C
 * imprime los comprobantes por la cola «F_ELECT METRITO».
 *
 * Como la anterior, viaja en una migración porque Render solo corre
 * `migrate --force`, y no pisa nada: completa un campo solo si está vacío. Si
 * el dueño ya escribió otra dirección u otra cola desde Configuración, se
 * respeta.
 */
return new class extends Migration
{
    private const CLAVE = 'datos_fiscales';

    private const COMPLETAR = [
        'direccion'         => 'Av. Santa Rosa 103, San Juan de Lurigancho, Lima',
        'impresora_termica' => 'F_ELECT METRITO',
    ];

    public function up(): void
    {
        $fila = DB::table('configuraciones')->where('clave', self::CLAVE)->first();
        if (! $fila) {
            return;
        }

        $valor = json_decode((string) $fila->valor, true) ?: [];
        $cambio = false;

        foreach (self::COMPLETAR as $campo => $dato) {
            if (trim((string) ($valor[$campo] ?? '')) === '') {
                $valor[$campo] = $dato;
                $cambio = true;
            }
        }

        if ($cambio) {
            DB::table('configuraciones')->where('clave', self::CLAVE)->update([
                'valor'      => json_encode($valor, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        }
    }

    /** No se deshace: para entonces el dueño pudo haber editado la fila. */
    public function down(): void
    {
    }
};
