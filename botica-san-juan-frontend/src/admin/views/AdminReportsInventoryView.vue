<script setup lang="ts">
/**
 * Reporte de inventario.
 * ---------------------------------------------------------------------------
 * Antes compartía componente con el reporte de ventas y pedía
 * `/productos?per_page=200`: veía 200 de más de 1.200 productos, clasificaba en
 * el navegador sin mirar vencimientos y el CSV sólo traía esas filas.
 *
 * Ahora todo lo decide el servidor (`GET /reportes/inventario`): el estado de
 * cada producto sale de cruzar su stock con sus lotes, la paginación es real y
 * los contadores de los chips se calculan sobre la búsqueda completa, no sobre
 * la página visible. Un contador que cambia al pasar de página no sirve.
 *
 * El CSV se pide al endpoint de exportación con los mismos filtros, así
 * descarga todas las filas que cumplen, no sólo las que están en pantalla.
 *
 * Los dos gráficos (distribución por estado y tendencia de salida) se habían
 * quedado en el componente compartido al separar los reportes y desaparecieron
 * de la pantalla. La dona lee los mismos `conteos` que los chips y su leyenda
 * filtra igual que ellos; la tendencia se pide aparte y, si falla, sólo deja el
 * gráfico vacío: no es motivo para tapar el reporte con un error.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Download, RefreshCw, Search, SearchX, TriangleAlert } from 'lucide-vue-next'
import api from '@/services/api'
import BoticaBadge from '../components/ui/BoticaBadge.vue'
import BoticaButton from '../components/ui/BoticaButton.vue'
import BoticaEstadoVacio from '../components/ui/BoticaEstadoVacio.vue'
import GraficoDistribucionInventario from '../components/graficos/GraficoDistribucionInventario.vue'
import GraficoTendenciaSalida, { type PuntoTendencia } from '../components/graficos/GraficoTendenciaSalida.vue'
import { useAdminToast } from '../composables/useAdminToast'

type EstadoInventario = 'vigente' | 'por_vencer' | 'vencido' | 'agotado'
type FiltroEstado = 'todos' | EstadoInventario

interface FilaInventario {
  id: number
  nombre: string
  concentracion: string | null
  presentacion: string | null
  laboratorio: string | null
  categoria: string | null
  codigo_barras: string | null
  codigo_digemid: string | null
  stock: number
  stock_minimo: number
  estado: EstadoInventario
  proximo_vencimiento: string | null
  cantidad_por_vencer: number
  cantidad_vencida: number
  valor_costo: number
}

interface RespuestaInventario {
  data: FilaInventario[]
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
  conteos: Record<FiltroEstado, number>
  umbral_dias_por_vencer: number
  fecha_corte: string
}

/** Espera tras la última tecla antes de consultar: evita una petición por letra. */
const DEBOUNCE_MS = 300

/* Apariencia de cada estado en un solo sitio, para que el chip y la insignia
   de la fila no puedan contradecirse. El orden es el de gravedad. */
const ESTADOS: Array<{ clave: FiltroEstado; etiqueta: string; tono: 'neutro' | 'vence-critico' | 'vence-medio' | 'agotado' | 'vigente' }> = [
  { clave: 'todos', etiqueta: 'Todos', tono: 'neutro' },
  { clave: 'vencido', etiqueta: 'Vencido', tono: 'vence-critico' },
  { clave: 'por_vencer', etiqueta: 'Por vencer', tono: 'vence-medio' },
  { clave: 'agotado', etiqueta: 'Agotado', tono: 'agotado' },
  { clave: 'vigente', etiqueta: 'Vigente', tono: 'vigente' },
]
const APARIENCIA = Object.fromEntries(ESTADOS.map(e => [e.clave, e])) as Record<FiltroEstado, typeof ESTADOS[number]>

const POR_PAGINA = [25, 50, 100] as const

const { notifyError, notifySuccess } = useAdminToast()

const textoBusqueda = ref('')
const busqueda = ref('')
const estado = ref<FiltroEstado>('todos')
const pagina = ref(1)
const porPagina = ref<number>(25)

const respuesta = ref<RespuestaInventario | null>(null)
const cargando = ref(false)
const error = ref('')
const descargando = ref(false)
const tendencia = ref<PuntoTendencia[]>([])
const cargandoTendencia = ref(false)

const filas = computed(() => respuesta.value?.data ?? [])
const conteos = computed(() => respuesta.value?.conteos)
const hayFiltros = computed(() => busqueda.value !== '' || estado.value !== 'todos')

