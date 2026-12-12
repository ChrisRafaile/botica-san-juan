<script setup lang="ts">
/**
 * AdminPosView · Punto de venta de mostrador
 * ---------------------------------------------------------------------------
 * DISEÑADA PARA TECLADO, NO PARA RATÓN
 *
 * El sistema actual de la botica (SYSVGES) se opera con F4, F7, F8 sin soltar
 * el teclado, y quien atiende lo hace con un cliente delante. Un punto de
 * venta que obligue a apuntar y hacer clic es más lento que lo que ya tienen,
 * por muy moderno que se vea — y eso bastaría para que dejaran de usarlo.
 *
 * Atajos, calcados de la lógica del sistema anterior:
 *   F2        buscar producto
 *   ↑ ↓       moverse por los resultados
 *   Enter     pedir la cantidad del producto marcado; Enter otra vez la agrega
 *   1 2 3     elegir presentación mientras se navega (unidad/blíster/caja)
 *   F11       editar el precio unitario (P.U.) de la línea seleccionada
 *   F4 / F7   cobrar (F7 es la tecla de cobro en SYSVGES)
 *   F8        datos del cliente
 *   Supr      quitar la línea seleccionada
 *   Esc       cerrar el panel abierto o limpiar la búsqueda
 *
 * El foco vuelve siempre al cuadro de búsqueda después de agregar: la
 * secuencia natural es escribir, Enter, cantidad, Enter, sin tocar nada más.
 */

import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import {
  Search, ShoppingCart, Trash2, User, Receipt, TriangleAlert,
  Package, X, CircleCheck, Keyboard, Loader, QrCode, Printer, ScanBarcode, Pencil, Smartphone,
} from 'lucide-vue-next'
import {
  usePuntoVenta, MEDIOS_PAGO, daVuelto, precioDeLinea,
  type ProductoPos, type FormaVenta, type MedioPago, type LineaPago,
} from '../composables/usePuntoVenta'
import ClientePosPanel from '../components/ClientePosPanel.vue'
import { useAdminToast } from '../composables/useAdminToast'
import BoticaButton from '../components/ui/BoticaButton.vue'
import BoticaBadge from '../components/ui/BoticaBadge.vue'
import { etiquetaVencimiento, tonoVencimiento } from '../utils/vencimientos'
import { motivoNoEmitible, puedeFactura as puedeFacturaCliente } from '../utils/comprobante'
import BoticaEstadoVacio from '../components/ui/BoticaEstadoVacio.vue'
import EstadoConexionCaja from '../components/EstadoConexionCaja.vue'
import TicketContingencia from '../components/TicketContingencia.vue'
import QrComprobante from '../components/QrComprobante.vue'
import EscanerCamara from '../components/EscanerCamara.vue'
import { useLectorCodigoBarras } from '../composables/useLectorCodigoBarras'
import { imprimirTicketDeComprobante, imprimirTicketDeNotaVenta } from '../services/ticketComprobante'
import { mensajeDeError } from '@/services/impresionNativa'
import { esEscritorio } from '@/services/impresionNativa'
import { cobrosConQr, obtenerMediosQr, type MediosQr } from '../services/mediosPagoQr'
import {
  coincideConTotal, descartarPagoMovil, haceCuanto, ETIQUETA_BILLETERA, type PagoMovilReciente,
} from '../services/pagosMoviles'
import { usePagosMovilesRecientes } from '../composables/usePagosMovilesRecientes'
import { urlDeMedia } from '@/utils/media'
import ImagenConRespaldo from '@/components/ImagenConRespaldo.vue'
import api from '@/services/api'
import { useOfflineStore } from '@/stores/offline'
import { useAuthStore } from '@/stores/auth'
import { reconciliarCorrelativo, siguienteNotaContingencia } from '@/offline/notaContingencia'
import { sincronizarCatalogo } from '@/offline/catalogo'
import type { ComprobanteEmitido, NotaVentaEmitida, TipoComprobante, VentaLocal } from '@/offline/tipos'

const {
  lineas, resultados, catalogo, cargandoCatalogo, cargarCatalogo, desdeCatalogoLocal, buscando, registrando, cliente, totales, carritoRecuperado,
  buscar, buscarPorCodigo, limpiarBusqueda, agregar, cambiarCantidad, cambiarForma, cambiarPrecio, quitar, vaciar,
  verificar, registrar,
} = usePuntoVenta()

const { notifyError, notifySuccess } = useAdminToast()

/* Filtros rápidos de la cuadrícula. «Todas» es null. */
const categorias = ref<{ id: number; nombre: string }[]>([])
const categoriaActiva = ref<number | null>(null)

async function cargarCategorias() {
  try {
    type Cat = { id: number; nombre: string; productos_count?: number }
    const { data } = await api.get<Cat[] | { data: Cat[] }>('/categorias', {
      params: { activa: 1, with_counts: 1 },
    })
    const lista = Array.isArray(data) ? data : data.data
    /* Un filtro que deja la cuadrícula vacía es ruido: solo las que tienen productos. */
    categorias.value = lista.filter((c) => (c.productos_count ?? 1) > 0)
  } catch {
    categorias.value = []
  }
}

function elegirCategoria(id: number | null) {
  categoriaActiva.value = id
  void cargarCatalogo(id)
}

const termino = ref('')
const campoBusqueda = ref<HTMLInputElement | null>(null)
const indiceMarcado = ref(0)
const listaResultados = ref<HTMLElement | null>(null)
const lineaSeleccionada = ref<string | null>(null)

/* Edición del P.U.: clic en el precio de la línea o F11 sobre la seleccionada.
   Enter guarda, Esc deja el precio como estaba. */
const lineaEditandoPrecio = ref<string | null>(null)
const precioEnEdicion = ref<string>('')

function editarPrecio(clave: string) {
  const linea = lineas.value.find((l) => l.clave === clave)
  if (!linea) return
  lineaSeleccionada.value = clave
  lineaEditandoPrecio.value = clave
  precioEnEdicion.value = precioDeLinea(linea).toFixed(2)
  nextTick(() => {
    const campo = document.querySelector<HTMLInputElement>('[data-prueba="editar-precio"]')
    campo?.focus()
    campo?.select()
  })
}

function guardarPrecio() {
  if (!lineaEditandoPrecio.value) return
  const valor = Number(precioEnEdicion.value.replace(',', '.'))
  cambiarPrecio(lineaEditandoPrecio.value, Number.isFinite(valor) && valor > 0 ? valor : null)
  lineaEditandoPrecio.value = null
  enfocarBusqueda()
}

function cancelarPrecio() {
  lineaEditandoPrecio.value = null
  enfocarBusqueda()
}

/** "31/08/2028" a partir de "2028-08-31". */
function fechaCorta(iso: string | null | undefined): string {
  if (!iso) return ''
  const [a, m, d] = iso.slice(0, 10).split('-')
  return `${d}/${m}/${a}`
}
const panelCliente = ref(false)
const panelAtajos = ref(false)
const confirmacionParcial = ref<null | { faltantes: number; total: number }>(null)
const qrComprobanteId = ref<number | null>(null)
const ultimaVenta = ref<null | {
  id: number
  total: number
  comprobante: ComprobanteEmitido | null
  notaVenta?: NotaVentaEmitida | null
}>(null)

/* Contingencia: el store decide el camino del cobro y la vista solo refleja
   su estado. */
const offline = useOfflineStore()
const auth = useAuthStore()
const ventaDeContingencia = ref<VentaLocal | null>(null)

let temporizador: number | undefined
let dejarDeVigilarLaRed: (() => void) | null = null

/* ---------------------------------------------------------------------------
   Estado del cobro
   ---------------------------------------------------------------------------
   El caso corriente en mostrador es efectivo y exacto, así que el panel abre
   ya resuelto para ese caso: basta pulsar Enter. Todo lo demás —cambiar de
   medio, declarar cuánto entregó el cliente, dividir el pago— está a una tecla
   de distancia, pero no estorba a la venta rápida.
*/
const panelCobro = ref(false)
const medioElegido = ref<MedioPago>('efectivo')
const recibido = ref<number | null>(null)
const referenciaPago = ref('')
const campoRecibido = ref<HTMLInputElement | null>(null)

/* Segundo medio, sólo cuando el cliente divide el pago. */
const dividir = ref(false)
const medioSecundario = ref<MedioPago>('yape')
const montoPrimero = ref<number | null>(null)

const vuelto = computed(() => {
  if (!daVuelto(medioElegido.value) || recibido.value === null) return 0
  return Math.round((recibido.value - importePrimero.value) * 100) / 100
})

/** Lo que cubre el primer medio: todo, o la parte declarada si se divide. */
const importePrimero = computed(() => {
  if (!dividir.value) return totales.value.total
  return Math.min(montoPrimero.value ?? 0, totales.value.total)
})

const importeSegundo = computed(
  () => Math.round((totales.value.total - importePrimero.value) * 100) / 100,
)

/* QR de Yape y Plin de la botica (Configuración). Se piden al abrir la caja;
   si fallan, el cobro sigue igual, solo que sin el QR en pantalla. */
const mediosQr = ref<MediosQr | null>(null)
const qrsRotos = ref<Set<string>>(new Set())

function marcarQrRoto(medio: string) {
  qrsRotos.value = new Set(qrsRotos.value).add(medio)
}

const esBilletera = (medio: MedioPago) => medio === 'yape' || medio === 'plin'

/** Lo que se cobra con Yape o Plin en este cobro, con el monto exacto de cada uno. */
const cobrosConQrEnPantalla = computed(() =>
  cobrosConQr(
    {
      medio: medioElegido.value,
      monto: importePrimero.value,
      segundoMedio: dividir.value ? medioSecundario.value : null,
      montoSegundo: importeSegundo.value,
    },
    mediosQr.value,
  ).map(cobro => ({ ...cobro, imagen: urlDeMedia(cobro.imagen) ?? '' })),
)

async function cargarMediosQr() {
  try {
    mediosQr.value = await obtenerMediosQr()
    qrsRotos.value = new Set()
  } catch {
    mediosQr.value = null
  }
}

/* ---------------------------------------------------------------------------
   Avisos reales de Yape y Plin
   ---------------------------------------------------------------------------
   El celular de la botica reenvía cada notificación de pago al servidor y la
   caja los muestra aquí. Elegir uno al cobrar deja la venta vinculada a ese
   pago (remitente y código de seguridad incluidos).

   REGLA: el aviso es una ayuda, nunca un requisito. Si el celular se queda
   sin batería o sin datos, no llega nada y se cobra exactamente igual que
   antes. Nada de lo que hay aquí entra en `cobroValido`.
*/
const pagosMoviles = usePagosMovilesRecientes()
/** Aviso elegido para vincular en el cobro abierto. */
const pagoMovilElegido = ref<number | null>(null)
/** Aviso pulsado fuera del cobro: se aplica al abrir el panel. */
const intencionPagoMovil = ref<PagoMovilReciente | null>(null)

/** Lo que cubre la línea pagada con billetera en el cobro abierto. */
const importeBilletera = computed(() => {
  if (esBilletera(medioElegido.value)) return importePrimero.value
  if (dividir.value && esBilletera(medioSecundario.value)) return importeSegundo.value
  return 0
})

const hayBilleteraEnCobro = computed(() => importeBilletera.value > 0)

/** Avisos coherentes con el carrito: monto exacto al total de la venta. */
function coincideConCarrito(pago: Pick<PagoMovilReciente, 'monto'>): boolean {
  return lineas.value.length > 0 && coincideConTotal(pago, totales.value.total)
}

