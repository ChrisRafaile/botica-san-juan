<?php

namespace App\Services\Catalogo;

use Illuminate\Support\Str;

/**
 * Decide qué foto versionada corresponde a qué producto del catálogo SIN usar
 * IDs de base de datos.
 *
 * POR QUÉ NO POR ID
 * El manifiesto de fotos se armó contra el catálogo viejo (884 productos). Al
 * reimportar el catálogo desde SYSVGES todos los productos recibieron IDs
 * nuevos y ninguna foto volvió a casar. Un ID es un detalle de la base, no del
 * producto; lo que sobrevive a una reimportación es el código de barras (si
 * existe) y el nombre comercial con su concentración.
 *
 * CÓMO EMPAREJA, EN ORDEN
 *  1. Código de barras exacto, si la entrada del manifiesto lo trae y un único
 *     producto lo tiene.
 *  2. Nombre normalizado: el nombre de la foto tiene que ser el COMIENZO del
 *     nombre del producto, palabra por palabra ("IBUPROFENO" casa con
 *     "IBUPROFENO 400MG X 100 TB PORTUGAL"). Lo que sobra en el nombre del
 *     producto solo puede ser concentración, cantidades, forma farmacéutica,
 *     envase o el laboratorio (SYSVGES pega abreviaturas como "- PORT" o
 *     "PORTUGAL" al final). Si sobra cualquier otra palabra ("PANADOL FORTE",
 *     "IBUPROFENO ... KIDS") es OTRO producto y no se le asigna la foto: se
 *     informa como parecido para que alguien lo revise.
 *  3. La concentración de la foto tiene que estar entera en el producto
 *     (400 mg + 30 mg / 5 mL exige los tres valores) y la forma farmacéutica,
 *     si ambos la declaran, tiene que coincidir (tabletas no casa con jarabe).
 *  4. Si quedan varios candidatos se desempata, en este orden y quedándose en
 *     cada paso con los que mejor encajan: la concentración escrita completa,
 *     el laboratorio de la foto, la forma que nombra el título de la ficha de
 *     origen ("... Ungüento - Tubo 25 G" frente a una crema) y las unidades del
 *     envase ("Caja 100 UN" frente a "X200"). Si aun así quedan varios, NO se
 *     asigna: dos productos idénticos en todo lo que la foto deja ver son
 *     ambiguos y poner la caja de uno en el producto de otro confunde al cliente.
 *
 * Igual que el importador de SYSVGES, no empareja por parecido difuso: dejar un
 * producto sin foto es mejor que mostrar la de otro medicamento.
 */
final class EmparejadorImagenes
{
    /** Formas farmacéuticas: dos productos con formas distintas no comparten foto. */
    private const FORMAS = [
        'TABLETA' => ['TAB', 'TABS', 'TB', 'TABLETA', 'TABLETAS', 'COMP', 'COMPRIMIDO', 'COMPRIMIDOS', 'GRAG', 'GRAGEA', 'GRAGEAS'],
        'CAPSULA' => ['CAP', 'CAPS', 'CAPSULA', 'CAPSULAS'],
        'JARABE' => ['JBE', 'JRB', 'JARABE'],
        'SUSPENSION' => ['SUSP', 'SUSPENSION'],
        'GOTAS' => ['GOT', 'GTS', 'GOTAS', 'GOTERO'],
        'INYECTABLE' => ['AMP', 'AMPOLLA', 'AMPOLLAS', 'AMPOLLETA', 'INY', 'INYECT', 'INYECTABLE', 'VIAL', 'VIALES'],
        'SOLUCION' => ['SOL', 'SOLUCION'],
        'CREMA' => ['CRE', 'CREMA'],
        'UNGUENTO' => ['UNG', 'UNGUENTO', 'POMADA'],
        'GEL' => ['GEL'],
        'SOBRE' => ['SOB', 'SOBRE', 'SOBRES'],
        'SUPOSITORIO' => ['SUP', 'SUPOSITORIO', 'SUPOSITORIOS'],
        'OVULO' => ['OV', 'OVU', 'OVULO', 'OVULOS'],
        'SPRAY' => ['SPRAY', 'AERO', 'AEROSOL', 'INH', 'INHALADOR'],
    ];

