<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import api from '@/services/api'
import { useAdminToast } from '../composables/useAdminToast'
import {
  ArrowDownLeft,
  ArrowUpRight,
  Boxes,
  History,
  PackageOpen,
  RefreshCw,
  X,
} from 'lucide-vue-next'
import BoticaBadge from './ui/BoticaBadge.vue'
import BoticaButton from './ui/BoticaButton.vue'
import BoticaEstadoVacio from './ui/BoticaEstadoVacio.vue'

export interface ProductoKardexResumen {
  id: number
  nombre: string
  codigo?: string
  presentacion?: string | null
  concentracion?: string | null
  laboratorio?: string | null
  codigo_barras?: string | null
  stock?: number
}

export interface LoteProductoKardex {
  id: number
  numero_lote?: string
  codigo_lote?: string
  fecha_vencimiento: string | null
  dias_para_vencer?: number | null
  stock_disponible?: number
  cantidad_actual?: number
  cantidad_inicial?: number | null
  costo_unitario: number | string | null
  estado: 'Vigente' | 'Próximo a vencer' | 'Vencido' | string
  estado_codigo?: 'vigente' | 'proximo_a_vencer' | 'vencido' | string
}

export interface MovimientoKardex {
  id: number
  fecha_hora: string | null
  tipo: string
  tipo_etiqueta?: string | null
  lote_id?: number | null
  numero_lote?: string | null
  codigo_lote?: string | null
  cantidad: number
  stock_anterior?: number | null
  stock_posterior?: number | null
  referencia?: string | null
  motivo?: string | null
  referencia_tipo?: string | null
  referencia_id?: number | null
  usuario?: string | null
}

interface RespuestaKardex {
  producto?: ProductoKardexResumen
  lotes: LoteProductoKardex[]
  movimientos: MovimientoKardex[]
}

const props = defineProps<{
  abierto: boolean
  producto: ProductoKardexResumen | null
}>()

const emit = defineEmits<{
  cerrar: []
}>()

const { notifyError } = useAdminToast()

const tabActiva = ref<'lotes' | 'kardex'>('lotes')
const cargando = ref(false)
const incluirAgotados = ref(false)
const productoDetalle = ref<ProductoKardexResumen | null>(null)
const lotes = ref<LoteProductoKardex[]>([])
const movimientos = ref<MovimientoKardex[]>([])

const nombreProducto = computed(
  () => productoDetalle.value?.nombre ?? props.producto?.nombre ?? 'Producto',
)

const subtituloProducto = computed(() => {
  const fuente = productoDetalle.value ?? props.producto
  if (!fuente) return ''
  return [
    fuente.codigo_barras || fuente.codigo,
    fuente.concentracion,
    fuente.presentacion,
    fuente.laboratorio,
  ]
    .filter(Boolean)
    .join(' · ')
})

function numeroLote(item: { numero_lote?: string | null; codigo_lote?: string | null }): string {
  return item.numero_lote || item.codigo_lote || '—'
}

function stockLote(lote: LoteProductoKardex): number {
  return Number(lote.stock_disponible ?? lote.cantidad_actual ?? 0)
}

function soles(valor: number | string | null | undefined): string {
  const numero = Number(valor ?? 0)
  return `S/ ${Number.isFinite(numero) ? numero.toFixed(2) : '0.00'}`
}

function tonoEstadoLote(lote: LoteProductoKardex) {
  const codigo = (lote.estado_codigo ?? lote.estado ?? '').toLowerCase()
  if (codigo.includes('vencido')) return 'vence-critico' as const
  if (codigo.includes('proximo') || codigo.includes('próximo')) return 'vence-alto' as const
  return 'vigente' as const
}

function etiquetaEstadoLote(lote: LoteProductoKardex): string {
  if (lote.estado === 'Vigente' || lote.estado === 'Próximo a vencer' || lote.estado === 'Vencido') {
    return lote.estado
  }
  const codigo = (lote.estado_codigo ?? lote.estado ?? '').toLowerCase()
  if (codigo.includes('vencido')) return 'Vencido'
  if (codigo.includes('proximo') || codigo.includes('próximo')) return 'Próximo a vencer'
  return 'Vigente'
}