/** Si solo un aviso cuadra con lo que se cobra por billetera, se propone él. */
function proponerPagoMovil(): void {
  if (pagoMovilElegido.value !== null || !hayBilleteraEnCobro.value) return
  const candidatos = pagosMoviles.pagos.value.filter((p) => coincideConTotal(p, importeBilletera.value))
  if (candidatos.length === 1) pagoMovilElegido.value = candidatos[0]!.id
}

watch([medioElegido, medioSecundario, dividir], () => {
  if (!panelCobro.value) return
  if (!hayBilleteraEnCobro.value) {
    pagoMovilElegido.value = null
    return
  }
  proponerPagoMovil()
})

/* Un aviso que llega con el cobro ya abierto también se propone. */
watch(() => pagosMoviles.pagos.value.map((p) => p.id).join(','), () => {
  if (panelCobro.value) proponerPagoMovil()
})

function elegirPagoMovil(id: number | null): void {
  pagoMovilElegido.value = pagoMovilElegido.value === id ? null : id
}

/** «Usar al cobrar» desde el aviso flotante. */
function usarPagoMovil(pago: PagoMovilReciente): void {
  if (lineas.value.length === 0) {
    notifyError('Venta vacía', 'Agrega los productos y luego elige el pago recibido.')
    return
  }
  intencionPagoMovil.value = pago
  void cobrar()
}

async function descartarAviso(pago: PagoMovilReciente): Promise<void> {
  pagosMoviles.ocultar(pago.id)
  try {
    await descartarPagoMovil(pago.id)
    pagosMoviles.quitar(pago.id)
  } catch {
    /* Si falla, queda oculto en esta caja y sigue elegible al cobrar. */
  }
}

/** Billetes habituales, para no teclear el importe recibido. */
const atajosEfectivo = computed(() => {
  const t = importePrimero.value
  return [10, 20, 50, 100, 200].filter((b) => b > t).slice(0, 4)
})

/* ---------------------------------------------------------------------------
   Comprobante
   ---------------------------------------------------------------------------
   Boleta por defecto. Factura solo con RUC de 11 dígitos y razón social, y una
   boleta de más de S/ 700 exige identificar al comprador: son las reglas de
   SUNAT, y el servidor las vuelve a comprobar (responde 422 y no registra la
   venta). Aquí se comprueban antes para no hacer esperar al cliente por un
   rechazo seguro.
*/
const tipoComprobante = ref<TipoComprobante>('boleta')
/* Un solo cobro a la vez: el envío a SUNAT es síncrono y puede tardar unos
   segundos; un segundo Enter no debe registrar otra venta. */
const enviandoCobro = ref(false)

const puedeFactura = computed(() => puedeFacturaCliente({
  tipoDocumento: cliente.value.tipo_documento,
  documento: cliente.value.documento,
  nombre: cliente.value.nombre,
}))

const errorComprobante = computed<string | null>(() => motivoNoEmitible({
  tipo: tipoComprobante.value,
  tipoDocumento: cliente.value.tipo_documento,
  documento: cliente.value.documento,
  nombre: cliente.value.nombre,
  total: totales.value.total,
}))

const ESTADO_SUNAT: Record<ComprobanteEmitido['estado_sunat'], string> = {
  aceptada: 'aceptada por SUNAT',
  observada: 'aceptada con observaciones',
  rechazada: 'rechazada por SUNAT',
  pendiente: 'pendiente de envío a SUNAT',
}

const cobroValido = computed(() => {
  if (enviandoCobro.value) return false
  if (errorComprobante.value !== null) return false
  if (dividir.value && importePrimero.value <= 0) return false
  if (dividir.value && importeSegundo.value <= 0) return false
  if (daVuelto(medioElegido.value) && recibido.value !== null
      && recibido.value + 0.005 < importePrimero.value) return false
  return true
})

function abrirCobro(): void {
  medioElegido.value = 'efectivo'
  recibido.value = null
  referenciaPago.value = ''
  dividir.value = false
  medioSecundario.value = 'yape'
  montoPrimero.value = null
  tipoComprobante.value = 'boleta'
  pagoMovilElegido.value = null

  /* Viene de «Usar al cobrar»: el medio y el aviso ya están decididos. */
  if (intencionPagoMovil.value !== null) {
    medioElegido.value = intencionPagoMovil.value.billetera
    pagoMovilElegido.value = intencionPagoMovil.value.id
    intencionPagoMovil.value = null
  }

  panelCobro.value = true

  nextTick(() => campoRecibido.value?.focus())
}

/** Traduce el estado del panel a lo que espera la API. */
function armarPagos(): LineaPago[] {
  const primero: LineaPago = { medio: medioElegido.value }

  if (dividir.value) primero.monto = importePrimero.value

  if (daVuelto(medioElegido.value) && recibido.value !== null) {
    primero.monto_recibido = recibido.value
  }

  if (referenciaPago.value.trim()) primero.referencia = referenciaPago.value.trim()

  /* El aviso va en la línea pagada con billetera. Si el servidor no puede
     vincularlo (ya usado, monto distinto), registra la venta igual. */
  const aviso = hayBilleteraEnCobro.value ? pagoMovilElegido.value : null
  if (aviso !== null && esBilletera(medioElegido.value)) primero.notificacion_id = aviso

  if (!dividir.value) return [primero]

  const segundo: LineaPago = { medio: medioSecundario.value, monto: importeSegundo.value }
  if (aviso !== null && !esBilletera(medioElegido.value) && esBilletera(medioSecundario.value)) {
    segundo.notificacion_id = aviso
  }

  return [primero, segundo]
}

/* ---------------------------------------------------------------------------
   Búsqueda con rebote
   --------------------------------------------------------------------------- */

watch(termino, (valor) => {
  if (temporizador) window.clearTimeout(temporizador)

  /* 250 ms: por debajo se lanzan peticiones a cada tecla; por encima el
     vendedor percibe que la lista "va detrás" de lo que escribe. */
  temporizador = window.setTimeout(async () => {
    try {
      /* Si la caja YA sabe que no hay red, se va directo al catalogo
         local en vez de gastar un intento contra un servidor que no
         esta. */
      await buscar(valor, !offline.enLinea)
      indiceMarcado.value = 0
      /* Una búsqueda nueva empieza arriba, donde está la marca. */
      if (listaResultados.value) listaResultados.value.scrollTop = 0
    } catch {
      notifyError('Búsqueda fallida', 'No se pudo consultar el catálogo.')
    }
  }, 250)
})

const productoMarcado = computed<ProductoPos | undefined>(
  () => resultados.value[indiceMarcado.value],
)

/**
 * Mueve la marca con ↑/↓ y lleva la fila a la vista. Va aquí y no en un
 * watch del índice porque el ratón también mueve la marca (mouseenter), y
 * desplazar la lista bajo el puntero la haría saltar.
 */
function moverMarca(delta: number) {
  const total = resultados.value.length
  if (!total) return
  indiceMarcado.value = Math.min(Math.max(indiceMarcado.value + delta, 0), total - 1)
  nextTick(() => {
    listaResultados.value
      ?.querySelector<HTMLElement>(`[data-indice="${indiceMarcado.value}"]`)
      ?.scrollIntoView({ block: 'nearest' })
  })
}

/* ---------------------------------------------------------------------------
   Agregar al carrito
   --------------------------------------------------------------------------- */

function formaPorDefecto(producto: ProductoPos): FormaVenta | undefined {
  /* Se prefiere la presentación más pequeña que tenga stock: en mostrador lo
     habitual es vender suelto, y ofrecer una caja que no alcanza obliga a
     corregir. */
  return producto.formas_venta.find((f) => f.disponible) ?? producto.formas_venta[0]
}

function agregarProducto(producto: ProductoPos, forma?: FormaVenta, cantidad = 1) {
  const elegida = forma ?? formaPorDefecto(producto)

  if (!elegida) {
    notifyError('Sin presentaciones', 'El producto no tiene forma de venta configurada.')
    return
  }

  if (producto.stock_disponible === 0) {
    /* Igual que abajo, no se bloquea; pero «no alcanza para una unidad» se
       lee mal cuando no queda nada. */
    notifyError(
      'Sin stock',
      `${producto.nombre} no tiene stock disponible. Se agregó igual: confírmalo antes de cobrar.`,
    )
  } else if (!elegida.disponible) {
    /* No se bloquea: se avisa y se deja continuar. La regla del negocio es
       que decide el vendedor con el cliente delante, no el software. */
    notifyError(
      'Sin stock suficiente',
      `${producto.nombre}: no alcanza para una ${elegida.unidad_venta} completa.`,
    )
  } else if (producto.stock_disponible > 0 && cantidad > elegida.maximo_vendible) {
    /* Con stock sin verificar (sin conexión, stock < 0) no hay con qué comparar. */
    notifyError(
      'Sin stock suficiente',
      `${producto.nombre}: se pidieron ${cantidad} y alcanza para ${elegida.maximo_vendible}. Se agregó igual: confírmalo antes de cobrar.`,
    )
  }

  agregar(producto, elegida, cantidad)
  termino.value = ''
  limpiarBusqueda()
  enfocarBusqueda()
}

/* ---------------------------------------------------------------------------
   Paso de cantidad (Enter sobre un resultado)
   ---------------------------------------------------------------------------
   Como en SYSVGES: Enter sobre el producto pide la cantidad en la misma fila,
   con el 1 ya seleccionado para escribir encima; Enter la agrega y devuelve
   el foco al buscador limpio, Esc la descarta. El clic, las teclas 1/2/3 y el
   lector de códigos siguen agregando 1 al instante. */

/* Tope de una línea. Además de atajar un dedazo, ataja una lectura del lector
   que caiga en este campo (que no está marcado para él): un código de barras
   tiene 8 o más dígitos y no pasa como cantidad. */
const CANTIDAD_MAXIMA = 999

const cantidadPendiente = ref<{ producto: ProductoPos; forma: FormaVenta } | null>(null)
const cantidadEnEdicion = ref('1')

function campoCantidad(): HTMLInputElement | null {
  return document.querySelector<HTMLInputElement>('[data-prueba="cantidad-pendiente"]')
}

function seleccionarCantidad() {
  nextTick(() => {
    const campo = campoCantidad()
    campo?.focus()
    campo?.select()
  })
}

function pedirCantidad(producto: ProductoPos) {
  const forma = formaPorDefecto(producto)
  if (!forma) {
    notifyError('Sin presentaciones', 'El producto no tiene forma de venta configurada.')
    return
  }
  cantidadPendiente.value = { producto, forma }
  cantidadEnEdicion.value = '1'
  seleccionarCantidad()
}

function confirmarCantidad() {
  const pendiente = cantidadPendiente.value
  if (!pendiente) return

  const texto = cantidadEnEdicion.value.trim()
  const cantidad = Number(texto)
  if (!/^\d+$/.test(texto) || cantidad < 1 || cantidad > CANTIDAD_MAXIMA) {
    notifyError('Cantidad no válida', `Escribe un número entero entre 1 y ${CANTIDAD_MAXIMA}.`)
    seleccionarCantidad()
    return
  }

  cantidadPendiente.value = null
  agregarProducto(pendiente.producto, pendiente.forma, cantidad)
}

function cancelarCantidad() {
  cantidadPendiente.value = null
  enfocarBusqueda()
}

/* Si el foco se va con el ratón a otra parte, el paso se descarta sin robarle
   el foco a lo que se pulsó. Al confirmar o cancelar ya llega en null. */
function alSalirDeCantidad() {
  cantidadPendiente.value = null
}

