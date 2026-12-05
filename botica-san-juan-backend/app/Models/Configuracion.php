<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un ajuste de la botica, guardado como JSON bajo una clave única.
 *
 * @property string $clave
 * @property array<string, mixed>|null $valor
 */
class Configuracion extends Model
{
    protected $table = 'configuraciones';

    protected $fillable = ['clave', 'valor'];

    protected $casts = ['valor' => 'array'];

    /** @return array<string, mixed>|null */
    public static function leer(string $clave): ?array
    {
        return static::query()->where('clave', $clave)->first()?->valor;
    }

    /** @param  array<string, mixed>  $valor */
    public static function guardar(string $clave, array $valor): void
    {
        static::query()->updateOrCreate(['clave' => $clave], ['valor' => $valor]);
    }
}
