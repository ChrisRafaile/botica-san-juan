<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import api from '@/services/api'
import { useAdminToast } from '../composables/useAdminToast'
import {
  AlertTriangle,
  CalendarClock,
  CircleCheck,
  PackageOpen,
  Search,
  X,
} from 'lucide-vue-next'
import BoticaBadge from './ui/BoticaBadge.vue'
import BoticaButton from './ui/BoticaButton.vue'
import BoticaStat from './ui/BoticaStat.vue'
import BoticaEstadoVacio from './ui/BoticaEstadoVacio.vue'
import { etiquetaVencimiento, tonoVencimiento } from '../utils/vencimientos'

export type BucketVencimiento = 'todos' | 'vencido' | '<=30' | '<=60' | '<=90' | 'vigente'

interface LoteVencimiento {
  id: number
  producto_id: number
  codigo_lote: string
  fecha_vencimiento: string | null
  dias_para_vencer: number | null
  bucket: Exclude<BucketVencimiento, 'todos'>
  nivel_vencimiento: string
  cantidad_actual: number
  costo_unitario: number
  valor_en_riesgo: number
  estado: string
  producto: {
    id: number
    nombre: string
    concentracion: string | null
    presentacion: string | null
    laboratorio: string | null
    codigo_barras?: string | null
    codigo_digemid?: string | null
  } | null
}

interface ResumenVencimientos {
  total: number
  vencido: number
  '<=30': number
  '<=60': number
  '<=90': number
  vigente: number
  valor_en_riesgo_90d: number
  valor_vencido: number
}

interface PaginacionVencimientos {
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
}

interface RespuestaVencimientos {
  resumen: ResumenVencimientos
  lotes: LoteVencimiento[]
  paginacion?: PaginacionVencimientos
}

const OPCIONES_POR_PAGINA = [10, 25, 50] as const

const { notifyError } = useAdminToast()

const loading = ref(false)
const bucketActivo = ref<BucketVencimiento>('todos')
const busqueda = ref('')
const paginaActual = ref(1)
const porPagina = ref<(typeof OPCIONES_POR_PAGINA)[number]>(25)
const totalPaginas = ref(1)
const totalLotes = ref(0)
const rangoDesde = ref<number | null>(null)
const rangoHasta = ref<number | null>(null)
const lotes = ref<LoteVencimiento[]>([])
const resumen = ref<ResumenVencimientos>({
  total: 0,
  vencido: 0,
  '<=30': 0,
  '<=60': 0,
  '<=90': 0,
  vigente: 0,
  valor_en_riesgo_90d: 0,
  valor_vencido: 0,
})

let temporizadorBusqueda: number | undefined

const buckets = computed(() => [
  { id: 'todos' as const, etiqueta: 'Todos', conteo: resumen.value.total },
  { id: 'vencido' as const, etiqueta: 'Vencidos', conteo: resumen.value.vencido },
  { id: '<=30' as const, etiqueta: '≤ 30 días', conteo: resumen.value['<=30'] },
  { id: '<=60' as const, etiqueta: '≤ 60 días', conteo: resumen.value['<=60'] },
  { id: '<=90' as const, etiqueta: '≤ 90 días', conteo: resumen.value['<=90'] },
  { id: 'vigente' as const, etiqueta: 'Vigentes', conteo: resumen.value.vigente },
])

const hayBusquedaActiva = computed(() => busqueda.value.trim() !== '')

const textoMostrando = computed(() => {
  if (totalLotes.value === 0) return '0 lotes'
  if (rangoDesde.value !== null && rangoHasta.value !== null) {
    return `Mostrando ${rangoDesde.value}–${rangoHasta.value} de ${totalLotes.value} lotes`
  }
  return `Mostrando ${lotes.value.length} de ${totalLotes.value} lotes`
})

function soles(valor: number): string {
  return `S/ ${valor.toFixed(2)}`
}

function codigoProducto(lote: LoteVencimiento): string | null {
  return lote.producto?.codigo_barras || lote.producto?.codigo_digemid || null
}