/* ---------------------------------------------------------------------------
   Lector de código de barras (USB) y cámara
   --------------------------------------------------------------------------- */

const escanerAbierto = ref(false)

/**
 * Una lectura agrega el producto por coincidencia exacta del código, sin
 * pasar por la lista de resultados: el Enter del lector llega antes de que
 * la búsqueda con rebote haya respondido.
 */
async function alEscanear(codigo: string): Promise<void> {
  termino.value = ''
  limpiarBusqueda()

  try {
    const producto = await buscarPorCodigo(codigo, !offline.enLinea)
    if (!producto) {
      notifyError('Código no registrado', `${codigo} no corresponde a ningún producto del catálogo.`)
      enfocarBusqueda()
      return
    }
    agregarProducto(producto)
  } catch {
    notifyError('Lectura fallida', `No se pudo consultar el código ${codigo}.`)
    enfocarBusqueda()
  }
}

useLectorCodigoBarras((codigo) => void alEscanear(codigo), {
  /* Con el cobro, un modal o la cámara abiertos, una lectura no debe meter
     productos en una venta que ya se está cerrando. */
  activo: () => !panelCobro.value && !ventaDeContingencia.value && !confirmacionParcial.value && !escanerAbierto.value
    && !cantidadPendiente.value,
})

function leidoPorCamara(codigo: string): void {
  escanerAbierto.value = false
  void alEscanear(codigo)
}

function enfocarBusqueda() {
  nextTick(() => campoBusqueda.value?.focus())
}

/* ---------------------------------------------------------------------------
   Cobro
   --------------------------------------------------------------------------- */

/**
 * Primer paso: comprobar stock y, si alcanza, pedir la forma de pago.
 *
 * El stock se verifica ANTES de preguntar cómo paga: no tiene sentido hacer que
 * el cliente elija medio de pago para después avisarle de que falta producto.
 */
async function cobrar(confirmarParcial = false) {
  if (lineas.value.length === 0) {
    notifyError('Venta vacía', 'Agrega al menos un producto.')
    return
  }

  try {
    if (!confirmarParcial) {
      const { hayFaltantes } = await verificar()

      if (hayFaltantes) {
        const faltantes = lineas.value.filter((l) => (l.disponibilidad?.faltante ?? 0) > 0)
        confirmacionParcial.value = {
          faltantes: faltantes.length,
          total: totales.value.total,
        }
        return
      }
    }

    confirmacionParcial.value = null
    abrirCobro()
  } catch (error: unknown) {
    manejarErrorDeVenta(error)
  }
}

/**
 * Segundo paso: registrar la venta con el cobro ya decidido.
 *
 * El cobro pasa SIEMPRE por el store de contingencia, que es quien decide el
 * camino: con red va contra `POST /pos/ventas` —así se conserva la
 * conversación de entrega parcial, que la sincronización no hace— y sin red,
 * o si la respuesta se pierde, la venta cae en la cola local con su ticket
 * NV. La pantalla no comprueba `navigator.onLine` por su cuenta.
 */
async function confirmarCobro(confirmarParcial = false) {
  if (!cobroValido.value) return
  enviandoCobro.value = true

  let nota: string
  try {
    nota = await siguienteNotaContingencia()
  } catch (error: unknown) {
    enviandoCobro.value = false
    throw error
  }

  /* El vuelto se anuncia en el aviso porque es lo que el vendedor necesita
     leer en ese instante, con el cliente esperando delante. */
  const cambio = vuelto.value > 0 ? ` Vuelto: S/ ${vuelto.value.toFixed(2)}.` : ''

  try {
    const resultado = await offline.cobrar(
      {
        nota_contingencia: nota,
        registrada_en: new Date().toISOString(),
        cliente: {
          nombre: cliente.value.nombre || null,
          documento: cliente.value.documento || null,
          tipo_documento: cliente.value.tipo_documento,
        },
        observacion: null,
        tipo_comprobante: tipoComprobante.value,
        items: lineas.value.map((l) => ({
          producto_id: l.producto.id,
          unidad_venta: l.forma.unidad_venta,
          cantidad: l.cantidad,
          nombre: l.producto.nombre,
          precio_unitario: precioDeLinea(l),
          ...(l.precio_editado ? { precio_editado: true } : {}),
        })),
        pagos: armarPagos(),
        total: totales.value.total,
      },
      { confirmarParcial },
    )

    panelCobro.value = false
    confirmacionParcial.value = null

    if (pagoMovilElegido.value !== null) {
      pagosMoviles.quitar(pagoMovilElegido.value)
      pagoMovilElegido.value = null
      void pagosMoviles.refrescar()
    }

    if (resultado.via === 'servidor') {
      const venta = resultado.venta as { id: number; total: number }
      const comprobante = resultado.comprobante ?? null
      const notaVenta = resultado.nota_venta ?? null
      ultimaVenta.value = { id: venta.id, total: venta.total, comprobante, notaVenta }

      /* En la app de escritorio el ticket sale solo por la ticketera, sin
         diálogo. En el navegador se deja al botón: abrir el diálogo de
         impresión tras cada cobro estorbaría la venta siguiente. */
      if (comprobante !== null && esEscritorio()) {
        void imprimirTicketComprobante(comprobante.id)
      } else if (notaVenta !== null && esEscritorio()) {
        void imprimirTicketNota(venta.id)
      }

      const importe = `S/ ${Number(venta.total).toFixed(2)}`

      if (notaVenta !== null) {
        notifySuccess(`Nota de venta ${notaVenta.numero}`, `${importe}. No se envía a SUNAT.${cambio}`)
      } else if (comprobante === null) {
        notifySuccess('Venta registrada', `Venta #${venta.id} por ${importe}.${cambio}`)
      } else if (comprobante.estado_sunat === 'aceptada' || comprobante.estado_sunat === 'observada') {
        notifySuccess(
          `${comprobante.tipo === 'factura' ? 'Factura' : 'Boleta'} ${comprobante.numero}`,
          `${importe}, ${ESTADO_SUNAT[comprobante.estado_sunat]}.${cambio}`,
        )
      } else {
        /* La venta está registrada pase lo que pase: lo que falló es SUNAT.
           Se dice en rojo para que el vendedor lo sepa, pero el cliente se
           lleva su comprobante igual y Facturación lo reenvía. */
        notifyError(
          `${comprobante.tipo === 'factura' ? 'Factura' : 'Boleta'} ${comprobante.numero}: ${ESTADO_SUNAT[comprobante.estado_sunat]}`,
          `Venta registrada por ${importe}.${cambio} ${comprobante.mensaje_sunat ?? 'Reintenta el envío desde Facturación.'}`,
        )
      }
    } else {
      /* Sin conexión el ticket se muestra en pantalla para imprimirlo: es lo
         único que el cliente se lleva, y si el vendedor no lo ve no lo
         entrega. */
      ventaDeContingencia.value = resultado.local
      ultimaVenta.value = null

      notifySuccess(
        'Venta guardada sin conexión',
        `${nota} por S/ ${resultado.local.total.toFixed(2)}.${cambio} Se enviará al volver la red.`,
      )
    }

    vaciar()
    termino.value = ''
    if (!ventaDeContingencia.value) enfocarBusqueda()
  } catch (error: unknown) {
    manejarErrorDeVenta(error)
  } finally {
    enviandoCobro.value = false
  }
}

function imprimirTicket(): void {
  window.print()
}

const imprimiendoTicket = ref(false)

/** Ticket térmico del comprobante: ESC/POS en escritorio, diálogo en web. */
async function imprimirTicketComprobante(comprobanteId: number): Promise<void> {
  if (imprimiendoTicket.value) return
  imprimiendoTicket.value = true
  try {
    await imprimirTicketDeComprobante(comprobanteId, {
      alUsarRespaldo: (motivo) =>
        notifyError('No se imprimió en la ticketera', `${motivo} Se abrió la vista de impresión para previsualizarlo o guardarlo en PDF.`),
    })
  } catch (error: unknown) {
    const mensaje = mensajeDeError(error)
    notifyError('No se imprimió el ticket', mensaje || 'Revisa la ticketera y vuelve a intentarlo.')
  } finally {
    imprimiendoTicket.value = false
  }
}

/** Ticket térmico de la nota de venta: mismo encabezado, sin QR. */
async function imprimirTicketNota(pedidoId: number): Promise<void> {
  if (imprimiendoTicket.value) return
  imprimiendoTicket.value = true
  try {
    await imprimirTicketDeNotaVenta(pedidoId, {
      alUsarRespaldo: (motivo) =>
        notifyError('No se imprimió en la ticketera', `${motivo} Se abrió la vista de impresión para previsualizarlo o guardarlo en PDF.`),
    })
  } catch (error: unknown) {
    const mensaje = mensajeDeError(error)
    notifyError('No se imprimió la nota de venta', mensaje || 'Revisa la ticketera y vuelve a intentarlo.')
  } finally {
    imprimiendoTicket.value = false
  }
}

function cerrarTicket(): void {
  ventaDeContingencia.value = null
  enfocarBusqueda()
}

/**
 * Traduce la respuesta del servidor a algo accionable en el mostrador.
 *
 * El criterio es dónde deja al vendedor cada error: si puede resolverlo
 * confirmando, se le ofrece el diálogo; si tiene que corregir el carrito, se
 * cierran los paneles para que lo vea; si es el cobro lo que no cuadra, el
 * panel de cobro se queda abierto con lo que ya había tecleado.
 */
function manejarErrorDeVenta(error: unknown): void {
  const respuesta = (error as {
    response?: {
      status?: number
      data?: { message?: string; sin_stock?: boolean; error_pago?: boolean; error_comprobante?: boolean }
    }
  }).response

  if (respuesta?.status === 409) {
    panelCobro.value = false
    confirmacionParcial.value = { faltantes: 1, total: totales.value.total }
    return
  }

  /* No había ni una unidad que entregar. El servidor no registró nada, así que
     se cierra todo y se deja el carrito intacto para corregir cantidades en
     lugar de volver a intentarlo a ciegas. */
  if (respuesta?.status === 422 && respuesta.data?.sin_stock) {
    panelCobro.value = false
    confirmacionParcial.value = null
    notifyError(
      'Sin stock disponible',
      respuesta.data.message ?? 'Ninguno de los productos tiene stock para entregar.',
    )
    return
  }

  /* El comprobante pedido no es emitible (factura sin RUC, boleta grande sin
     documento). El servidor no registró la venta; el panel sigue abierto para
     corregir los datos del cliente o cambiar a boleta. */
  if (respuesta?.status === 422 && respuesta.data?.error_comprobante) {
    notifyError('Revisa el comprobante', respuesta.data.message ?? 'Faltan datos del cliente.')
    return
  }

  /* El cobro no cuadra. El panel sigue abierto: lo que hay que corregir está
     ahí mismo, y cerrarlo obligaría a teclearlo todo de nuevo. */
  if (respuesta?.status === 422 && respuesta.data?.error_pago) {
    notifyError('Revisa el cobro', respuesta.data.message ?? 'Los importes no cuadran.')
    return
  }

  notifyError('No se pudo registrar', respuesta?.data?.message ?? 'Error al guardar la venta.')
}

