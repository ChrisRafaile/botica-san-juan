<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Compra extends Model
{
    protected $table = 'compras';

    public const ESTADOS = ['borrador', 'emitida', 'recibida', 'anulada'];

    public const CONDICIONES_PAGO = ['contra_entrega', 'contado', 'credito'];

    protected $fillable = [
        'proveedor_id',
        'numero_compra',
        'numero_factura',
        'guia_remision',
        'fecha_compra',
        'fecha_vencimiento_pago',
        'condicion_pago',
        'precios_incluyen_igv',
        'subtotal',
        'igv',
        'estado',
        'total',
        'observaciones',
    ];

    protected $casts = [
        'fecha_compra' => 'date:Y-m-d',
        'fecha_vencimiento_pago' => 'date:Y-m-d',
        'precios_incluyen_igv' => 'boolean',
        'subtotal' => 'decimal:2',
        'igv' => 'decimal:2',
        'total' => 'decimal:2',
        'recibida_en' => 'datetime',
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(CompraDetalle::class)->orderBy('id');
    }

    /** Lotes que entraron con esta compra (también los de SYSVGES). */
    public function lotes(): HasMany
    {
        return $this->hasMany(Lote::class, 'compra_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    /** Solo un borrador se edita: lo recibido ya movió inventario. */
    public function editable(): bool
    {
        return in_array($this->estado, ['borrador', 'emitida'], true);
    }
}