function formatearFechaLima(iso: string | null | undefined): string {
  if (!iso) return '—'
  const fecha = new Date(iso)
  if (Number.isNaN(fecha.getTime())) return iso
  try {
    const formateador = new Intl.DateTimeFormat('es-PE', {
      timeZone: 'America/Lima',
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    })
    return `${formateador.format(fecha)} (-05:00)`
  } catch {
    return iso
  }
}

function cantidadFormateada(cantidad: number): string {
  const valor = Number(cantidad)
  if (!Number.isFinite(valor)) return '0'
  return valor > 0 ? `+${valor}` : `${valor}`
}

function referenciaOMotivo(mov: MovimientoKardex): { principal: string; secundario: string | null } {
  const refTexto = mov.referencia?.trim() || ''
  const motTexto = mov.motivo?.trim() || ''
  if (refTexto && motTexto && refTexto.toLowerCase() !== motTexto.toLowerCase()) {
    return { principal: refTexto, secundario: motTexto }
  }
  return { principal: refTexto || motTexto || '—', secundario: null }
}

function tonoTipoMovimiento(mov: MovimientoKardex) {
  if (mov.cantidad > 0) return 'normal' as const
  if (mov.cantidad < 0) return 'critico' as const
  return 'neutro' as const
}

async function cargar() {
  if (!props.producto?.id) return
  cargando.value = true
  try {
    const { data } = await api.get<RespuestaKardex>(
      `/inventario/productos/${props.producto.id}/kardex`,
      {
        params: incluirAgotados.value ? { incluir_agotados: 1 } : undefined,
      },
    )
    productoDetalle.value = data.producto ?? props.producto
    lotes.value = Array.isArray(data.lotes) ? data.lotes : []
    movimientos.value = Array.isArray(data.movimientos) ? data.movimientos : []
  } catch (error) {
    console.error('Error cargando lotes y kardex:', error)
    notifyError('Error de carga', 'No se pudieron cargar los lotes y movimientos del producto.')
  } finally {
    cargando.value = false
  }
}

function cerrar() {
  emit('cerrar')
}

watch(
  () => [props.abierto, props.producto?.id] as const,
  ([abierto, id]) => {
    if (abierto && id) {
      tabActiva.value = 'lotes'
      incluirAgotados.value = false
      lotes.value = []
      movimientos.value = []
      productoDetalle.value = props.producto
      void cargar()
    }
  },
  { immediate: true },
)

