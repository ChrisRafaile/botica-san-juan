/**
 * usePuntoVenta · Estado y operaciones del carrito de mostrador
 * ---------------------------------------------------------------------------
 * Separa la lógica de la venta de su presentación, por dos razones prácticas:
 * se puede probar sin montar la pantalla, y la pantalla queda libre para
 * ocuparse solo de lo que el vendedor ve y teclea.
 *
 * SOBRE LOS TOTALES
 * Los que se calculan aquí son para MOSTRAR mientras se arma la venta. El
 * importe que vale es el que devuelve el servidor al registrarla: el precio y
 * el stock pueden haber cambiado entre que se agregó la línea y se cobró. El
 * cliente nunca es la fuente de verdad del dinero.
 *
 * SOBRE LOS PRECIOS
 * Los precios de la base ya incluyen IGV: son el importe final que paga el
 * cliente. El impuesto se extrae hacia atrás (base = precio / 1.18); nunca se
 * suma encima.
 */

import { computed, ref, watch } from 'vue'
import api from '@/services/api'
import { buscarEnCatalogoLocal } from '@/offline/catalogo'

/* --------------------------------------------------------------------------
   Tipos que devuelve la API del POS
   -------------------------------------------------------------------------- */

export interface FormaVenta {
  unidad_venta: 'unidad' | 'blister' | 'caja'
  factor_unidades: number
  precio: number
  maximo_vendible: number
  disponible: boolean
}

export interface ProductoPos {
  id: number
  nombre: string
  concentracion: string | null
  presentacion: string | null
  laboratorio: string | null
  principio_activo: string | null
  codigo_barras: string | null
  requiere_receta: boolean
  afecto_igv: boolean
  /**
   * Catálogo 07 de la SUNAT: 10 gravado, 20 exonerado, 30 inafecto.
   *
   * Es del PRODUCTO, no de la presentación. Vender en caja o suelto cambia la
   * cantidad y el precio; no cambia si la operación paga IGV. Por eso este
   * campo vive aquí y no dentro de `formas_venta`.
   */
  tipo_afectacion_igv: '10' | '20' | '30'
  afectacion: string
  stock_contable: number
  stock_disponible: number
  dias_para_vencer?: number | null
  nivel_vencimiento?: string | null
  venta_fraccionada: boolean
  formas_venta: FormaVenta[]
  /** Ruta de la foto tal como la guarda la base (también en el catálogo local). */
  imagen?: string | null
  categoria_id?: number | null
  /** Indicaciones o dosis rápida para decírselas al cliente. */
  indicaciones?: string | null
  /** Lote que saldrá primero al vender (FEFO). Sin red no se conoce. */
  lote_fefo?: { codigo_lote: string; fecha_vencimiento: string | null } | null
}

/** Una línea del carrito, ya resuelta a precio y unidades. */
export interface LineaVenta {
  /** Identificador local de la línea; permite repetir el mismo producto
      en dos presentaciones distintas sin que se pisen. */
  clave: string
  producto: ProductoPos
  forma: FormaVenta
  cantidad: number
  /**
   * Precio unitario (P.U.) editado en la caja para la forma de la línea, con
   * IGV. Null o ausente: vale el de la ficha. Solo este viaja al servidor; el
   * de la ficha lo pone el propio servidor con su tabla.
   */
  precio_editado?: number | null
  /** Resultado de la última verificación contra el servidor. */
  disponibilidad?: {
    faltante: number
    cantidad_atendible: number
    lotes: { codigo_lote: string; fecha_vencimiento: string | null; cantidad: number }[]
  }
}

/* --------------------------------------------------------------------------
   Cobro
   -------------------------------------------------------------------------- */

export type MedioPago = 'efectivo' | 'tarjeta' | 'yape' | 'plin' | 'transferencia'

export interface LineaPago {
  medio: MedioPago
  /** Importe que cubre este medio. Con un solo medio lo deduce el servidor. */
  monto?: number
  /** Sólo efectivo: lo que puso el cliente sobre el mostrador. */
  monto_recibido?: number
  /** Últimos 4 de la tarjeta, código de operación de Yape/Plin. */
  referencia?: string
  /** Aviso real de Yape/Plin que el vendedor vinculó al cobro. */
  notificacion_id?: number
}

