<script setup lang="ts">
/**
 * GestionCompras · Abastecimiento → Órdenes de compra
 * ---------------------------------------------------------------------------
 * - Listado paginado en el servidor (10 / 25 / 50) con filtros por proveedor,
 *   estado, fechas y búsqueda por N° de orden, factura o guía. Hay cientos de
 *   compras históricas de SYSVGES: traerlas todas de golpe ya no sirve.
 * - Detalle de cualquier compra. Las de SYSVGES no tienen ítems; se muestran
 *   los lotes que entraron con ellas.
 * - Formulario como la factura del proveedor: cabecera (factura, guía, fechas,
 *   condición de pago, con o sin IGV) e ítems con cajas × factor, lote,
 *   vencimiento, costo, descuento y precio de venta.
 * - Al recibir, el servidor ingresa cada ítem en su lote (CompraService).
 */
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue'
import { Eye, PackageCheck, Pencil, Plus, Search, Trash2, X, Ban } from 'lucide-vue-next'
import api from '@/services/api'
import { useAdminToast } from '../composables/useAdminToast'
import {
  CONDICIONES_PAGO, ESTADOS_COMPRA, TIPOS_DOCUMENTO_COMPRA, calcularLinea, factorSugerido, totalesCompra,
  totalesCabecera, utilidadPct, precioPorUtilidad,
  type CondicionPago, type EstadoCompra, type TipoDocumentoCompra, type TipoDescuento,
} from '../utils/compras'

/* La ficha completa de producto solo se carga si se usa "+ Nuevo producto". */
const ProductModal = defineAsyncComponent(() => import('./ProductModal.vue'))

interface Proveedor { id: number; nombre: string; ruc?: string | null; activo?: boolean }

interface ProductoBusqueda {
  id: number
  nombre: string
  concentracion?: string | null
  presentacion?: string | null
  codigo_barras?: string | null
  precio: number | string
  tipo_afectacion_igv?: string | null
  venta_fraccionada?: boolean | null
  unidades_por_blister?: number | null
  blisters_por_caja?: number | null
}

interface CompraFila {
  id: number
  numero_compra: string
  numero_factura?: string | null
  guia_remision?: string | null
  fecha_compra: string
  estado: EstadoCompra
  total: string | number
  proveedor?: { id: number; nombre: string } | null
  detalles_count?: number
  lotes_count?: number
  observaciones?: string | null
}

interface DetalleApi {
  producto_id: number
  producto: ProductoBusqueda
  cantidad: number
  factor: number
  unidades: number
  codigo_lote: string | null
  fecha_vencimiento: string | null
  costo_unitario: string
  descuento_pct: string
  importe: string
  costo_unitario_base: string
  precio_venta: string | null
}

interface CompraDetalle extends CompraFila {
  proveedor_id: number
  fecha_vencimiento_pago?: string | null
  condicion_pago?: CondicionPago | null
  precios_incluyen_igv?: boolean
  tipo_documento?: TipoDocumentoCompra
  fecha_ingreso?: string | null
  descuento_tipo?: TipoDescuento
  descuento_valor?: string | number | null
  descuento_monto?: string | number | null
  percepcion_pct?: string | number | null
  percepcion_monto?: string | number | null
  flete?: string | number | null
  subtotal?: string | null
  igv?: string | null
  editable: boolean
  recibida_en?: string | null
  detalles: DetalleApi[]
  lotes: { id: number; codigo_lote: string; fecha_vencimiento: string | null; cantidad_inicial: number; cantidad_actual: number; costo_unitario: number | null; producto: ProductoBusqueda | null }[]
}

interface FilaItem {
  clave: number
  producto: ProductoBusqueda
  cantidad: number
  factor: number
  codigo_lote: string
  fecha_vencimiento: string
  costo_unitario: number | string
  descuento_pct: number | string
  precio_venta: number | string
}

const props = defineProps<{ proveedores: Proveedor[] }>()
const { notifyError, notifySuccess } = useAdminToast()

/* ------------------------------------------------------------- listado */

const POR_PAGINA = [10, 25, 50] as const
const filtros = ref({ q: '', proveedor_id: '' as number | '', estado: '' as EstadoCompra | '', desde: '', hasta: '' })
const pagina = ref(1)
const porPagina = ref<number>(10)
const compras = ref<CompraFila[]>([])
const total = ref(0)
const ultimaPagina = ref(1)
const cargando = ref(false)
let pedido = 0

async function cargar(): Promise<void> {
  const mio = ++pedido
  cargando.value = true
  try {
    const params: Record<string, string | number> = { page: pagina.value, per_page: porPagina.value }
    for (const [k, v] of Object.entries(filtros.value)) {
      if (v !== '' && v !== null) params[k] = typeof v === 'string' ? v.trim() : v
    }
    const { data } = await api.get<{ data: CompraFila[]; total: number; last_page: number; current_page: number }>('/compras', { params })
    if (mio !== pedido) return
    compras.value = data.data
    total.value = data.total
    ultimaPagina.value = Math.max(1, data.last_page)
  } catch (error) {
    if (mio !== pedido) return
    console.error('Error cargando compras:', error)
    notifyError('Compras', 'No se pudo cargar el listado de compras.')
  } finally {
    if (mio === pedido) cargando.value = false
  }
}

let rebote: ReturnType<typeof setTimeout> | undefined
watch(() => filtros.value.q, () => {
  clearTimeout(rebote)
  rebote = setTimeout(() => { pagina.value = 1; void cargar() }, 300)
})
watch(() => [filtros.value.proveedor_id, filtros.value.estado, filtros.value.desde, filtros.value.hasta, porPagina.value], () => {
  pagina.value = 1
  void cargar()
})
watch(pagina, () => void cargar())

function limpiarFiltros(): void {
  filtros.value = { q: '', proveedor_id: '', estado: '', desde: '', hasta: '' }
}

const soles = (n: number | string | null | undefined) => `S/ ${Number(n ?? 0).toFixed(2)}`
const fecha = (f?: string | null) => (f ? f.slice(0, 10).split('-').reverse().join('/') : '—')
const claseEstado = (e: EstadoCompra) => ({
  borrador: 'bg-alerta-50 text-alerta-700',
  emitida: 'bg-botica-50 text-botica-700',
  recibida: 'bg-exito-50 text-exito-700',
  anulada: 'bg-superficie-interactiva text-texto-secundario',
}[e] ?? 'bg-superficie-interactiva text-texto-secundario')
const editableEstado = (e: EstadoCompra) => e === 'borrador' || e === 'emitida'

