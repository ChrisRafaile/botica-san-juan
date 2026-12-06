<?php

namespace App\Http\Controllers;

use App\Rules\RucSunat;
use App\Services\DatosFiscales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Datos fiscales del emisor y del ticket, editables desde Configuración.
 *
 *   GET /configuracion/fiscal   los campos ya resueltos (lo guardado o, si
 *                                falta, el entorno), para llenar el formulario.
 *   PUT /configuracion/fiscal   guarda los campos que lleguen; los demás no se
 *                                tocan.
 *
 * Solo el administrador: el RUC y la razón social salen en cada comprobante
 * que se declara a la SUNAT.
 */
class ConfiguracionFiscalController extends Controller
{
    public function __construct(private readonly DatosFiscales $datos)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json($this->datos->todos());
    }

    public function update(Request $request): JsonResponse
    {
        $validados = $request->validate([
            /* Los tres que identifican al emisor ante la SUNAT no se pueden
               vaciar: un comprobante sin RUC ni razón social no es válido. */
            'ruc'               => ['sometimes', 'required', 'string', new RucSunat()],
            'razon_social'      => ['sometimes', 'required', 'string', 'max:150'],
            'nombre_comercial'  => ['sometimes', 'nullable', 'string', 'max:120'],
            'direccion'         => ['sometimes', 'nullable', 'string', 'max:200'],
            'telefono'          => ['sometimes', 'nullable', 'string', 'max:40'],
            'correo'            => ['sometimes', 'nullable', 'email', 'max:120'],
            'horario'           => ['sometimes', 'nullable', 'string', 'max:120'],
            'igv'               => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'ancho_ticket'      => ['sometimes', 'required', Rule::in(DatosFiscales::ANCHOS_TICKET)],
            /* Nombre de la cola de impresión de Windows tal cual (p. ej.
               «TICKET METRITO»): texto libre, lo resuelve el equipo de caja. */
            'impresora_termica' => ['sometimes', 'nullable', 'string', 'max:120'],
        ], [
            'razon_social.required' => 'La razón social es obligatoria: sale en cada comprobante.',
            'ruc.required'          => 'El RUC es obligatorio: sale en cada comprobante.',
            'correo.email'          => 'El correo electrónico no tiene un formato válido.',
            'igv.min'               => 'El IGV no puede ser negativo.',
            'igv.max'               => 'El IGV no puede superar el 100 %.',
            'ancho_ticket.in'       => 'El ancho del ticket debe ser 80mm o 58mm.',
        ]);

        return response()->json($this->datos->guardar($validados));
    }
}
