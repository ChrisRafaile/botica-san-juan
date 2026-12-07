<?php

namespace App\Services\Notificaciones;

use App\Models\Notificacion;
use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reparte avisos de la bandeja interna.
 * ---------------------------------------------------------------------------
 * TRES REGLAS QUE NO SE NEGOCIAN
 *
 *  1. Nunca rompe el flujo principal. Un pedido confirmado, una receta subida
 *     o una caja cerrada valen más que el aviso que generan: si escribir la
 *     notificación falla, se deja constancia en el log y la operación sigue.
 *
 *  2. Se escribe DESPUÉS del commit. Avisar de un pedido que luego se revierte
 *     por falta de stock es mandar al personal a preparar algo que no existe.
 *     `DB::afterCommit` descarta el aviso si la transacción no llega a buen
 *     puerto; fuera de una transacción se ejecuta en el acto.
 *
 *  3. Una fila por destinatario, deduplicada por `clave_unica`. El índice
 *     único (usuario_id, clave_unica) y `insertOrIgnore` hacen que repetir el
 *     mismo aviso —un reintento de la cola, un doble clic— no lo duplique.
 */
class Notificador
{
    /**
     * Roles con acceso al panel. Hoy la base solo admite 'administrador', pero
     * el asistente ya contempla 'farmaceutico' y aquí se sigue la misma regla
     * para no tener dos definiciones de «personal».
     */
    public const ROLES_PERSONAL = ['administrador', 'farmaceutico'];

    public const ROLES_ADMINISTRACION = ['administrador'];

    /** Todo el personal del panel: dueño, administradores y farmacéuticos. */
    public function aPersonal(
        string $tipo,
        string $titulo,
        string $mensaje,
        ?string $enlace = null,
        string $nivel = Notificacion::NIVEL_INFO,
        array $datos = [],
        ?string $claveUnica = null,
    ): void {
        $this->despachar(
            fn () => $this->idsPorRol(self::ROLES_PERSONAL),
            compact('tipo', 'titulo', 'mensaje', 'enlace', 'nivel', 'datos', 'claveUnica'),
        );
    }

    /** Solo administración: SUNAT y caja, que son dinero y fisco. */
    public function aAdministradores(
        string $tipo,
        string $titulo,
        string $mensaje,
        ?string $enlace = null,
        string $nivel = Notificacion::NIVEL_INFO,
        array $datos = [],
        ?string $claveUnica = null,
    ): void {
        $this->despachar(
            fn () => $this->idsPorRol(self::ROLES_ADMINISTRACION),
            compact('tipo', 'titulo', 'mensaje', 'enlace', 'nivel', 'datos', 'claveUnica'),
        );
    }

    /** Una persona concreta (normalmente el cliente dueño del pedido). */
    public function aUsuario(
        Usuario|int $usuario,
        string $tipo,
        string $titulo,
        string $mensaje,
        ?string $enlace = null,
        string $nivel = Notificacion::NIVEL_INFO,
        array $datos = [],
        ?string $claveUnica = null,
    ): void {
        $id = $usuario instanceof Usuario ? (int) $usuario->id : (int) $usuario;

        $this->despachar(
            fn () => $id > 0 ? [$id] : [],
            compact('tipo', 'titulo', 'mensaje', 'enlace', 'nivel', 'datos', 'claveUnica'),
        );
    }

    /**
     * @param  callable(): array<int, int>  $destinatarios
     * @param  array{tipo:string, titulo:string, mensaje:string, enlace:?string, nivel:string, datos:array, claveUnica:?string}  $aviso
     */
    private function despachar(callable $destinatarios, array $aviso): void
    {
        try {
            DB::afterCommit(function () use ($destinatarios, $aviso) {
                try {
                    $this->escribir($destinatarios(), $aviso);
                } catch (Throwable $e) {
                    $this->registrarFallo($aviso['tipo'], $e);
                }
            });
        } catch (Throwable $e) {
            $this->registrarFallo($aviso['tipo'], $e);
        }
    }

    /** @param array<int, int> $ids */
    private function escribir(array $ids, array $aviso): void
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === []) {
            return;
        }

        $nivel = in_array($aviso['nivel'], Notificacion::NIVELES, true)
            ? $aviso['nivel']
            : Notificacion::NIVEL_INFO;
        $ahora = now();
        $datos = $aviso['datos'] === [] ? null : json_encode($aviso['datos'], JSON_UNESCAPED_UNICODE);

        $filas = array_map(fn (int $id) => [
            'usuario_id' => $id,
            'tipo' => mb_substr($aviso['tipo'], 0, 40),
            'titulo' => mb_substr($aviso['titulo'], 0, 150),
            'mensaje' => $aviso['mensaje'],
            'enlace' => $aviso['enlace'] !== null ? mb_substr($aviso['enlace'], 0, 255) : null,
            'nivel' => $nivel,
            'datos' => $datos,
            'clave_unica' => $aviso['claveUnica'] !== null ? mb_substr($aviso['claveUnica'], 0, 120) : null,
            'leida_en' => null,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ], $ids);

        /* En su propia transacción (un SAVEPOINT si ya hay una abierta): en
           PostgreSQL un error a medias deja abortada la transacción entera, y
           el aviso no puede arrastrar consigo a quien lo provocó. */
        DB::transaction(fn () => Notificacion::query()->insertOrIgnore($filas));
    }

    /** @return array<int, int> */
    private function idsPorRol(array $roles): array
    {
        return Usuario::query()
            ->whereIn('rol', $roles)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function registrarFallo(string $tipo, Throwable $e): void
    {
        // Solo la clase y el tipo: el mensaje de la excepción puede arrastrar
        // datos del cliente incrustados en el texto del aviso.
        Log::warning('No se pudo registrar la notificación interna', [
            'tipo' => $tipo,
            'excepcion' => $e::class,
        ]);
    }
}