export const MEDIOS_PAGO: { valor: MedioPago; etiqueta: string; atajo: string }[] = [
  { valor: 'efectivo', etiqueta: 'Efectivo', atajo: '1' },
  { valor: 'tarjeta', etiqueta: 'Tarjeta', atajo: '2' },
  { valor: 'yape', etiqueta: 'Yape', atajo: '3' },
  { valor: 'plin', etiqueta: 'Plin', atajo: '4' },
  { valor: 'transferencia', etiqueta: 'Transferencia', atajo: '5' },
]

/** De estos medios sí se da vuelto: sólo del efectivo. */
export function daVuelto(medio: MedioPago): boolean {
  return medio === 'efectivo'
}

const TASA_IGV = 0.18

/** Precio unitario que vale para la línea: el editado en caja o el de la ficha. */
export function precioDeLinea(linea: Pick<LineaVenta, 'forma' | 'precio_editado'>): number {
  return linea.precio_editado ?? linea.forma.precio
}

/* --------------------------------------------------------------------------
   Supervivencia del carrito
   --------------------------------------------------------------------------
   POR QUÉ HACE FALTA
   El carrito vive en memoria, y en un mostrador eso es frágil: si se agota la
   sesión, se recarga la página sin querer o el navegador se cierra, la venta a
   medio armar desaparece con el cliente delante esperando. Volver a teclear
   ocho productos es exactamente el tipo de fricción que hace que el vendedor
   abandone el sistema y vuelva al de siempre.

   POR QUÉ CADUCA
   Un carrito de ayer no sirve: los precios pueden haber cambiado y el stock
   seguro que sí. Restaurarlo sin más cobraría importes de otro día. Por eso se
   descarta pasado un plazo corto y, aunque esté fresco, se marca como
   recuperado para que la pantalla lo vuelva a verificar contra el servidor
   antes de cobrar.
*/
const CLAVE_CARRITO = 'botica:pos:carrito'

/** Un turno de mostrador. Pasado esto, el carrito ya no representa nada. */
const VIGENCIA_CARRITO_MS = 8 * 60 * 60 * 1000

interface CarritoGuardado {
  guardadoEn: number
  lineas: LineaVenta[]
  cliente: { nombre: string; documento: string; tipo_documento: string }
}

function leerCarritoGuardado(): CarritoGuardado | null {
  try {
    const crudo = localStorage.getItem(CLAVE_CARRITO)
    if (!crudo) return null

    const datos = JSON.parse(crudo) as CarritoGuardado

    if (!Array.isArray(datos?.lineas) || datos.lineas.length === 0) return null

    if (Date.now() - (datos.guardadoEn ?? 0) > VIGENCIA_CARRITO_MS) {
      localStorage.removeItem(CLAVE_CARRITO)
      return null
    }

    return datos
  } catch {
    /* Almacenamiento bloqueado, ventana privada o dato corrupto: se sigue sin
       carrito recuperado, que es peor que tenerlo pero mejor que no arrancar. */
    return null
  }
}

