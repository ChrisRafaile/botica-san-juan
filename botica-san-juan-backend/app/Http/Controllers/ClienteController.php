<?php

namespace App\Http\Controllers;

use App\Exceptions\ConsultaDocumentoException;
use App\Models\Cliente;
use App\Services\ConsultaDocumentos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Clientes de mostrador (DNI / RUC / CE) y su consulta en RENIEC / SUNAT.
 *
 * `store` es un "guardar o actualizar" por documento: el POS crea y asigna el
 * cliente en un solo paso sin preguntar antes si ya existía.
 */
class ClienteController extends Controller
{
    public function __construct(private readonly ConsultaDocumentos $consultas)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $q = trim($datos['q'] ?? '');

        $clientes = Cliente::query()
            ->when($q !== '', function ($consulta) use ($q) {
                $consulta->where(function ($w) use ($q) {
                    $w->where('numero_documento', 'like', $q.'%')
                        ->orWhere('nombre', 'ilike', '%'.$q.'%');
                });
            })
            ->orderBy('nombre')
            ->paginate((int) ($datos['per_page'] ?? 20));

        return response()->json($clientes);
    }

    public function store(Request $request): JsonResponse
    {
        /* Sin regla de único: si el documento ya existe, se actualiza. */
        $datos = $request->validate($this->reglas(unico: false));
        $datos['numero_documento'] = preg_replace('/\D/', '', $datos['numero_documento']);
        $this->validarDocumento($datos['tipo_documento'], $datos['numero_documento']);

        $cliente = Cliente::updateOrCreate(
            ['tipo_documento' => $datos['tipo_documento'], 'numero_documento' => $datos['numero_documento']],
            $datos,
        );

        return response()->json(['data' => $cliente], $cliente->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, Cliente $cliente): JsonResponse
    {
        $datos = $request->validate($this->reglas($cliente));
        $datos['numero_documento'] = preg_replace('/\D/', '', $datos['numero_documento']);
        $this->validarDocumento($datos['tipo_documento'], $datos['numero_documento']);
        $cliente->update($datos);

        return response()->json(['data' => $cliente]);
    }

    public function destroy(Cliente $cliente): JsonResponse
    {
        $cliente->delete();

        return response()->json(['message' => 'Cliente eliminado.']);
    }

    /** GET /clientes/consultar/{tipo}/{numero} */
    public function consultar(string $tipo, string $numero): JsonResponse
    {
        try {
            return response()->json(['data' => $this->consultas->consultar($tipo, $numero)]);
        } catch (ConsultaDocumentoException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 503);
        }
    }

    private function reglas(?Cliente $cliente = null, bool $unico = true): array
    {
        $numero = ['required', 'string', 'max:15'];
        if ($unico) {
            $numero[] = Rule::unique('clientes', 'numero_documento')
                ->where(fn ($q) => $q->where('tipo_documento', request('tipo_documento')))
                ->ignore($cliente?->id);
        }

        return [
            'tipo_documento' => ['required', Rule::in(Cliente::TIPOS_DOCUMENTO)],
            'numero_documento' => $numero,
            'nombre' => ['required', 'string', 'max:255'],
            'direccion' => ['nullable', 'string', 'max:255'],
            'distrito' => ['nullable', 'string', 'max:100'],
            'provincia' => ['nullable', 'string', 'max:100'],
            'departamento' => ['nullable', 'string', 'max:100'],
            'ubigeo' => ['nullable', 'string', 'max:6'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'correo' => ['nullable', 'email', 'max:150'],
            'estado_sunat' => ['nullable', 'string', 'max:30'],
            'condicion_sunat' => ['nullable', 'string', 'max:30'],
        ];
    }

    private function validarDocumento(string $tipo, string $numero): void
    {
        $ok = match ($tipo) {
            'dni' => (bool) preg_match('/^\d{8}$/', $numero),
            'ruc' => ConsultaDocumentos::rucValido($numero),
            default => (bool) preg_match('/^\d{6,12}$/', $numero),
        };
        if (! $ok) {
            abort(response()->json([
                'message' => 'El número de documento no es válido.',
                'errors' => ['numero_documento' => ['El número de documento no es válido para '.strtoupper($tipo).'.']],
            ], 422));
        }
    }
}
