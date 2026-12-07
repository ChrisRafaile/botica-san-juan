<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aviso de la bandeja interna para UNA persona.
 *
 * No se crea con `create()` desde los controladores: pasa por
 * `App\Services\Notificaciones\Notificador`, que decide destinatarios,
 * deduplica y se asegura de que un fallo aquí no tumbe la operación que lo
 * provocó.
 */
class Notificacion extends Model
{
    protected $table = 'notificaciones';

    public const NIVEL_INFO = 'info';

    public const NIVEL_AVISO = 'aviso';

    public const NIVEL_CRITICO = 'critico';

    public const NIVELES = [self::NIVEL_INFO, self::NIVEL_AVISO, self::NIVEL_CRITICO];

    /* Tipos estables: el portal elige el icono por el tipo. */
    public const TIPO_PEDIDO_NUEVO = 'pedido_nuevo';

    public const TIPO_RECETA_PENDIENTE = 'receta_pendiente';

    public const TIPO_SUNAT_RECHAZO = 'sunat_rechazo';

    public const TIPO_STOCK_CRITICO = 'stock_critico';

    public const TIPO_CAJA_MONTO_INICIAL = 'caja_monto_inicial';

    public const TIPO_CAJA_DIFERENCIA = 'caja_diferencia';

    public const TIPO_PEDIDO_ESTADO = 'pedido_estado';

    public const TIPO_RECETA_REVISADA = 'receta_revisada';

    public const TIPO_COMPROBANTE_EMITIDO = 'comprobante_emitido';

    protected $fillable = [
        'usuario_id', 'tipo', 'titulo', 'mensaje', 'enlace',
        'nivel', 'datos', 'clave_unica', 'leida_en',
    ];

    protected $casts = [
        'datos' => 'array',
        'leida_en' => 'datetime',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function scopeDe(Builder $query, int $usuarioId): Builder
    {
        return $query->where('usuario_id', $usuarioId);
    }

    public function scopeNoLeidas(Builder $query): Builder
    {
        return $query->whereNull('leida_en');
    }

    /** Forma pública del aviso: la que consume la campanita. */
    public function comoArreglo(): array
    {
        return [
            'id' => $this->id,
            'tipo' => $this->tipo,
            'titulo' => $this->titulo,
            'mensaje' => $this->mensaje,
            'enlace' => $this->enlace,
            'nivel' => $this->nivel,
            'leida' => $this->leida_en !== null,
            'creada_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