/* ------------------------------------------------------------- detalle */

const detalle = ref<CompraDetalle | null>(null)

async function verDetalle(id: number): Promise<void> {
  try {
    const { data } = await api.get<CompraDetalle>(`/compras/${id}`)
    detalle.value = data
  } catch (error) {
    console.error('Error cargando compra:', error)
    notifyError('Compras', 'No se pudo abrir la compra.')
  }
}

/* ------------------------------------------------------------ acciones */

function mensajeServidor(error: unknown, porDefecto: string): string {
  const r = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data
  const primero = r?.errors ? Object.values(r.errors)[0]?.[0] : undefined
  return primero || r?.message || porDefecto
}

async function recibir(c: { id: number; numero_compra: string; numero_factura?: string | null }): Promise<void> {
  if (!window.confirm(`¿Recibir la compra ${c.numero_factura || c.numero_compra}? Sus productos entrarán al inventario y ya no se podrá editar.`)) return
  try {
    await api.post(`/compras/${c.id}/recibir`)
    notifySuccess('Compra recibida', 'Los productos ingresaron al inventario en sus lotes.')
    detalle.value = null
    await cargar()
  } catch (error) {
    notifyError('No se pudo recibir', mensajeServidor(error, 'Revisa los ítems de la compra.'))
  }
}

async function anular(c: CompraFila): Promise<void> {
  if (!window.confirm(`¿Anular la compra ${c.numero_factura || c.numero_compra}?`)) return
  try {
    await api.put(`/compras/${c.id}`, { estado: 'anulada' })
    notifySuccess('Compras', 'Compra anulada.')
    await cargar()
  } catch (error) {
    notifyError('No se pudo anular', mensajeServidor(error, 'Inténtalo de nuevo.'))
  }
}

async function eliminar(c: CompraFila): Promise<void> {
  if (!window.confirm(`¿Eliminar la compra ${c.numero_compra}? Esta acción no se puede deshacer.`)) return
  try {
    await api.delete(`/compras/${c.id}`)
    notifySuccess('Compras', 'Compra eliminada.')
    await cargar()
  } catch (error) {
    notifyError('No se pudo eliminar', mensajeServidor(error, 'Inténtalo de nuevo.'))
  }
}

/* ---------------------------------------------------------- formulario */

const hoy = () => new Date().toISOString().slice(0, 10)
const formAbierto = ref(false)
const guardando = ref(false)
const form = ref({
  id: null as number | null,
  proveedor_id: '' as number | '',
  numero_factura: '',
  guia_remision: '',
  fecha_compra: hoy(),
  fecha_vencimiento_pago: '',
  condicion_pago: 'contado' as CondicionPago,
  precios_incluyen_igv: true,
  observaciones: '',
  ...cabeceraVacia(),
})

/** Campos de cabecera que trajo la paridad con SYSVGES. */
function cabeceraVacia() {
  return {
    tipo_documento: 'factura' as TipoDocumentoCompra,
    fecha_ingreso: '',
    descuento_tipo: 'pct' as TipoDescuento,
    descuento_valor: 0 as number | string,
    percepcion_pct: 0 as number | string,
    flete: 0 as number | string,
  }
}
const items = ref<FilaItem[]>([])
let claves = 0

function nuevaCompra(): void {
  form.value = {
    id: null, proveedor_id: '', numero_factura: '', guia_remision: '', fecha_compra: hoy(),
    fecha_vencimiento_pago: '', condicion_pago: 'contado', precios_incluyen_igv: true, observaciones: '',
    ...cabeceraVacia(),
  }
  items.value = []
  busqueda.value = ''
  resultados.value = []
  formAbierto.value = true
}

async function editar(id: number): Promise<void> {
  try {
    const { data } = await api.get<CompraDetalle>(`/compras/${id}`)
    if (!data.editable) {
      notifyError('Compras', 'Solo se puede editar una compra en borrador.')
      return
    }
    form.value = {
      id: data.id,
      proveedor_id: data.proveedor_id,
      numero_factura: data.numero_factura ?? '',
      guia_remision: data.guia_remision ?? '',
      fecha_compra: (data.fecha_compra ?? hoy()).slice(0, 10),
      fecha_vencimiento_pago: data.fecha_vencimiento_pago?.slice(0, 10) ?? '',
      condicion_pago: data.condicion_pago ?? 'contado',
      precios_incluyen_igv: data.precios_incluyen_igv ?? true,
      observaciones: data.observaciones ?? '',
      tipo_documento: data.tipo_documento ?? 'factura',
      fecha_ingreso: data.fecha_ingreso?.slice(0, 10) ?? '',
      descuento_tipo: data.descuento_tipo ?? 'pct',
      descuento_valor: Number(data.descuento_valor ?? 0),
      percepcion_pct: Number(data.percepcion_pct ?? 0),
      flete: Number(data.flete ?? 0),
    }
    items.value = data.detalles.map((d) => ({
      clave: ++claves,
      producto: d.producto,
      cantidad: d.cantidad,
      factor: d.factor,
      codigo_lote: d.codigo_lote ?? '',
      fecha_vencimiento: d.fecha_vencimiento?.slice(0, 10) ?? '',
      costo_unitario: Number(d.costo_unitario),
      descuento_pct: Number(d.descuento_pct),
      precio_venta: d.precio_venta !== null ? Number(d.precio_venta) : Number(d.producto.precio),
    }))
    detalle.value = null
    formAbierto.value = true
  } catch (error) {
    notifyError('Compras', mensajeServidor(error, 'No se pudo abrir la compra.'))
  }
}

/* Buscador de productos para agregar ítems. */
const busqueda = ref('')
const resultados = ref<ProductoBusqueda[]>([])
const buscando = ref(false)
let reboteProducto: ReturnType<typeof setTimeout> | undefined

watch(busqueda, (t) => {
  clearTimeout(reboteProducto)
  if (t.trim().length < 2) { resultados.value = []; return }
  reboteProducto = setTimeout(async () => {
    buscando.value = true
    try {
      const { data } = await api.get<{ data: ProductoBusqueda[] }>('/pos/productos', { params: { q: t.trim(), limit: 10 } })
      resultados.value = data.data
    } catch {
      resultados.value = []
    } finally {
      buscando.value = false
    }
  }, 250)
})

function agregarProducto(p: ProductoBusqueda): void {
  items.value.push({
    clave: ++claves,
    producto: p,
    cantidad: 1,
    factor: factorSugerido(p),
    codigo_lote: '',
    fecha_vencimiento: '',
    costo_unitario: '',
    descuento_pct: 0,
    precio_venta: Number(p.precio),
  })
  busqueda.value = ''
  resultados.value = []
}

