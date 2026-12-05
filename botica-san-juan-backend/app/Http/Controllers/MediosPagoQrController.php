<?php

namespace App\Http\Controllers;

use App\Models\Configuracion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * QR de cobro de Yape y Plin de la botica.
 *
 * Configuración los sube una vez; el POS los muestra al cobrar con esos
 * medios. Las imágenes van al mismo disco que las fotos del catálogo: el
 * bucket R2/S3 cuando está configurado (no se pierden al redesplegar Render)
 * o el disco público local en desarrollo.
 */
class MediosPagoQrController extends Controller
{
    public const MEDIOS = ['yape', 'plin'];

    private const CLAVE = 'medios_pago_qr';

    private const CARPETA = 'pagos';

    public function index(): JsonResponse
    {
        return response()->json($this->configuracion());
    }

    public function update(Request $request, string $medio): JsonResponse
    {
        abort_unless(in_array($medio, self::MEDIOS, true), 404);

        /* Llega como multipart/form-data: "1"/"0", "true"/"false". */
        if ($request->exists('quitar_imagen')) {
            $request->merge(['quitar_imagen' => filter_var($request->input('quitar_imagen'), FILTER_VALIDATE_BOOLEAN)]);
        }

        $datos = $request->validate([
            'numero'        => ['nullable', 'string', 'regex:/^9\d{8}$/'],
            'titular'       => ['nullable', 'string', 'max:80'],
            'imagen'        => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'quitar_imagen' => ['nullable', 'boolean'],
        ], [
            'numero.regex' => 'El número debe ser un celular peruano de 9 dígitos que empiece por 9.',
            'imagen.max'   => 'La imagen del QR no puede superar los 2 MB.',
        ]);

        $config = $this->configuracion();
        $actual = $config[$medio];

        if ($request->hasFile('imagen')) {
            $this->borrarImagen($actual['imagen']);
            $actual['imagen'] = $this->guardarImagen($request->file('imagen'), $medio);
        } elseif ($request->boolean('quitar_imagen')) {
            $this->borrarImagen($actual['imagen']);
            $actual['imagen'] = null;
        }

        if ($request->exists('numero')) {
            $actual['numero'] = $datos['numero'] ?? null;
        }
        if ($request->exists('titular')) {
            $actual['titular'] = isset($datos['titular']) ? trim($datos['titular']) : null;
        }

        $config[$medio] = $actual;
        Configuracion::guardar(self::CLAVE, $config);

        return response()->json($config);
    }

    /** @return array<string, array{imagen: ?string, numero: ?string, titular: ?string}> */
    private function configuracion(): array
    {
        $guardada = Configuracion::leer(self::CLAVE) ?? [];
        $config = [];
        foreach (self::MEDIOS as $medio) {
            $config[$medio] = [
                'imagen'  => $guardada[$medio]['imagen'] ?? null,
                'numero'  => $guardada[$medio]['numero'] ?? null,
                'titular' => $guardada[$medio]['titular'] ?? null,
            ];
        }

        return $config;
    }

    private function disco(): string
    {
        return (string) config('filesystems.disco_imagenes_productos', 'public');
    }

    private function guardarImagen(UploadedFile $archivo, string $medio): string
    {
        $nombre = $medio.'-'.Str::random(12).'.'.($archivo->extension() ?: 'png');
        $ruta = $archivo->storeAs(self::CARPETA, $nombre, $this->disco());
        if (! is_string($ruta) || $ruta === '') {
            throw new RuntimeException('No se pudo guardar la imagen del QR.');
        }

        return $this->disco() === 'public'
            ? 'storage/'.$ruta
            : Storage::disk($this->disco())->url($ruta);
    }

    /** Borra solo imágenes propias de la carpeta `pagos/`; nunca otra cosa. */
    private function borrarImagen(?string $imagen): void
    {
        if (! $imagen) {
            return;
        }

        $marcador = '/'.self::CARPETA.'/';
        $posicion = strpos('/'.ltrim($imagen, '/'), $marcador);
        if ($posicion === false) {
            return;
        }
        $ruta = self::CARPETA.'/'.basename($imagen);

        try {
            Storage::disk($this->disco())->delete($ruta);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
