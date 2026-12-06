<?php

namespace Tests\Concerns;

use App\Services\DatosFiscales;

/**
 * Para las pruebas que fijan el emisor con `config(['company.*' => …])`.
 *
 * Desde que los datos fiscales viven en `configuraciones`, la migración
 * `registrar_datos_fiscales_del_emisor` deja en la base de pruebas el RUC
 * real (10075148297), que gana sobre `config/company.php`. Estas pruebas
 * comprueban otra cosa —el formato del nombre, la cadena del QR— con un RUC
 * ficticio, así que se les da un servicio sin nada guardado: cada campo cae a
 * la configuración que la propia prueba fijó, como antes.
 */
trait DatosFiscalesDesdeConfiguracion
{
    protected function usarDatosFiscalesDeConfiguracion(): void
    {
        $this->app->instance(DatosFiscales::class, new DatosFiscales([]));
    }
}
