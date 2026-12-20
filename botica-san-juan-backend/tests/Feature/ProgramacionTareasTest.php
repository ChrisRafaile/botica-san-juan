<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Las tareas programadas que consultan PostgreSQL corren cada 10 minutos y solo
 * dentro del horario de atención (07:00 a 23:00, hora de Lima), para que la
 * base pueda suspender el cómputo de madrugada.
 */
class ProgramacionTareasTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * between() de Laravel toma la hora actual al definir la tarea (en
     * producción, cada `schedule:run` vuelve a cargar routes/console.php), así
     * que la app se reconstruye después de fijar la hora.
     */
    private function a_las(string $hora): void
    {
        Carbon::setTestNow(Carbon::parse($hora, 'America/Lima'));
        $this->refreshApplication();
        config(['queue.default' => 'database']);
    }

    private function tarea(string $fragmento): Event
    {
        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, $fragmento)
                || $e->description === $fragmento);

        $this->assertNotNull($evento, "No se encontró la tarea programada «{$fragmento}»");

        return $evento;
    }

    public static function tareasDeBase(): array
    {
        return [
            'liberar reservas vencidas' => ['pedidos:liberar-expirados'],
            'worker de colas' => ['queue:work'],
        ];
    }

    /** @dataProvider tareasDeBase */
    public function test_corre_cada_diez_minutos_en_hora_de_lima(string $fragmento): void
    {
        $evento = $this->tarea($fragmento);

        $this->assertSame('*/10 * * * *', $evento->expression);
        $this->assertSame('America/Lima', (string) $evento->timezone);
    }

    /** @dataProvider tareasDeBase */
    public function test_no_corre_fuera_del_horario_de_atencion(string $fragmento): void
    {
        foreach (['2026-12-20 03:00:00', '2026-12-20 06:50:00', '2026-12-20 23:10:00'] as $hora) {
            $this->a_las($hora);
            $this->assertFalse($this->tarea($fragmento)->filtersPass($this->app), "No debía correr a las {$hora} (Lima)");
        }

        foreach (['2026-12-20 07:00:00', '2026-12-20 13:30:00', '2026-12-20 22:50:00'] as $hora) {
            $this->a_las($hora);
            $this->assertTrue($this->tarea($fragmento)->filtersPass($this->app), "Debía correr a las {$hora} (Lima)");
        }
    }

    public function test_el_worker_sale_cuando_la_cola_queda_vacia(): void
    {
        $this->assertStringContainsString('--stop-when-empty', (string) $this->tarea('queue:work')->command);
    }

    public function test_ninguna_tarea_corre_de_madrugada(): void
    {
        $this->a_las('2026-12-20 03:00:00');

        $debidas = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (Event $e) => $e->isDue($this->app) && $e->filtersPass($this->app))
            ->map(fn (Event $e) => $e->description ?: $e->command)
            ->values()
            ->all();

        $this->assertSame([], $debidas);
    }
}
