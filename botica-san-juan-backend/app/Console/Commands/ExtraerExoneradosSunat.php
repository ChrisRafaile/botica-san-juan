<?php

namespace App\Console\Commands;

use App\Models\Producto;
use DOMDocument;
use DOMXPath;
use Illuminate\Console\Command;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Deduce la afectación al IGV de cada producto a partir de los comprobantes
 * UBL firmados que el sistema anterior (SFS) ya emitió ante la SUNAT.
 * ---------------------------------------------------------------------------
 * POR QUE EXISTE
 *
 * El importador de catálogo (`legado:importar-sysvfarm`) trae nombre, código y
 * stock, pero NO la afectación: lo deja dicho en su propio informe («confírmala
 * con el contador»). Clasificar a mano si cada uno de los ~12 000 artículos es
 * gravado, exonerado o inafecto es inviable y propenso a error.
 *
 * Pero esa clasificación YA se tomó, una por una, cada vez que la botica emitió
 * una boleta o factura: el XML firmado lleva en cada línea el
 * `TaxExemptionReasonCode` del catálogo 07 de la SUNAT —`10` gravado, `20`
 * exonerado, `30` inafecto—. Este comando lee esos XML y construye el mapa
 * producto → afectación a partir de lo que realmente se declaró, que es la
 * fuente más fiable que existe: lo que ya pasó por la SUNAT y tiene CDR.
 *
 *     php artisan sunat:extraer-exonerados <carpeta-ENVIO>
 *     php artisan sunat:extraer-exonerados <carpeta-ENVIO> --json --min=2
 *
 * QUE DECIDE Y QUE NO
 *
 * Decide la afectación por frecuencia: la que más veces se declaró para ese
 * producto. Lo que NO hace es ocultar las contradicciones: si un mismo producto
 * se emitió unas veces gravado y otras exonerado, la fila se marca
 * `conflicto=si` para que una persona la revise. Igual que el importador, no
 * adivina cuando hay ambigüedad: la señala.
 *
 * No escribe en la base. Produce un CSV (y opcionalmente un JSON) que luego se
 * revisa y se aplica. Mantener separada la lectura de la escritura permite
 * mirar el resultado antes de tocar el catálogo.
 */
class ExtraerExoneradosSunat extends Command
{
    protected $signature = 'sunat:extraer-exonerados
        {carpeta : Carpeta con los XML firmados (la ruta ENVIO de SFS; se recorre en profundidad)}
        {--salida= : Ruta del CSV de salida (por defecto storage/app/sunat/afectacion-historica.csv)}
        {--json : Escribe además un .json junto al CSV}
        {--min=1 : Veces mínimas que un producto debe aparecer para incluirlo}';

    protected $description = 'Deduce la afectación al IGV por producto leyendo los comprobantes UBL firmados históricos.';

    /** Catálogo 07 de la SUNAT. */
    private const NOMBRE_AFECTACION = [
        Producto::GRAVADO   => 'Gravado',
        Producto::EXONERADO => 'Exonerado',
        Producto::INAFECTO  => 'Inafecto',
    ];