/* Si el usuario escribe rápido o cambia de chip con una petición en vuelo,
   la respuesta vieja puede llegar después de la nueva. Sólo se aplica la
   última que se pidió. */
let ultimaPeticion = 0
let temporizador: ReturnType<typeof setTimeout> | undefined

const filtrosActuales = () => ({
  q: busqueda.value || undefined,
  estado: estado.value,
})

const cargar = async () => {
  const peticion = ++ultimaPeticion
  cargando.value = true
  error.value = ''

  try {
    const { data } = await api.get<RespuestaInventario>('/reportes/inventario', {
      params: { ...filtrosActuales(), page: pagina.value, per_page: porPagina.value },
    })
    if (peticion !== ultimaPeticion) return
    respuesta.value = data
  } catch (e) {
    if (peticion !== ultimaPeticion) return
    console.error('Error cargando el reporte de inventario:', e)
    error.value = 'No se pudo cargar el reporte de inventario. Revisa la conexión e inténtalo de nuevo.'
  } finally {
    if (peticion === ultimaPeticion) cargando.value = false
  }
}

const cargarTendencia = async () => {
  cargandoTendencia.value = true
  try {
    const { data } = await api.get<{ daily_rows?: Array<{ fecha: string; productos: number }> }>('/reportes/ventas', {
      params: { period: 'month' },
    })
    tendencia.value = (data.daily_rows ?? []).map(fila => ({ fecha: fila.fecha, unidades: Number(fila.productos || 0) }))
  } catch (e) {
    console.error('Error cargando la tendencia de salida:', e)
    tendencia.value = []
  } finally {
    cargandoTendencia.value = false
  }
}

const actualizar = () => {
  cargar()
  cargarTendencia()
}

const alEscribir = () => {
  clearTimeout(temporizador)
  temporizador = setTimeout(() => {
    const termino = textoBusqueda.value.trim()
    if (termino === busqueda.value) return
    busqueda.value = termino
    pagina.value = 1
    cargar()
  }, DEBOUNCE_MS)
}

const elegirEstado = (clave: FiltroEstado) => {
  if (estado.value === clave) return
  estado.value = clave
  pagina.value = 1
  cargar()
}

const irAPagina = (destino: number) => {
  const ultima = respuesta.value?.last_page ?? 1
  if (destino < 1 || destino > ultima || destino === pagina.value) return
  pagina.value = destino
  cargar()
}

const cambiarPorPagina = (event: Event) => {
  porPagina.value = Number((event.target as HTMLSelectElement).value)
  pagina.value = 1
  cargar()
}

const limpiarFiltros = () => {
  clearTimeout(temporizador)
  textoBusqueda.value = ''
  busqueda.value = ''
  estado.value = 'todos'
  pagina.value = 1
  cargar()
}

/** Toma el nombre que propone el servidor; si no llega, uno razonable. */
const nombreDeArchivo = (cabecera: unknown): string => {
  const coincidencia = typeof cabecera === 'string' ? /filename="?([^";]+)"?/i.exec(cabecera) : null
  return coincidencia?.[1] ?? 'reporte-inventario.csv'
}

/* Descarga autenticada: un <a href> directo no llevaría el token, así que se
   pide como blob por el cliente HTTP y se entrega al navegador. */
