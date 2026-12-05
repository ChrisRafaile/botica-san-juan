<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ComprobanteElectronico extends Model
{
    protected $table = 'comprobantes_electronicos';

    protected $fillable = [
        'pedido_id',
        'tipo_comprobante',
        'serie',
        'numero',
        'cliente_nombre',
        'cliente_documento',
        'total',
        'monto_comision',
        'estado_comision',
        'estado_sunat',
        'codigo_respuesta_sunat',
        'sunat_ticket',
        'sunat_payload',
        'sunat_response',
        'mensaje_sunat',
        'fecha_emision',
        'fecha_envio_sunat',
        'hash_documento',
        'xml_path',
        'anulado_en',
        'motivo_anulacion',

        /* Constancia de recepcion. El documento vive en disco; aqui queda su
           rastro. Ver app/Services/Sunat/ConstanciaRecepcion.php. */
        'cdr_path',
        'cdr_recibido_en',
        'cdr_hash',

        /* Respaldo en base: el disco de Render es efimero. Ver
           app/Services/Sunat/RespaldoComprobante.php. */
        'xml_firmado',
        'xml_firmado_sha256',
        'cdr_zip_base64',
        'envio_en_curso_desde',
    ];

    /* Los binarios no viajan en una serializacion accidental (logs, toArray
       en una respuesta JSON): se descargan por sus endpoints. */
    protected $hidden = [
        'xml_firmado',
        'cdr_zip_base64',
    ];

    protected $casts = [
        'total' => 'decimal:2',
        'monto_comision' => 'decimal:2',
        'sunat_payload' => 'array',
        'sunat_response' => 'array',
        'fecha_emision' => 'datetime',
        'fecha_envio_sunat' => 'datetime',
        'cdr_recibido_en' => 'datetime',
        'envio_en_curso_desde' => 'datetime',
        'anulado_en' => 'datetime',
    ];

    public function pedido()
    {
        return $this->belongsTo(Pedido::class, 'pedido_id');
    }

    public function comisiones(): HasMany
    {
        return $this->hasMany(Comision::class, 'comprobante_electronico_id');
    }
}