function quitarItem(clave: number): void {
  items.value = items.value.filter((i) => i.clave !== clave)
}

const calculos = computed(() => items.value.map((i) => calcularLinea({
  cantidad: i.cantidad,
  factor: i.factor,
  costo: Number(i.costo_unitario),
  descuentoPct: Number(i.descuento_pct),
  conIgv: form.value.precios_incluyen_igv,
  gravado: (i.producto.tipo_afectacion_igv ?? '10') === '10',
})))
const totales = computed(() => totalesCompra(calculos.value))
const cabecera = computed(() => totalesCabecera(
  totales.value.total,
  form.value.descuento_tipo,
  Number(form.value.descuento_valor),
  Number(form.value.percepcion_pct),
  Number(form.value.flete),
))

/** Utilidad % de la fila: precio de venta frente al costo por unidad. */
function utilidadFila(n: number): number | null {
  const i = items.value[n]
  return i ? utilidadPct(calculos.value[n]?.costoUnitarioBase ?? 0, Number(i.precio_venta)) : null
}

/** Escribir la utilidad recalcula el precio de venta. */
function cambiarUtilidad(n: number, valor: string): void {
  const i = items.value[n]
  const costo = calculos.value[n]?.costoUnitarioBase ?? 0
  if (!i || costo <= 0 || valor === '' || !Number.isFinite(Number(valor))) return
  i.precio_venta = precioPorUtilidad(costo, Number(valor))
}

/* "+ Nuevo producto": la ficha se abre encima de la compra, que sigue
   abierta con todo lo digitado; al guardar, el producto entra como fila. */
const productoNuevoAbierto = ref(false)
const categoriasFicha = ref<{ id: number; name: string }[]>([])
const subcategoriasFicha = ref<{ id: number; categoria_id: number; name: string }[]>([])

async function abrirProductoNuevo(): Promise<void> {
  productoNuevoAbierto.value = true
  if (categoriasFicha.value.length) return
  try {
    type Cat = { id: number; nombre: string; categoria_id?: number }
    const lista = (d: Cat[] | { data: Cat[] }) => (Array.isArray(d) ? d : d.data ?? [])
    const [cats, subs] = await Promise.all([api.get('/categorias'), api.get('/subcategorias')])
    categoriasFicha.value = lista(cats.data).map((c) => ({ id: c.id, name: c.nombre }))
    subcategoriasFicha.value = lista(subs.data).map((c) => ({ id: c.id, categoria_id: c.categoria_id ?? 0, name: c.nombre }))
  } catch {
    /* Sin categorías la ficha igual se puede llenar; el servidor avisará. */
  }
}

function productoCreado(respuesta: unknown): void {
  const r = respuesta as { data?: ProductoBusqueda } & ProductoBusqueda
  const p = (r?.data ?? r) as ProductoBusqueda
  productoNuevoAbierto.value = false
  if (p?.id) {
    agregarProducto(p)
    notifySuccess('Producto creado', `${p.nombre} se agregó a la compra.`)
  }
}

function validar(recibirAhora: boolean): string | null {
  if (!form.value.proveedor_id) return 'Elige el proveedor.'
  if (!form.value.fecha_compra) return 'Indica la fecha de emisión.'
  if (form.value.fecha_vencimiento_pago && form.value.fecha_vencimiento_pago < form.value.fecha_compra) {
    return 'El vencimiento del pago no puede ser anterior a la emisión.'
  }
  if (form.value.fecha_ingreso && form.value.fecha_ingreso < form.value.fecha_compra) {
    return 'El ingreso de la mercadería no puede ser anterior a la emisión.'
  }
  if (Number(form.value.percepcion_pct) < 0 || Number(form.value.percepcion_pct) > 10) return 'La percepción va de 0 a 10 %.'
  if (form.value.descuento_tipo === 'pct' && Number(form.value.descuento_valor) > 100) return 'El descuento no puede pasar de 100 %.'
  for (const [n, i] of items.value.entries()) {
    if (!(Number(i.cantidad) >= 1)) return `Fila ${n + 1}: la cantidad debe ser al menos 1.`
    if (!(Number(i.factor) >= 1)) return `Fila ${n + 1}: las unidades por caja deben ser al menos 1.`
    if (i.costo_unitario === '' || Number(i.costo_unitario) < 0) return `Fila ${n + 1}: falta el costo unitario.`
  }
  if (recibirAhora && items.value.length === 0) return 'Agrega al menos un producto para recibir la compra.'
  return null
}

async function guardar(recibirAhora: boolean): Promise<void> {
  const problema = validar(recibirAhora)
  if (problema) { notifyError('Compra', problema); return }
  if (recibirAhora && !window.confirm('Al recibir, los productos entran al inventario y la compra ya no se podrá editar. ¿Continuar?')) return

  const payload = {
    proveedor_id: form.value.proveedor_id,
    numero_factura: form.value.numero_factura.trim().toUpperCase() || null,
    guia_remision: form.value.guia_remision.trim().toUpperCase() || null,
    fecha_compra: form.value.fecha_compra,
    fecha_vencimiento_pago: form.value.fecha_vencimiento_pago || null,
    condicion_pago: form.value.condicion_pago,
    precios_incluyen_igv: form.value.precios_incluyen_igv,
    observaciones: form.value.observaciones.trim() || null,
    tipo_documento: form.value.tipo_documento,
    fecha_ingreso: form.value.fecha_ingreso || null,
    descuento_tipo: form.value.descuento_tipo,
    descuento_valor: Number(form.value.descuento_valor) || 0,
    percepcion_pct: Number(form.value.percepcion_pct) || 0,
    flete: Number(form.value.flete) || 0,
    estado: recibirAhora ? 'recibida' : 'borrador',
    items: items.value.map((i) => ({
      producto_id: i.producto.id,
      cantidad: Number(i.cantidad),
      factor: Number(i.factor) || 1,
      codigo_lote: i.codigo_lote.trim().toUpperCase() || null,
      fecha_vencimiento: i.fecha_vencimiento || null,
      costo_unitario: Number(i.costo_unitario),
      descuento_pct: Number(i.descuento_pct) || 0,
      /* Solo se envía si cambió: así no se reescribe el precio sin querer. */
      precio_venta: i.precio_venta !== '' && Number(i.precio_venta) !== Number(i.producto.precio) ? Number(i.precio_venta) : null,
    })),
  }

  guardando.value = true
  try {
    if (form.value.id) await api.put(`/compras/${form.value.id}`, payload)
    else await api.post('/compras', payload)
    notifySuccess('Compra guardada', recibirAhora ? 'Los productos ingresaron al inventario.' : 'Quedó como borrador.')
    formAbierto.value = false
    await cargar()
  } catch (error) {
    notifyError('No se pudo guardar la compra', mensajeServidor(error, 'Revisa los datos e inténtalo de nuevo.'))
  } finally {
    guardando.value = false
  }
}