const descargarCsv = async () => {
  descargando.value = true
  try {
    const res = await api.get('/reportes/inventario/exportar', {
      params: filtrosActuales(),
      responseType: 'blob',
    })
    const blob = new Blob([res.data], { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const enlace = document.createElement('a')
    enlace.href = url
    enlace.download = nombreDeArchivo(res.headers?.['content-disposition'])
    document.body.appendChild(enlace)
    enlace.click()
    document.body.removeChild(enlace)
    URL.revokeObjectURL(url)
    notifySuccess('CSV descargado', 'El archivo incluye todas las filas de los filtros activos.')
  } catch (e) {
    console.error('Error descargando el CSV de inventario:', e)
    notifyError('Descarga', 'No se pudo descargar el CSV de inventario.')
  } finally {
    descargando.value = false
  }
}

const formatoFecha = (valor: string | null) => {
  if (!valor) return '—'
  // La fecha llega como AAAA-MM-DD: se arma en hora local para que la zona
  // horaria no la corra un día hacia atrás.
  const [a, m, d] = valor.split('-').map(Number)
  return new Date(a ?? 0, (m ?? 1) - 1, d ?? 1).toLocaleDateString('es-PE', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  })
}

const formatoSoles = (valor: number) => `S/ ${valor.toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const detalleProducto = (fila: FilaInventario) =>
  [fila.concentracion, fila.presentacion].filter(Boolean).join(' · ')

const codigoProducto = (fila: FilaInventario) => fila.codigo_barras || fila.codigo_digemid || ''

onMounted(actualizar)
onBeforeUnmount(() => clearTimeout(temporizador))
</script>

<template>
  <div class="space-y-6 p-4 sm:p-6 lg:p-8">
    <header class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 class="text-3xl font-bold text-texto-primario">
          Reporte de inventario
        </h1>
        <p class="mt-1 text-texto-secundario">
          Estado de cada producto según su stock y sus lotes.
          <template v-if="respuesta">
            «Por vencer» = vence en {{ respuesta.umbral_dias_por_vencer }} días o menos · corte {{ formatoFecha(respuesta.fecha_corte) }}.
          </template>
        </p>
      </div>

      <div class="flex flex-wrap gap-2">
        <BoticaButton
          :icono="RefreshCw"
          :disabled="cargando"
          @click="actualizar"
        >
          Actualizar
        </BoticaButton>
        <BoticaButton
          variante="primario"
          :icono="Download"
          :cargando="descargando"
          data-test="descargar-csv"
          @click="descargarCsv"
        >
          Descargar CSV
        </BoticaButton>
      </div>
    </header>

    <section class="space-y-4 rounded-2xl bg-superficie-elevada p-4 shadow-lg ring-1 ring-borde-sutil/80 sm:p-5">
      <label class="relative block">
        <span class="sr-only">Buscar producto</span>
        <Search
          class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-texto-terciario"
          aria-hidden="true"
        />
        <input
          v-model="textoBusqueda"
          type="search"
          placeholder="Buscar por nombre, principio activo o código de barras…"
          class="w-full rounded-lg border border-borde-base bg-superficie-base py-2 pl-9 pr-3 text-texto-primario focus:border-botica-500 focus:outline-none focus:ring-2 focus:ring-botica-500/20"
          data-test="buscador"
          @input="alEscribir"
        />
      </label>

      <!-- Chips de estado. Los contadores vienen del servidor y cubren la
           búsqueda entera, independientemente del chip elegido. -->
      <div
        class="flex flex-wrap gap-2"
        role="group"
        aria-label="Filtrar por estado"
      >
        <button
          v-for="opcion in ESTADOS"
          :key="opcion.clave"
          type="button"
          class="inline-flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
          :class="estado === opcion.clave
            ? 'border-botica-600 bg-botica-700 text-white'
            : 'border-borde-base bg-superficie-elevada text-texto-secundario hover:bg-superficie-interactiva'"
          :aria-pressed="estado === opcion.clave"
          :data-test="`chip-${opcion.clave}`"
          @click="elegirEstado(opcion.clave)"
        >
          {{ opcion.etiqueta }}
          <span
            class="rounded-full px-1.5 text-xs tabular-nums"
            :class="estado === opcion.clave ? 'bg-white/20' : 'bg-superficie-interactiva'"
          >{{ conteos?.[opcion.clave] ?? 0 }}</span>
        </button>
      </div>
    </section>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
      <GraficoDistribucionInventario
        :conteos="conteos"
        :activo="estado"
        @filtrar="elegirEstado"
      />
      <GraficoTendenciaSalida
        :puntos="tendencia"
        :cargando="cargandoTendencia"
      />
    </div>

    <p
      v-if="error"
      class="flex flex-wrap items-center gap-2 rounded-lg bg-peligro-50 px-3 py-2.5 text-sm text-peligro-700 dark:bg-peligro-600/10 dark:text-peligro-500"
      role="alert"
    >
      <TriangleAlert class="size-4 shrink-0" />
      <span class="flex-1">{{ error }}</span>
      <BoticaButton
        tamano="sm"
        @click="cargar"
      >
        Reintentar
      </BoticaButton>
    </p>

    <section class="overflow-hidden rounded-2xl bg-superficie-elevada shadow-lg ring-1 ring-borde-sutil/80">
      <!-- Esqueleto sólo en la primera carga; al paginar se conserva la tabla
           anterior atenuada para que no salte el contenido. -->
      <div
        v-if="cargando && !respuesta"
        class="divide-y divide-borde-sutil"
        aria-busy="true"
      >
        <div
          v-for="n in 8"
          :key="n"
          class="h-14 animate-pulse bg-superficie-hundida/40"
        />
      </div>

      <BoticaEstadoVacio
        v-else-if="!filas.length && !error"
        :icono="hayFiltros ? SearchX : undefined"
        :titulo="hayFiltros ? 'Ningún producto coincide con estos filtros' : 'No hay productos en el inventario'"
        :descripcion="hayFiltros ? 'Prueba con otro término o con otro estado.' : undefined"
        data-test="vacio"
      >
        <template
          v-if="hayFiltros"
          #accion
        >
          <BoticaButton @click="limpiarFiltros">
            Quitar filtros
          </BoticaButton>
        </template>
      </BoticaEstadoVacio>

      <div
        v-else-if="filas.length"
        class="overflow-x-auto transition-opacity"
        :class="{ 'opacity-60': cargando }"
        :aria-busy="cargando || undefined"
      >
        <table class="min-w-full divide-y divide-borde-sutil text-sm">
          <thead class="bg-superficie-hundida">
            <tr class="text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
              <th class="px-4 py-3">
                Producto
              </th>
              <th class="px-4 py-3">
                Categoría
              </th>
              <th class="px-4 py-3 text-right">
                Stock
              </th>
              <th class="px-4 py-3">
                Estado
              </th>
              <th class="px-4 py-3">
                Próx. vencimiento
              </th>
              <th class="px-4 py-3 text-right">
                Por vencer
              </th>
              <th class="px-4 py-3 text-right">
                Vencido
              </th>
              <th class="px-4 py-3 text-right">
                Valor (costo)
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-borde-sutil">
            <tr
              v-for="fila in filas"
              :key="fila.id"
              class="hover:bg-superficie-interactiva"
              data-test="fila"
            >
              <td class="px-4 py-3">
                <p class="font-semibold text-texto-primario">
                  {{ fila.nombre }}
                </p>
                <p class="text-xs text-texto-terciario">
                  {{ detalleProducto(fila) }}
                  <code
                    v-if="codigoProducto(fila)"
                    class="ml-1"
                  >{{ codigoProducto(fila) }}</code>
                </p>
              </td>
              <td class="px-4 py-3 text-texto-secundario">
                {{ fila.categoria || 'Sin categoría' }}
              </td>
              <td class="px-4 py-3 text-right tabular-nums">
                <span class="font-semibold text-texto-primario">{{ fila.stock }}</span>
                <span class="block text-xs text-texto-terciario">mín. {{ fila.stock_minimo }}</span>
              </td>
              <td class="px-4 py-3">
                <BoticaBadge
                  :tono="APARIENCIA[fila.estado].tono"
                  punto
                >
                  {{ APARIENCIA[fila.estado].etiqueta }}
                </BoticaBadge>
              </td>
              <td class="px-4 py-3 text-texto-secundario tabular-nums">
                {{ formatoFecha(fila.proximo_vencimiento) }}
              </td>
              <td class="px-4 py-3 text-right tabular-nums text-texto-secundario">
                {{ fila.cantidad_por_vencer || '—' }}
              </td>
              <td
                class="px-4 py-3 text-right tabular-nums"
                :class="fila.cantidad_vencida ? 'font-semibold text-peligro-700 dark:text-peligro-500' : 'text-texto-secundario'"
              >
                {{ fila.cantidad_vencida || '—' }}
              </td>
              <td class="px-4 py-3 text-right tabular-nums text-texto-primario">
                {{ formatoSoles(fila.valor_costo) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <footer
        v-if="respuesta && respuesta.total > 0"
        class="flex flex-wrap items-center justify-between gap-3 border-t border-borde-sutil px-4 py-3 text-sm text-texto-secundario"
      >
        <p
          class="tabular-nums"
          data-test="resumen-paginacion"
        >
          {{ respuesta.from }}–{{ respuesta.to }} de {{ respuesta.total }} productos
        </p>

        <div class="flex items-center gap-2">
          <label class="flex items-center gap-2">
            <span>Por página</span>
            <select
              :value="porPagina"
              class="rounded-lg border border-borde-base bg-superficie-base px-2 py-1 text-texto-primario"
              data-test="por-pagina"
              @change="cambiarPorPagina"
            >
              <option
                v-for="n in POR_PAGINA"
                :key="n"
                :value="n"
              >
                {{ n }}
              </option>
            </select>
          </label>
          <BoticaButton
            tamano="sm"
            :disabled="cargando || respuesta.current_page <= 1"
            data-test="anterior"
            @click="irAPagina(respuesta.current_page - 1)"
          >
            Anterior
          </BoticaButton>
          <span class="tabular-nums">{{ respuesta.current_page }} / {{ respuesta.last_page }}</span>
          <BoticaButton
            tamano="sm"
            :disabled="cargando || respuesta.current_page >= respuesta.last_page"
            data-test="siguiente"
            @click="irAPagina(respuesta.current_page + 1)"
          >
            Siguiente
          </BoticaButton>
        </div>
      </footer>
    </section>
  </div>
</template>
