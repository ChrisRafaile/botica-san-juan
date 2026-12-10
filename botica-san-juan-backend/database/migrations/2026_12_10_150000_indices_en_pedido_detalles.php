<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| Índices en las dos claves foráneas de pedido_detalles.
|
| PostgreSQL no crea índices para las claves foráneas por su cuenta, y
| pedido_detalles solo tenía la clave primaria: cargar los detalles de un pedido
| (historial, anulación, reportes) y buscar las ventas de un producto recorrían
| la tabla entera. Hoy es pequeña, pero crece con cada venta del POS.
|
| En producción ya se crearon a mano el 10-dic con CREATE INDEX CONCURRENTLY,
| con estos mismos nombres (los que Laravel les daría). Por eso todo va con IF
| NOT EXISTS: en Neon la migración no hace nada y en una base nueva los crea.
|
| CONCURRENTLY no puede ir dentro de una transacción; de ahí $withinTransaction.
| Así la tabla no se bloquea para escribir mientras se construye el índice.
*/
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS pedido_detalles_pedido_id_index ON pedido_detalles (pedido_id)');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS pedido_detalles_producto_id_index ON pedido_detalles (producto_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS pedido_detalles_producto_id_index');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS pedido_detalles_pedido_id_index');
    }
};
