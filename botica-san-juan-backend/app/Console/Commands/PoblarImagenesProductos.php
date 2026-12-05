<?php

namespace App\Console\Commands;

use App\Models\Producto;
use App\Services\Catalogo\AlmacenImagenesProductos;
use App\Services\Catalogo\EmparejadorImagenes;
use App\Services\Catalogo\ManifiestoImagenes;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Asigna de forma idempotente las fotos versionadas (storage/app/public/productos)
 * a los productos del catálogo.
 *
 * El emparejamiento ya no usa IDs: el catálogo se reimportó desde SYSVGES con
 * IDs nuevos y el manifiesto viejo dejó a todos los productos sin foto. Ahora
 * se empareja por código de barras o por nombre + concentración + forma (ver
 * EmparejadorImagenes). Una foto con varios productos candidatos no se asigna:
 * se informa.
 *
 * Corre en cada arranque del contenedor (docker/entrypoint.sh), así que:
 *  - es idempotente: una segunda ejecución no cambia nada;
 *  - solo toca productos cuya imagen "administra": la de respaldo, una foto del
 *    manifiesto o una ruta local cuyo archivo ya no existe. Una foto subida
 *    desde el panel (URL del bucket o archivo local vigente) nunca se pisa;
 *  - un manifiesto ilegible devuelve FAILURE sin escribir; el entrypoint lo
 *    tolera con `||` y la tienda arranca con la ilustración de respaldo.
 *
 * Para medir la cobertura contra el catálogo real sin escribir:
 *     php artisan catalogo:poblar-imagenes --simular
 */
class PoblarImagenesProductos extends Command
{
    public const IMAGEN_RESPALDO_DEFECTO = 'images/default_image.png';

    /** Fotos con defectos visuales verificados (además de scripts/exclusiones_imagenes.json). */
    private const ARCHIVOS_EXCLUIDOS_DEFECTO = ['08976.webp', '43664.webp', '28640-tableta.webp'];

    protected $signature = 'catalogo:poblar-imagenes
        {--archivo= : Ruta alternativa al archivo JSON de correspondencias}
        {--simular : Muestra qué asignaría, qué quedó ambiguo y qué no tiene pareja, sin escribir}
        {--dry-run : Alias de --simular}
        {--subir-a-nube : Con bucket configurado, sube las fotos del catálogo que falten en él}';

    protected $description = 'Asigna de forma idempotente las fotos versionadas del catálogo emparejando por código de barras o nombre';

