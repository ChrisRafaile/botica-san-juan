<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Tarea programada minuto a minuto para liberar reservas de stock de pedidos web
 * que expiraron sin completar el pago con tarjeta.
 */
Schedule::command('pedidos:liberar-expirados')
    ->everyMinute()
    ->withoutOverlapping();

/*
 * Worker de colas sin proceso dedicado: en la capa gratuita de Render no hay
 * otro. Atiende `default` (envíos a SUNAT encolados: ventas offline
 * sincronizadas, `enviar-sunat-async`, reintentos) y `correos`. Antes solo
 * atendía `correos`, y lo encolado en `default` no salía nunca.
 * `--stop-when-empty` lo hace barato.
 */
Schedule::command('queue:work --queue=default,correos --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(5)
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
    ->between('07:00', '22:00')
    ->withoutOverlapping()
    ->name('notificaciones:alertas-inventario');

/*
 * Purga diaria de claves de idempotencia cuya vigencia de 24 horas haya expirado.
 */
Schedule::call(function () {
    \App\Models\ClaveIdempotencia::where('expira_en', '<', now())->delete();
})->daily()->name('idempotencia:purgar-vencidas');
