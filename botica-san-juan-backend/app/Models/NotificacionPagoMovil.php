<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un aviso de Yape o Plin recibido en el celular de la botica.
 *
 * El texto crudo se guarda tal cual llegó: si el formato de la app cambia y el
 * monto o el remitente salen mal, el original permite revisar qué pasó.
 */
class NotificacionPagoMovil extends Model
{
    protected $table = 'notificaciones_pago_movil';

    public const PENDIENTE = 'pendiente';
    public const VINCULADO = 'vinculado';
    public const DESCARTADO = 'descartado';

    public const ESTADOS = [self::PENDIENTE, self::VINCULADO, self::DESCARTADO];

    protected $fillable = [
        'billetera', 'monto', 'remitente', 'codigo_seguridad', 'texto_crudo',
        'hash_unico', 'estado', 'pedido_id', 'recibido_en',
    ];

    protected function casts(): array
    {
        return [
            'monto'       => 'decimal:2',
            'recibido_en' => 'datetime',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    public function scopePendientes(Builder $query): Builder
    {
        return $query->where('estado', self::PENDIENTE);
    }

    /** Pendientes llegados en los últimos `$minutos`, el más reciente primero. */
    public function scopeRecientes(Builder $query, int $minutos): Builder
    {
        return $query->pendientes()
            ->where('recibido_en', '>=', now()->subMinutes($minutos))
            ->orderByDesc('recibido_en')
            ->orderByDesc('id');
    }
}