/* ---------------------------------------------------------------------------
   Carrito recuperado
   ---------------------------------------------------------------------------
   Al abrir la pantalla con una venta a medias de antes, se avisa y se contrasta
   contra el servidor. El stock pudo cambiar mientras la pantalla estaba
   cerrada, así que restaurar sin verificar mostraría disponibilidades que ya no
   son ciertas.
*/
onMounted(async () => {
  if (!carritoRecuperado.value) return

  try {
    const { hayFaltantes } = await verificar()

    notifySuccess(
      'Venta recuperada',
      hayFaltantes
        ? 'Se recuperó la venta anterior, pero algún producto ya no tiene stock suficiente.'
        : `Se recuperó la venta anterior: ${lineas.value.length} ${lineas.value.length === 1 ? 'línea' : 'líneas'}.`,
    )
  } catch {
    notifyError(
      'Venta recuperada sin verificar',
      'No se pudo contrastar el stock. Revísalo antes de cobrar.',
    )
  } finally {
    carritoRecuperado.value = false
  }
})

/* ---------------------------------------------------------------------------
   Atajos de teclado
   --------------------------------------------------------------------------- */

function alPulsar(evento: KeyboardEvent) {
  const enCampo = (evento.target as HTMLElement)?.tagName === 'INPUT'
    || (evento.target as HTMLElement)?.tagName === 'SELECT'

  /* Con el ticket de contingencia en pantalla, el teclado tiene dos usos y
     ninguno más: imprimirlo o cerrarlo. Dejar activos F2 o Supr aquí haría
     que el vendedor empezara la venta siguiente con el papel de la anterior
     todavía sin entregar. */
  if (ventaDeContingencia.value) {
    if (evento.key === 'Escape' || evento.key === 'Enter') {
      evento.preventDefault()
      cerrarTicket()
      return
    }

    if (evento.key === 'F2') {
      evento.preventDefault()
      imprimirTicket()
      return
    }

    return
  }

  /* Con el cobro abierto el teclado le pertenece: 1-5 eligen medio y Enter
     confirma. Si los atajos generales siguieran activos, teclear el importe
     recibido dispararía la selección de presentación de un producto. */
  if (panelCobro.value) {
    const medio = MEDIOS_PAGO.find((m) => m.atajo === evento.key)

    if (medio && !enCampo) {
      evento.preventDefault()
      medioElegido.value = medio.valor
      return
    }

    if (evento.key === 'Enter') {
      evento.preventDefault()
      confirmarCobro(confirmacionParcial.value !== null)
      return
    }

    if (evento.key === 'Escape') {
      evento.preventDefault()
      panelCobro.value = false
      enfocarBusqueda()
      return
    }

    return
  }

  /* Con el paso de cantidad abierto, Enter confirma y Esc descarta; el resto
     de teclas son para escribir el número, no atajos. */
  if (cantidadPendiente.value) {
    if (evento.key === 'Enter') {
      evento.preventDefault()
      confirmarCantidad()
    } else if (evento.key === 'Escape') {
      evento.preventDefault()
      cancelarCantidad()
    }
    return
  }

  switch (evento.key) {
    case 'F2':
      evento.preventDefault()
      enfocarBusqueda()
      break

    case 'F4':
    case 'F7':
      evento.preventDefault()
      cobrar()
      break

    case 'F8':
      evento.preventDefault()
      panelCliente.value = !panelCliente.value
      break

    case 'F11': {
      /* Editar el P.U. de la línea seleccionada (o de la última agregada),
         como en SYSVGES. */
      evento.preventDefault()
      const clave = lineaSeleccionada.value ?? lineas.value[lineas.value.length - 1]?.clave
      if (clave) editarPrecio(clave)
      break
    }

    case 'F1':
      evento.preventDefault()
      panelAtajos.value = !panelAtajos.value
      break

    case 'ArrowDown':
      if (resultados.value.length) {
        evento.preventDefault()
        moverMarca(1)
      }
      break

    case 'ArrowUp':
      if (resultados.value.length) {
        evento.preventDefault()
        moverMarca(-1)
      }
      break

    case 'Enter':
      if (productoMarcado.value && resultados.value.length) {
        evento.preventDefault()
        pedirCantidad(productoMarcado.value)
      }
      break

    case 'Delete':
      if (!enCampo && lineaSeleccionada.value) {
        evento.preventDefault()
        quitar(lineaSeleccionada.value)
        lineaSeleccionada.value = null
      }
      break

    case 'Escape':
      if (confirmacionParcial.value) confirmacionParcial.value = null
      else if (panelAtajos.value) panelAtajos.value = false
      else if (panelCliente.value) panelCliente.value = false
      else if (resultados.value.length) { termino.value = ''; limpiarBusqueda() }
      break

    /* Elegir presentación con 1/2/3 mientras se navega por los resultados,
       sin salir del teclado numérico. */
    case '1':
    case '2':
    case '3':
      if (!enCampo && productoMarcado.value) {
        const indice = Number(evento.key) - 1
        const forma = productoMarcado.value.formas_venta[indice]
        if (forma) {
          evento.preventDefault()
          agregarProducto(productoMarcado.value, forma)
        }
      }
      break
  }
}

/**
 * Despierta al firmante SUNAT en cuanto se abre la caja.
 *
 * El microservicio vive en el plan gratuito de Render y se duerme; su arranque
 * en frío dejó la B001-14 en `pendiente` porque el primer cobro tuvo que
 * esperarlo. Con este aviso, el contenedor ya está levantando mientras el
 * vendedor arma la venta. Es silencioso a propósito: si falla, el cobro sigue
 * funcionando igual y el comprobante, en el peor caso, queda pendiente.
 */
function precalentarSunat() {
  api
    .get('/pos/precalentar-sunat', {
      timeout: 15_000,
      headers: { 'X-Silenciar-Aviso': '1' },
    })
    .catch(() => {})
}

onMounted(async () => {
  window.addEventListener('keydown', alPulsar)
  enfocarBusqueda()
  precalentarSunat()
  void cargarMediosQr()
  void cargarCategorias()
  void cargarCatalogo(null)

  /* La caja abre el almacén local y empieza a vigilar la red. Si esto
     fallara, cobrar en línea seguiría funcionando: la contingencia es una
     red de seguridad, no un requisito para operar. */
  try {
    await offline.iniciar()
    await reconciliarCorrelativo()
    dejarDeVigilarLaRed = offline.vigilar()

    /* El catalogo se baja en segundo plano: la caja ya es usable mientras
       llega, y si falla solo significa que la contingencia no tendra
       busqueda, no que no se pueda cobrar en linea. */
    if (offline.enLinea) {
      sincronizarCatalogo().catch(() => {
        notifyError(
          'Catalogo sin descargar',
          'No se pudo guardar el catalogo local. Sin red no podras buscar productos.',
        )
      })
    }
  } catch {
    notifyError(
      'Contingencia no disponible',
      'No se pudo preparar el almacén local. Si se cae la red, no podrás cobrar.',
    )
  }
})

onUnmounted(() => {
  window.removeEventListener('keydown', alPulsar)
  if (temporizador) window.clearTimeout(temporizador)
  /* El temporizador de reintento vive mientras la caja está abierta. Sin
     esto, cada entrada a la pantalla dejaría uno más corriendo. */
  dejarDeVigilarLaRed?.()
})

const soles = (n: number) => `S/ ${n.toFixed(2)}`

const etiquetaForma: Record<string, string> = {
  unidad: 'Unidad',
  blister: 'Blíster',
  caja: 'Caja',
}
</script>