    /**
     * Familia de cada forma. Sirve cuando un lado solo deja ver el envase: un
     * "X120ML" sin forma es un líquido y no puede llevar la foto de una caja de
     * tabletas; un "Tubo x 20 g" es una crema o un ungüento.
     */
    private const FAMILIAS = [
        'TABLETA' => 'SOLIDO', 'CAPSULA' => 'SOLIDO', 'SOBRE' => 'SOLIDO', 'SUPOSITORIO' => 'SOLIDO', 'OVULO' => 'SOLIDO',
        'JARABE' => 'LIQUIDO', 'SUSPENSION' => 'LIQUIDO', 'GOTAS' => 'LIQUIDO', 'INYECTABLE' => 'LIQUIDO',
        'SOLUCION' => 'LIQUIDO', 'SPRAY' => 'LIQUIDO',
        'CREMA' => 'SEMISOLIDO', 'UNGUENTO' => 'SEMISOLIDO', 'GEL' => 'SEMISOLIDO',
    ];

    /** Envases que delatan la familia cuando no hay forma escrita. */
    private const ENVASES_SEMISOLIDO = ['TBO', 'TUBO', 'TBOX'];

    private const ENVASES_LIQUIDO = ['FCO', 'FC', 'FCX', 'FCOX', 'FRASCO'];

    /**
     * Sales que SYSVGES suele omitir ("CLORFENAMINA 4MG" frente a "CLORFENAMINA
     * MALEATO 4 mg"): se quitan de ambos nombres antes de comparar.
     */
    private const SALES = ['MALEATO', 'CITRATO', 'HICLATO', 'CLORHIDRATO', 'SODICO', 'SODICA', 'POTASICO', 'CALCICO', 'MAGNESICO'];

    /**
     * Palabras de envase, unidades y relleno que SYSVGES mezcla en el nombre y
     * que no convierten un producto en otro. Incluye las abreviaturas pegadas a
     * la "x" de cantidad ("CJAX100" → "CJAX 100").
     */
    private const RELLENO = [
        'X', 'CJA', 'CJAX', 'CAJA', 'CAJX', 'FCO', 'FCOX', 'FC', 'FCX', 'FRASCO', 'TBO', 'TBOX', 'TUBO', 'BLISTER',
        'BLIS', 'ENVASE', 'UND', 'UNID', 'UNIDAD', 'UNIDADES', 'UN', 'ORAL', 'OFT', 'OFTALMICO', 'OFTALMICA', 'REC',
        'RECUBIERTA', 'RECUBIERTAS', 'DE', 'CON', 'POR', 'MG', 'ML', 'G', 'GR', 'GRS', 'MCG', 'UI', 'MGX', 'MLX',
        'GRX', 'GX', 'CC', 'TOPICO', 'TOPICA', 'VAG', 'VAGINAL', 'DISP', 'DISPERSABLE', 'MASTICABLE', 'MASTICABLES',
        'EFERV', 'EFERVESCENTE', 'BLANDA', 'BLANDAS', 'SA', 'SAC', 'EIRL', 'LAB', 'LABORATORIO', 'LABORATORIOS',
        'GENERICO',
    ];

    /**
     * Laboratorios que SYSVGES y las fichas de origen escriben distinto:
     * "FARMAINDUSTRIA" en el catálogo, "FARMINDUSTRIA" en la foto.
     */
    private const ALIAS_LABORATORIO = ['FARMAINDUSTRIA' => 'FARMINDUSTRIA'];

    /**
     * Abreviaturas de laboratorio que SYSVGES pega al nombre aunque el campo
     * laboratorio diga otra cosa: "ALBENDAZOL JBE 100MGx20ML-PORT" figura como
     * de "GENERICOS".
     */
    private const ABREVIATURAS_LABORATORIO = ['PORT', 'PORTUGAL'];

