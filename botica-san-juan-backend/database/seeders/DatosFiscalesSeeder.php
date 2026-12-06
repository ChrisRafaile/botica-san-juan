<?php

namespace Database\Seeders;

use App\Models\Configuracion;
use App\Services\DatosFiscales;
use Illuminate\Database\Seeder;

/**
 * Datos fiscales oficiales del emisor para una base local recién sembrada.
 *
 * Hace lo mismo que la migración `registrar_datos_fiscales_del_emisor`: solo
 * escribe si la clave no existe, así que correrlo sobre una base ya migrada (o
 * con datos editados desde el panel) no cambia nada.
 */
class DatosFiscalesSeeder extends Seeder
{
    public function run(): void
    {
        if (Configuracion::leer(DatosFiscales::CLAVE) !== null) {
            return;
        }

        Configuracion::guardar(DatosFiscales::CLAVE, DatosFiscales::OFICIALES);
    }
}