<template>
  <div class="mx-auto flex h-[calc(100dvh-7rem)] max-w-[110rem] flex-col gap-4 max-lg:h-auto lg:flex-row">
    <!-- ================= Columna izquierda: búsqueda y carrito ============ -->
    <section
      class="flex min-h-0 min-w-0 flex-1 flex-col gap-3"
      aria-label="Productos de la venta"
    >
      <!-- Estado de la conexión y de la cola de contingencia -->
      <EstadoConexionCaja
        class="shrink-0"
        :en-linea="offline.enLinea"
        :sincronizando="offline.sincronizando"
        :pendientes="offline.pendientes.length"
        :horas-de-atraso="offline.horasDeAtraso"
        :nivel-de-atraso="offline.nivelDeAtraso"
        :almacenamiento-degradado="offline.almacenamientoDegradado"
        @sincronizar="offline.sincronizar()"
      />

      <!-- Buscador -->
      <div class="relative shrink-0">
        <Search
          class="pointer-events-none absolute left-3.5 top-1/2 size-5 -translate-y-1/2 text-texto-terciario"
          aria-hidden="true"
        />
        <input
          ref="campoBusqueda"
          v-model="termino"
          data-lector-codigo
          type="search"
          autocomplete="off"
          placeholder="Buscar producto, principio activo o código de barras…   (F2)"
          aria-label="Buscar producto"
          class="h-14 w-full rounded-xl border border-borde-base bg-superficie-elevada pl-11 pr-24 text-base text-texto-primario shadow-xs outline-none transition placeholder:text-texto-terciario focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
        >
        <Loader
          v-if="buscando"
          class="absolute right-14 top-1/2 size-4 -translate-y-1/2 animate-spin text-texto-terciario"
          aria-hidden="true"
        />
        <button
          type="button"
          class="absolute right-2 top-1/2 -translate-y-1/2 rounded-lg p-2.5 text-texto-secundario hover:bg-superficie-interactiva"
          title="Escanear con cámara"
          aria-label="Escanear con cámara"
          data-prueba="escanear-camara"
          @click="escanerAbierto = true"
        >
          <ScanBarcode class="size-5" />
        </button>
        <EscanerCamara
          :abierto="escanerAbierto"
          @leido="leidoPorCamara"
          @close="escanerAbierto = false; enfocarBusqueda()"
        />
      </div>

      <!-- Resultados de búsqueda -->
      <!-- scroll-fino + gutter estable: WebView2 dibuja barras superpuestas que
           solo aparecen con el ratón; fijar ancho y color deja la barra visible
           para quien navega con flechas. -->
      <div
        v-if="resultados.length"
        ref="listaResultados"
        class="scroll-fino max-h-72 shrink-0 overflow-y-auto rounded-xl border border-borde-sutil bg-superficie-elevada shadow-[var(--elev-2)] [scrollbar-gutter:stable]"
        role="listbox"
        aria-label="Resultados de búsqueda"
      >
        <!-- Decir de dónde salieron los resultados no es un detalle: cambia
             lo que el vendedor puede prometerle al cliente. -->
        <p
          v-if="desdeCatalogoLocal"
          class="border-b border-borde-sutil bg-alerta-50 px-4 py-1.5 text-xs text-alerta-700 dark:bg-alerta-500/15 dark:text-alerta-500"
        >
          Catálogo guardado en esta caja · el stock no está verificado
        </p>

        <ul class="divide-y divide-borde-sutil">
          <li
            v-for="(producto, indice) in resultados"
            :key="producto.id"
            role="option"
            :data-indice="indice"
            :aria-selected="indice === indiceMarcado"
            class="cursor-pointer px-4 py-2.5 transition-colors duration-[var(--mov-rapido)] ease-[var(--curva-entrada)]"
            :class="indice === indiceMarcado
              ? 'bg-superficie-seleccionada shadow-[inset_4px_0_0_var(--borde-seleccionado),inset_0_0_0_2px_var(--marco-seleccionado)]'
              : 'hover:bg-superficie-interactiva'"
            @mouseenter="indiceMarcado = indice"
            @click="agregarProducto(producto)"
          >
            <div class="flex items-start justify-between gap-3">
              <!-- Miniatura: sin ella el vendedor solo distinguía por el
                   nombre dos productos parecidos. Tamaño fijo para que la
                   lista no salte mientras carga. -->
              <ImagenConRespaldo
                :ruta="producto.imagen"
                :alt="producto.nombre"
                clase-contenedor="size-10 shrink-0 rounded-md bg-botica-50"
                clase-imagen="h-full w-full object-cover"
                data-prueba="miniatura-resultado"
              >
                <template #respaldo>
                  <div class="flex h-full w-full items-center justify-center bg-botica-50">
                    <Package
                      class="size-5 text-texto-marca"
                      aria-hidden="true"
                    />
                  </div>
                </template>
              </ImagenConRespaldo>
              <div class="min-w-0 flex-1">
                <p class="truncate font-medium text-texto-primario">
                  {{ producto.nombre }}
                  <span
                    v-if="producto.concentracion"
                    class="font-normal text-texto-secundario"
                  >{{ producto.concentracion }}</span>
                </p>
                <p class="mt-0.5 truncate text-xs text-texto-terciario">
                  {{ producto.presentacion }}
                  <template v-if="producto.laboratorio"> · {{ producto.laboratorio }}</template>
                </p>
              </div>

              <div class="flex shrink-0 items-center gap-2">
                <BoticaBadge
                  v-if="producto.requiere_receta"
                  tono="vence-medio"
                >
                  Receta
                </BoticaBadge>
                <!-- El tratamiento es del producto: vale igual se venda
                     suelto, en blíster o en caja. -->
                <BoticaBadge
                  v-if="producto.tipo_afectacion_igv !== '10'"
                  tono="neutro"
                >
                  {{ producto.afectacion }}
                </BoticaBadge>
                <!-- Sin conexión el stock no se puede verificar. Se dice así,
                     no con un cero: cero significaría «no hay», y lo que pasa
                     es que no se sabe. Quien decide es el anaquel. -->
                <BoticaBadge
                  v-if="producto.stock_disponible < 0"
                  tono="neutro"
                >
                  Stock sin verificar
                </BoticaBadge>
                <BoticaBadge v-else :tono="producto.stock_disponible > 0 ? 'normal' : 'critico'">
                  {{ producto.stock_disponible }} disp.
                </BoticaBadge>
                <BoticaBadge
                  v-if="producto.dias_para_vencer !== null && producto.dias_para_vencer !== undefined"
                  :tono="tonoVencimiento(producto.dias_para_vencer, producto.nivel_vencimiento)"
                  :title="`Primer lote FEFO vence en ${producto.dias_para_vencer} día(s)`"
                >
                  {{ etiquetaVencimiento(producto.dias_para_vencer) }}
                </BoticaBadge>
              </div>
            </div>

            <!-- Presentaciones: se eligen con 1, 2, 3 -->
            <div class="mt-2 flex flex-wrap gap-1.5">
              <button
                v-for="(forma, i) in producto.formas_venta"
                :key="forma.unidad_venta"
                type="button"
                class="inline-flex items-center gap-1.5 rounded-lg border px-2 py-1 text-xs transition-colors"
                :class="forma.disponible
                  ? 'border-borde-base bg-superficie-hundida text-texto-primario hover:border-borde-marca'
                  : 'border-borde-sutil bg-superficie-hundida text-texto-deshabilitado'"
                @click.stop="agregarProducto(producto, forma)"
              >
                <kbd class="rounded bg-superficie-interactiva px-1 font-mono text-2xs">{{ i + 1 }}</kbd>
                {{ etiquetaForma[forma.unidad_venta] }}
                <span class="font-medium">{{ soles(forma.precio) }}</span>
                <span
                  v-if="forma.factor_unidades > 1"
                  class="text-texto-terciario"
                >×{{ forma.factor_unidades }}</span>
              </button>
            </div>

            <!-- Paso de cantidad: lo abre Enter sobre esta fila. -->
            <div
              v-if="cantidadPendiente && cantidadPendiente.producto.id === producto.id"
              class="mt-2 flex items-center gap-2 text-xs text-texto-secundario"
              @click.stop
            >
              <label
                for="cantidad-pendiente"
                class="font-medium text-texto-primario"
              >Cantidad ({{ etiquetaForma[cantidadPendiente.forma.unidad_venta] }})</label>
              <input
                id="cantidad-pendiente"
                v-model="cantidadEnEdicion"
                data-prueba="cantidad-pendiente"
                type="text"
                inputmode="numeric"
                autocomplete="off"
                class="cifras-tabulares h-9 w-20 rounded-lg border border-borde-marca bg-superficie-elevada px-2 text-center text-base font-semibold text-texto-primario outline-none focus:ring-2 focus:ring-botica-500/30"
                @blur="alSalirDeCantidad"
              >
              <span>Enter agrega · Esc cancela</span>
            </div>

            <!-- Lo que el vendedor le dice al cliente sin ir al anaquel: qué
                 lote sale, cuándo vence, qué es y cómo se toma. -->
            <div
              v-if="producto.lote_fefo || producto.principio_activo || producto.indicaciones"
              class="mt-1.5 space-y-0.5 text-xs text-texto-secundario"
              data-prueba="info-mostrador"
            >
              <p
                v-if="producto.lote_fefo"
                class="truncate"
              >
                Lote <span class="font-mono">{{ producto.lote_fefo.codigo_lote }}</span>
                <template v-if="producto.lote_fefo.fecha_vencimiento">
                  · vence {{ fechaCorta(producto.lote_fefo.fecha_vencimiento) }}
                </template>
              </p>
              <p
                v-if="producto.principio_activo"
                class="truncate"
              >
                <span class="text-texto-terciario">P. activo:</span> {{ producto.principio_activo }}
              </p>
              <p
                v-if="producto.indicaciones"
                class="line-clamp-2"
              >
                <span class="text-texto-terciario">Indicaciones:</span> {{ producto.indicaciones }}
              </p>
            </div>
          </li>
        </ul>
      </div>

      <!-- Filtros rápidos por categoría -->
      <div
        class="flex shrink-0 gap-2 overflow-x-auto pb-1"
        role="group"
        aria-label="Filtrar por categoría"
      >
        <button
          type="button"
          class="shrink-0 whitespace-nowrap rounded-full border px-3.5 py-1.5 text-sm font-medium transition-colors"
          :class="categoriaActiva === null
            ? 'border-borde-marca bg-botica-600 text-white'
            : 'border-borde-base bg-superficie-elevada text-texto-secundario hover:border-borde-marca'"
          :aria-pressed="categoriaActiva === null"
          @click="elegirCategoria(null)"
        >
          Todas
        </button>
        <button
          v-for="categoria in categorias"
          :key="categoria.id"
          type="button"
          class="shrink-0 whitespace-nowrap rounded-full border px-3.5 py-1.5 text-sm font-medium transition-colors"
          :class="categoriaActiva === categoria.id
            ? 'border-borde-marca bg-botica-600 text-white'
            : 'border-borde-base bg-superficie-elevada text-texto-secundario hover:border-borde-marca'"
          :aria-pressed="categoriaActiva === categoria.id"
          @click="elegirCategoria(categoria.id)"
        >
          {{ categoria.nombre }}
        </button>
      </div>

      <!-- Cuadrícula de productos: un clic agrega la presentación por defecto.
           La altura mínima evita que el cambio de categoría mueva la página. -->
      <div
        class="min-h-48 flex-1 overflow-y-auto rounded-xl border border-borde-sutil bg-superficie-hundida p-3 max-lg:h-[26rem] max-lg:flex-none"
        aria-label="Catálogo de productos"
        :aria-busy="cargandoCatalogo"
      >
        <p
          v-if="!catalogo.length && !cargandoCatalogo"
          class="py-10 text-center text-sm text-texto-terciario"
        >
          No hay productos en esta categoría.
        </p>
        <ul
          v-else
          class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5"
        >
          <li
            v-for="producto in catalogo"
            :key="producto.id"
            class="min-w-0"
          >
            <button
              type="button"
              class="flex h-full w-full flex-col overflow-hidden rounded-xl border border-borde-sutil bg-superficie-elevada text-left shadow-xs transition hover:border-borde-marca hover:shadow-[var(--elev-2)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-botica-400 disabled:cursor-not-allowed disabled:opacity-60"
              :disabled="producto.stock_disponible === 0"
              :aria-label="`Agregar ${producto.nombre} a la venta`"
              @click="agregarProducto(producto)"
            >
              <ImagenConRespaldo
                :ruta="producto.imagen"
                :alt="producto.nombre"
                clase-contenedor="aspect-square w-full bg-botica-50"
                clase-imagen="h-full w-full object-cover"
              >
                <template #respaldo>
                  <div class="flex h-full w-full items-center justify-center bg-botica-50">
                    <Package
                      class="size-8 text-texto-marca"
                      aria-hidden="true"
                    />
                  </div>
                </template>
              </ImagenConRespaldo>
              <div class="flex min-h-0 flex-1 flex-col gap-1 p-2.5">
                <p class="line-clamp-2 text-sm font-medium leading-snug text-texto-primario">
                  {{ producto.nombre }}
                  <span
                    v-if="producto.concentracion"
                    class="font-normal text-texto-secundario"
                  >{{ producto.concentracion }}</span>
                </p>
                <p class="truncate text-xs text-texto-terciario">
                  {{ producto.presentacion }}
                  <template v-if="producto.laboratorio"> · {{ producto.laboratorio }}</template>
                </p>
                <div class="mt-auto flex flex-wrap items-center gap-1.5 pt-1">
                  <BoticaBadge
                    v-if="producto.dias_para_vencer !== null && producto.dias_para_vencer !== undefined"
                    :tono="tonoVencimiento(producto.dias_para_vencer, producto.nivel_vencimiento)"
                    :title="`Primer lote FEFO vence en ${producto.dias_para_vencer} día(s)`"
                  >
                    {{ etiquetaVencimiento(producto.dias_para_vencer) }}
                  </BoticaBadge>
                  <BoticaBadge :tono="producto.stock_disponible > 0 ? 'normal' : 'critico'">
                    {{ producto.stock_disponible }} disp.
                  </BoticaBadge>
                </div>
                <p class="cifras-tabulares text-base font-semibold text-texto-primario">
                  {{ soles(formaPorDefecto(producto)?.precio ?? producto.formas_venta[0]?.precio ?? 0) }}
                </p>
              </div>
            </button>
          </li>
        </ul>
      </div>

      <!-- Carrito -->
      <div class="flex max-h-64 min-h-40 shrink-0 flex-col overflow-hidden rounded-xl border border-borde-sutil bg-superficie-elevada">
        <div class="flex shrink-0 items-center justify-between border-b border-borde-sutil px-4 py-2.5">
          <h2 class="flex items-center gap-2 font-display text-md font-semibold text-texto-primario">
            <ShoppingCart
              class="size-4 text-texto-secundario"
              aria-hidden="true"
            />
            Venta actual
            <span
              v-if="totales.lineas"
              class="cifras-tabulares text-sm font-normal text-texto-terciario"
            >· {{ totales.lineas }} {{ totales.lineas === 1 ? 'línea' : 'líneas' }}</span>
          </h2>
          <BoticaButton
            v-if="lineas.length"
            tamano="sm"
            variante="fantasma"
            :icono="Trash2"
            @click="vaciar()"
          >
            Vaciar
          </BoticaButton>
        </div>

        <BoticaEstadoVacio
          v-if="!lineas.length"
          :icono="Package"
          titulo="Sin productos"
          descripcion="Busca un producto arriba y pulsa Enter para agregarlo."
          compacto
        />

        <ul
          v-else
          class="min-h-0 flex-1 divide-y divide-borde-sutil overflow-y-auto"
        >
          <li
            v-for="linea in lineas"
            :key="linea.clave"
            class="cursor-default px-4 py-3 transition-colors"
            :class="lineaSeleccionada === linea.clave
              ? 'bg-superficie-seleccionada shadow-[inset_4px_0_0_var(--borde-seleccionado),inset_0_0_0_2px_var(--marco-seleccionado)]'
              : 'hover:bg-superficie-interactiva'"
            @click="lineaSeleccionada = linea.clave"
          >
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0 flex-1">
                <p class="truncate font-medium text-texto-primario">
                  {{ linea.producto.nombre }}
                </p>
                <div class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-texto-terciario">
                  <!-- Unidades o cajas: cambia la presentación sin perder la cantidad. -->
                  <div
                    v-if="linea.producto.formas_venta.length > 1"
                    class="inline-flex overflow-hidden rounded-md border border-borde-base"
                    role="radiogroup"
                    :aria-label="`Presentación de ${linea.producto.nombre}`"
                  >
                    <button
                      v-for="forma in linea.producto.formas_venta"
                      :key="forma.unidad_venta"
                      type="button"
                      role="radio"
                      :aria-checked="forma.unidad_venta === linea.forma.unidad_venta"
                      class="px-1.5 py-0.5 text-2xs font-medium transition-colors"
                      :class="forma.unidad_venta === linea.forma.unidad_venta
                        ? 'bg-botica-600 text-white'
                        : 'bg-superficie-hundida text-texto-secundario hover:bg-superficie-interactiva'"
                      :data-prueba="`forma-${forma.unidad_venta}`"
                      @click.stop="cambiarForma(linea.clave, forma)"
                    >
                      {{ etiquetaForma[forma.unidad_venta] }}<template v-if="forma.factor_unidades > 1">
                        ×{{ forma.factor_unidades }}
                      </template>
                    </button>
                  </div>
                  <span v-else>{{ etiquetaForma[linea.forma.unidad_venta] }}</span>

                  <!-- P.U.: clic para editarlo (o F11 sobre la línea). -->
                  <input
                    v-if="lineaEditandoPrecio === linea.clave"
                    v-model="precioEnEdicion"
                    type="text"
                    inputmode="decimal"
                    data-prueba="editar-precio"
                    :aria-label="`Precio unitario de ${linea.producto.nombre}`"
                    class="cifras-tabulares h-6 w-20 rounded border border-borde-marca bg-superficie-hundida px-1.5 text-right text-xs text-texto-primario outline-none"
                    @click.stop
                    @keydown.enter.prevent.stop="guardarPrecio()"
                    @keydown.esc.prevent.stop="cancelarPrecio()"
                    @blur="guardarPrecio()"
                  >
                  <button
                    v-else
                    type="button"
                    class="inline-flex items-center gap-1 rounded px-1 py-0.5 hover:bg-superficie-interactiva"
                    :class="linea.precio_editado ? 'font-semibold text-alerta-700 dark:text-alerta-500' : ''"
                    :title="linea.precio_editado ? `Precio editado (ficha: ${soles(linea.forma.precio)}) · F11` : 'Editar precio unitario · F11'"
                    @click.stop="editarPrecio(linea.clave)"
                  >
                    P.U. {{ soles(precioDeLinea(linea)) }}
                    <Pencil
                      class="size-3"
                      aria-hidden="true"
                    />
                  </button>
                  <template v-if="linea.forma.factor_unidades > 1">
                    · {{ linea.forma.factor_unidades }} und c/u
                  </template>
                </div>

                <p
                  v-if="linea.disponibilidad && linea.disponibilidad.faltante > 0"
                  class="mt-1 flex items-center gap-1 text-xs font-medium text-venc-critico"
                >
                  <TriangleAlert
                    class="size-3.5"
                    aria-hidden="true"
                  />
                  Faltan {{ linea.disponibilidad.faltante }} unidades: se entregarán
                  {{ linea.disponibilidad.cantidad_atendible }}
                </p>
              </div>

              <div class="flex shrink-0 items-center gap-2">
                <input
                  :value="linea.cantidad"
                  type="number"
                  min="1"
                  :aria-label="`Cantidad de ${linea.producto.nombre}`"
                  class="cifras-tabulares h-9 w-16 rounded-lg border border-borde-base bg-superficie-hundida px-2 text-center text-sm text-texto-primario outline-none focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
                  @input="cambiarCantidad(linea.clave, Number(($event.target as HTMLInputElement).value))"
                >
                <span class="cifras-tabulares w-20 text-right text-sm font-semibold text-texto-primario">
                  {{ soles(precioDeLinea(linea) * linea.cantidad) }}
                </span>
                <BoticaButton
                  tamano="sm"
                  variante="fantasma"
                  :icono="X"
                  :etiqueta-accesible="`Quitar ${linea.producto.nombre}`"
                  @click.stop="quitar(linea.clave)"
                />
              </div>
            </div>
          </li>
        </ul>
      </div>
    </section>

    <!-- ================= Columna derecha: totales y cobro ================= -->
    <!-- pb-20 y lg:overflow-y-auto: el botón flotante del Asistente
         (fixed bottom-4 right-4, ~44 px) ocupa la esquina inferior derecha;
         la columna reserva ese hueco para que Cobrar y los atajos nunca
         queden debajo de él, y si la ventana es baja se desplaza. -->
    <aside
      class="flex w-full shrink-0 flex-col gap-3 pb-20 lg:min-h-0 lg:w-80 lg:overflow-y-auto"
      aria-label="Resumen y cobro"
      data-prueba="columna-cobro"
    >
      <!-- Cliente -->
      <div class="rounded-xl border border-borde-sutil bg-superficie-elevada p-3">
        <button
          type="button"
          class="flex w-full items-center justify-between gap-2 text-left"
          :aria-expanded="panelCliente"
          @click="panelCliente = !panelCliente"
        >
          <span class="flex items-center gap-2 text-sm font-medium text-texto-primario">
            <User
              class="size-4 text-texto-secundario"
              aria-hidden="true"
            />
            {{ cliente.nombre || 'Cliente eventual' }}
          </span>
          <kbd class="rounded bg-superficie-interactiva px-1.5 py-0.5 font-mono text-2xs text-texto-terciario">F8</kbd>
        </button>

        <div
          v-if="panelCliente"
          class="mt-3 border-t border-borde-sutil pt-3"
        >
          <ClientePosPanel v-model="cliente" />
        </div>
      </div>

      <!-- Totales: sin flex-1, para que Cobrar quede justo debajo del Total
           y no empujado al fondo de la pantalla. -->
      <div class="shrink-0 rounded-xl border border-borde-sutil bg-superficie-elevada p-4">
        <dl class="space-y-2 text-sm">
          <div class="flex justify-between">
            <dt class="text-texto-secundario">
              Valor de venta
            </dt>
            <dd class="cifras-tabulares text-texto-primario">
              {{ soles(totales.base) }}
            </dd>
          </div>
          <div class="flex justify-between">
            <dt class="text-texto-secundario">
              IGV (18 %)
            </dt>
            <dd class="cifras-tabulares text-texto-primario">
              {{ soles(totales.igv) }}
            </dd>
          </div>
          <div
            v-if="totales.exonerado > 0"
            class="flex justify-between"
          >
            <dt class="text-texto-secundario">
              Exonerado de IGV
            </dt>
            <dd class="cifras-tabulares text-texto-primario">
              {{ soles(totales.exonerado) }}
            </dd>
          </div>
          <div
            v-if="totales.inafecto > 0"
            class="flex justify-between"
          >
            <dt class="text-texto-secundario">
              Inafecto
            </dt>
            <dd class="cifras-tabulares text-texto-primario">
              {{ soles(totales.inafecto) }}
            </dd>
          </div>

          <div class="flex items-baseline justify-between border-t border-borde-base pt-3">
            <dt class="font-display text-md font-semibold text-texto-primario">
              Total
            </dt>
            <dd class="cifras-tabulares font-display text-2xl font-semibold text-botica-700 dark:text-botica-300">
              {{ soles(totales.total) }}
            </dd>
          </div>
        </dl>

        <p
          v-if="totales.unidades"
          class="mt-2 text-xs text-texto-terciario"
        >
          {{ totales.unidades }} unidades en total
        </p>
      </div>

      <!-- Cobrar -->
      <div class="shrink-0 space-y-2">
        <button
          type="button"
          data-prueba="boton-cobrar"
          class="flex h-16 w-full items-center justify-center gap-2.5 rounded-xl bg-botica-700 text-lg font-bold tracking-wide text-white shadow-lg shadow-botica-700/30 ring-2 ring-botica-500/40 ring-offset-2 ring-offset-superficie-base transition hover:bg-botica-800 hover:shadow-xl active:scale-[0.99] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco disabled:cursor-not-allowed disabled:opacity-55 disabled:shadow-none disabled:ring-0 motion-reduce:transition-none"
          :disabled="!lineas.length || registrando"
          @click="cobrar()"
        >
          <Receipt
            class="size-6"
            aria-hidden="true"
          />
          {{ registrando ? 'Registrando…' : 'Cobrar' }}
          <kbd class="ml-1 rounded-md bg-white/20 px-2 py-0.5 font-mono text-sm font-semibold">F4 / F7</kbd>
        </button>

        <button
          type="button"
          data-prueba="boton-atajos"
          class="flex w-full items-center justify-center gap-2 rounded-lg border border-borde-sutil bg-superficie-elevada px-3 py-2 text-sm font-medium text-texto-secundario transition-colors hover:border-borde-marca hover:text-texto-primario motion-reduce:transition-none"
          @click="panelAtajos = !panelAtajos"
        >
          <Keyboard
            class="size-4"
            aria-hidden="true"
          />
          Atajos de teclado
          <kbd class="rounded bg-superficie-interactiva px-1.5 py-0.5 font-mono text-xs font-semibold text-texto-primario">F1</kbd>
        </button>
      </div>

      <!-- Última venta -->
      <div
        v-if="ultimaVenta"
        class="flex shrink-0 items-center gap-2 rounded-xl border border-exito-500/30 bg-exito-50 px-3 py-2 text-sm dark:bg-exito-500/10"
      >
        <CircleCheck
          class="size-4 shrink-0 text-exito-600"
          aria-hidden="true"
        />
        <span
          class="text-texto-primario"
          data-prueba="ultima-venta"
        >
          <template v-if="ultimaVenta.comprobante">
            {{ ultimaVenta.comprobante.numero }} · {{ soles(Number(ultimaVenta.total)) }} ·
            <span
              :class="['aceptada', 'observada'].includes(ultimaVenta.comprobante.estado_sunat)
                ? 'text-exito-700 dark:text-exito-500'
                : 'font-medium text-peligro-700 dark:text-peligro-500'"
            >{{ ESTADO_SUNAT[ultimaVenta.comprobante.estado_sunat] }}</span>
          </template>
          <template v-else-if="ultimaVenta.notaVenta">
            Nota de venta {{ ultimaVenta.notaVenta.numero }} · {{ soles(Number(ultimaVenta.total)) }}
          </template>
          <template v-else>
            Última venta #{{ ultimaVenta.id }} · {{ soles(Number(ultimaVenta.total)) }}
          </template>
        </span>
        <button
          v-if="ultimaVenta.comprobante"
          type="button"
          class="ml-auto rounded-lg p-1.5 text-texto-secundario hover:bg-exito-500/10 disabled:opacity-50"
          title="Imprimir ticket"
          aria-label="Imprimir ticket"
          data-prueba="ticket-ultima-venta"
          :disabled="imprimiendoTicket"
          @click="imprimirTicketComprobante(ultimaVenta.comprobante.id)"
        >
          <Printer class="size-4" />
        </button>
        <button
          v-else-if="ultimaVenta.notaVenta"
          type="button"
          class="ml-auto rounded-lg p-1.5 text-texto-secundario hover:bg-exito-500/10 disabled:opacity-50"
          title="Imprimir nota de venta"
          aria-label="Imprimir nota de venta"
          data-prueba="ticket-nota-venta"
          :disabled="imprimiendoTicket"
          @click="imprimirTicketNota(ultimaVenta.id)"
        >
          <Printer class="size-4" />
        </button>
        <button
          v-if="ultimaVenta.comprobante"
          type="button"
          class="rounded-lg p-1.5 text-texto-secundario hover:bg-exito-500/10"
          title="Ver código QR SUNAT"
          aria-label="Ver código QR SUNAT"
          data-prueba="qr-ultima-venta"
          @click="qrComprobanteId = ultimaVenta.comprobante.id"
        >
          <QrCode class="size-4" />
        </button>
        <QrComprobante
          :comprobante-id="qrComprobanteId"
          @close="qrComprobanteId = null"
        />
      </div>
    </aside>

    <!-- ================= Confirmación de venta parcial ==================== -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition duration-200"
        enter-from-class="opacity-0"
        leave-active-class="transition duration-150"
        leave-to-class="opacity-0"
      >
        <div
          v-if="confirmacionParcial"
          class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/60 p-4 backdrop-blur-sm"
          role="dialog"
          aria-modal="true"
          aria-labelledby="titulo-parcial"
          @click.self="confirmacionParcial = null"
        >
          <div class="vidrio w-full max-w-md rounded-2xl p-5">
            <div class="flex items-start gap-3">
              <span
                class="grid size-10 shrink-0 place-items-center rounded-xl bg-alerta-50 text-alerta-700 dark:bg-alerta-500/15 dark:text-alerta-500"
                aria-hidden="true"
              >
                <TriangleAlert class="size-5" />
              </span>
              <div>
                <h2
                  id="titulo-parcial"
                  class="font-display text-lg font-semibold text-texto-primario"
                >
                  No hay stock para todo
                </h2>
                <p class="mt-1 text-sm text-texto-secundario">
                  Hay {{ confirmacionParcial.faltantes }}
                  {{ confirmacionParcial.faltantes === 1 ? 'producto' : 'productos' }}
                  con menos existencias de las pedidas.
                </p>
              </div>
            </div>

            <ul class="mt-4 space-y-1.5 rounded-lg bg-superficie-hundida p-3 text-sm">
              <li
                v-for="linea in lineas.filter(l => (l.disponibilidad?.faltante ?? 0) > 0)"
                :key="linea.clave"
                class="flex justify-between gap-3"
              >
                <span class="truncate text-texto-primario">{{ linea.producto.nombre }}</span>
                <span class="cifras-tabulares shrink-0 text-texto-secundario">
                  se entregan {{ linea.disponibilidad?.cantidad_atendible }}
                </span>
              </li>
            </ul>

            <p class="mt-3 text-xs text-texto-terciario">
              Si el cliente acepta, la venta se registra por lo que se entrega y queda
              anotado el faltante para reponer.
            </p>

            <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
              <BoticaButton @click="confirmacionParcial = null">
                Cancelar
              </BoticaButton>
              <BoticaButton
                variante="primario"
                :cargando="registrando"
                @click="cobrar(true)"
              >
                Cobrar lo disponible
              </BoticaButton>
            </div>
          </div>
        </div>
      </Transition>

      <!-- ================= Panel de atajos =============================== -->
      <Transition
        enter-active-class="transition duration-150"
        enter-from-class="opacity-0"
        leave-active-class="transition duration-100"
        leave-to-class="opacity-0"
      >
        <div
          v-if="panelAtajos"
          class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/60 p-4 backdrop-blur-sm"
          role="dialog"
          aria-modal="true"
          @click.self="panelAtajos = false"
        >
          <div class="vidrio w-full max-w-sm rounded-2xl p-5">
            <h2 class="font-display text-lg font-semibold text-texto-primario">
              Atajos de teclado
            </h2>
            <p class="mt-1 text-xs text-texto-secundario">
              Pensados para atender sin soltar el teclado.
            </p>
            <dl class="mt-4 space-y-2 text-sm">
              <div
                v-for="atajo in [
                  ['F2', 'Ir al buscador'],
                  ['↑ ↓', 'Moverse por los resultados'],
                  ['Enter', 'Cantidad del producto marcado · Enter agrega'],
                  ['1 2 3', 'Elegir presentación'],
                  ['F4 / F7', 'Cobrar'],
                  ['F8', 'Datos del cliente'],
                  ['F11', 'Editar precio de la línea'],
                  ['Supr', 'Quitar la línea seleccionada'],
                  ['Esc', 'Cerrar o limpiar'],
                ]"
                :key="atajo[0]"
                class="flex items-center justify-between gap-3"
              >
                <dt>
                  <kbd class="rounded border border-borde-base bg-superficie-hundida px-2 py-0.5 font-mono text-xs text-texto-primario">{{ atajo[0] }}</kbd>
                </dt>
                <dd class="text-texto-secundario">
                  {{ atajo[1] }}
                </dd>
              </div>
            </dl>
            <BoticaButton
              class="mt-5 w-full"
              @click="panelAtajos = false"
            >
              Cerrar
            </BoticaButton>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- ========================= Cobro ==================================== -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition duration-200"
        enter-from-class="opacity-0"
        leave-active-class="transition duration-150"
        leave-to-class="opacity-0"
      >
        <div
          v-if="panelCobro"
          class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/60 p-4 backdrop-blur-sm"
          role="dialog"
          aria-modal="true"
          aria-labelledby="titulo-cobro"
          @click.self="panelCobro = false"
        >
          <div class="vidrio w-full max-w-lg rounded-2xl p-5">
            <div class="flex items-baseline justify-between gap-4">
              <h2
                id="titulo-cobro"
                class="font-display text-lg font-semibold text-texto-primario"
              >
                Cobrar
              </h2>
              <p class="font-display text-3xl font-semibold tabular-nums text-botica-700 dark:text-botica-500">
                S/ {{ totales.total.toFixed(2) }}
              </p>
            </div>

            <!-- Comprobante -->
            <fieldset class="mt-4">
              <legend class="text-xs font-medium uppercase tracking-wide text-texto-terciario">
                Comprobante
              </legend>

              <div
                class="mt-2 grid grid-cols-3 gap-2"
                role="radiogroup"
                aria-label="Tipo de comprobante"
              >
                <button
                  type="button"
                  role="radio"
                  data-prueba="comprobante-boleta"
                  class="rounded-lg border px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
                  :class="tipoComprobante === 'boleta'
                    ? 'border-botica-700 bg-botica-700 text-white'
                    : 'border-borde-base bg-superficie-elevada text-texto-primario hover:bg-superficie-interactiva'"
                  :aria-checked="tipoComprobante === 'boleta'"
                  @click="tipoComprobante = 'boleta'"
                >
                  Boleta
                </button>
                <button
                  type="button"
                  role="radio"
                  data-prueba="comprobante-factura"
                  class="rounded-lg border px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco disabled:cursor-not-allowed disabled:opacity-50"
                  :class="tipoComprobante === 'factura'
                    ? 'border-botica-700 bg-botica-700 text-white'
                    : 'border-borde-base bg-superficie-elevada text-texto-primario hover:bg-superficie-interactiva'"
                  :aria-checked="tipoComprobante === 'factura'"
                  :disabled="!puedeFactura"
                  :title="puedeFactura ? 'Factura a nombre del RUC' : 'Escribe un RUC de 11 dígitos y la razón social'"
                  @click="tipoComprobante = 'factura'"
                >
                  Factura
                </button>
                <button
                  type="button"
                  role="radio"
                  data-prueba="comprobante-nota-venta"
                  class="rounded-lg border px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
                  :class="tipoComprobante === 'nota_venta'
                    ? 'border-botica-700 bg-botica-700 text-white'
                    : 'border-borde-base bg-superficie-elevada text-texto-primario hover:bg-superficie-interactiva'"
                  :aria-checked="tipoComprobante === 'nota_venta'"
                  title="Documento interno: descuenta stock y suma a la caja, pero no se envía a SUNAT"
                  @click="tipoComprobante = 'nota_venta'"
                >
                  Nota de venta
                </button>
              </div>
              <p
                v-if="tipoComprobante === 'nota_venta'"
                class="mt-1 text-xs text-texto-secundario"
                data-prueba="aviso-nota-venta"
              >
                Documento interno: no es comprobante de pago y no se envía a SUNAT.
              </p>

              <!-- Datos del cliente: los mismos del panel lateral, a mano aquí
                   porque es donde se descubre que faltan. -->
              <div class="mt-2">
                <ClientePosPanel
                  v-model="cliente"
                  compacto
                />
              </div>

              <p
                v-if="errorComprobante"
                role="alert"
                data-prueba="error-comprobante"
                class="mt-2 text-xs font-medium text-peligro-700 dark:text-peligro-500"
              >
                {{ errorComprobante }}
              </p>
            </fieldset>

            <!-- Medio de pago -->
            <fieldset class="mt-4">
              <legend class="text-xs font-medium uppercase tracking-wide text-texto-terciario">
                Medio de pago
              </legend>

              <div class="mt-2 flex flex-wrap gap-2">
                <button
                  v-for="medio in MEDIOS_PAGO"
                  :key="medio.valor"
                  type="button"
                  class="inline-flex items-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
                  :class="medioElegido === medio.valor
                    ? 'border-botica-700 bg-botica-700 text-white'
                    : 'border-borde-base bg-superficie-elevada text-texto-primario hover:bg-superficie-interactiva'"
                  :aria-pressed="medioElegido === medio.valor"
                  @click="medioElegido = medio.valor"
                >
                  {{ medio.etiqueta }}
                  <kbd
                    class="rounded px-1 text-[10px] font-semibold"
                    :class="medioElegido === medio.valor ? 'bg-superficie-elevada/20' : 'bg-superficie-hundida text-texto-terciario'"
                  >{{ medio.atajo }}</kbd>
                </button>
              </div>
            </fieldset>

            <!-- Efectivo: cuánto entregó el cliente -->
            <div v-if="daVuelto(medioElegido)" class="mt-4">
              <label
                for="cobro-recibido"
                class="text-xs font-medium uppercase tracking-wide text-texto-terciario"
              >
                Recibido
              </label>

              <div class="mt-1.5 flex flex-wrap items-center gap-2">
                <input
                  id="cobro-recibido"
                  ref="campoRecibido"
                  v-model.number="recibido"
                  type="number"
                  step="0.10"
                  min="0"
                  :placeholder="importePrimero.toFixed(2)"
                  class="h-11 w-36 rounded-lg border border-borde-base bg-superficie-elevada px-3 text-right font-display text-lg tabular-nums text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
                >

                <button
                  v-for="billete in atajosEfectivo"
                  :key="billete"
                  type="button"
                  class="h-11 rounded-lg border border-borde-base bg-superficie-elevada px-3 text-sm font-medium tabular-nums text-texto-primario transition-colors hover:bg-superficie-interactiva"
                  @click="recibido = billete"
                >
                  {{ billete }}
                </button>
              </div>

              <p class="mt-1 text-xs text-texto-terciario">
                Déjalo vacío si paga con el importe exacto.
              </p>
            </div>

            <!-- Yape / Plin: el QR de la botica con el monto exacto -->
            <div
              v-for="cobroQr in cobrosConQrEnPantalla"
              :key="cobroQr.medio"
              class="mt-4 flex items-center gap-4 rounded-xl border border-botica-200 bg-botica-50/60 p-3 dark:bg-botica-500/10"
              :data-prueba="`qr-${cobroQr.medio}`"
            >
              <img
                v-if="cobroQr.imagen && !qrsRotos.has(cobroQr.medio)"
                :src="cobroQr.imagen"
                :alt="`QR de ${cobroQr.etiqueta} de la botica`"
                class="size-36 shrink-0 rounded-lg bg-white object-contain p-1"
                @error="marcarQrRoto(cobroQr.medio)"
              >
              <div
                v-else
                class="flex size-36 shrink-0 items-center justify-center rounded-lg border border-dashed border-borde-base bg-white p-2 text-center text-xs text-texto-terciario"
              >
                Sin QR de {{ cobroQr.etiqueta }}. Súbelo en Configuración.
              </div>
              <div class="min-w-0">
                <p class="text-xs font-medium uppercase tracking-wide text-texto-terciario">
                  Cobrar con {{ cobroQr.etiqueta }}
                </p>
                <p
                  class="font-display text-3xl font-semibold tabular-nums text-texto-primario"
                  :data-prueba="`monto-${cobroQr.medio}`"
                >
                  S/ {{ cobroQr.monto.toFixed(2) }}
                </p>
                <p
                  v-if="cobroQr.numero"
                  class="mt-1 text-sm tabular-nums text-texto-secundario"
                >
                  {{ cobroQr.numero }}
                </p>
                <p
                  v-if="cobroQr.titular"
                  class="truncate text-sm text-texto-secundario"
                >
                  {{ cobroQr.titular }}
                </p>
              </div>
            </div>

            <!-- Avisos reales de Yape / Plin para vincular (opcional) -->
            <fieldset
              v-if="hayBilleteraEnCobro"
              class="mt-4 rounded-xl border border-borde-sutil p-3"
              data-prueba="pagos-moviles-cobro"
            >
              <legend class="px-1 text-xs font-medium uppercase tracking-wide text-texto-terciario">
                Pagos recibidos en el celular
              </legend>

              <p
                v-if="pagosMoviles.pagos.value.length === 0"
                class="text-sm text-texto-secundario"
              >
                Aún no llega ningún aviso. Puedes cobrar igual.
              </p>

              <ul v-else class="space-y-2">
                <li v-for="pago in pagosMoviles.pagos.value.slice(0, 5)" :key="pago.id">
                  <button
                    type="button"
                    class="flex w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-left text-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
                    :class="pagoMovilElegido === pago.id
                      ? 'border-botica-600 bg-botica-50 dark:bg-botica-500/15'
                      : 'border-borde-sutil hover:bg-superficie-hundida'"
                    :aria-pressed="pagoMovilElegido === pago.id"
                    :data-prueba="`pago-movil-${pago.id}`"
                    @click="elegirPagoMovil(pago.id)"
                  >
                    <span class="min-w-0">
                      <span class="font-semibold tabular-nums text-texto-primario">
                        {{ ETIQUETA_BILLETERA[pago.billetera] }} · {{ soles(pago.monto) }}
                      </span>
                      <span class="block truncate text-xs text-texto-secundario">
                        {{ pago.remitente ?? 'Remitente no indicado' }}
                        <template v-if="pago.codigo_seguridad"> · Código {{ pago.codigo_seguridad }}</template>
                        · {{ haceCuanto(pago.segundos_transcurridos) }}
                      </span>
                    </span>
                    <BoticaBadge
                      v-if="coincideConTotal(pago, importeBilletera)"
                      tono="vigente"
                      :punto="true"
                    >
                      Coincide con el total
                    </BoticaBadge>
                  </button>
                </li>
              </ul>

              <p class="mt-2 text-xs text-texto-terciario">
                Opcional. Si el aviso no llegó (celular sin batería o sin datos), cobra igual.
              </p>
            </fieldset>

            <!-- Tarjeta / billetera: referencia para conciliar -->
            <div v-if="!daVuelto(medioElegido)" class="mt-4">
              <label
                for="cobro-referencia"
                class="text-xs font-medium uppercase tracking-wide text-texto-terciario"
              >
                {{ esBilletera(medioElegido) ? 'Número de operación' : 'Referencia' }}
                <span class="normal-case text-texto-terciario">(opcional)</span>
              </label>

              <input
                id="cobro-referencia"
                v-model="referenciaPago"
                type="text"
                maxlength="60"
                :placeholder="medioElegido === 'tarjeta' ? 'Últimos 4 dígitos' : 'Nº de operación del comprobante del cliente'"
                class="mt-1.5 h-11 w-full rounded-lg border border-borde-base bg-superficie-elevada px-3 text-sm text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
              >
            </div>

            <!-- Pago dividido -->
            <div class="mt-4 rounded-xl border border-borde-sutil bg-superficie-hundida p-3">
              <label class="flex items-center gap-2 text-sm font-medium text-texto-primario">
                <input v-model="dividir" type="checkbox" class="size-4 accent-botica-700">
                El cliente divide el pago
              </label>

              <div v-if="dividir" class="mt-3 grid gap-3 sm:grid-cols-2">
                <div>
                  <label for="cobro-monto-1" class="text-xs text-texto-terciario">
                    Con {{ MEDIOS_PAGO.find((m) => m.valor === medioElegido)?.etiqueta }}
                  </label>
                  <input
                    id="cobro-monto-1"
                    v-model.number="montoPrimero"
                    type="number"
                    step="0.10"
                    min="0"
                    :max="totales.total"
                    class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-elevada px-3 text-right tabular-nums text-texto-primario"
                  >
                </div>

                <div>
                  <label for="cobro-medio-2" class="text-xs text-texto-terciario">
                    Resto: S/ {{ importeSegundo.toFixed(2) }} con
                  </label>
                  <select
                    id="cobro-medio-2"
                    v-model="medioSecundario"
                    class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-elevada px-2 text-sm text-texto-primario"
                  >
                    <option
                      v-for="medio in MEDIOS_PAGO.filter((m) => m.valor !== medioElegido)"
                      :key="medio.valor"
                      :value="medio.valor"
                    >
                      {{ medio.etiqueta }}
                    </option>
                  </select>
                </div>
              </div>
            </div>

            <!-- Vuelto: la cifra que el vendedor necesita leer de un vistazo -->
            <div
              v-if="daVuelto(medioElegido) && recibido !== null && recibido > 0"
              class="mt-4 flex items-baseline justify-between rounded-xl px-4 py-3"
              :class="vuelto < 0
                ? 'bg-peligro-50 dark:bg-peligro-500/10'
                : 'bg-botica-50 dark:bg-botica-500/10'"
            >
              <span class="text-sm font-medium text-texto-secundario">
                {{ vuelto < 0 ? 'Falta' : 'Vuelto' }}
              </span>
              <span
                class="font-display text-2xl font-semibold tabular-nums"
                :class="vuelto < 0
                  ? 'text-peligro-700 dark:text-peligro-500'
                  : 'text-botica-700 dark:text-botica-500'"
              >
                S/ {{ Math.abs(vuelto).toFixed(2) }}
              </span>
            </div>

            <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
              <BoticaButton @click="panelCobro = false">
                Cancelar
              </BoticaButton>
              <BoticaButton
                variante="primario"
                :cargando="registrando || enviandoCobro"
                :disabled="!cobroValido"
                @click="confirmarCobro(confirmacionParcial !== null)"
              >
                {{ enviandoCobro ? 'Emitiendo y enviando a SUNAT…' : 'Confirmar venta' }}
              </BoticaButton>
            </div>

            <p class="mt-3 text-center text-xs text-texto-terciario">
              Enter confirma · 1-5 eligen medio · Esc cancela
            </p>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- ============ Ticket de contingencia (venta sin conexión) =========== -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-opacity duration-150"
        enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-100"
        leave-to-class="opacity-0"
      >
        <div
          v-if="ventaDeContingencia"
          class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/50 p-4 print:static print:bg-transparent print:p-0"
          role="dialog"
          aria-modal="true"
          aria-labelledby="titulo-ticket"
        >
          <div class="max-h-full w-full max-w-sm overflow-y-auto rounded-2xl bg-superficie-flotante p-5 shadow-xl print:max-w-none print:overflow-visible print:p-0 print:shadow-none">
            <h2 id="titulo-ticket" class="mb-1 text-base font-bold text-texto-primario print:hidden">
              Venta guardada sin conexión
            </h2>
            <p class="mb-4 text-sm text-texto-secundario print:hidden">
              Entrega este ticket al cliente. La boleta se emitirá cuando vuelva la red.
            </p>

            <TicketContingencia :venta="ventaDeContingencia" :vendedor="auth.user?.nombre" />

            <div class="mt-4 flex justify-end gap-2 print:hidden">
              <BoticaButton @click="cerrarTicket">
                Cerrar
                <kbd class="ml-1 rounded bg-superficie-hundida px-1.5 py-0.5 font-mono text-xs">Esc</kbd>
              </BoticaButton>
              <BoticaButton variante="primario" @click="imprimirTicket">
                Imprimir
                <kbd class="ml-1 rounded bg-superficie-elevada/20 px-1.5 py-0.5 font-mono text-xs">F2</kbd>
              </BoticaButton>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
    <!-- ============ Aviso discreto de pagos Yape / Plin ==================== -->
    <aside
      v-if="!panelCobro && pagosMoviles.enAviso.value.length > 0"
      class="fixed bottom-4 right-4 z-40 w-80 max-w-[calc(100vw-2rem)] space-y-2"
      role="status"
      aria-live="polite"
      aria-label="Pagos recibidos en el celular"
      data-prueba="aviso-pagos-moviles"
    >
      <div
        v-for="pago in pagosMoviles.enAviso.value"
        :key="pago.id"
        class="rounded-xl border border-borde-sutil bg-superficie-flotante p-3 shadow-lg"
      >
        <div class="flex items-start gap-3">
          <Smartphone class="mt-0.5 size-5 shrink-0 text-texto-marca" aria-hidden="true" />
          <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold tabular-nums text-texto-primario">
              {{ ETIQUETA_BILLETERA[pago.billetera] }} · {{ soles(pago.monto) }}
            </p>
            <p class="truncate text-xs text-texto-secundario">
              {{ pago.remitente ?? 'Remitente no indicado' }}
            </p>
            <p class="text-xs text-texto-terciario">
              <template v-if="pago.codigo_seguridad">Código <strong class="font-semibold text-texto-secundario">{{ pago.codigo_seguridad }}</strong> · </template>
              {{ haceCuanto(pago.segundos_transcurridos) }}
            </p>
            <BoticaBadge
              v-if="coincideConCarrito(pago)"
              tono="vigente"
              :punto="true"
              class="mt-1.5"
            >
              Coincide con el total
            </BoticaBadge>
          </div>
          <button
            type="button"
            class="rounded p-1 text-texto-terciario hover:bg-superficie-hundida focus-visible:outline-2 focus-visible:outline-anillo-foco"
            :aria-label="`Cerrar aviso de ${soles(pago.monto)}`"
            @click="pagosMoviles.ocultar(pago.id)"
          >
            <X class="size-4" aria-hidden="true" />
          </button>
        </div>
        <div class="mt-2 flex justify-end gap-2">
          <BoticaButton tamano="sm" variante="fantasma" @click="descartarAviso(pago)">
            No es de una venta
          </BoticaButton>
          <BoticaButton
            tamano="sm"
            :variante="coincideConCarrito(pago) ? 'primario' : 'secundario'"
            :data-prueba="`usar-pago-movil-${pago.id}`"
            @click="usarPagoMovil(pago)"
          >
            Usar al cobrar
          </BoticaButton>
        </div>
      </div>
    </aside>
  </div>
</template>
