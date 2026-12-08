<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cliente de mostrador identificado por DNI, RUC o carné de extranjería.
 *
 * No es una cuenta de la tienda web (eso es `Usuario`): no tiene correo
 * obligatorio ni contraseña. Sirve para no volver a digitar el nombre y la
 * dirección de quien ya compró antes.
 */
class Cliente extends Model
{
    public const TIPOS_DOCUMENTO = ['dni', 'ruc', 'ce'];

    protected $table = 'clientes';

    protected $fillable = [
        'tipo_documento',
        'numero_documento',
        'nombre',
        'direccion',
        'distrito',
        'provincia',
        'departamento',
        'ubigeo',
        'telefono',
        'correo',
        'estado_sunat',
        'condicion_sunat',
    ];

    /** Dirección en una línea, como la imprime un comprobante. */
    public function direccionCompleta(): string
    {
        return collect([$this->direccion, $this->distrito, $this->provincia, $this->departamento])
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn ($v) => $v !== '' && $v !== '-')
            ->implode(' - ');
    }
}