watch(incluirAgotados, () => {
  if (props.abierto && props.producto?.id) {
    void cargar()
  }
})
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-[cubic-bezier(0.22,1,0.36,1)]"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-150 ease-in"
      leave-to-class="opacity-0"
    >
      <div
        v-if="abierto && producto"
        class="fixed inset-0 z-50 flex items-end justify-center bg-neutro-950/60 p-0 backdrop-blur-sm sm:items-center sm:p-6"
        role="dialog"
        aria-modal="true"
        aria-labelledby="titulo-lotes-kardex"
        data-prueba="modal-lotes-kardex"
        @click.self="cerrar"
        @keydown.esc="cerrar"
      >
        <div
          class="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-t-2xl border border-borde-sutil bg-superficie-flotante shadow-2xl sm:rounded-2xl"
        >
          <!-- Encabezado -->
          <div class="flex items-start justify-between gap-4 border-b border-borde-sutil px-5 py-4">
            <div class="min-w-0">
              <h2
                id="titulo-lotes-kardex"
                class="font-display truncate text-lg font-semibold text-texto-primario"
              >
                Lotes y Kardex · {{ nombreProducto }}
              </h2>
              <p
                v-if="subtituloProducto"
                class="mt-0.5 truncate text-xs text-texto-secundario"
              >
                {{ subtituloProducto }}
              </p>
            </div>
            <div class="flex shrink-0 items-center gap-1.5">
              <BoticaButton
                tamano="sm"
                variante="fantasma"
                :icono="RefreshCw"
                :cargando="cargando"
                etiqueta-accesible="Actualizar lotes y movimientos"
                @click="cargar"
              />
              <BoticaButton
                tamano="sm"
                variante="fantasma"
                :icono="X"
                etiqueta-accesible="Cerrar visor de lotes y Kardex"
                @click="cerrar"
              />
            </div>
          </div>

          <!-- Pestañas -->
          <div
            class="flex flex-wrap items-center justify-between gap-3 border-b border-borde-sutil bg-superficie-hundida/60 px-5 py-3"
          >
            <div
              class="flex gap-2"
              role="tablist"
              aria-label="Vistas del producto"
            >
              <button
                type="button"
                role="tab"
                data-prueba="tab-lotes-actuales"
                :aria-selected="tabActiva === 'lotes'"
                class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors"
                :class="tabActiva === 'lotes'
                  ? 'bg-botica-700 text-white'
                  : 'bg-superficie-elevada text-texto-secundario hover:text-texto-primario'"
                @click="tabActiva = 'lotes'"
              >
                <Boxes class="size-4" aria-hidden="true" />
                <span>Lotes actuales</span>
                <span
                  class="rounded-full px-1.5 py-0.5 text-2xs font-semibold tabular-nums"
                  :class="tabActiva === 'lotes' ? 'bg-white/20 text-white' : 'bg-superficie-hundida text-texto-secundario'"
                >
                  {{ lotes.length }}
                </span>
              </button>

              <button
                type="button"
                role="tab"
                data-prueba="tab-historial-kardex"
                :aria-selected="tabActiva === 'kardex'"
                class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors"
                :class="tabActiva === 'kardex'
                  ? 'bg-botica-700 text-white'
                  : 'bg-superficie-elevada text-texto-secundario hover:text-texto-primario'"
                @click="tabActiva = 'kardex'"
              >
                <History class="size-4" aria-hidden="true" />
                <span>Historial de movimientos (Kardex)</span>
                <span
                  class="rounded-full px-1.5 py-0.5 text-2xs font-semibold tabular-nums"
                  :class="tabActiva === 'kardex' ? 'bg-white/20 text-white' : 'bg-superficie-hundida text-texto-secundario'"
                >
                  {{ movimientos.length }}
                </span>
              </button>
            </div>

            <label
              v-if="tabActiva === 'lotes'"
              class="inline-flex cursor-pointer items-center gap-2 text-xs text-texto-secundario"
            >
              <input
                v-model="incluirAgotados"
                type="checkbox"
                class="size-4 rounded border-borde-base text-botica-600 focus:ring-botica-500"
              />
              <span>Incluir lotes agotados</span>
            </label>
          </div>

          <!-- Contenido -->
          <div class="flex-1 overflow-y-auto p-5">
            <!-- Esqueleto de carga -->
            <div
              v-if="cargando"
              class="space-y-3"
              aria-hidden="true"
            >
              <div
                v-for="n in 4"
                :key="n"
                class="flex items-center justify-between gap-4 rounded-lg border border-borde-sutil p-3"
              >
                <div class="flex-1 space-y-2">
                  <div class="h-3.5 w-1/3 animate-pulse rounded bg-superficie-interactiva" />
                  <div class="h-3 w-1/4 animate-pulse rounded bg-superficie-hundida" />
                </div>
                <div class="h-6 w-20 animate-pulse rounded-full bg-superficie-interactiva" />
              </div>
            </div>

            <!-- Pestaña 1: Lotes actuales -->
            <template v-else-if="tabActiva === 'lotes'">
              <BoticaEstadoVacio
                v-if="lotes.length === 0"
                :icono="PackageOpen"
                titulo="Sin lotes registrados"
                descripcion="Este producto no tiene lotes con stock disponible en este momento."
              />

              <div
                v-else
                class="overflow-x-auto rounded-xl border border-borde-sutil bg-superficie-elevada"
              >
                <table class="min-w-full divide-y divide-borde-sutil text-sm">
                  <thead class="bg-superficie-hundida text-left text-xs font-semibold uppercase tracking-wide text-texto-terciario">
                    <tr>
                      <th scope="col" class="px-4 py-3">N° Lote</th>
                      <th scope="col" class="px-4 py-3">Fecha de vencimiento</th>
                      <th scope="col" class="px-4 py-3 text-right">Stock disponible</th>
                      <th scope="col" class="px-4 py-3 text-right">Costo unitario</th>
                      <th scope="col" class="px-4 py-3 text-right">Estado</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-borde-sutil">
                    <tr
                      v-for="lote in lotes"
                      :key="lote.id"
                      class="transition-colors hover:bg-superficie-interactiva/50"
                    >
                      <td class="px-4 py-3 font-mono text-xs font-medium text-texto-primario">
                        {{ numeroLote(lote) }}
                      </td>
                      <td class="px-4 py-3 cifras-tabulares text-texto-secundario">
                        {{ lote.fecha_vencimiento ?? 'Sin fecha' }}
                      </td>
                      <td class="px-4 py-3 text-right cifras-tabulares font-semibold text-texto-primario">
                        {{ stockLote(lote) }}
                      </td>
                      <td class="px-4 py-3 text-right cifras-tabulares text-texto-secundario">
                        {{ soles(lote.costo_unitario) }}
                      </td>
                      <td class="px-4 py-3 text-right">
                        <BoticaBadge
                          :tono="tonoEstadoLote(lote)"
                          punto
                        >
                          {{ etiquetaEstadoLote(lote) }}
                        </BoticaBadge>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </template>

            <!-- Pestaña 2: Historial de movimientos (Kardex) -->
            <template v-else>
              <BoticaEstadoVacio
                v-if="movimientos.length === 0"
                :icono="History"
                titulo="Sin movimientos en el Kardex"
                descripcion="Aún no se han registrado entradas, salidas, ventas ni ajustes para este producto."
              />

              <div
                v-else
                class="overflow-x-auto rounded-xl border border-borde-sutil bg-superficie-elevada"
              >
                <table class="min-w-full divide-y divide-borde-sutil text-sm">
                  <thead class="bg-superficie-hundida text-left text-xs font-semibold uppercase tracking-wide text-texto-terciario">
                    <tr>
                      <th scope="col" class="px-4 py-3">Fecha y hora (Lima)</th>
                      <th scope="col" class="px-4 py-3">Tipo</th>
                      <th scope="col" class="px-4 py-3">Lote</th>
                      <th scope="col" class="px-4 py-3 text-right">Cantidad</th>
                      <th scope="col" class="px-4 py-3">Referencia / Motivo</th>
                      <th scope="col" class="px-4 py-3">Usuario</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-borde-sutil">
                    <tr
                      v-for="mov in movimientos"
                      :key="mov.id"
                      class="transition-colors hover:bg-superficie-interactiva/50"
                    >
                      <td class="whitespace-nowrap px-4 py-3 text-xs cifras-tabulares text-texto-secundario">
                        {{ formatearFechaLima(mov.fecha_hora) }}
                      </td>
                      <td class="whitespace-nowrap px-4 py-3">
                        <BoticaBadge :tono="tonoTipoMovimiento(mov)">
                          {{ mov.tipo_etiqueta || mov.tipo }}
                        </BoticaBadge>
                      </td>
                      <td class="whitespace-nowrap px-4 py-3 font-mono text-xs text-texto-secundario">
                        {{ numeroLote(mov) }}
                      </td>
                      <td class="whitespace-nowrap px-4 py-3 text-right cifras-tabulares font-semibold">
                        <span
                          class="inline-flex items-center justify-end gap-1"
                          :class="mov.cantidad > 0
                            ? 'text-exito-700 dark:text-exito-400'
                            : mov.cantidad < 0
                              ? 'text-peligro-700 dark:text-peligro-400'
                              : 'text-texto-secundario'"
                        >
                          <ArrowDownLeft
                            v-if="mov.cantidad > 0"
                            class="size-3.5"
                            aria-hidden="true"
                          />
                          <ArrowUpRight
                            v-else-if="mov.cantidad < 0"
                            class="size-3.5"
                            aria-hidden="true"
                          />
                          {{ cantidadFormateada(mov.cantidad) }}
                        </span>
                      </td>
                      <td class="px-4 py-3">
                        <p class="font-medium text-texto-primario">
                          {{ referenciaOMotivo(mov).principal }}
                        </p>
                        <p
                          v-if="referenciaOMotivo(mov).secundario"
                          class="text-xs text-texto-terciario"
                        >
                          {{ referenciaOMotivo(mov).secundario }}
                        </p>
                      </td>
                      <td class="whitespace-nowrap px-4 py-3 text-xs text-texto-secundario">
                        {{ mov.usuario || 'Sistema' }}
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </template>
          </div>

          <!-- Pie -->
          <div class="flex justify-end border-t border-borde-sutil px-5 py-3">
            <BoticaButton @click="cerrar">
              Cerrar
            </BoticaButton>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
