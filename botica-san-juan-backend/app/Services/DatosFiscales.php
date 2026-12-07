<?php

namespace App\Services;

use App\Models\Configuracion;
use Illuminate\Database\QueryException;

/**
 * Datos fiscales del emisor: quién vende, con qué RUC y cómo se imprime.
 * ---------------------------------------------------------------------------
 * DE DONDE SALEN
 *
 * De la fila `datos_fiscales` de `configuraciones`, que el dueño edita desde
 * Configuración. Cada campo que esa fila no tenga —o tenga vacío— cae a su
 * equivalente de `config/company.php` (variables COMPANY_* de Render), así que
 * una instalación sin la fila sigue imprimiendo lo de siempre, y la dirección
 * o el teléfono que aún no se escribieron en el panel salen del entorno.
 *
 * POR QUE UN SOLO SITIO
 *
 * El RUC aparece en el XML firmado, en el nombre de los archivos, en el PDF,
 * en el QR y en el ticket térmico. Si cada pieza lo leyera por su lado, bastaba
 * con que una siguiera mirando el .env para que el papel dijera un RUC y el
 * comprobante declarado otro: un QR que la app de la SUNAT no encuentra. Todo
 * el que necesite un dato del emisor lo pide aquí.
 *
 * CACHE POR PETICION
 *
 * La boleta pide el RUC cinco o seis veces mientras se compone; se lee la base
 * una vez y se guarda en la instancia. El servicio se registra `scoped`, así
 * que cada petición o trabajo en cola empieza con una lectura fresca y un
 * cambio guardado desde el panel se ve en el siguiente comprobante.
 */
class DatosFiscales
{
    public const CLAVE = 'datos_fiscales';

    public const ANCHOS_TICKET = ['80mm', '58mm'];

    /** Lema del encabezado del ticket, el mismo del sistema anterior. */
    public const LEMA = 'Venta de Productos Farmacéuticos y de Tocador de Calidad y Garantía';

    /**
     * Valores oficiales del emisor, tal como los imprime el sistema anterior.
     * Los que no se conocen (horario) no se inventan: quedan nulos, caen al entorno y el dueño los
     * completa desde Configuración. La impresora es la cola de comprobantes
     * de la POS-80C del local.
     */
    public const OFICIALES = [
        'ruc'               => '10075148297',
        'razon_social'      => 'RAFAILE ORUE RUTHERFORD LINCOLN',
        'nombre_comercial'  => 'BOTICAS SAN JUAN',
        'direccion'         => 'AV. SANTA ROSA 103 URB. LOS PINOS S.J.L. LIMA LIMA',
        'telefono'          => '963341343',
        'correo'            => 'boticassanjuan16@gmail.com',
        'horario'           => null,
        'igv'               => 18,
        'ancho_ticket'      => '80mm',
        'impresora_termica' => 'F_ELECT METRITO',
    ];

    /** Campo propio → clave de `config/company.php` que lo respalda. */
    private const RESPALDO_CONFIG = [
        'ruc'              => 'company.ruc',
        'razon_social'     => 'company.razon_social',
        'nombre_comercial' => 'company.nombre_comercial',
        'direccion'        => 'company.direccion',
        'telefono'         => 'company.telefono',
        'correo'           => 'company.email',
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /**
     * @param  array<string, mixed>|null  $guardados  Lo que ya se leyó de la base. Nulo: se
     *                                                 lee al primer uso.
     */
    public function __construct(private ?array $guardados = null)
    {
    }

    /**
     * Los diez campos resueltos: lo guardado y, si falta, el entorno.
     *
     * @return array{ruc: string, razon_social: string, nombre_comercial: string, direccion: string, telefono: string, correo: string, horario: string, igv: float, ancho_ticket: string, impresora_termica: string}
     */
    public function todos(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $guardados = $this->guardados();

        $texto = function (string $campo) use ($guardados): string {
            $valor = trim((string) ($guardados[$campo] ?? ''));
            if ($valor === '' && isset(self::RESPALDO_CONFIG[$campo])) {
                $valor = trim((string) config(self::RESPALDO_CONFIG[$campo], ''));
            }

            return $valor;
        };

        $igv = $guardados['igv'] ?? null;
        $ancho = (string) ($guardados['ancho_ticket'] ?? '');

        return $this->cache = [
            'ruc'               => $texto('ruc'),
            'razon_social'      => $texto('razon_social'),
            'nombre_comercial'  => $texto('nombre_comercial'),
            'direccion'         => $texto('direccion'),
            'telefono'          => $texto('telefono'),
            'correo'            => $texto('correo'),
            'horario'           => $texto('horario'),
            /* Sin tasa guardada, la del motor fiscal (IGV_TASA), en porcentaje. */
            'igv'               => is_numeric($igv)
                ? (float) $igv
                : round((float) config('inventario.tasa_igv', 0.18) * 100, 2),
            'ancho_ticket'      => in_array($ancho, self::ANCHOS_TICKET, true) ? $ancho : '80mm',
            'impresora_termica' => $texto('impresora_termica'),
        ];
    }

    public function ruc(): string
    {
        return $this->todos()['ruc'];
    }

    public function razonSocial(): string
    {
        return $this->todos()['razon_social'];
    }

    /** El nombre de fantasía; si no hay, la razón social. */
    public function nombreComercial(): string
    {
        return $this->todos()['nombre_comercial'] ?: $this->todos()['razon_social'];
    }

    /** Tasa de IGV en porcentaje (18), para imprimirla. */
    public function igv(): float
    {
        return $this->todos()['igv'];
    }

    /**
     * Guarda los campos recibidos (ya validados) encima de lo que hubiera.
     *
     * Un campo que no viene no se toca; uno que viene vacío se guarda nulo y
     * vuelve a caer al entorno. Así el panel puede mandar solo lo que cambió.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>  Los campos resueltos tras guardar.
     */
    public function guardar(array $datos): array
    {
        $actuales = Configuracion::leer(self::CLAVE) ?? [];

        foreach (array_keys(self::OFICIALES) as $campo) {
            if (! array_key_exists($campo, $datos)) {
                continue;
            }
            $valor = $datos[$campo];
            if (is_string($valor)) {
                $valor = trim($valor);
            }
            $actuales[$campo] = ($valor === '' || $valor === null) ? null : $valor;
        }

        if (isset($actuales['igv'])) {
            $actuales['igv'] = (float) $actuales['igv'];
        }

        Configuracion::guardar(self::CLAVE, $actuales);
        $this->guardados = $actuales;
        $this->cache = null;

        return $this->todos();
    }

    /** Descarta lo leído: la próxima consulta vuelve a la base. */
    public function olvidar(): void
    {
        $this->guardados = null;
        $this->cache = null;
    }

    /** @return array<string, mixed> */
    private function guardados(): array
    {
        if ($this->guardados !== null) {
            return $this->guardados;
        }

        /* Sin la tabla (una instalación a medio migrar, un comando que corre
           antes de `migrate`) se imprime con el entorno en vez de romper la
           emisión: el RUC del .env es mejor que ninguna boleta. */
        try {
            return $this->guardados = Configuracion::leer(self::CLAVE) ?? [];
        } catch (QueryException $e) {
            report($e);

            return $this->guardados = [];
        }
    }
}