async function cargar(
  bucket: BucketVencimiento = bucketActivo.value,
  pagina: number = paginaActual.value,
) {
  loading.value = true
  try {
    const params: Record<string, string | number> = {
      page: pagina,
      per_page: porPagina.value,
    }
    if (bucket !== 'todos') {
      params.bucket = bucket
    }
    const termino = busqueda.value.trim()
    if (termino !== '') {
      params.q = termino
    }

    const { data } = await api.get<RespuestaVencimientos>(
      '/inventario/vencimientos',
      { params },
    )
    resumen.value = data.resumen
    lotes.value = data.lotes

    if (data.paginacion) {
      paginaActual.value = data.paginacion.current_page
      totalPaginas.value = Math.max(1, data.paginacion.last_page)
      totalLotes.value = data.paginacion.total
      rangoDesde.value = data.paginacion.from
      rangoHasta.value = data.paginacion.to
    } else {
      paginaActual.value = 1
      totalPaginas.value = 1
      totalLotes.value = data.lotes.length
      rangoDesde.value = data.lotes.length > 0 ? 1 : null
      rangoHasta.value = data.lotes.length > 0 ? data.lotes.length : null
    }
  } catch {
    notifyError('No se pudieron cargar las alertas de vencimiento.')
  } finally {
    loading.value = false
  }
}

function seleccionarBucket(bucket: BucketVencimiento) {
  bucketActivo.value = bucket
  paginaActual.value = 1
  void cargar(bucket, 1)
}

function limpiarBusqueda() {
  if (temporizadorBusqueda) window.clearTimeout(temporizadorBusqueda)
  busqueda.value = ''
  paginaActual.value = 1
  void cargar(bucketActivo.value, 1)
}

function cambiarPagina(nuevaPagina: number) {
  if (nuevaPagina < 1 || nuevaPagina > totalPaginas.value || nuevaPagina === paginaActual.value) {
    return
  }
  paginaActual.value = nuevaPagina
  void cargar(bucketActivo.value, nuevaPagina)
}

watch(porPagina, () => {
  paginaActual.value = 1
  void cargar(bucketActivo.value, 1)
})

watch(busqueda, () => {
  if (temporizadorBusqueda) window.clearTimeout(temporizadorBusqueda)
  temporizadorBusqueda = window.setTimeout(() => {
    paginaActual.value = 1
    void cargar(bucketActivo.value, 1)
  }, 300)
})

onBeforeUnmount(() => {
  if (temporizadorBusqueda) window.clearTimeout(temporizadorBusqueda)
})

defineExpose({ cargar })

onMounted(() => {
  void cargar()
})
</script>

