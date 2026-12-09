<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Producto extends Model
{
    protected $table = 'productos';

    /**
     * Perfil clínico del producto.
     *
     * Separado de la identidad comercial —nombre y laboratorio— porque son
     * dos cosas distintas: el cliente pide la marca y el consultor de
     * interacciones razona sobre el principio activo.
     */
    public function principioActivo(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PrincipioActivo::class, 'principio_activo_id');
    }

    protected $fillable = [
        'nombre',
        'concentracion',
        'adicional',
        'laboratorio',
        'presentacion',
        'unidad_base',
        'venta_fraccionada',
        'unidades_por_blister',
        'blisters_por_caja',
        'tipo',
        'categoria_id',
        'subcategoria_id',
        'stock',
        'stock_minimo',
        'stock_reposicion',
        'precio',
        'precio_blister',
        'precio_caja',
        'imagen',
        'codigo_barras',
        'codigo_digemid',
        'principio_activo',
        /* Indicaciones o dosis rápida que el POS muestra al buscar. */
        'indicaciones',
        /* Vínculo al perfil clínico. Lo escriben el normalizador, el
           importador del padrón o el químico farmacéutico; nunca llega
           desde una petición del cliente. */
        'principio_activo_id',
        'requiere_receta',
        'laboratorio_fabricante',
        'afecto_igv',
        'tipo_afectacion_igv',
        'base_legal_exoneracion',
    ];

    protected $casts = [
        'precio' => 'decimal:2',
        'precio_blister' => 'decimal:2',
        'precio_caja' => 'decimal:2',
        'stock' => 'integer',
        'unidades_por_blister' => 'integer',
        'blisters_por_caja' => 'integer',
        'stock_minimo' => 'integer',
        'stock_reposicion' => 'integer',
        'venta_fraccionada' => 'boolean',
        'requiere_receta' => 'boolean',
        'afecto_igv' => 'boolean',
    ];

    protected $appends = [
        'imagen_url',
    ];

    /**
     * URL absoluta lista para web y Tauri (`tauri.localhost`).
     *
     * `imagen` conserva el valor original almacenado en la base para no romper
     * comandos ni contratos previos; `imagen_url` resuelve cualquier ruta
     * relativa (`/storage/...`, `storage/...`, `productos/...`, `images/...`)
     * contra `APP_URL`.
     */
    public function getImagenUrlAttribute(): ?string
    {
        return self::resolverImagenUrl($this->attributes['imagen'] ?? null);
    }

    public static function resolverImagenUrl(?string $imagen): ?string
    {
        $valor = trim((string) $imagen);
        if ($valor === '') {
            return null;
        }

        if (preg_match('#^(https?://|data:|blob:)#i', $valor)) {
            return $valor;
        }

        if (str_starts_with($valor, '//')) {
            return 'https:'.$valor;
        }

        $relativa = ltrim($valor, '/');
        if (str_starts_with($relativa, 'productos/')) {
            $relativa = 'storage/'.$relativa;
        }

        $base = rtrim((string) config('app.url', ''), '/');

        return $base !== '' ? "{$base}/{$relativa}" : "/{$relativa}";
    }

    /* ======================================================================
       Afectación al IGV
       ======================================================================
       La presentación comercial —unidad, blíster o caja— NO interviene aquí.
       Es el mismo medicamento: cambia cuánto se entrega y a qué precio, no si
       la operación está gravada. El tratamiento tributario es del producto y
       se aplica igual a las tres formas de venta.
    */

    /** Catálogo 07 de la SUNAT, reducido a lo que una botica necesita. */
    public const GRAVADO   = '10';
    public const EXONERADO = '20';
    public const INAFECTO  = '30';

    public const TIPOS_AFECTACION = [
        self::GRAVADO   => 'Gravado',
        self::EXONERADO => 'Exonerado',
        self::INAFECTO  => 'Inafecto',
    ];

    /**
     * Por qué un producto no paga IGV.
     *
     * Se guarda la base legal, no sólo el hecho, porque la lista de
     * medicamentos exonerados la actualiza el MINSA cada año por Decreto
     * Supremo: cuando salga la nueva, hay que saber qué productos revisar.
     */
    public const BASES_LEGALES = [
        /* Verificado contra el texto oficial del TUO (sunat.gob.pe, literal A
           del Apéndice I): NO contiene ni una sola partida del capítulo 30,
           el de productos farmacéuticos. Son productos agrícolas frescos,
           fertilizantes, lana, algodón, oro y algunos vehículos. Para una
           botica sólo aplicaría si vendiera alimentos frescos. */
        'apendice_i' => 'Apéndice I del TUO de la Ley del IGV · bienes exonerados, sin medicamentos',

        /* Aquí es donde está la exoneración de medicamentos. La relación de
           principios activos la aprueba el MINSA por Decreto Supremo y se
           actualiza cada año, por eso hay que anotar cuál aplica. */
        'ley_27450'  => 'Ley 27450 · medicamentos oncológicos y para VIH/SIDA',
        'ley_28553'  => 'Ley 28553 · medicamentos para diabetes',
        'otra'       => 'Otra norma (detallar con el contador)',
    ];

    public function estaGravado(): bool
    {
        return $this->tipo_afectacion_igv === self::GRAVADO;
    }

    public function estaExonerado(): bool
    {
        return $this->tipo_afectacion_igv === self::EXONERADO;
    }

    public function esInafecto(): bool
    {
        return $this->tipo_afectacion_igv === self::INAFECTO;
    }

    public function etiquetaAfectacion(): string
    {
        return self::TIPOS_AFECTACION[$this->tipo_afectacion_igv] ?? 'Gravado';
    }

    public function scopeExonerados($query)
    {
        return $query->where('tipo_afectacion_igv', self::EXONERADO);
    }

    public function scopeGravados($query)
    {
        return $query->where('tipo_afectacion_igv', self::GRAVADO);
    }

    /**
     * Escapa comodines SQL LIKE (\, %, _) para tratar la entrada del usuario como texto literal.
     */
    public static function escaparLike(string $valor): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valor);
    }

    /**
     * Búsqueda insensible a mayúsculas y tildes sobre las columnas indicadas.
     * En PostgreSQL delega en `public.f_unaccent` para aprovechar índices GIN trigram.
     *
     * @param  list<string>  $columnas
     */
    public function scopeBuscar(
        Builder $query,
        string $termino,
        array $columnas = ['nombre', 'principio_activo', 'laboratorio']
    ): Builder {
        $limpio = trim($termino);
        if ($limpio === '' || $columnas === []) {
            return $query;
        }

        $patron = '%'.self::escaparLike($limpio).'%';
        $esPostgres = $query->getConnection()->getDriverName() === 'pgsql';

        return $query->where(function (Builder $sub) use ($columnas, $patron, $esPostgres) {
            foreach ($columnas as $columna) {
                if ($esPostgres) {
                    $sub->orWhereRaw(
                        "lower(public.f_unaccent({$columna})) LIKE lower(public.f_unaccent(?)) ESCAPE '\\'",
                        [$patron]
                    );
                } else {
                    $sub->orWhereRaw(
                        "lower({$columna}) LIKE lower(?) ESCAPE '\\'",
                        [$patron]
                    );
                }
            }
        });
    }

    /**
     * Orden «Destacados / Relevancia» para el catálogo público:
     * 1) disponibles según lotes FEFO vigentes con fotografía real,
     * 2) disponibles según lotes FEFO vigentes con ilustración referencial,
     * 3) resto (sin stock FEFO), ordenados alfabéticamente y por id para estabilidad.
     */
    public function scopeOrdenDestacado(Builder $query): Builder
    {
        $subLotes = Lote::query()
            ->selectRaw('1')
            ->whereColumn('lotes.producto_id', 'productos.id')
            ->disponible();

        $sqlDisponible = "EXISTS ({$subLotes->toSql()})";
        $sqlFotoReal = "(productos.imagen IS NOT NULL AND trim(productos.imagen) <> '' AND lower(trim(productos.imagen)) <> 'images/default_image.png')";

        $bindings = $subLotes->getBindings();

        return $query
            ->orderByRaw(
                "CASE WHEN {$sqlDisponible} AND {$sqlFotoReal} THEN 0 WHEN {$sqlDisponible} THEN 1 ELSE 2 END",
                array_merge($bindings, $bindings)
            )
            ->orderBy('productos.nombre')
            ->orderBy('productos.id');
    }

    /**
     * Mantiene `afecto_igv` como espejo de la afectación.
     *
     * La columna booleana sigue existiendo porque hay consultas y pantallas
     * que la usan. Dejar que las dos se editen por separado sería pedir que se
     * contradigan: aquí la fuente de verdad es `tipo_afectacion_igv` y la otra
     * se deriva, nunca al revés.
     */
    protected static function booted(): void
    {
        static::saving(function (self $producto) {
            $tipo = $producto->tipo_afectacion_igv ?? self::GRAVADO;

            if (! array_key_exists($tipo, self::TIPOS_AFECTACION)) {
                $tipo = self::GRAVADO;
            }
            /* Siempre se asigna: si llegó vacía (null) la columna NOT NULL la
               rechazaría aunque aquí ya se decidió que es gravado. */
            $producto->tipo_afectacion_igv = $tipo;

            $producto->afecto_igv = $tipo === self::GRAVADO;

            /* Un producto gravado no arrastra base legal de exoneración: si
               dejó de estar exonerado, el motivo ya no aplica. */
            if ($tipo === self::GRAVADO) {
                $producto->base_legal_exoneracion = null;
            }
        });
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class, 'categoria_id');
    }

    public function subcategoria(): BelongsTo
    {
        return $this->belongsTo(Subcategoria::class, 'subcategoria_id');
    }

    public function digemidCatalogo(): BelongsTo
    {
        return $this->belongsTo(DigemidCatalogo::class, 'codigo_digemid', 'codigo_digemid');
    }

    public function carritos()
    {
        return $this->hasMany(Carrito::class, 'producto_id');
    }

    public function pedidoDetalles()
    {
        return $this->hasMany(PedidoDetalle::class, 'producto_id');
    }

    public function lotes()
    {
        return $this->hasMany(Lote::class, 'producto_id');
    }

    public function movimientos()
    {
        return $this->hasMany(MovimientoStock::class, 'producto_id');
    }

    public function incidencias()
    {
        return $this->hasMany(IncidenciaVenta::class, 'producto_id');
    }
}
