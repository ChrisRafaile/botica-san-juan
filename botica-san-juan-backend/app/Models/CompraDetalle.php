<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ítem de una factura de compra. Ver CompraService. */
class CompraDetalle extends Model
{
    protected $table = 'compra_detalles';

    protected $fillable = [
        'compra_id', 'producto_id', 'cantidad', 'factor', 'unidades',
        'codigo_lote', 'fecha_vencimiento', 'costo_unitario', 'descuento_pct',
        'valor', 'igv', 'importe', 'costo_unitario_base', 'precio_venta', 'lote_id',
    ];

    protected $casts = [
        'cantidad' => 'integer',
        'factor' => 'integer',
        'unidades' => 'integer',
        'fecha_vencimiento' => 'date:Y-m-d',
        'costo_unitario' => 'decimal:4',
        'descuento_pct' => 'decimal:2',
        'valor' => 'decimal:2',
        'igv' => 'decimal:2',
        'importe' => 'decimal:2',
        'costo_unitario_base' => 'decimal:4',
        'precio_venta' => 'decimal:2',
    ];

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }
}
