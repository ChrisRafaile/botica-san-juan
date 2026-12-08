<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las fechas con hora pasan de UTC a hora de Lima.
 * ---------------------------------------------------------------------------
 * Hasta la v1.0.6 la aplicación corría en UTC, así que toda columna
 * `timestamp without time zone` tiene la hora UTC (una venta de las 18:44 en
 * Lima quedó como 23:44). Ahora la aplicación corre en America/Lima: sin esta
 * conversión, esos registros se leerían como hora de Lima y se verían cinco
 * horas adelantados.
 *
 * Se convierten todas las columnas de ese tipo del esquema público con
 * (c AT TIME ZONE 'UTC') AT TIME ZONE 'America/Lima', que no depende de la
 * zona de la sesión. Las `timestamp with time zone` guardan el instante
 * exacto y no se tocan; las de tipo `date` tampoco.
 *
 * Corre una sola vez (tabla migrations). Antes de aplicarla en producción se
 * creó la rama de respaldo pre-tz-lima en Neon.
 */
return new class extends Migration
{
    private const ORIGEN = 'UTC';

    private const DESTINO = 'America/Lima';

    public function up(): void
    {
        $this->convertir(self::ORIGEN, self::DESTINO);
    }

    public function down(): void
    {
        $this->convertir(self::DESTINO, self::ORIGEN);
    }

    private function convertir(string $desde, string $hacia): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $columnas = DB::select(<<<'SQL'
            SELECT c.table_name, c.column_name
            FROM information_schema.columns c
            JOIN information_schema.tables t
              ON t.table_schema = c.table_schema AND t.table_name = c.table_name
            WHERE c.table_schema = 'public'
              AND t.table_type = 'BASE TABLE'
              AND c.data_type = 'timestamp without time zone'
            ORDER BY c.table_name, c.column_name
        SQL);

        $porTabla = [];
        foreach ($columnas as $c) {
            $porTabla[$c->table_name][] = $c->column_name;
        }

        foreach ($porTabla as $tabla => $campos) {
            $asignaciones = implode(', ', array_map(
                fn (string $campo) => sprintf(
                    '"%1$s" = ("%1$s" AT TIME ZONE %2$s) AT TIME ZONE %3$s',
                    $campo,
                    DB::getPdo()->quote($desde),
                    DB::getPdo()->quote($hacia),
                ),
                $campos,
            ));

            DB::statement(sprintf('UPDATE "%s" SET %s', $tabla, $asignaciones));
        }
    }
};