    /** @var array<string, string> palabra => forma */
    private array $formaPorPalabra = [];

    /** @var array<string, true> */
    private array $relleno = [];

    public function __construct()
    {
        foreach (self::FORMAS as $forma => $palabras) {
            foreach ($palabras as $palabra) {
                $this->formaPorPalabra[$palabra] = $forma;
            }
        }
        $this->relleno = array_fill_keys(self::RELLENO, true);
    }

    /**
     * Mayúsculas, sin tildes, sin signos y con números y letras separados
     * ("600MGx20" → "600 MG X 20"), para comparar palabra por palabra.
     */
    public static function normalizar(?string $texto): string
    {
        $texto = Str::upper(Str::ascii((string) $texto));
        $texto = preg_replace('/[^A-Z0-9]+/', ' ', $texto) ?? '';
        $texto = preg_replace('/(?<=\d)(?=[A-Z])|(?<=[A-Z])(?=\d)/', ' ', $texto) ?? '';

        return trim(preg_replace('/\s+/', ' ', $texto) ?? '');
    }

    /**
     * Nombre del producto sin la abreviatura de laboratorio que SYSVGES agrega
     * al final con " - ": "ACICLOVIR TAB 200MGx20 - GENE" → "ACICLOVIR TAB 200MGx20".
     */
    public static function nombreSinSufijoLaboratorio(string $nombre): string
    {
        return preg_replace('/\s+-\s+[A-Za-z0-9.]{2,8}\s*$/', '', trim($nombre)) ?? $nombre;
    }

    /**
     * Concentraciones como conjunto de "valor+unidad": "400 mg + 30 mg / 5 mL"
     * → ['400MG', '30MG', '5ML']. "GR" se lee como "G" y la coma decimal como punto.
     *
     * @return list<string>
     */
    public static function concentraciones(?string $texto): array
    {
        $texto = Str::upper(Str::ascii((string) $texto));
        preg_match_all('/(\d+(?:[.,]\d+)?)\s*(MCG|MG|ML|GRS|GR|G|UI|%)(?![A-WYZ])/', $texto, $m, PREG_SET_ORDER);

        $salida = [];
        foreach ($m as [, $valor, $unidad]) {
            $unidad = in_array($unidad, ['GR', 'GRS'], true) ? 'G' : $unidad;
            $salida[self::numero($valor).$unidad] = true;
        }

        return array_keys($salida);
    }

    /**
     * Concentraciones sin el volumen de referencia: "250 mg / 5 mL" → ['250MG'].
     * SYSVGES casi nunca escribe el "/5 mL" ("METRONIDAZOL 250MG FCOX60ML"), así
     * que exigirlo dejaría fuera a todos los jarabes.
     *
     * @return list<string>
     */
    public static function concentracionesPrincipales(?string $texto): array
    {
        $texto = Str::upper(Str::ascii((string) $texto));
        $texto = preg_replace('#/\s*\d+(?:[.,]\d+)?\s*(?:ML|GRS|GR|G)(?![A-Z])#', ' ', $texto) ?? $texto;

        return self::concentraciones($texto);
    }