const proveedoresActivos = computed(() => props.proveedores.filter((p) => p.activo !== false || p.id === form.value.proveedor_id))

defineExpose({ nuevaCompra, cargar })
onMounted(cargar)
</script>

<template>
  <div class="space-y-6 p-4 sm:p-6 lg:p-8">
    <div class="flex flex-col gap-2 md:flex-row md:items-center md:justify-between">
      <div>
        <h1 class="text-3xl font-bold text-texto-primario">
          Gestión de Compras
        </h1>
        <p class="text-texto-secundario">
          Facturas de proveedores, lotes y vencimientos. Al recibir una compra, sus productos entran al inventario.
        </p>
      </div>
      <button
        type="button"
        data-prueba="nueva-compra"
        class="inline-flex items-center rounded-xl bg-botica-700 px-4 py-2.5 text-white shadow-lg shadow-botica-700/20 transition hover:bg-botica-800"
        @click="nuevaCompra"
      >
        <Plus class="mr-2 h-4 w-4" />
        Nueva compra
      </button>
    </div>

    <!-- Filtros -->
    <section
      class="grid gap-3 rounded-2xl bg-superficie-elevada p-4 shadow ring-1 ring-borde-sutil/80 md:grid-cols-2 xl:grid-cols-6"
      aria-label="Filtros de compras"
    >
      <div class="relative xl:col-span-2">
        <Search
          class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-texto-terciario"
          aria-hidden="true"
        />
        <input
          v-model="filtros.q"
          type="search"
          data-prueba="filtro-q"
          aria-label="Buscar compra"
          placeholder="N° de orden, factura o guía de remisión"
          class="h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida pl-9 pr-3 text-sm"
        />
      </div>
      <select
        v-model="filtros.proveedor_id"
        data-prueba="filtro-proveedor"
        aria-label="Filtrar por proveedor"
        class="h-10 rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm"
      >
        <option value="">
          Todos los proveedores
        </option>
        <option
          v-for="p in props.proveedores"
          :key="p.id"
          :value="p.id"
        >
          {{ p.nombre }}
        </option>
      </select>
      <select
        v-model="filtros.estado"
        data-prueba="filtro-estado"
        aria-label="Filtrar por estado"
        class="h-10 rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm"
      >
        <option value="">
          Todos los estados
        </option>
        <option value="borrador">
          Borrador
        </option>
        <option value="recibida">
          Recibida
        </option>
        <option value="anulada">
          Anulada
        </option>
      </select>
      <input
        v-model="filtros.desde"
        type="date"
        data-prueba="filtro-desde"
        aria-label="Desde"
        class="h-10 rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm"
      />
      <input
        v-model="filtros.hasta"
        type="date"
        data-prueba="filtro-hasta"
        aria-label="Hasta"
        class="h-10 rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm"
      />
    </section>

    <!-- Listado -->
    <section class="overflow-hidden rounded-2xl bg-superficie-elevada shadow-lg ring-1 ring-borde-sutil/80">
      <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-borde-sutil text-sm">
          <thead class="bg-superficie-hundida text-left text-xs uppercase tracking-wide text-texto-secundario">
            <tr>
              <th class="px-4 py-3">
                N° orden
              </th>
              <th class="px-4 py-3">
                Factura / Guía
              </th>
              <th class="px-4 py-3">
                Proveedor
              </th>
              <th class="px-4 py-3">
                Emisión
              </th>
              <th class="px-4 py-3">
                Estado
              </th>
              <th class="px-4 py-3 text-right">
                Ítems
              </th>
              <th class="px-4 py-3 text-right">
                Total
              </th>
              <th class="px-4 py-3 text-right">
                Acciones
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-borde-sutil">
            <tr
              v-for="c in compras"
              :key="c.id"
              data-prueba="fila-compra"
              class="hover:bg-superficie-interactiva/50"
            >
              <td class="px-4 py-3 font-medium text-texto-primario">
                {{ c.numero_compra }}
              </td>
              <td class="px-4 py-3 text-texto-secundario">
                <div>{{ c.numero_factura || '—' }}</div>
                <div
                  v-if="c.guia_remision"
                  class="text-xs"
                >
                  Guía {{ c.guia_remision }}
                </div>
              </td>
              <td class="px-4 py-3">
                {{ c.proveedor?.nombre || '—' }}
              </td>
              <td class="px-4 py-3">
                {{ fecha(c.fecha_compra) }}
              </td>
              <td class="px-4 py-3">
                <span :class="['rounded-full px-2.5 py-1 text-xs font-medium', claseEstado(c.estado)]">
                  {{ ESTADOS_COMPRA[c.estado] ?? c.estado }}
                </span>
              </td>
              <td class="cifras-tabulares px-4 py-3 text-right">
                {{ c.detalles_count || c.lotes_count || 0 }}
              </td>
              <td class="cifras-tabulares px-4 py-3 text-right font-medium">
                {{ soles(c.total) }}
              </td>
              <td class="px-4 py-3">
                <div class="flex justify-end gap-1">
                  <button
                    type="button"
                    class="rounded-lg p-1.5 text-texto-secundario hover:bg-superficie-interactiva"
                    :aria-label="`Ver compra ${c.numero_compra}`"
                    title="Ver detalle"
                    @click="verDetalle(c.id)"
                  >
                    <Eye class="size-4" />
                  </button>
                  <template v-if="editableEstado(c.estado)">
                    <button
                      type="button"
                      class="rounded-lg p-1.5 text-texto-secundario hover:bg-superficie-interactiva"
                      :aria-label="`Editar compra ${c.numero_compra}`"
                      title="Editar"
                      @click="editar(c.id)"
                    >
                      <Pencil class="size-4" />
                    </button>
                    <button
                      type="button"
                      class="rounded-lg p-1.5 text-exito-700 hover:bg-exito-50"
                      :aria-label="`Recibir compra ${c.numero_compra}`"
                      title="Marcar como recibida"
                      @click="recibir(c)"
                    >
                      <PackageCheck class="size-4" />
                    </button>
                    <button
                      type="button"
                      class="rounded-lg p-1.5 text-texto-secundario hover:bg-superficie-interactiva"
                      :aria-label="`Anular compra ${c.numero_compra}`"
                      title="Anular"
                      @click="anular(c)"
                    >
                      <Ban class="size-4" />
                    </button>
                    <button
                      type="button"
                      class="rounded-lg p-1.5 text-peligro-600 hover:bg-peligro-50"
                      :aria-label="`Eliminar compra ${c.numero_compra}`"
                      title="Eliminar"
                      @click="eliminar(c)"
                    >
                      <Trash2 class="size-4" />
                    </button>
                  </template>
                </div>
              </td>
            </tr>
            <tr v-if="!cargando && compras.length === 0">
              <td
                colspan="8"
                class="px-4 py-10 text-center text-texto-secundario"
              >
                No hay compras con estos filtros.
                <button
                  type="button"
                  class="ml-1 font-medium text-botica-700 underline"
                  @click="limpiarFiltros"
                >
                  Limpiar filtros
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Paginación -->
      <div class="flex flex-col items-center justify-between gap-3 border-t border-borde-sutil px-4 py-3 text-sm sm:flex-row">
        <div class="flex items-center gap-2 text-texto-secundario">
          <span data-prueba="total-compras">{{ total }} compra(s)</span>
          <label
            for="compras-por-pagina"
            class="sr-only"
          >Por página</label>
          <select
            id="compras-por-pagina"
            v-model.number="porPagina"
            data-prueba="por-pagina"
            class="h-8 rounded-lg border border-borde-base bg-superficie-hundida px-2 text-sm"
          >
            <option
              v-for="n in POR_PAGINA"
              :key="n"
              :value="n"
            >
              {{ n }} por página
            </option>
          </select>
        </div>
        <div class="flex items-center gap-2">
          <button
            type="button"
            data-prueba="pagina-anterior"
            class="rounded-lg border border-borde-base px-3 py-1.5 disabled:opacity-40"
            :disabled="pagina <= 1 || cargando"
            @click="pagina--"
          >
            Anterior
          </button>
          <span data-prueba="pagina-actual">Página {{ pagina }} de {{ ultimaPagina }}</span>
          <button
            type="button"
            data-prueba="pagina-siguiente"
            class="rounded-lg border border-borde-base px-3 py-1.5 disabled:opacity-40"
            :disabled="pagina >= ultimaPagina || cargando"
            @click="pagina++"
          >
            Siguiente
          </button>
        </div>
      </div>
    </section>

    <!-- Detalle -->
    <div
      v-if="detalle"
      class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/60 p-4"
      @click.self="detalle = null"
    >
      <div
        class="max-h-[90vh] w-full max-w-5xl overflow-y-auto rounded-2xl bg-superficie-elevada p-6 shadow-2xl"
        role="dialog"
        aria-modal="true"
        aria-labelledby="titulo-detalle-compra"
        data-prueba="detalle-compra"
      >
        <div class="flex items-start justify-between gap-4">
          <div>
            <h2
              id="titulo-detalle-compra"
              class="text-xl font-semibold text-texto-primario"
            >
              Compra {{ detalle.numero_compra }}
            </h2>
            <p class="text-sm text-texto-secundario">
              {{ detalle.proveedor?.nombre }} ·
              <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', claseEstado(detalle.estado)]">{{ ESTADOS_COMPRA[detalle.estado] }}</span>
            </p>
          </div>
          <button
            type="button"
            class="rounded-lg p-1.5 hover:bg-superficie-interactiva"
            aria-label="Cerrar"
            @click="detalle = null"
          >
            <X class="size-5" />
          </button>
        </div>

        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-4">
          <div>
            <dt class="text-texto-terciario">
              N° factura
            </dt><dd>{{ detalle.numero_factura || '—' }}</dd>
          </div>
          <div>
            <dt class="text-texto-terciario">
              Guía de remisión
            </dt><dd>{{ detalle.guia_remision || '—' }}</dd>
          </div>
          <div>
            <dt class="text-texto-terciario">
              Emisión
            </dt><dd>{{ fecha(detalle.fecha_compra) }}</dd>
          </div>
          <div>
            <dt class="text-texto-terciario">
              Vence el pago
            </dt><dd>{{ fecha(detalle.fecha_vencimiento_pago) }}</dd>
          </div>
          <div>
            <dt class="text-texto-terciario">
              Condición
            </dt><dd>{{ detalle.condicion_pago ? CONDICIONES_PAGO[detalle.condicion_pago] : '—' }}</dd>
          </div>
          <div>
            <dt class="text-texto-terciario">
              Precios
            </dt><dd>{{ detalle.precios_incluyen_igv === false ? 'Sin IGV' : 'Con IGV' }}</dd>
          </div>
          <div>
            <dt class="text-texto-terciario">
              Subtotal / IGV
            </dt><dd>{{ detalle.subtotal ? `${soles(detalle.subtotal)} / ${soles(detalle.igv)}` : '—' }}</dd>
          </div>
          <div>
            <dt class="text-texto-terciario">
              Total
            </dt><dd class="font-semibold">
              {{ soles(detalle.total) }}
            </dd>
          </div>
        </dl>
        <p
          v-if="detalle.observaciones"
          class="mt-3 text-sm text-texto-secundario"
        >
          {{ detalle.observaciones }}
        </p>

        <table
          v-if="detalle.detalles.length"
          class="mt-4 min-w-full divide-y divide-borde-sutil text-sm"
        >
          <thead class="text-left text-xs uppercase text-texto-secundario">
            <tr>
              <th class="py-2 pr-3">
                Producto
              </th><th class="py-2 pr-3 text-right">
                Cant. × Factor
              </th><th class="py-2 pr-3 text-right">
                Unidades
              </th>
              <th class="py-2 pr-3">
                Lote
              </th><th class="py-2 pr-3">
                Vence
              </th><th class="py-2 pr-3 text-right">
                Costo/und
              </th>
              <th class="py-2 pr-3 text-right">
                Importe
              </th><th class="py-2 text-right">
                P. venta
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-borde-sutil">
            <tr
              v-for="(d, n) in detalle.detalles"
              :key="n"
            >
              <td class="py-2 pr-3">
                {{ d.producto?.nombre }} {{ d.producto?.concentracion }}
              </td>
              <td class="cifras-tabulares py-2 pr-3 text-right">
                {{ d.cantidad }} × {{ d.factor }}
              </td>
              <td class="cifras-tabulares py-2 pr-3 text-right">
                {{ d.unidades }}
              </td>
              <td class="py-2 pr-3">
                {{ d.codigo_lote || '—' }}
              </td>
              <td class="py-2 pr-3">
                {{ fecha(d.fecha_vencimiento) }}
              </td>
              <td class="cifras-tabulares py-2 pr-3 text-right">
                {{ Number(d.costo_unitario_base).toFixed(4) }}
              </td>
              <td class="cifras-tabulares py-2 pr-3 text-right">
                {{ soles(d.importe) }}
              </td>
              <td class="cifras-tabulares py-2 text-right">
                {{ d.precio_venta ? soles(d.precio_venta) : '—' }}
              </td>
            </tr>
          </tbody>
        </table>
        <div
          v-else-if="detalle.lotes.length"
          class="mt-4"
        >
          <p class="text-xs text-texto-terciario">
            Compra sin ítems registrados (histórica). Estos son los lotes que ingresaron con ella:
          </p>
          <table class="mt-2 min-w-full divide-y divide-borde-sutil text-sm">
            <thead class="text-left text-xs uppercase text-texto-secundario">
              <tr>
                <th class="py-2 pr-3">
                  Producto
                </th><th class="py-2 pr-3">
                  Lote
                </th><th class="py-2 pr-3">
                  Vence
                </th>
                <th class="py-2 pr-3 text-right">
                  Ingresó
                </th><th class="py-2 pr-3 text-right">
                  Queda
                </th><th class="py-2 text-right">
                  Costo/und
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-borde-sutil">
              <tr
                v-for="l in detalle.lotes"
                :key="l.id"
              >
                <td class="py-2 pr-3">
                  {{ l.producto?.nombre }} {{ l.producto?.concentracion }}
                </td>
                <td class="py-2 pr-3">
                  {{ l.codigo_lote }}
                </td>
                <td class="py-2 pr-3">
                  {{ fecha(l.fecha_vencimiento) }}
                </td>
                <td class="cifras-tabulares py-2 pr-3 text-right">
                  {{ l.cantidad_inicial }}
                </td>
                <td class="cifras-tabulares py-2 pr-3 text-right">
                  {{ l.cantidad_actual }}
                </td>
                <td class="cifras-tabulares py-2 text-right">
                  {{ l.costo_unitario !== null ? l.costo_unitario.toFixed(4) : '—' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p
          v-else
          class="mt-4 text-sm text-texto-secundario"
        >
          Esta compra no tiene ítems.
        </p>

        <div
          v-if="detalle.editable"
          class="mt-6 flex justify-end gap-2"
        >
          <button
            type="button"
            class="rounded-xl border border-borde-base px-4 py-2"
            @click="editar(detalle.id)"
          >
            Editar
          </button>
          <button
            type="button"
            class="rounded-xl bg-exito-700 px-4 py-2 text-white"
            @click="recibir(detalle)"
          >
            Marcar como recibida
          </button>
        </div>
      </div>
    </div>

    <!-- Formulario -->
    <div
      v-if="formAbierto"
      class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-neutro-950/60 p-4"
    >
      <form
        class="my-4 w-full max-w-7xl rounded-2xl bg-superficie-elevada p-6 shadow-2xl"
        role="dialog"
        aria-modal="true"
        aria-labelledby="titulo-form-compra"
        data-prueba="form-compra"
        @submit.prevent="guardar(false)"
      >
        <div class="flex items-start justify-between">
          <h2
            id="titulo-form-compra"
            class="text-xl font-semibold text-texto-primario"
          >
            {{ form.id ? 'Editar compra' : 'Nueva compra' }}
          </h2>
          <button
            type="button"
            class="rounded-lg p-1.5 hover:bg-superficie-interactiva"
            aria-label="Cerrar"
            @click="formAbierto = false"
          >
            <X class="size-5" />
          </button>
        </div>

        <!-- Cabecera de la factura -->
        <div class="mt-4 grid gap-3 md:grid-cols-4">
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">Tipo de documento</span>
            <select
              v-model="form.tipo_documento"
              data-prueba="compra-tipo-documento"
              class="h-10 w-full rounded-lg border border-borde-base px-3"
            >
              <option
                v-for="(etiqueta, valor) in TIPOS_DOCUMENTO_COMPRA"
                :key="valor"
                :value="valor"
              >{{ etiqueta }}</option>
            </select>
          </label>
          <label class="text-sm md:col-span-3">
            <span class="mb-1 block font-medium text-texto-secundario">Proveedor *</span>
            <select
              v-model="form.proveedor_id"
              required
              data-prueba="compra-proveedor"
              class="h-10 w-full rounded-lg border border-borde-base px-3"
            >
              <option value="">Selecciona un proveedor</option>
              <option
                v-for="p in proveedoresActivos"
                :key="p.id"
                :value="p.id"
              >{{ p.nombre }}{{ p.ruc ? ` · ${p.ruc}` : '' }}</option>
            </select>
          </label>
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">N° factura del proveedor</span>
            <input
              v-model="form.numero_factura"
              data-prueba="compra-factura"
              maxlength="30"
              placeholder="F002-00018744"
              class="h-10 w-full rounded-lg border border-borde-base px-3 uppercase"
            />
          </label>
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">Guía de remisión</span>
            <input
              v-model="form.guia_remision"
              data-prueba="compra-guia"
              maxlength="30"
              placeholder="T002-00020763"
              class="h-10 w-full rounded-lg border border-borde-base px-3 uppercase"
            />
          </label>
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">Fecha de emisión *</span>
            <input
              v-model="form.fecha_compra"
              type="date"
              required
              data-prueba="compra-emision"
              class="h-10 w-full rounded-lg border border-borde-base px-3"
            />
          </label>
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">Ingreso de mercadería</span>
            <input
              v-model="form.fecha_ingreso"
              type="date"
              :min="form.fecha_compra"
              data-prueba="compra-ingreso"
              class="h-10 w-full rounded-lg border border-borde-base px-3"
            />
          </label>
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">Vencimiento del pago</span>
            <input
              v-model="form.fecha_vencimiento_pago"
              type="date"
              data-prueba="compra-vence-pago"
              class="h-10 w-full rounded-lg border border-borde-base px-3"
            />
          </label>
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">Condición de pago</span>
            <select
              v-model="form.condicion_pago"
              data-prueba="compra-condicion"
              class="h-10 w-full rounded-lg border border-borde-base px-3"
            >
              <option
                v-for="(etiqueta, valor) in CONDICIONES_PAGO"
                :key="valor"
                :value="valor"
              >{{ etiqueta }}</option>
            </select>
          </label>
          <fieldset class="text-sm">
            <legend class="mb-1 block font-medium text-texto-secundario">
              Los costos vienen
            </legend>
            <div
              class="inline-flex rounded-lg border border-borde-base p-0.5"
              role="radiogroup"
            >
              <button
                type="button"
                role="radio"
                data-prueba="compra-con-igv"
                :aria-checked="form.precios_incluyen_igv"
                :class="['rounded-md px-3 py-1.5', form.precios_incluyen_igv ? 'bg-botica-700 text-white' : '']"
                @click="form.precios_incluyen_igv = true"
              >
                Con IGV
              </button>
              <button
                type="button"
                role="radio"
                data-prueba="compra-sin-igv"
                :aria-checked="!form.precios_incluyen_igv"
                :class="['rounded-md px-3 py-1.5', !form.precios_incluyen_igv ? 'bg-botica-700 text-white' : '']"
                @click="form.precios_incluyen_igv = false"
              >
                Sin IGV
              </button>
            </div>
          </fieldset>
        </div>

        <!-- Ítems -->
        <div class="mt-6 flex items-center justify-between gap-2">
          <h3 class="text-sm font-semibold text-texto-primario">
            Productos de la factura
          </h3>
          <button
            type="button"
            data-prueba="compra-nuevo-producto"
            class="inline-flex items-center gap-1 rounded-lg border border-botica-700 px-3 py-1.5 text-sm text-botica-700 hover:bg-botica-50"
            @click="abrirProductoNuevo()"
          >
            <Plus class="size-4" />
            Nuevo producto
          </button>
        </div>
        <div class="relative mt-2">
          <Search
            class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-texto-terciario"
            aria-hidden="true"
          />
          <input
            v-model="busqueda"
            type="search"
            data-prueba="buscar-producto-compra"
            aria-label="Buscar producto para agregar"
            placeholder="Agregar producto: nombre, código interno o código de barras"
            class="h-10 w-full rounded-lg border border-borde-base pl-9 pr-3 text-sm"
            @keydown.enter.prevent="resultados[0] && agregarProducto(resultados[0])"
          />
          <ul
            v-if="resultados.length"
            class="absolute z-10 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-borde-base bg-superficie-elevada shadow-lg"
            role="listbox"
          >
            <li
              v-for="p in resultados"
              :key="p.id"
              role="option"
              :aria-selected="false"
              data-prueba="resultado-producto-compra"
              class="cursor-pointer px-3 py-2 text-sm hover:bg-superficie-interactiva"
              @click="agregarProducto(p)"
            >
              <span class="font-medium">{{ p.nombre }} {{ p.concentracion }}</span>
              <span class="text-texto-terciario"> · {{ p.presentacion }} · cód. {{ p.id }}{{ p.codigo_barras ? ` · ${p.codigo_barras}` : '' }} · {{ soles(p.precio) }}</span>
            </li>
          </ul>
        </div>

        <div class="mt-3 overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="text-left text-xs uppercase text-texto-secundario">
              <tr>
                <th class="py-2 pr-2">
                  Producto
                </th>
                <th class="py-2 pr-2">
                  Cant.
                </th>
                <th class="py-2 pr-2">
                  Und/caja
                </th>
                <th class="py-2 pr-2">
                  N° lote
                </th>
                <th class="py-2 pr-2">
                  Vence
                </th>
                <th class="py-2 pr-2">
                  Costo {{ form.precios_incluyen_igv ? 'c/IGV' : 's/IGV' }}
                </th>
                <th class="py-2 pr-2">
                  Dto %
                </th>
                <th class="py-2 pr-2 text-right">
                  Importe
                </th>
                <th class="py-2 pr-2">
                  P. venta
                </th>
                <th class="py-2 pr-2">
                  Utilidad %
                </th>
                <th />
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(i, n) in items"
                :key="i.clave"
                data-prueba="item-compra"
                class="border-t border-borde-sutil align-top"
              >
                <td class="py-2 pr-2">
                  <div class="font-medium">
                    {{ i.producto.nombre }} {{ i.producto.concentracion }}
                  </div>
                  <div class="text-xs text-texto-terciario">
                    {{ i.producto.presentacion }} · cód. {{ i.producto.id }}
                    <span v-if="(i.producto.tipo_afectacion_igv ?? '10') !== '10'"> · sin IGV</span>
                  </div>
                </td>
                <td class="py-2 pr-2">
                  <input
                    v-model.number="i.cantidad"
                    type="number"
                    min="1"
                    data-prueba="item-cantidad"
                    :aria-label="`Cantidad fila ${n + 1}`"
                    class="h-9 w-16 rounded border border-borde-base px-2"
                  />
                </td>
                <td class="py-2 pr-2">
                  <input
                    v-model.number="i.factor"
                    type="number"
                    min="1"
                    data-prueba="item-factor"
                    :aria-label="`Unidades por caja fila ${n + 1}`"
                    class="h-9 w-16 rounded border border-borde-base px-2"
                  />
                  <div class="mt-1 text-xs text-texto-terciario">
                    = {{ calculos[n]?.unidades ?? 0 }} und
                  </div>
                </td>
                <td class="py-2 pr-2">
                  <input
                    v-model="i.codigo_lote"
                    maxlength="60"
                    data-prueba="item-lote"
                    :aria-label="`Lote fila ${n + 1}`"
                    placeholder="ME25J022"
                    class="h-9 w-28 rounded border border-borde-base px-2 uppercase"
                  />
                </td>
                <td class="py-2 pr-2">
                  <input
                    v-model="i.fecha_vencimiento"
                    type="date"
                    data-prueba="item-vence"
                    :aria-label="`Vencimiento fila ${n + 1}`"
                    class="h-9 w-36 rounded border border-borde-base px-2"
                  />
                </td>
                <td class="py-2 pr-2">
                  <input
                    v-model="i.costo_unitario"
                    type="number"
                    min="0"
                    step="0.0001"
                    data-prueba="item-costo"
                    :aria-label="`Costo unitario fila ${n + 1}`"
                    class="h-9 w-24 rounded border border-borde-base px-2"
                  />
                  <div class="mt-1 text-xs text-texto-terciario">
                    {{ (calculos[n]?.costoUnitarioBase ?? 0).toFixed(4) }} /und
                  </div>
                </td>
                <td class="py-2 pr-2">
                  <input
                    v-model="i.descuento_pct"
                    type="number"
                    min="0"
                    max="100"
                    step="0.01"
                    data-prueba="item-descuento"
                    :aria-label="`Descuento fila ${n + 1}`"
                    class="h-9 w-16 rounded border border-borde-base px-2"
                  />
                </td>
                <td
                  class="cifras-tabulares py-2 pr-2 text-right font-medium"
                  data-prueba="item-importe"
                >
                  {{ soles(calculos[n]?.importe) }}
                </td>
                <td class="py-2 pr-2">
                  <input
                    v-model="i.precio_venta"
                    type="number"
                    min="0"
                    step="0.01"
                    data-prueba="item-precio-venta"
                    :aria-label="`Precio de venta fila ${n + 1}`"
                    class="h-9 w-20 rounded border border-borde-base px-2"
                  />
                  <div
                    class="mt-1 text-xs"
                    :class="Number(i.precio_venta) !== Number(i.producto.precio) ? 'text-alerta-700' : 'text-texto-terciario'"
                  >
                    actual {{ soles(i.producto.precio) }}
                  </div>
                </td>
                <td class="py-2 pr-2">
                  <input
                    :value="utilidadFila(n) ?? ''"
                    type="number"
                    step="0.1"
                    data-prueba="item-utilidad"
                    :disabled="!(calculos[n]?.costoUnitarioBase)"
                    :aria-label="`Utilidad por ciento fila ${n + 1}`"
                    :title="calculos[n]?.costoUnitarioBase ? 'Sobre el costo por unidad; cambiarla recalcula el precio de venta' : 'Escribe primero el costo'"
                    class="h-9 w-20 rounded border border-borde-base px-2 disabled:opacity-50"
                    :class="(utilidadFila(n) ?? 0) < 0 ? 'text-peligro-700' : ''"
                    @change="cambiarUtilidad(n, ($event.target as HTMLInputElement).value)"
                  />
                </td>
                <td class="py-2">
                  <button
                    type="button"
                    class="rounded p-1.5 text-peligro-600 hover:bg-peligro-50"
                    :aria-label="`Quitar fila ${n + 1}`"
                    @click="quitarItem(i.clave)"
                  >
                    <Trash2 class="size-4" />
                  </button>
                </td>
              </tr>
              <tr v-if="items.length === 0">
                <td
                  colspan="11"
                  class="py-6 text-center text-texto-secundario"
                >
                  Busca un producto arriba para agregarlo a la factura.
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="mt-4 grid gap-4 md:grid-cols-[1fr_auto]">
          <label class="text-sm">
            <span class="mb-1 block font-medium text-texto-secundario">Observaciones</span>
            <textarea
              v-model="form.observaciones"
              rows="2"
              maxlength="1000"
              class="w-full rounded-lg border border-borde-base px-3 py-2"
            />
          </label>
          <dl
            class="cifras-tabulares grid grid-cols-2 gap-x-6 gap-y-1 self-end text-sm"
            data-prueba="totales-compra"
          >
            <dt class="text-texto-secundario">
              Unidades
            </dt><dd class="text-right">
              {{ totales.unidades }}
            </dd>
            <dt class="text-texto-secundario">
              Subtotal
            </dt><dd class="text-right">
              {{ soles(totales.subtotal) }}
            </dd>
            <dt class="text-texto-secundario">
              IGV
            </dt><dd class="text-right">
              {{ soles(totales.igv) }}
            </dd>
            <dt class="text-texto-secundario">
              <span class="inline-flex items-center gap-1">
                Descuento
                <select
                  v-model="form.descuento_tipo"
                  data-prueba="compra-descuento-tipo"
                  aria-label="Tipo de descuento"
                  class="h-7 rounded border border-borde-base px-1 text-xs"
                >
                  <option value="pct">%</option>
                  <option value="monto">S/</option>
                </select>
                <input
                  v-model="form.descuento_valor"
                  type="number"
                  min="0"
                  step="0.01"
                  data-prueba="compra-descuento-valor"
                  aria-label="Descuento global"
                  class="h-7 w-20 rounded border border-borde-base px-1 text-xs"
                />
              </span>
            </dt><dd class="text-right">
              − {{ soles(cabecera.descuento) }}
            </dd>
            <dt class="text-texto-secundario">
              <span class="inline-flex items-center gap-1">
                Percepción %
                <input
                  v-model="form.percepcion_pct"
                  type="number"
                  min="0"
                  max="10"
                  step="0.01"
                  data-prueba="compra-percepcion"
                  aria-label="Percepción por ciento"
                  class="h-7 w-16 rounded border border-borde-base px-1 text-xs"
                />
              </span>
            </dt><dd
              class="text-right"
              data-prueba="compra-percepcion-monto"
            >
              {{ soles(cabecera.percepcion) }}
            </dd>
            <dt class="text-texto-secundario">
              <span class="inline-flex items-center gap-1">
                Flete S/
                <input
                  v-model="form.flete"
                  type="number"
                  min="0"
                  step="0.01"
                  data-prueba="compra-flete"
                  aria-label="Flete"
                  class="h-7 w-20 rounded border border-borde-base px-1 text-xs"
                />
              </span>
            </dt><dd class="text-right">
              {{ soles(cabecera.flete) }}
            </dd>
            <dt class="font-semibold">
              Total
            </dt><dd
              class="text-right font-semibold"
              data-prueba="total-factura"
            >
              {{ soles(cabecera.total) }}
            </dd>
          </dl>
        </div>

        <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button
            type="button"
            class="rounded-xl border border-borde-base px-4 py-2"
            @click="formAbierto = false"
          >
            Cancelar
          </button>
          <button
            type="submit"
            data-prueba="guardar-borrador"
            :disabled="guardando"
            class="rounded-xl border border-botica-700 px-4 py-2 text-botica-700 disabled:opacity-50"
          >
            Guardar borrador
          </button>
          <button
            type="button"
            data-prueba="guardar-recibir"
            :disabled="guardando"
            class="rounded-xl bg-exito-700 px-4 py-2 text-white disabled:opacity-50"
            @click="guardar(true)"
          >
            Guardar y recibir
          </button>
        </div>
      </form>
    </div>

    <ProductModal
      v-if="productoNuevoAbierto"
      :is-open="productoNuevoAbierto"
      :categories="categoriasFicha"
      :subcategories="subcategoriasFicha"
      @close="productoNuevoAbierto = false"
      @saved="productoCreado"
    />
  </div>
</template>