    public function handle(): int
    {
        $carpeta = (string) $this->argument('carpeta');

        if (! is_dir($carpeta)) {
            $this->error("No existe la carpeta: {$carpeta}");

            return self::FAILURE;
        }

        $min = max(1, (int) $this->option('min'));
        $salida = (string) ($this->option('salida')
            ?: storage_path('app/sunat/afectacion-historica.csv'));

        /* Acumulador: clave de producto => ['descripcion'=>..., 'conteo'=>[cod=>veces]] */
        $productos = [];
        $stats = ['archivos' => 0, 'ilegibles' => 0, 'lineas' => 0, 'sin_codigo' => 0];

        foreach ($this->xmls($carpeta) as $nombre => $xml) {
            $stats['archivos']++;
            $doc = $this->cargar($xml);

            if ($doc === null) {
                $stats['ilegibles']++;
                $this->warn("  XML ilegible, se omite: {$nombre}");
                continue;
            }

            foreach ($this->lineas($doc) as $linea) {
                $stats['lineas']++;

                if ($linea['codigo'] === '') {
                    $stats['sin_codigo']++;
                }

                $clave = $linea['codigo'] !== ''
                    ? 'COD:'.$linea['codigo']
                    : 'DESC:'.$this->normalizar($linea['descripcion']);

                if ($clave === 'DESC:') {
                    // Línea sin código y sin descripción utilizable: nada que anclar.
                    continue;
                }

                $productos[$clave] ??= [
                    'codigo' => $linea['codigo'],
                    'descripcion' => $linea['descripcion'],
                    'conteo' => [],
                ];

                // Conserva la descripción más larga vista: suele ser la más completa.
                if (mb_strlen($linea['descripcion']) > mb_strlen($productos[$clave]['descripcion'])) {
                    $productos[$clave]['descripcion'] = $linea['descripcion'];
                }

                $cod = $linea['afectacion'];
                $productos[$clave]['conteo'][$cod] = ($productos[$clave]['conteo'][$cod] ?? 0) + 1;
            }
        }

        if ($productos === []) {
            $this->warn('No se encontró ninguna línea de comprobante. ¿Es la carpeta correcta?');
            $this->resumen($stats, 0, 0);

            return self::SUCCESS;
        }

        $filas = $this->consolidar($productos, $min);
        $this->escribirCsv($salida, $filas);

        if ($this->option('json')) {
            $rutaJson = preg_replace('/\.csv$/i', '', $salida).'.json';
            file_put_contents($rutaJson, json_encode($filas, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->line("JSON:  {$rutaJson}");
        }

        $conflictos = count(array_filter($filas, fn ($f) => $f['conflicto']));
        $this->line("CSV:   {$salida}");
        $this->resumen($stats, count($filas), $conflictos);

        if ($conflictos > 0) {
            $this->warn("{$conflictos} producto(s) se declararon con afectaciones distintas en el tiempo: revisa las filas con conflicto=si antes de aplicar.");
        }

        return self::SUCCESS;
    }

    /**
     * Devuelve el contenido de cada XML bajo la carpeta, sean sueltos o dentro
     * de ZIP (la carpeta ENVIO de SFS guarda ambos).
     *
     * @return iterable<string, string>  nombre lógico => contenido XML
     */
    private function xmls(string $carpeta): iterable
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($carpeta, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($it as $archivo) {
            $ruta = $archivo->getPathname();
            $ext = strtolower($archivo->getExtension());

            if ($ext === 'xml') {
                $contenido = @file_get_contents($ruta);
                if ($contenido !== false && trim($contenido) !== '') {
                    yield $ruta => $contenido;
                }
                continue;
            }

            if ($ext === 'zip') {
                $zip = new ZipArchive();
                if ($zip->open($ruta) !== true) {
                    $this->warn("  ZIP ilegible, se omite: {$ruta}");
                    continue;
                }

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $nombre = (string) $zip->getNameIndex($i);
                    if (strtolower((string) pathinfo($nombre, PATHINFO_EXTENSION)) !== 'xml') {
                        continue;
                    }
                    $contenido = $zip->getFromIndex($i);
                    if ($contenido !== false && trim($contenido) !== '') {
                        yield "{$ruta}!{$nombre}" => $contenido;
                    }
                }

                $zip->close();
            }
        }
    }

    private function cargar(string $xml): ?DOMDocument
    {
        $doc = new DOMDocument();
        $previo = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previo);

        return $ok ? $doc : null;
    }

    /**
     * Extrae las líneas del comprobante, sea factura, boleta o nota.
     *
     * Se navega por `local-name()` a propósito: los XML reales llegan con
     * prefijos de espacio de nombres distintos (`cbc:`, `n0:`, sin prefijo…) y
     * anclarse al prefijo rompe con el primer proveedor que use otro. Lo único
     * estable es el nombre local del elemento.
     *
     * @return list<array{codigo:string, descripcion:string, afectacion:string}>
     */
    private function lineas(DOMDocument $doc): array
    {
        $xp = new DOMXPath($doc);
        $lineas = [];

        $nodos = $xp->query(
            "//*[local-name()='InvoiceLine' or local-name()='CreditNoteLine' or local-name()='DebitNoteLine']"
        );

        if ($nodos === false) {
            return [];
        }

        foreach ($nodos as $nodo) {
            $codigo = $this->texto($xp, $nodo,
                ".//*[local-name()='Item']/*[local-name()='SellersItemIdentification']/*[local-name()='ID']");

            if ($codigo === '') {
                // Algunos emisores usan el código de la SUNAT (catálogo propio).
                $codigo = $this->texto($xp, $nodo,
                    ".//*[local-name()='Item']/*[local-name()='StandardItemIdentification']/*[local-name()='ID']");
            }

            $descripcion = $this->texto($xp, $nodo,
                ".//*[local-name()='Item']/*[local-name()='Description']");

            $afectacion = $this->texto($xp, $nodo,
                ".//*[local-name()='TaxCategory']/*[local-name()='TaxExemptionReasonCode']");

            // Sin afectación declarada la línea no aporta nada al mapa.
            if ($afectacion === '') {
                continue;
            }

            $lineas[] = [
                'codigo' => trim($codigo),
                'descripcion' => $this->limpiar($descripcion),
                'afectacion' => trim($afectacion),
            ];
        }

        return $lineas;
    }

