<?php

namespace App\Http\Controllers;

use App\Models\Proveedor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProveedorController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q'                 => ['nullable', 'string', 'max:120'],
            'estado'            => ['nullable', 'string', Rule::in(['todos', 'activos', 'inactivos'])],
            'condicion_credito' => ['nullable', 'string', Rule::in(['todos', 'con_credito', 'sin_credito'])],
            'page'              => ['nullable', 'integer', 'min:1'],
            'per_page'          => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Proveedor::query()->orderBy('nombre');

        if (! empty($validated['q']) && trim($validated['q']) !== '') {
            $search = mb_strtolower(trim($validated['q']));
            $patron = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where(function ($inner) use ($patron) {
                $inner->whereRaw("lower(nombre) LIKE ? ESCAPE '\\'", [$patron])
                    ->orWhereRaw("lower(coalesce(ruc, '')) LIKE ? ESCAPE '\\'", [$patron])
                    ->orWhereRaw("lower(coalesce(contacto, '')) LIKE ? ESCAPE '\\'", [$patron]);
            });
        }

        $estado = $validated['estado'] ?? null;
        if ($estado === 'activos') {
            $query->where('activo', true);
        } elseif ($estado === 'inactivos') {
            $query->where('activo', false);
        } elseif ($estado === null && $request->filled('activo')) {
            $query->where('activo', $request->boolean('activo'));
        }

        $condicionCredito = $validated['condicion_credito'] ?? null;
        if ($condicionCredito === 'con_credito') {
            $query->where('dias_credito', '>', 0);
        } elseif ($condicionCredito === 'sin_credito') {
            $query->where(function ($inner) {
                $inner->whereNull('dias_credito')->orWhere('dias_credito', '<=', 0);
            });
        }

        if ($request->boolean('with_counts')) {
            $query->withCount('compras');
        }

        $shouldPaginate = $request->has('page') || $request->has('per_page') || $request->boolean('paginate');
        if ($shouldPaginate) {
            $perPage = (int) ($validated['per_page'] ?? 10);
            return $query->paginate(max(1, min($perPage, 100)));
        }

        return $query->get();
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nombre' => 'required|string|max:160',
            'ruc' => 'nullable|string|size:11|unique:proveedores,ruc',
            'contacto' => 'nullable|string|max:140',
            'telefono' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:160',
            'direccion' => 'nullable|string|max:255',
            'dias_credito' => 'nullable|integer|min:0|max:90',
            'activo' => 'nullable|boolean',
        ]);

        $proveedor = Proveedor::create([
            'nombre' => trim($validated['nombre']),
            'ruc' => $validated['ruc'] ?? null,
            'contacto' => $validated['contacto'] ?? null,
            'telefono' => $validated['telefono'] ?? null,
            'email' => $validated['email'] ?? null,
            'direccion' => $validated['direccion'] ?? null,
            'dias_credito' => $validated['dias_credito'] ?? 0,
            'activo' => $validated['activo'] ?? true,
        ]);

        return response()->json($proveedor, 201);
    }

    public function show(string $id)
    {
        return Proveedor::withCount('compras')->findOrFail($id);
    }

    public function update(Request $request, string $id)
    {
        /* La regla de unicidad se arma con Rule::unique()->ignore($id) y no
           concatenando el id de un modelo leído antes de validar. Con la
           concatenación hacía falta consultar la base solo para construir la
           cadena, y la regla quedaba invisible para cualquier herramienta que
           lea el código sin ejecutarlo —entre ellas el generador de OpenAPI,
           que la omitía del documento publicado—. */
        $validated = $request->validate([
            'nombre' => 'sometimes|required|string|max:160',
            'ruc' => ['nullable', 'string', 'size:11', Rule::unique('proveedores', 'ruc')->ignore($id)],
            'contacto' => 'nullable|string|max:140',
            'telefono' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:160',
            'direccion' => 'nullable|string|max:255',
            'dias_credito' => 'nullable|integer|min:0|max:90',
            'activo' => 'nullable|boolean',
        ]);

        $proveedor = Proveedor::findOrFail($id);

        if (array_key_exists('nombre', $validated)) {
            $proveedor->nombre = trim($validated['nombre']);
        }

        foreach (['ruc', 'contacto', 'telefono', 'email', 'direccion', 'dias_credito', 'activo'] as $field) {
            if (array_key_exists($field, $validated)) {
                /* dias_credito y activo son NOT NULL: vacíos conservan su valor. */
                if ($validated[$field] === null && in_array($field, ['dias_credito', 'activo'], true)) {
                    continue;
                }
                $proveedor->{$field} = $validated[$field];
            }
        }

        $proveedor->save();

        return response()->json($proveedor);
    }

    public function destroy(string $id)
    {
        $proveedor = Proveedor::withCount('compras')->findOrFail($id);

        /* compras.proveedor_id es restrictOnDelete: borrar un proveedor con
           compras reventaba en la base con un 500. Se responde 409 y se
           sugiere desactivarlo, que conserva el historial de compras. */
        if ($proveedor->compras_count > 0) {
            return response()->json([
                'message' => "El proveedor tiene {$proveedor->compras_count} compra(s) registrada(s). Desactívalo en lugar de eliminarlo para conservar el historial.",
                'compras' => $proveedor->compras_count,
            ], 409);
        }

        $proveedor->delete();

        return response()->json(['message' => 'Proveedor eliminado correctamente']);
    }
}