    public function handle(EmparejadorImagenes $emparejador, AlmacenImagenesProductos $almacen): int
    {
        $rutaJson = $this->option('archivo') ?: ManifiestoImagenes::rutaPorDefecto();

        try {
            $entradas = ManifiestoImagenes::cargar($rutaJson);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $simular = (bool) ($this->option('simular') || $this->option('dry-run'));
        $discoPublico = Storage::disk('public');
        $excluidos = array_fill_keys($this->archivosExcluidos(), true);

        /* Toda ruta de foto del manifiesto la administra este comando, incluso
           las excluidas o ausentes: así puede retirarlas de un producto. */
        $rutasDelManifiesto = [];
        $disponibles = [];
        $archivosFaltantes = 0;
        foreach ($entradas as $entrada) {
            $rutasDelManifiesto['storage/productos/'.$entrada['archivo']] = true;
            if (isset($excluidos[$entrada['archivo']])) {
                continue;
            }
            if (! $discoPublico->exists('productos/'.$entrada['archivo'])) {
                $archivosFaltantes++;

                continue;
            }
            $disponibles[] = $entrada;
        }
        foreach (array_keys($excluidos) as $archivo) {
            $rutasDelManifiesto['storage/productos/'.$archivo] = true;
        }

        /* Con bucket, la foto se sirve desde él y deja de depender de la
           imagen Docker. Solo se apunta al bucket la foto que de verdad está
           allí; si no se puede consultar, todo sigue en local como siempre. */
        $urlsEnNube = $almacen->enNube()
            ? $this->fotosEnNube($almacen, $disponibles, $simular)
            : [];
        if ($almacen->enNube()) {
            $nube = Storage::disk($almacen->disco());
            foreach (array_merge(array_column($entradas, 'archivo'), array_keys($excluidos)) as $archivo) {
                $rutasDelManifiesto[$nube->url('productos/'.$archivo)] = true;
            }
        }

        $productos = Producto::query()
            ->select(['id', 'nombre', 'concentracion', 'presentacion', 'laboratorio', 'codigo_barras', 'imagen'])
            ->orderBy('id')
            ->get();

        $resultado = $emparejador->emparejar($disponibles, $productos);
        $asignaciones = $resultado['asignaciones'];

        $contadores = ['actualizados' => 0, 'sin_cambios' => 0, 'sin_coincidencia' => 0, 'restaurados' => 0, 'personalizadas' => 0];
        $cambios = [];
        foreach ($productos as $producto) {
            $actual = trim((string) $producto->imagen);
            $archivo = $asignaciones[$producto->id]['archivo'] ?? null;
            $objetivo = $archivo === null
                ? null
                : ($urlsEnNube[$archivo] ?? 'storage/productos/'.$archivo);

            if (! $this->esAdministrada($actual, $rutasDelManifiesto, $discoPublico)) {
                $contadores['personalizadas']++;

                continue;
            }

            if ($objetivo !== null) {
                if ($actual === $objetivo) {
                    $contadores['sin_cambios']++;
                } else {
                    $cambios[$producto->id] = $objetivo;
                    $contadores['actualizados']++;
                }

                continue;
            }

            $contadores['sin_coincidencia']++;
            if ($actual !== self::IMAGEN_RESPALDO_DEFECTO) {
                $cambios[$producto->id] = self::IMAGEN_RESPALDO_DEFECTO;
                $contadores['restaurados']++;
            }
        }

        if (! $simular && $cambios !== []) {
            DB::transaction(function () use ($cambios): void {
                foreach ($cambios as $id => $imagen) {
                    Producto::query()->whereKey($id)->update(['imagen' => $imagen]);
                }
            });
        }

        $prefijo = $simular ? '[Simulación] ' : '';
        $this->info(
            "{$prefijo}Catálogo analizado: {$productos->count()} productos | " .
            "Actualizados: {$contadores['actualizados']} | Sin cambios: {$contadores['sin_cambios']} | " .
            "Sin coincidencia (respaldo): {$contadores['sin_coincidencia']} | Archivos faltantes en disco: {$archivosFaltantes} | " .
            "Restaurados a respaldo: {$contadores['restaurados']} | Personalizadas (no se tocan): {$contadores['personalizadas']}"
        );
        $this->info(
            "{$prefijo}Fotos del manifiesto: " . count($entradas) . ' | Disponibles: ' . count($disponibles) .
            ' | Asignadas: ' . count($asignaciones) . ' | Ambiguas: ' . count($resultado['ambiguas']) .
            ' | Sin pareja: ' . count($resultado['sin_pareja'])
        );

        if ($simular || $this->output->isVerbose()) {
            $this->detallar($resultado, $productos->keyBy('id')->all(), $disponibles);
        }

        return self::SUCCESS;
    }

    /**
     * URL pública de cada foto del catálogo que está en el bucket. Con
     * --subir-a-nube sube antes las que falten (desde el disco local). Una
     * sola petición para listar; si falla, no se usa el bucket.
     *
     * @param  list<array<string, mixed>>  $disponibles
     * @return array<string, string> archivo => URL
     */
    private function fotosEnNube(AlmacenImagenesProductos $almacen, array $disponibles, bool $simular): array
    {
        $nube = Storage::disk($almacen->disco());

        try {
            $enBucket = array_fill_keys($nube->files('productos'), true);

            $subidas = 0;
            if ($this->option('subir-a-nube') && ! $simular) {
                foreach ($disponibles as $entrada) {
                    $ruta = 'productos/'.$entrada['archivo'];
                    if (! isset($enBucket[$ruta])) {
                        $nube->put($ruta, (string) Storage::disk('public')->get($ruta));
                        $enBucket[$ruta] = true;
                        $subidas++;
                    }
                }
            }
            if ($subidas > 0) {
                $this->info("Fotos del catálogo subidas al bucket: {$subidas}");
            }
        } catch (Throwable $e) {
            $this->warn('No se pudo consultar el bucket; las fotos del catálogo siguen en local: '.$e->getMessage());

            return [];
        }

        $urls = [];
        foreach ($disponibles as $entrada) {
            if (isset($enBucket['productos/'.$entrada['archivo']])) {
                $urls[$entrada['archivo']] = $nube->url('productos/'.$entrada['archivo']);
            }
        }

        return $urls;
    }

    /**
     * La imagen la administra este comando si es la de respaldo, una foto del
     * manifiesto o una ruta local rota. Cualquier otra cosa (URL del bucket,
     * subida local vigente) la puso una persona y se respeta.
     *
     * @param  array<string, true>  $rutasDelManifiesto
     */
    private function esAdministrada(string $imagen, array $rutasDelManifiesto, Filesystem $discoPublico): bool
    {
        if ($imagen === '' || $imagen === self::IMAGEN_RESPALDO_DEFECTO) {
            return true;
        }
        $relativa = ltrim($imagen, '/');
        if (isset($rutasDelManifiesto[$relativa])) {
            return true;
        }

        return str_starts_with($relativa, 'storage/')
            && ! $discoPublico->exists(substr($relativa, strlen('storage/')));
    }

    /**
     * @param  array<string, mixed>  $resultado
     * @param  array<int, Producto>  $productos
     * @param  list<array<string, mixed>>  $entradas
     */
    private function detallar(array $resultado, array $productos, array $entradas): void
    {
        $porArchivo = array_column($entradas, null, 'archivo');
        $describir = function (array $ids) use ($productos): string {
            return implode(' ; ', array_map(
                fn (int $id) => "#{$id} " . ($productos[$id]->nombre ?? '?'),
                array_slice($ids, 0, 6)
            )) . (count($ids) > 6 ? ' ; …(' . count($ids) . ')' : '');
        };
        $foto = fn (string $archivo) => trim(($porArchivo[$archivo]['nombre'] ?? '') . ' ' . ($porArchivo[$archivo]['concentracion'] ?? ''));

        if ($resultado['asignaciones'] !== []) {
            $this->line('Asignaciones:');
            $this->table(['Producto', 'Foto', 'Método'], array_map(
                fn (int $id, array $a) => ["#{$id} " . ($productos[$id]->nombre ?? '?'), $a['archivo'] . ' (' . $foto($a['archivo']) . ')', $a['metodo']],
                array_keys($resultado['asignaciones']),
                $resultado['asignaciones']
            ));
        }

        if ($resultado['ambiguas'] !== []) {
            $this->warn('Ambiguas (no se asignan):');
            $this->table(['Foto', 'Motivo', 'Candidatos'], array_map(
                fn (array $a) => [$a['archivo'] . ' (' . $foto($a['archivo']) . ')', $a['motivo'], $describir($a['candidatos'])],
                $resultado['ambiguas']
            ));
        }

        if ($resultado['sin_pareja'] !== []) {
            $this->warn('Sin pareja en el catálogo:');
            $this->table(['Foto', 'Parecidos (otra variante; revisar a mano)'], array_map(
                fn (array $s) => [$s['archivo'] . ' (' . $foto($s['archivo']) . ')', $describir($s['parecidos'])],
                $resultado['sin_pareja']
            ));
        }
    }

    /**
     * Combina las exclusiones fijas de auditoría con scripts/exclusiones_imagenes.json.
     * Se excluye el ARCHIVO (la foto es la defectuosa), no un producto.
     *
     * @return list<string>
     */
    private function archivosExcluidos(): array
    {
        $archivos = self::ARCHIVOS_EXCLUIDOS_DEFECTO;
        $rutaExclusiones = dirname(base_path()) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'exclusiones_imagenes.json';

        if (is_file($rutaExclusiones)) {
            $contenido = file_get_contents($rutaExclusiones);
            $datos = is_string($contenido) ? json_decode($contenido, true) : null;
            foreach ((is_array($datos) ? ($datos['exclusiones'] ?? []) : []) as $item) {
                $archivo = is_array($item) ? basename(str_replace('\\', '/', (string) ($item['archivo'] ?? $item['imagen'] ?? ''))) : '';
                if ($archivo !== '') {
                    $archivos[] = $archivo;
                }
            }
        }

        return array_values(array_unique($archivos));
    }
}
