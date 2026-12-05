<?php

use App\Services\Sunat\RespaldoComprobante;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Respaldo en base del XML firmado y del CDR.
 * ---------------------------------------------------------------------------
 * El disco de Render es efímero: lo escrito en storage/ desaparece en cada
 * despliegue. El XML firmado y la constancia de recepción son la prueba legal
 * de lo declarado, y no pueden depender de que el contenedor no se reinicie.
 * El archivo en disco queda como caché; la base es la fuente.
 *
 *   xml_firmado           el UBL exacto que salió hacia la SUNAT
 *   cdr_zip_base64        el ZIP del CDR tal como llegó
 *   envio_en_curso_desde  marca de un envío en vuelo: corta el doble envío
 *
 * Al subir, rellena los comprobantes ya enviados por el microservicio, cuya
 * respuesta guardó el CDR en `sunat_response` sin escribirlo en ninguna parte
 * (la B001-12 de beta). Su XML firmado no se puede recuperar: nunca salió del
 * microservicio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes_electronicos', function (Blueprint $table) {
            $table->longText('xml_firmado')->nullable()->after('xml_path');
            $table->string('xml_firmado_sha256', 64)->nullable()->after('xml_firmado');
            $table->longText('cdr_zip_base64')->nullable()->after('cdr_hash');
            $table->timestamp('envio_en_curso_desde')->nullable()->after('fecha_envio_sunat');
        });

        app(RespaldoComprobante::class)->rellenarPendientes();
    }

    public function down(): void
    {
        Schema::table('comprobantes_electronicos', function (Blueprint $table) {
            $table->dropColumn(['xml_firmado', 'xml_firmado_sha256', 'cdr_zip_base64', 'envio_en_curso_desde']);
        });
    }
};
