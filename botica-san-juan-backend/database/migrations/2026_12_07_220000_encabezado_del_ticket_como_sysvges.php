<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Encabezado del ticket igual al del sistema anterior (SYSVGES).
 * ---------------------------------------------------------------------------
 * El ticket de SYSVGES imprime la dirección completa con la urbanización y el
 * correo de la botica. La fila `datos_fiscales` tenía una dirección abreviada
 * y el correo vacío, así que el papel nuevo no se parecía al que los clientes
 * conocen.
 *
 * Igual que las anteriores, viaja en una migración porque Render solo corre
 * `migrate --force`, y no pisa lo que el dueño haya escrito: la dirección se
 * cambia solo si está vacía o sigue siendo la abreviada que dejó la migración
 * del 6 de diciembre, y el correo solo si está vacío.
 */
return new class extends Migration
{
    private const CLAVE = 'datos_fiscales';

    private const DIRECCION_ANTERIOR = 'Av. Santa Rosa 103, San Juan de Lurigancho, Lima';

    private const DIRECCION = 'AV. SANTA ROSA 103 URB. LOS PINOS S.J.L. LIMA LIMA';

    private const CORREO = 'boticassanjuan16@gmail.com';

    public function up(): void
    {
        $fila = DB::table('configuraciones')->where('clave', self::CLAVE)->first();
        if (! $fila) {
            return;
        }

        $valor = json_decode((string) $fila->valor, true) ?: [];
        $cambio = false;

        $direccion = trim((string) ($valor['direccion'] ?? ''));
        if ($direccion === '' || $direccion === self::DIRECCION_ANTERIOR) {
            $valor['direccion'] = self::DIRECCION;
            $cambio = true;
        }

        if (trim((string) ($valor['correo'] ?? '')) === '') {
            $valor['correo'] = self::CORREO;
            $cambio = true;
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