export function usePuntoVenta() {
  const guardado = leerCarritoGuardado()

  const lineas = ref<LineaVenta[]>(guardado?.lineas ?? [])
  const buscando = ref(false)

  /* Cuadrícula del mostrador: catálogo navegable por categoría, aparte de los
     resultados de la búsqueda por teclado. */
  const catalogo = ref<ProductoPos[]>([])
  const cargandoCatalogo = ref(false)
  let peticionCatalogo: AbortController | null = null

  async function cargarCatalogo(categoriaId: number | null = null): Promise<void> {
    peticionCatalogo?.abort()
    peticionCatalogo = new AbortController()
    cargandoCatalogo.value = true

    try {
      const { data } = await api.get<{ data: ProductoPos[] }>('/pos/productos', {
        params: { explorar: 1, limit: 48, ...(categoriaId ? { categoria_id: categoriaId } : {}) },
        signal: peticionCatalogo.signal,
      })
      catalogo.value = data.data
    } catch (error: unknown) {
      if ((error as { code?: string })?.code === 'ERR_CANCELED') return
      /* Sin red la cuadrícula queda vacía y el buscador sigue sirviendo del
         catálogo guardado en la caja. */
      catalogo.value = []
    } finally {
      cargandoCatalogo.value = false
    }
  }
  const resultados = ref<ProductoPos[]>([])
  /* Dice si lo que se ve salio del catalogo guardado en la caja. La
     pantalla lo necesita para avisar de que el stock no esta verificado. */
  const desdeCatalogoLocal = ref(false)
  const registrando = ref(false)

  /** Avisa a la pantalla de que estas líneas vienen de una sesión anterior. */
  const carritoRecuperado = ref(guardado !== null)

  const cliente = ref({
    nombre: guardado?.cliente?.nombre ?? '',
    documento: guardado?.cliente?.documento ?? '',
    tipo_documento: (guardado?.cliente?.tipo_documento ?? 'sin_documento') as
      'dni' | 'ruc' | 'ce' | 'sin_documento',
  })

  /* Se guarda en cada cambio del carrito. Es barato —son unas pocas líneas— y
     evita tener que decidir en qué momentos conviene guardar. */
  watch(
    [lineas, cliente],
    () => {
      try {
        if (lineas.value.length === 0) {
          localStorage.removeItem(CLAVE_CARRITO)
          return
        }

        localStorage.setItem(
          CLAVE_CARRITO,
          JSON.stringify({
            guardadoEn: Date.now(),
            lineas: lineas.value,
            cliente: cliente.value,
          }),
        )
      } catch {
        /* Que no se pueda guardar no debe impedir vender. */
      }
    },
    { deep: true },
  )

  let peticionBusqueda: AbortController | null = null

  /* ------------------------------------------------------------------------
     Búsqueda
     ------------------------------------------------------------------------ */

  /**
   * Busca productos, con red o sin ella.
   * -------------------------------------------------------------------------
   * Con red manda el servidor, que es el único que sabe el stock vendible.
   * Sin red —o si la petición no obtiene respuesta— se busca en el catálogo
   * guardado en la caja.
   *
   * EL ORDEN IMPORTA Y NO ES EL OBVIO
   *
   * No se consulta `navigator.onLine` para decidir: se intenta la API y se
   * cae al catálogo local cuando falla. `navigator.onLine` dice si hay
   * interfaz de red, no si el servidor responde, y un router encendido sin
   * salida a internet devuelve `true`. Preguntarle primero dejaría al
   * vendedor esperando un servidor inalcanzable mientras tiene el catálogo
   * en disco.
   *
   * La excepción es el caso en que la caja YA sabe que está sin red, porque
   * el escuchador del navegador lo anunció: ahí se va directo a lo local sin
   * gastar el intento.
   *
   * Cancela la petición anterior si aún está en vuelo: sin esto, escribir
   * rápido deja varias respuestas compitiendo y la lista puede terminar
   * mostrando el resultado de una búsqueda ya obsoleta.
   */
  async function buscar(termino: string, preferirLocal = false): Promise<void> {
    peticionBusqueda?.abort()

    const aguja = termino.trim()

    if (aguja.length < 2) {
      resultados.value = []
      buscando.value = false
      desdeCatalogoLocal.value = false
      return
    }

    buscando.value = true

    if (preferirLocal) {
      await buscarEnLocal(aguja)
      buscando.value = false
      return
    }

    peticionBusqueda = new AbortController()

    try {
      const { data } = await api.get<{ data: ProductoPos[] }>('/pos/productos', {
        params: { q: aguja, limit: 20 },
        signal: peticionBusqueda.signal,
      })
      resultados.value = data.data
      desdeCatalogoLocal.value = false
    } catch (error: unknown) {
      /* Una petición cancelada no es un fallo: es lo que se buscaba. */
      const cancelada = (error as { code?: string })?.code === 'ERR_CANCELED'
      if (cancelada) return

      /* Un error CON respuesta HTTP es del servidor y hay que verlo: sesión
         caducada, permiso denegado. Caer al catálogo local lo taparía. */
      if ((error as { response?: unknown })?.response !== undefined) {
        resultados.value = []
        desdeCatalogoLocal.value = false
        throw error
      }

      await buscarEnLocal(aguja)
    } finally {
      buscando.value = false
    }
  }

  async function buscarEnLocal(termino: string): Promise<void> {
    try {
      resultados.value = await buscarEnCatalogoLocal(termino)
      desdeCatalogoLocal.value = true
    } catch {
      /* Ni red ni catálogo descargado. Se deja la lista vacía; la pantalla
         ya avisa de que está sin conexión. */
      resultados.value = []
      desdeCatalogoLocal.value = false
    }
  }

  /**
   * Producto cuyo código de barras es exactamente `codigo` (lector USB o
   * cámara), o null si no hay ninguno.
   *
   * Sin red, o si el servidor no responde, se busca en el catálogo local con
   * la misma regla de coincidencia exacta.
   */
  async function buscarPorCodigo(codigo: string, preferirLocal = false): Promise<ProductoPos | null> {
    const limpio = codigo.trim()
    if (!limpio) return null

    const enLocal = async (): Promise<ProductoPos | null> => {
      try {
        const candidatos = await buscarEnCatalogoLocal(limpio)
        return candidatos.find((p) => p.codigo_barras?.trim() === limpio) ?? null
      } catch {
        return null
      }
    }

    if (preferirLocal) return enLocal()

    try {
      /* `q` va también para un servidor aún sin el parámetro `codigo`: su
         búsqueda por texto ya compara el código exacto, y aquí solo se acepta
         la coincidencia exacta. */
      const { data } = await api.get<{ data: ProductoPos[] }>('/pos/productos', {
        params: { codigo: limpio, q: limpio, limit: 50 },
      })
      return data.data.find((p) => p.codigo_barras?.trim() === limpio) ?? null
    } catch (error: unknown) {
      if ((error as { response?: unknown })?.response !== undefined) throw error
      return enLocal()
    }
  }

  function limpiarBusqueda(): void {
    resultados.value = []
  }

  /* ------------------------------------------------------------------------
     Carrito
     ------------------------------------------------------------------------ */

  function claveDe(productoId: number, unidad: string): string {
    return `${productoId}:${unidad}`
  }

  /**
   * Agrega una línea o incrementa la existente.
   *
   * Si el producto ya está en el carrito con la MISMA presentación, suma a esa
   * línea en lugar de duplicarla. Con presentación distinta crea una nueva:
   * dos cajas y tres unidades sueltas del mismo medicamento son dos conceptos
   * con precios diferentes.
   */
  function agregar(producto: ProductoPos, forma: FormaVenta, cantidad = 1): void {
    const clave = claveDe(producto.id, forma.unidad_venta)
    const existente = lineas.value.find((l) => l.clave === clave)

    if (existente) {
      existente.cantidad += cantidad
      return
    }

    lineas.value.push({ clave, producto, forma, cantidad })
  }

  function cambiarCantidad(clave: string, cantidad: number): void {
    const linea = lineas.value.find((l) => l.clave === clave)
    if (!linea) return

    if (cantidad <= 0) {
      quitar(clave)
      return
    }

    linea.cantidad = cantidad
  }

  /**
   * Cambia la presentación de una línea (unidad ↔ caja) sin perder la
   * cantidad. Si ya hay otra línea del mismo producto en esa presentación,
   * se suman en una sola. El precio editado no sobrevive al cambio: era el
   * de la otra presentación.
   */
  function cambiarForma(clave: string, forma: FormaVenta): void {
    const linea = lineas.value.find((l) => l.clave === clave)
    if (!linea || linea.forma.unidad_venta === forma.unidad_venta) return

    const nuevaClave = claveDe(linea.producto.id, forma.unidad_venta)
    const destino = lineas.value.find((l) => l.clave === nuevaClave)

    if (destino) {
      destino.cantidad += linea.cantidad
      quitar(clave)
      return
    }

    linea.clave = nuevaClave
    linea.forma = forma
    linea.precio_editado = null
    linea.disponibilidad = undefined
  }

  /** Edita el P.U. de una línea; null o el mismo de la ficha lo restablece. */
  function cambiarPrecio(clave: string, precio: number | null): void {
    const linea = lineas.value.find((l) => l.clave === clave)
    if (!linea) return

    if (precio === null || !Number.isFinite(precio) || precio <= 0
        || Math.abs(precio - linea.forma.precio) < 0.005) {
      linea.precio_editado = null
      return
    }

    linea.precio_editado = Math.round(precio * 100) / 100
  }

  function quitar(clave: string): void {
    lineas.value = lineas.value.filter((l) => l.clave !== clave)
  }

  function vaciar(): void {
    lineas.value = []
    cliente.value = { nombre: '', documento: '', tipo_documento: 'sin_documento' }
  }

  /* ------------------------------------------------------------------------
     Totales (solo para mostrar)
     ------------------------------------------------------------------------ */

  const totales = computed(() => {
    let gravadoConIgv = 0
    let exonerado = 0
    let inafecto = 0

    for (const linea of lineas.value) {
      /* El importe depende de la presentación; el tratamiento tributario, no.
         La afectación se lee del PRODUCTO aunque se esté vendiendo en caja. */
      const importe = precioDeLinea(linea) * linea.cantidad

      switch (linea.producto.tipo_afectacion_igv) {
        case '20':
          exonerado += importe
          break
        case '30':
          inafecto += importe
          break
        default:
          gravadoConIgv += importe
      }
    }

    /* Los precios YA incluyen IGV: se extrae dividiendo, no sumando. Lo
       exonerado y lo inafecto no llevan impuesto que extraer. */
    const base = gravadoConIgv / (1 + TASA_IGV)
    const igv = gravadoConIgv - base

    return {
      base: redondear(base),
      igv: redondear(igv),
      exonerado: redondear(exonerado),
      inafecto: redondear(inafecto),
      total: redondear(gravadoConIgv + exonerado + inafecto),
      unidades: lineas.value.reduce((n, l) => n + l.cantidad * l.forma.factor_unidades, 0),
      lineas: lineas.value.length,
      /* Para avisar en pantalla sólo cuando hay algo que avisar. */
      hayExonerados: exonerado > 0 || inafecto > 0,
    }
  })

  function redondear(valor: number): number {
    return Math.round(valor * 100) / 100
  }

  /* ------------------------------------------------------------------------
     Verificación y registro
     ------------------------------------------------------------------------ */

  const itemsParaApi = computed(() =>
    lineas.value.map((l) => ({
      producto_id: l.producto.id,
      unidad_venta: l.forma.unidad_venta,
      cantidad: l.cantidad,
      ...(l.precio_editado ? { precio_unitario: l.precio_editado } : {}),
    })),
  )

  /**
   * Contrasta el carrito con el stock real y anota el resultado en cada línea.
   * Se llama antes de cobrar, para poder avisar de faltantes a tiempo.
   */
  async function verificar(): Promise<{ hayFaltantes: boolean }> {
    if (lineas.value.length === 0) return { hayFaltantes: false }

    const { data } = await api.post<{
      data: Array<{
        producto_id: number
        faltante: number
        cantidad_atendible: number
        lotes: { codigo_lote: string; fecha_vencimiento: string | null; cantidad: number }[]
      }>
      hay_faltantes: boolean
    }>('/pos/verificar', { items: itemsParaApi.value })

    /* El servidor responde en el mismo orden en que se enviaron los items. */
    data.data.forEach((resultado, indice) => {
      const linea = lineas.value[indice]
      if (!linea) return

      linea.disponibilidad = {
        faltante: resultado.faltante,
        cantidad_atendible: resultado.cantidad_atendible,
        lotes: resultado.lotes ?? [],
      }
    })

    return { hayFaltantes: data.hay_faltantes }
  }

  /**
   * Registra la venta.
   *
   * `confirmarParcial` viaja al servidor: si hay faltantes y no se confirma,
   * la API responde 409 y no registra nada. Es la salvaguarda de la regla
   * acordada — nunca se cobra una entrega parcial sin que alguien la acepte.
   */
  async function registrar(confirmarParcial = false, pagos: LineaPago[] = []) {
    if (lineas.value.length === 0) {
      throw new Error('No hay productos en la venta.')
    }

    registrando.value = true

    try {
      const { data } = await api.post('/pos/ventas', {
        items: itemsParaApi.value,
        cliente_nombre: cliente.value.nombre || null,
        cliente_documento: cliente.value.documento || null,
        cliente_tipo_documento: cliente.value.tipo_documento,
        confirmar_parcial: confirmarParcial,
        /* Sin medios declarados el servidor asume efectivo exacto: no se
           envía un arreglo vacío disfrazado de decisión. */
        ...(pagos.length > 0 ? { pagos } : {}),
      })

      return data.data
    } finally {
      registrando.value = false
    }
  }

  return {
    lineas,
    resultados,
    desdeCatalogoLocal,
    buscando,
    catalogo,
    cargandoCatalogo,
    cargarCatalogo,
    registrando,
    cliente,
    totales,
    /** Lo que se manda al servidor (expuesto para las pruebas). */
    itemsParaApi,
    carritoRecuperado,
    buscar,
    buscarPorCodigo,
    limpiarBusqueda,
    agregar,
    cambiarCantidad,
    cambiarForma,
    cambiarPrecio,
    quitar,
    vaciar,
    verificar,
    registrar,
  }
}
