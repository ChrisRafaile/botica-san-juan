<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Horario de atención de la botica (hora de Lima). Fuera de él nadie compra ni
 * cobra, y las tareas que consultan PostgreSQL no se ejecutan: así Neon puede
 * suspender el cómputo de madrugada en vez de despertar cada minuto. Con la
 * base en el plan gratuito, consultarla minuto a minuto la mantenía activa las
 * 24 horas y agotaba la cuota mensual de cómputo.
 */
$horarioZona = 'America/Lima';  // antes de between(): fija la zona en que se compara la hora
$horarioInicio = '07:00';
$horarioFin = '23:00';

/*
 * Libera las reservas de stock de pedidos web que expiraron sin completar el
 * pago con tarjeta. Cada 10 minutos dentro del horario: una reserva vencida
 * puede tardar hasta 10 minutos en devolver su stock, y la que vence de noche
 * se libera en la primera pasada de las 07:00.
 */
Schedule::command('pedidos:liberar-expirados')
    ->everyTenMinutes()
    ->timezone($horarioZona)
    ->between($horarioInicio, $horarioFin)
    ->withoutOverlapping();

/*
 * Worker de colas sin proceso dedicado: en la capa gratuita de Render no hay
 * otro. Atiende `default` (envíos a SUNAT encolados: ventas offline
 * sincronizadas, `enviar-sunat-async`, reintentos) y `correos`.
 * `--stop-when-empty` lo hace barato: sale en cuanto la cola queda vacía, así
 * que no queda ningún proceso sondeando la tabla `jobs` entre pasadas. Cada 10
 * minutos dentro del horario; `--max-time=120` deja vaciar más trabajo por
 * pasada ahora que son menos frecuentes. Lo encolado de noche sale a las 07:00.
 */
Schedule::command('queue:work --queue=default,correos --stop-when-empty --max-time=120 --tries=3')
    ->everyTenMinutes()
    ->timezone($horarioZona)
    ->between($horarioInicio, $horarioFin)
    ->withoutOverlapping(10)
    ->when(fn () => config('queue.default') !== 'sync')
    ->name('correos:atender-cola');

/*
 * Aviso consolidado de inventario (stock crítico y lotes por vencer) para la
 * campanita del personal. Uno por día: la clave lleva la fecha, así que
 * ejecutarlo de nuevo no lo duplica. Cada 30 minutos de 07:00 a 22:00 (hora de
 * Lima): la primera pasada lo crea y las demás actualizan sus cifras si el
 * stock cambió. Son tres conteos: no pesa en la base.
 */
Schedule::command('notificaciones:alertas-inventario')
    ->everyThirtyMinutes()
    ->timezone($horarioZona)
    ->between('07:00', '22:00')
    ->withoutOverlapping()
    ->name('notificaciones:alertas-inventario');

/*
 * Purga diaria de claves de idempotencia cuya vigencia de 24 horas haya
 * expirado. Al abrir la botica y no a medianoche, para no despertar la base de
 * madrugada.
 */
Schedule::call(function () {
    \App\Models\ClaveIdempotencia::where('expira_en', '<', now())->delete();
})->dailyAt('07:05')->timezone($horarioZona)->name('idempotencia:purgar-vencidas');