    private function texto(DOMXPath $xp, \DOMNode $contexto, string $consulta): string
    {
        $r = $xp->query($consulta, $contexto);

        return ($r !== false && $r->length > 0) ? (string) $r->item(0)->nodeValue : '';
    }

    /**
     * Consolida el acumulador en filas ordenadas, eligiendo la afectación por
     * frecuencia y marcando los conflictos.
     *
     * @param  array<string, array{codigo:string, descripcion:string, conteo:array<string,int>}>  $productos
     * @return list<array<string, mixed>>
     */
    private function consolidar(array $productos, int $min): array
    {
        $filas = [];

        foreach ($productos as $p) {
            $veces = array_sum($p['conteo']);
            if ($veces < $min) {
                continue;
            }

            arsort($p['conteo']);
            $dominante = (string) array_key_first($p['conteo']);
            $conflicto = count($p['conteo']) > 1;

            $filas[] = [
                'codigo' => $p['codigo'],
                'descripcion' => $p['descripcion'],
                'afectacion' => $dominante,
                'nombre_afectacion' => self::NOMBRE_AFECTACION[$dominante] ?? 'Otro ('.$dominante.')',
                'afecto_igv' => $dominante === Producto::GRAVADO,
                'veces' => $veces,
                'conflicto' => $conflicto,
                'detalle_conteo' => $this->detalle($p['conteo']),
            ];
        }

        // Primero los conflictos (para revisarlos), luego por frecuencia.
        usort($filas, function ($a, $b) {
            if ($a['conflicto'] !== $b['conflicto']) {
                return $a['conflicto'] ? -1 : 1;
            }

            return $b['veces'] <=> $a['veces'];
        });

        return $filas;
    }

    /** @param array<string,int> $conteo */
    private function detalle(array $conteo): string
    {
        $partes = [];
        foreach ($conteo as $cod => $n) {
            $nombre = self::NOMBRE_AFECTACION[$cod] ?? $cod;
            $partes[] = "{$nombre}:{$n}";
        }

        return implode(' ', $partes);
    }

    /** @param list<array<string, mixed>> $filas */
    private function escribirCsv(string $ruta, array $filas): void
    {
        if (! is_dir(dirname($ruta))) {
            mkdir(dirname($ruta), 0775, true);
        }

        $f = fopen($ruta, 'w');
        // BOM para que Excel abra los acentos bien.
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['codigo', 'descripcion', 'afectacion', 'nombre_afectacion', 'afecto_igv', 'veces', 'conflicto', 'detalle_conteo'], ';');

        foreach ($filas as $fila) {
            fputcsv($f, [
                $fila['codigo'],
                $fila['descripcion'],
                $fila['afectacion'],
                $fila['nombre_afectacion'],
                $fila['afecto_igv'] ? 'si' : 'no',
                $fila['veces'],
                $fila['conflicto'] ? 'si' : 'no',
                $fila['detalle_conteo'],
            ], ';');
        }

        fclose($f);
    }

    /** @param array<string,int> $stats */
    private function resumen(array $stats, int $productos, int $conflictos): void
    {
        $this->newLine();
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Archivos leídos', $stats['archivos']],
                ['Archivos ilegibles', $stats['ilegibles']],
                ['Líneas de comprobante', $stats['lineas']],
                ['Líneas sin código (ancladas por descripción)', $stats['sin_codigo']],
                ['Productos distintos', $productos],
                ['Productos con conflicto', $conflictos],
            ]
        );
    }

    /** Colapsa espacios y recorta; deja la descripción legible. */
    private function limpiar(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }

    /** Clave de agrupación por descripción: mayúsculas sin dobles espacios. */
    private function normalizar(string $texto): string
    {
        return mb_strtoupper($this->limpiar($texto));
    }
}