    /**
     * @param  list<array<string, mixed>>  $entradas  del manifiesto: archivo, nombre, concentracion, presentacion, laboratorios?, codigo_barras?
     * @param  iterable<object|array<string, mixed>>  $productos  con id, nombre, concentracion, presentacion, laboratorio, codigo_barras
     * @return array{
     *     asignaciones: array<int, array{archivo: string, metodo: string}>,
     *     ambiguas: list<array{archivo: string, nombre: string, candidatos: list<int>, motivo: string}>,
     *     sin_pareja: list<array{archivo: string, nombre: string, parecidos: list<int>}>
     * }
     */
    public function emparejar(array $entradas, iterable $productos): array
    {
        $fichas = [];
        $porBarras = [];
        foreach ($productos as $p) {
            $p = (array) (is_object($p) && method_exists($p, 'toArray') ? $p->toArray() : $p);
            $ficha = $this->fichaProducto($p);
            $fichas[$ficha['id']] = $ficha;
            if ($ficha['barras'] !== '') {
                $porBarras[$ficha['barras']][] = $ficha['id'];
            }
        }

        /** @var array<int, list<array{archivo: string, metodo: string, clave: string}>> $reclamos */
        $reclamos = [];
        $ambiguas = [];
        $sinPareja = [];

        foreach ($entradas as $entrada) {
            $archivo = (string) $entrada['archivo'];
            $nombre = (string) ($entrada['nombre'] ?? '');

            /* 1. Código de barras: identifica el envase sin margen de duda. */
            $barras = trim((string) ($entrada['codigo_barras'] ?? ''));
            if ($barras !== '' && isset($porBarras[$barras])) {
                if (count($porBarras[$barras]) === 1) {
                    $reclamos[$porBarras[$barras][0]][] = ['archivo' => $archivo, 'metodo' => 'codigo_barras', 'clave' => 'barras:'.$barras];

                    continue;
                }
                $ambiguas[] = ['archivo' => $archivo, 'nombre' => $nombre, 'candidatos' => $porBarras[$barras], 'motivo' => 'código de barras repetido'];

                continue;
            }

            /* 2 y 3. Nombre, concentración y forma. */
            $foto = $this->fichaEntrada($entrada);
            if ($foto['compacto'] === '') {
                $sinPareja[] = ['archivo' => $archivo, 'nombre' => $nombre, 'parecidos' => []];

                continue;
            }

            $exactos = [];
            $parecidos = [];
            foreach ($fichas as $ficha) {
                $sobrantes = $this->sobrantesTrasNombre($foto['compacto'], $ficha['tokens']);
                if ($sobrantes === null
                    || ! $this->concentracionCompatible($foto, $ficha)
                    || ! $this->formaCompatible($foto['formas'], $ficha['formas'])) {
                    continue;
                }

                if ($this->sonSoloRelleno($sobrantes, $ficha, $foto)) {
                    $exactos[] = $ficha['id'];
                } else {
                    $parecidos[] = $ficha['id'];
                }
            }

            if (count($exactos) === 1) {
                $reclamos[$exactos[0]][] = ['archivo' => $archivo, 'metodo' => 'nombre', 'clave' => $foto['clave']];

                continue;
            }

            if (count($exactos) > 1) {
                $desempate = $this->desempatar($exactos, $foto, $fichas);
                if ($desempate !== null) {
                    $reclamos[$desempate[0]][] = ['archivo' => $archivo, 'metodo' => $desempate[1], 'clave' => $foto['clave']];

                    continue;
                }
                $ambiguas[] = ['archivo' => $archivo, 'nombre' => $nombre, 'candidatos' => $exactos, 'motivo' => 'varios productos con el mismo nombre y concentración'];

                continue;
            }

            $sinPareja[] = ['archivo' => $archivo, 'nombre' => $nombre, 'parecidos' => $parecidos];
        }

        /* Un producto reclamado por dos fotos: si son la misma ficha (dos tomas
           del mismo medicamento) se queda la primera por nombre de archivo; si
           son fichas distintas, alguna está mal y no se asigna ninguna. */
        $asignaciones = [];
        foreach ($reclamos as $productoId => $lista) {
            usort($lista, fn ($a, $b) => strcmp($a['archivo'], $b['archivo']));
            $claves = array_unique(array_column($lista, 'clave'));
            if (count($claves) === 1) {
                $asignaciones[$productoId] = ['archivo' => $lista[0]['archivo'], 'metodo' => $lista[0]['metodo']];

                continue;
            }
            foreach ($lista as $reclamo) {
                $ambiguas[] = [
                    'archivo' => $reclamo['archivo'],
                    'nombre' => (string) $fichas[$productoId]['nombre'],
                    'candidatos' => [$productoId],
                    'motivo' => 'el producto casa con varias fotos distintas',
                ];
            }
        }
        ksort($asignaciones);

        return ['asignaciones' => $asignaciones, 'ambiguas' => $ambiguas, 'sin_pareja' => $sinPareja];
    }

