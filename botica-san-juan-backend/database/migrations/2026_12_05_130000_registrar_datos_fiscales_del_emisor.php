<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Datos fiscales reales del emisor en `configuraciones`.
 * ---------------------------------------------------------------------------
 * POR QUE UNA MIGRACION Y NO SOLO UN SEEDER
 *
 * El despliegue de Render corre `php artisan migrate --force` y nunca los
 * seeders. Para que Neon tenga el RUC de verdad en el próximo despliegue, sin
 * que nadie entre a la consola, el dato tiene que viajar en una migración.
 *
 * IDEMPOTENTE Y SIN PISAR
 *
 * Solo inserta si la clave no existe. Si el dueño ya guardó sus datos desde
 * Configuración, o si la migración se repite, no cambia nada: un despliegue
 * nunca debe deshacer lo que alguien escribió en el panel.
 *
 * Los valores van escritos aquí y no leídos de `DatosFiscales::OFICIALES`: una
 * migración es una foto del día en que se escribió y no debe cambiar si mañana
 * cambia la clase. Dirección, teléfono, correo y horario quedan nulos a
 * propósito: no se inventan, caen a COMPANY_* y el dueño los completa.
 */
return new class extends Migration
{
    private const CLAVE = 'datos_fiscales';

    public function up(): void
    {
        if (DB::table('configuraciones')->where('clave', self::CLAVE)->exists()) {
            return;
        }

        DB::table('configuraciones')->insert([
            'clave' => self::CLAVE,
            'valor' => json_encode([
                'ruc'               => '10075148297',
                'razon_social'      => 'RAFAILE ORUE RUTHERFORD LINCOLN',
                'nombre_comercial'  => 'BOTICAS SAN JUAN',
                'direccion'         => null,
                'telefono'          => null,
                'correo'            => null,
                'horario'           => null,
                'igv'               => 18,
                'ancho_ticket'      => '80mm',
                'impresora_termica' => null,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * No se borra nada al revertir: para entonces la fila puede llevar lo que
     * el dueño escribió en el panel, y perderlo por un rollback sería peor que
     * dejarla. Sin la fila, el sistema vuelve a COMPANY_* igualmente.
     */
    public function down(): void
    {
    }
};