<template>
  <div class="space-y-5">
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <BoticaStat
        etiqueta="Valor en riesgo (90d)"
        :valor="soles(resumen.valor_en_riesgo_90d)"
        :icono="AlertTriangle"
        tono="alerta"
        detalle="Stock × costo de lotes que vencen en ≤ 90 días"
        :cargando="loading"
      />
      <BoticaStat
        etiqueta="Lotes vencidos"
        :valor="resumen.vencido"
        :icono="AlertTriangle"
        tono="critico"
        :detalle="`Valor retenido: ${soles(resumen.valor_vencido)}`"
        :cargando="loading"
      />
      <BoticaStat
        etiqueta="Críticos (≤ 30 días)"
        :valor="resumen['<=30']"
        :icono="CalendarClock"
        tono="critico"
        detalle="Priorizar salida FEFO o promoción"
        :cargando="loading"
      />
      <BoticaStat
        etiqueta="Próximos (31–90 días)"
        :valor="resumen['<=60'] + resumen['<=90']"
        :icono="CircleCheck"
        tono="info"
        detalle="Seguimiento preventivo de rotación"
        :cargando="loading"
      />
    </div>

    <!-- Filtros por ventana + buscador + tamaño de página -->
    <section
      class="space-y-3 rounded-xl border border-borde-sutil bg-superficie-elevada p-3 sm:p-4"
      aria-label="Filtros de alertas de vencimiento"
    >
      <div
        class="flex flex-wrap gap-2"
        role="tablist"
        aria-label="Filtros por ventana de vencimiento"
      >
        <button
          v-for="b in buckets"
          :key="b.id"
          type="button"
          role="tab"
          :aria-selected="bucketActivo === b.id"
          class="inline-flex items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
          :class="bucketActivo === b.id
            ? 'border-borde-marca bg-botica-50 text-botica-700 dark:bg-botica-500/15 dark:text-botica-300'
            : 'border-borde-base bg-superficie-hundida text-texto-secundario hover:text-texto-primario'"
          @click="seleccionarBucket(b.id)"
        >
          <span>{{ b.etiqueta }}</span>
          <span class="rounded-full bg-superficie-elevada px-1.5 py-0.5 text-2xs font-semibold tabular-nums">
            {{ b.conteo }}
          </span>
        </button>
      </div>

      <div class="grid grid-cols-1 gap-3 border-t border-borde-sutil pt-3 sm:grid-cols-[minmax(0,1fr)_160px]">
        <div class="relative">
          <Search
            class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-texto-terciario"
            aria-hidden="true"
          />
          <input
            v-model="busqueda"
            type="search"
            data-prueba="buscar-vencimientos"
            placeholder="Buscar por producto, código o número de lote…"
            aria-label="Buscar por producto, código o número de lote"
            class="h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida pl-9 pr-9 text-sm text-texto-primario outline-none transition placeholder:text-texto-terciario focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
          />
          <button
            v-if="hayBusquedaActiva"
            type="button"
            aria-label="Limpiar búsqueda"
            class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded p-1 text-texto-terciario hover:text-texto-primario"
            @click="limpiarBusqueda"
          >
            <X class="size-4" aria-hidden="true" />
          </button>
        </div>

        <select
          v-model.number="porPagina"
          data-prueba="por-pagina-vencimientos"
          aria-label="Lotes por página"
          class="h-10 rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none transition focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
        >
          <option
            v-for="tamano in OPCIONES_POR_PAGINA"
            :key="tamano"
            :value="tamano"
          >
            {{ tamano }} por página
          </option>
        </select>
      </div>
    </section>

    <section
      class="overflow-hidden rounded-xl border border-borde-sutil bg-superficie-elevada"
      aria-label="Lotes por fecha de vencimiento"
    >
      <div
        v-if="loading"
        class="divide-y divide-borde-sutil"
        aria-hidden="true"
      >
        <div
          v-for="n in 5"
          :key="n"
          class="flex items-center gap-4 px-4 py-4 sm:px-6"
        >
          <div class="flex-1 space-y-2">
            <div class="h-3.5 w-1/3 animate-pulse rounded bg-superficie-interactiva" />
            <div class="h-3 w-1/4 animate-pulse rounded bg-superficie-hundida" />
          </div>
          <div class="h-6 w-16 animate-pulse rounded-full bg-superficie-interactiva" />
        </div>
      </div>

      <BoticaEstadoVacio
        v-else-if="lotes.length === 0"
        :icono="PackageOpen"
        :titulo="hayBusquedaActiva ? 'Ningún lote coincide con tu búsqueda' : 'Sin lotes en esta ventana'"
        :descripcion="hayBusquedaActiva
          ? 'Prueba con otro nombre de producto, código o número de lote.'
          : 'No hay lotes con existencias para el filtro seleccionado.'"
      >
        <template
          v-if="hayBusquedaActiva"
          #accion
        >
          <BoticaButton
            :icono="X"
            @click="limpiarBusqueda"
          >
            Limpiar búsqueda
          </BoticaButton>
        </template>
      </BoticaEstadoVacio>

      <div v-else>
        <!-- Vista móvil (360 px) -->
        <ul class="divide-y divide-borde-sutil md:hidden">
          <li
            v-for="lote in lotes"
            :key="lote.id"
            class="space-y-2 p-4"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="truncate text-sm font-medium text-texto-primario">
                  {{ lote.producto?.nombre ?? `Producto #${lote.producto_id}` }}
                </p>
                <p class="text-xs text-texto-terciario">
                  Lote {{ lote.codigo_lote }} · {{ lote.fecha_vencimiento ?? 'Sin fecha' }}
                  <template v-if="codigoProducto(lote)">
                    · {{ codigoProducto(lote) }}
                  </template>
                </p>
              </div>
              <BoticaBadge :tono="tonoVencimiento(lote.dias_para_vencer, lote.nivel_vencimiento)">
                {{ etiquetaVencimiento(lote.dias_para_vencer) }}
              </BoticaBadge>
            </div>
            <div class="flex items-center justify-between text-xs text-texto-secundario">
              <span>{{ lote.cantidad_actual }} uds.</span>
              <span class="font-medium tabular-nums text-texto-primario">
                {{ soles(lote.valor_en_riesgo) }}
              </span>
            </div>
          </li>
        </ul>

        <!-- Vista escritorio -->
        <div class="hidden overflow-x-auto md:block">
          <table class="min-w-full divide-y divide-borde-sutil text-sm">
            <thead class="bg-superficie-hundida text-left text-xs font-medium uppercase tracking-wide text-texto-terciario">
              <tr>
                <th class="px-4 py-3">Producto</th>
                <th class="px-4 py-3">Lote</th>
                <th class="px-4 py-3">Vencimiento</th>
                <th class="px-4 py-3 text-right">Stock</th>
                <th class="px-4 py-3 text-right">Valor en riesgo</th>
                <th class="px-4 py-3 text-right">Semáforo</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-borde-sutil">
              <tr
                v-for="lote in lotes"
                :key="lote.id"
                class="transition-colors hover:bg-superficie-interactiva/50"
              >
                <td class="px-4 py-3">
                  <p class="font-medium text-texto-primario">
                    {{ lote.producto?.nombre ?? `Producto #${lote.producto_id}` }}
                  </p>
                  <p class="text-xs text-texto-terciario">
                    {{ [codigoProducto(lote), lote.producto?.concentracion, lote.producto?.presentacion].filter(Boolean).join(' · ') }}
                  </p>
                </td>
                <td class="px-4 py-3 font-mono text-xs text-texto-secundario">
                  {{ lote.codigo_lote }}
                </td>
                <td class="px-4 py-3 tabular-nums text-texto-secundario">
                  {{ lote.fecha_vencimiento ?? 'Sin fecha' }}
                </td>
                <td class="px-4 py-3 text-right tabular-nums text-texto-primario">
                  {{ lote.cantidad_actual }}
                </td>
                <td class="px-4 py-3 text-right font-medium tabular-nums text-texto-primario">
                  {{ soles(lote.valor_en_riesgo) }}
                </td>
                <td class="px-4 py-3 text-right">
                  <BoticaBadge :tono="tonoVencimiento(lote.dias_para_vencer, lote.nivel_vencimiento)">
                    {{ etiquetaVencimiento(lote.dias_para_vencer) }}
                  </BoticaBadge>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- Paginación -->
    <nav
      v-if="totalLotes > 0"
      data-prueba="paginacion-vencimientos"
      class="flex flex-col items-center justify-between gap-3 rounded-xl border border-borde-sutil bg-superficie-elevada px-4 py-3 sm:flex-row"
      aria-label="Paginación de alertas de vencimiento"
    >
      <p class="text-sm text-texto-secundario">
        {{ textoMostrando }}
      </p>
      <div class="flex items-center gap-2">
        <BoticaButton
          tamano="sm"
          :disabled="paginaActual <= 1 || loading"
          @click="cambiarPagina(paginaActual - 1)"
        >
          Anterior
        </BoticaButton>
        <span class="cifras-tabulares px-1 text-sm text-texto-secundario">
          {{ paginaActual }} / {{ totalPaginas }}
        </span>
        <BoticaButton
          tamano="sm"
          :disabled="paginaActual >= totalPaginas || loading"
          @click="cambiarPagina(paginaActual + 1)"
        >
          Siguiente
        </BoticaButton>
      </div>
    </nav>
  </div>
</template>