    /**
     * Desempate entre candidatos que casan por nombre, concentración y forma.
     * Cada paso se queda con los candidatos que cumplen; si no cumple ninguno,
     * el paso no dice nada y se sigue con los mismos. Gana el primero que deja
     * uno solo.
     *
     * @param  list<int>  $candidatos
     * @param  array<string, mixed>  $foto
     * @param  array<int, array<string, mixed>>  $fichas
     * @return array{0: int, 1: string}|null producto y método, o null si sigue habiendo varios
     */
    private function desempatar(array $candidatos, array $foto, array $fichas): ?array
    {
        $pasos = [
            /* La concentración completa, con su volumen ("100MG/2ML" gana a
               "100MG X10 AMP"). Solo si la foto declara algo más que la fuerza. */
            ['nombre_concentracion', fn (array $f) => count($foto['concentraciones_completas']) > count($foto['concentraciones'])
                && array_diff($foto['concentraciones_completas'], $f['concentraciones']) === []],
            /* La fuerza escrita gana a la deducida por el volumen del frasco. */
            ['nombre_concentracion', fn (array $f) => array_diff($foto['concentraciones'], $f['concentraciones']) === []],
            ['nombre_laboratorio', fn (array $f) => $this->laboratorioCompatible($foto['laboratorios'], $f['laboratorio'])],
            /* La forma del título: primero quien la escribe igual, después
               quien al menos no escribe otra (una crema no es el ungüento). */
            ['nombre_forma', fn (array $f) => $foto['titulo_formas'] !== []
                && array_intersect($foto['titulo_formas'], $f['formas']['formas']) !== []],
            ['nombre_forma', fn (array $f) => $foto['titulo_formas'] !== []
                && ($f['formas']['formas'] === [] || array_intersect($foto['titulo_formas'], $f['formas']['formas']) !== [])],
            ['nombre_envase', fn (array $f) => $foto['titulo_unidades'] !== null
                && in_array($foto['titulo_unidades'], $f['unidades'], true)],
        ];

        foreach ($pasos as [$metodo, $cumple]) {
            $quedan = array_values(array_filter($candidatos, fn (int $id) => $cumple($fichas[$id])));
            if (count($quedan) === 1) {
                return [$quedan[0], $metodo];
            }
            if ($quedan !== []) {
                $candidatos = $quedan;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function fichaProducto(array $p): array
    {
        $nombre = (string) ($p['nombre'] ?? '');
        $sinSufijo = self::nombreSinSufijoLaboratorio($nombre);
        $tokens = $this->tokensNombre($sinSufijo);
        $laboratorio = self::laboratorio((string) ($p['laboratorio'] ?? ''));
        $textoConcentracion = ((string) ($p['concentracion'] ?? '')).' '.$nombre;
        $concentraciones = self::concentraciones($textoConcentracion);
        $textoForma = $nombre.' '.($p['presentacion'] ?? '');
        $tieneVolumen = array_filter($concentraciones, fn (string $c) => str_ends_with($c, 'ML')) !== [];

        return [
            'id' => (int) $p['id'],
            'nombre' => $nombre,
            'tokens' => $tokens,
            'barras' => trim((string) ($p['codigo_barras'] ?? '')),
            'concentraciones' => $concentraciones,
            'numeros_sueltos' => $this->numerosSueltos($nombre),
            'formas' => $this->formas($textoForma, $tieneVolumen),
            'unidades' => self::unidadesDelNombre($nombre),
            'laboratorio' => $laboratorio,
            'laboratorio_tokens' => $laboratorio === '' ? [] : explode(' ', $laboratorio),
            'laboratorio_compacto' => str_replace(' ', '', $laboratorio),
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>
     */
    private function fichaEntrada(array $entrada): array
    {
        $nombre = (string) ($entrada['nombre'] ?? '');
        $concentracion = (string) ($entrada['concentracion'] ?? '');
        $presentacion = (string) ($entrada['presentacion'] ?? '');
        $concentraciones = self::concentracionesPrincipales($concentracion);
        if ($concentraciones === []) {
            $concentraciones = self::concentracionesPrincipales($nombre);
        }
        $tieneVolumen = array_filter(
            self::concentraciones($concentracion.' '.$presentacion),
            fn (string $c) => str_ends_with($c, 'ML')
        ) !== [];

        $laboratorios = [];
        foreach ((array) ($entrada['laboratorios'] ?? []) as $lab) {
            $lab = self::laboratorio((string) $lab);
            if ($lab !== '') {
                $laboratorios[] = $lab;
            }
        }

        $tokensNombre = $this->tokensNombre($nombre);
        sort($concentraciones);

        $completas = self::concentraciones($concentracion);
        $titulo = (string) ($entrada['titulo'] ?? '');

        return [
            /* Volumen del envase de la foto ("Frasco X 60 mL" → 60ML). */
            'volumenes' => array_values(array_filter(
                self::concentraciones($presentacion),
                fn (string $c) => str_ends_with($c, 'ML')
            )),
            'titulo_formas' => $this->formas($titulo, false)['formas'],
            'titulo_unidades' => self::unidadesDelTitulo($titulo),
            'compacto' => implode('', $tokensNombre),
            'concentraciones' => $concentraciones,
            'concentraciones_completas' => $completas === [] ? $concentraciones : $completas,
            /* La forma de la foto sale de su presentación, no del nombre: en
               "AERO OM" la palabra AERO es la marca, no un aerosol. */
            'formas' => $this->formas($presentacion.' '.$concentracion, $tieneVolumen),
            'laboratorios' => $laboratorios,
            /* Palabras que la propia foto declara; si el producto las repite no son "de más". */
            'palabras' => array_fill_keys($this->tokens($presentacion.' '.$concentracion), true),
            'clave' => implode(' ', $tokensNombre).'|'.implode('+', $concentraciones),
        ];
    }

    /** @return list<string> */
    private function tokens(string $texto): array
    {
        $normal = self::normalizar($texto);

        return $normal === '' ? [] : explode(' ', $normal);
    }

    /** @return list<string> */
    private function tokensNombre(string $texto): array
    {
        return array_values(array_diff($this->tokens($texto), self::SALES));
    }

    /**
     * Si el nombre de la foto (sin espacios) es el comienzo exacto del nombre
     * del producto, cortando en un límite de palabra, devuelve las palabras que
     * sobran; si no, null. Comparar sin espacios hace que "AB-BRONCOL" case con
     * "ABBRONCOL" y con "AB BRONCOL".
     *
     * @param  list<string>  $tokens
     * @return list<string>|null
     */
    private function sobrantesTrasNombre(string $compacto, array $tokens): ?array
    {
        $acumulado = '';
        foreach ($tokens as $i => $token) {
            $acumulado .= $token;
            if (strlen($acumulado) === strlen($compacto)) {
                return $acumulado === $compacto ? array_slice($tokens, $i + 1) : null;
            }
            if (strlen($acumulado) > strlen($compacto) || ! str_starts_with($compacto, $acumulado)) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $sobrantes
     * @param  array<string, mixed>  $ficha
     * @param  array<string, mixed>  $foto
     */
    private function sonSoloRelleno(array $sobrantes, array $ficha, array $foto): bool
    {
        foreach ($sobrantes as $token) {
            if (preg_match('/\d/', $token)              // cantidades, concentraciones, "1OO"
                || strlen($token) <= 2                  // sufijos sueltos de SYSVGES: "F", "M", "CH"
                || isset($this->relleno[$token])
                || isset($this->formaPorPalabra[$token])
                || isset($foto['palabras'][$token])
                || $this->esDelLaboratorio($token, $ficha)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * "PORT", "PORTUGAL" o "IQFARMA" en el nombre son el laboratorio del
     * producto ("PORTUGAL", "IQ FARMA GENERICOS"), no parte del medicamento.
     *
     * @param  array<string, mixed>  $ficha
     */
    private function esDelLaboratorio(string $token, array $ficha): bool
    {
        if (in_array($token, $ficha['laboratorio_tokens'], true)
            || in_array($token, self::ABREVIATURAS_LABORATORIO, true)) {
            return true;
        }
        if (strlen($token) < 3) {
            return false;
        }
        /* Erratas de SYSVGES que contienen el laboratorio entero: "IPORTUGAL". */
        foreach ($ficha['laboratorio_tokens'] as $parte) {
            if (strlen($parte) >= 6 && str_contains($token, $parte)) {
                return true;
            }
        }
        if ($ficha['laboratorio_compacto'] !== '' && str_starts_with($ficha['laboratorio_compacto'], $token)) {
            return true;
        }
        foreach ($ficha['laboratorio_tokens'] as $parte) {
            if (str_starts_with($parte, $token)) {
                return true;
            }
        }

        /* "OQCORP" u "OQC" para "OQ PHARMA S.A.C": empieza por la primera
           palabra del laboratorio. */
        $primera = $ficha['laboratorio_tokens'][0] ?? '';

        return strlen($primera) >= 2 && str_starts_with($token, $primera);
    }

    /**
     * Toda concentración de la foto tiene que estar en el producto. Se acepta
     * también el número sin unidad ("AB-BRONCOL NF 600" frente a "600 mg"),
     * pero nunca una cantidad de envase ("X100").
     *
     * @param  array<string, mixed>  $foto
     * @param  array<string, mixed>  $ficha
     */
    private function concentracionCompatible(array $foto, array $ficha): bool
    {
        /* Un líquido sin fuerza escrita ("PARACETAMOL JBE 60ML PORTUGAL") casa
           con la foto si el frasco tiene el mismo volumen: el nombre ya fijó el
           medicamento y el volumen fija la presentación. Si el producto escribe
           alguna fuerza, manda la regla general. */
        $fuerzas = array_filter($ficha['concentraciones'], fn (string $c) => ! str_ends_with($c, 'ML'));
        if ($fuerzas === [] && $ficha['numeros_sueltos'] === []
            && array_intersect($foto['volumenes'], $ficha['concentraciones']) !== []) {
            return true;
        }

        foreach ($foto['concentraciones'] as $c) {
            if (in_array($c, $ficha['concentraciones'], true)) {
                continue;
            }
            $valor = preg_replace('/[^0-9.]/', '', $c);
            if (in_array($valor, $ficha['numeros_sueltos'], true)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Si ambos lados escriben la forma, tienen que compartir alguna. Si uno
     * solo deja ver la familia (por el envase), basta con que la familia
     * coincida. Si alguno no dice nada, no hay con qué descartar.
     *
     * @param  array{formas: list<string>, familias: list<string>}  $deFoto
     * @param  array{formas: list<string>, familias: list<string>}  $deProducto
     */
    private function formaCompatible(array $deFoto, array $deProducto): bool
    {
        if ($deFoto['formas'] !== [] && $deProducto['formas'] !== []) {
            return array_intersect($deFoto['formas'], $deProducto['formas']) !== [];
        }
        if ($deFoto['familias'] === [] || $deProducto['familias'] === []) {
            return true;
        }

        return array_intersect($deFoto['familias'], $deProducto['familias']) !== [];
    }

    /**
     * @param  list<string>  $deFoto
     */
    private function laboratorioCompatible(array $deFoto, string $deProducto): bool
    {
        if ($deProducto === '') {
            return false;
        }
        $producto = str_replace(' ', '', $deProducto);
        foreach ($deFoto as $lab) {
            $foto = str_replace(' ', '', $lab);
            if (str_starts_with($producto, $foto) || str_starts_with($foto, $producto)
                || explode(' ', $lab)[0] === explode(' ', $deProducto)[0]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Formas escritas y familias (de las formas o, si no hay, del envase).
     *
     * @return array{formas: list<string>, familias: list<string>}
     */
    private function formas(string $texto, bool $tieneVolumen): array
    {
        $tokens = $this->tokens($texto);
        $formas = [];
        foreach ($tokens as $token) {
            if (isset($this->formaPorPalabra[$token])) {
                $formas[$this->formaPorPalabra[$token]] = true;
            }
        }
        /* "TAB VAG" es una tableta vaginal: lo que las fichas llaman óvulo. */
        if (isset($formas['TABLETA']) && array_intersect($tokens, ['VAG', 'VAGINAL']) !== []) {
            unset($formas['TABLETA']);
            $formas['OVULO'] = true;
        }
        $formas = array_keys($formas);

        $familias = array_values(array_unique(array_map(fn (string $f) => self::FAMILIAS[$f], $formas)));
        if ($familias === []) {
            if (array_intersect($tokens, self::ENVASES_SEMISOLIDO) !== []) {
                $familias = ['SEMISOLIDO'];
            } elseif ($tieneVolumen || array_intersect($tokens, self::ENVASES_LIQUIDO) !== []) {
                $familias = ['LIQUIDO'];
            }
        }

        return ['formas' => $formas, 'familias' => $familias];
    }

    /**
     * Números del nombre que no llevan unidad ni son cantidad de envase
     * ("X100", "x20"): "AB-BRONCOL NF 600 INY" → ['600'].
     *
     * @return list<string>
     */
    private function numerosSueltos(string $nombre): array
    {
        $texto = Str::upper(Str::ascii($nombre));
        preg_match_all('/(?<![X\d.,])(\d+(?:[.,]\d+)?)(?![\d.,]*\s*(?:MCG|MG|ML|GRS|GR|G|UI|%|CC))(?![\d.,])/', $texto, $m);

        return array_values(array_unique(array_map(self::numero(...), $m[1])));
    }

    /** Laboratorio normalizado, con la grafía unificada ("FARMAINDUSTRIA" → "FARMINDUSTRIA"). */
    private static function laboratorio(string $texto): string
    {
        $normal = self::normalizar($texto);

        return implode(' ', array_map(
            fn (string $parte) => self::ALIAS_LABORATORIO[$parte] ?? $parte,
            $normal === '' ? [] : explode(' ', $normal)
        ));
    }

    /**
     * Unidades del envase que SYSVGES escribe tras la "X": "ENALAPRIL 20MG
     * X100 TAB" → ['100']. No cuenta un volumen o un peso ("100MGx20ML").
     *
     * @return list<string>
     */
    public static function unidadesDelNombre(string $nombre): array
    {
        preg_match_all('/\bX (\d+)\b(?! (?:ML|MG|MCG|G|GR|GRS|CC)\b)/', self::normalizar($nombre), $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Unidades del envase en el título de la ficha de origen: "... - Caja 100
     * UN" → '100'; "Blister 10 UN" → '10'. Null si no las dice.
     */
    public static function unidadesDelTitulo(string $titulo): ?string
    {
        return preg_match(
            '/\b(?:CAJA|BLISTER|FRASCO|SOBRE|DISPLAY)\s+(\d+)\s+(?:UN|UND|UNIDADES|TABLETAS|CAPSULAS|COMPRIMIDOS|SOBRES|AMPOLLAS)\b/',
            self::normalizar($titulo),
            $m
        ) ? (string) (int) $m[1] : null;
    }

    private static function numero(string $valor): string
    {
        $valor = str_replace(',', '.', $valor);

        return str_contains($valor, '.') ? rtrim(rtrim($valor, '0'), '.') : (string) (int) $valor;
    }
}
