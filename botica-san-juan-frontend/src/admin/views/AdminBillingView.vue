<template>
  <div class="space-y-6 p-4 sm:p-6 lg:p-8">
    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
      <div>
        <h1 class="text-3xl font-bold text-texto-primario">
          {{ isSunatView ? 'SUNAT Electronica' : 'Facturacion Electronica' }}
        </h1>
        <p class="mt-2 text-texto-secundario">
          {{ isSunatView
            ? 'Panel exclusivo de estados, ticket y envio SUNAT.'
            : 'Gestion de boletas y facturas con estado de envio a SUNAT.' }}
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button
          v-if="!isSunatView"
          class="inline-flex items-center rounded-xl bg-neutro-800 px-4 py-3 text-white transition hover:bg-neutro-900"
          @click="generateDocuments"
        >
          <FilePlus2 class="mr-2 h-4 w-4" />
          Generar desde pedidos
        </button>
        <button
          class="inline-flex items-center rounded-xl bg-botica-700 px-4 py-3 text-white shadow-lg shadow-botica-700/20 transition hover:bg-botica-800"
          @click="loadDocuments"
        >
          <RefreshCw class="mr-2 h-4 w-4" />
          Actualizar documentos
        </button>
      </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
      <div class="rounded-2xl bg-botica-700 p-5 text-white">
        <p class="text-sm text-botica-100">
          Total documentos
        </p>
        <p
          class="mt-2 text-3xl font-bold"
          data-test="facturacion-kpi-total"
        >
          {{ totalCount }}
        </p>
      </div>
      <div class="rounded-2xl bg-exito-700 p-5 text-white">
        <p class="text-sm text-botica-100">
          Aceptadas SUNAT
        </p>
        <p
          class="mt-2 text-3xl font-bold"
          data-test="facturacion-kpi-aceptadas"
        >
          {{ acceptedCount }}
        </p>
      </div>
      <div class="rounded-2xl bg-alerta-700 p-5 text-white">
        <p class="text-sm text-alerta-50">
          Pendientes
        </p>
        <p
          class="mt-2 text-3xl font-bold"
          data-test="facturacion-kpi-pendientes"
        >
          {{ pendingCount }}
        </p>
      </div>
      <div class="rounded-2xl bg-peligro-600 p-5 text-white">
        <p class="text-sm text-peligro-50">
          Rechazadas
        </p>
        <p
          class="mt-2 text-3xl font-bold"
          data-test="facturacion-kpi-rechazadas"
        >
          {{ rejectedCount }}
        </p>
      </div>
    </div>

    <div class="rounded-2xl bg-superficie-elevada p-4 shadow ring-1 ring-borde-sutil/80 sm:p-6">
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-6">
        <div class="sm:col-span-2">
          <label
            for="facturacion-busqueda"
            class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-texto-terciario"
          >
            Buscar
          </label>
          <input
            id="facturacion-busqueda"
            v-model="search"
            type="search"
            data-test="facturacion-busqueda"
            placeholder="Buscar por numero, cliente o pedido..."
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>
        <div>
          <label
            for="facturacion-tipo"
            class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-texto-terciario"
          >
            Tipo
          </label>
          <select
            id="facturacion-tipo"
            v-model="docTypeFilter"
            data-test="facturacion-tipo"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          >
            <option value="all">
              Todos los tipos
            </option>
            <option value="boleta">
              Boletas
            </option>
            <option value="factura">
              Facturas
            </option>
          </select>
        </div>
        <div>
          <label
            for="facturacion-estado"
            class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-texto-terciario"
          >
            Estado SUNAT
          </label>
          <select
            id="facturacion-estado"
            v-model="statusFilter"
            data-test="facturacion-estado"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          >
            <option value="all">
              Todos los estados
            </option>
            <option value="pendiente">
              Pendiente
            </option>
            <option value="aceptada">
              Aceptada
            </option>
            <option value="rechazada">
              Rechazada
            </option>
          </select>
        </div>
        <div>
          <label
            for="facturacion-desde"
            class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-texto-terciario"
          >
            Desde
          </label>
          <input
            id="facturacion-desde"
            v-model="dateFrom"
            type="date"
            data-test="facturacion-desde"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>
        <div>
          <label
            for="facturacion-hasta"
            class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-texto-terciario"
          >
            Hasta
          </label>
          <input
            id="facturacion-hasta"
            v-model="dateTo"
            type="date"
            data-test="facturacion-hasta"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>
      </div>

      <div
        v-if="hasActiveFilters"
        class="mt-3 flex justify-end"
      >
        <button
          type="button"
          data-test="facturacion-limpiar-filtros"
          class="rounded-xl border border-borde-sutil px-3 py-1.5 text-sm font-medium text-texto-secundario transition hover:bg-superficie-interactiva"
          @click="resetFilters"
        >
          Limpiar filtros
        </button>
      </div>
    </div>

    <div class="overflow-hidden rounded-2xl bg-superficie-elevada shadow-lg ring-1 ring-borde-sutil/80">
      <div
        v-if="loading"
        class="py-16 text-center text-texto-secundario"
      >
        Cargando documentos...
      </div>

      <div
        v-else-if="docs.length === 0"
        class="py-16 text-center text-texto-terciario"
      >
        No hay documentos para los filtros seleccionados.
        <button
          v-if="hasActiveFilters"
          type="button"
          class="ml-1 font-medium text-botica-700 underline"
          @click="resetFilters"
        >
          Limpiar filtros
        </button>
      </div>

      <div
        v-else
        class="overflow-x-auto"
      >
        <table class="min-w-full divide-y divide-borde-sutil">
          <thead class="bg-superficie-hundida">
            <tr>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Documento
              </th>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Pedido
              </th>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Cliente
              </th>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Monto
              </th>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                SUNAT
              </th>
              <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Acciones
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-borde-sutil">
            <tr
              v-for="doc in docs"
              :key="doc.id"
              data-test="fila-comprobante"
              class="hover:bg-superficie-hundida"
            >
              <td class="px-6 py-4">
                <p class="font-semibold text-texto-primario">
                  {{ doc.number }}
                </p>
                <p class="text-xs text-texto-terciario uppercase">
                  {{ doc.type }}<span v-if="doc.issuedAt"> · {{ formatIssuedAt(doc.issuedAt) }}</span>
                </p>
                <p
                  v-if="doc.sunatTicket"
                  class="text-xs text-texto-terciario"
                >
                  Ticket: {{ doc.sunatTicket }}
                </p>
              </td>
              <td class="px-6 py-4 text-sm text-texto-secundario">
                #{{ doc.orderId }}
              </td>
              <td class="px-6 py-4">
                <p class="text-sm font-medium text-texto-primario">
                  {{ doc.customerName }}
                </p>
                <p class="text-xs text-texto-terciario">
                  {{ doc.customerDoc }}
                </p>
              </td>
              <td class="px-6 py-4 text-sm font-semibold text-texto-primario">
                S/ {{ doc.total.toFixed(2) }}
                <p
                  class="text-xs font-medium"
                  :class="doc.commissionStatus === 'liquidada' ? 'text-exito-700' : 'text-alerta-700'"
                >
                  Comision: S/ {{ (doc.commissionAmount || 0).toFixed(2) }} · {{ doc.commissionStatus || 'sin_comision' }}
                </p>
              </td>
              <td class="px-6 py-4">
                <span
                  class="inline-flex rounded-full px-3 py-1 text-xs font-semibold uppercase tracking-wide"
                  :class="statusClass(doc.sunatStatus)"
                >
                  {{ doc.sunatStatus }}
                </span>
              </td>
              <td class="px-6 py-4 text-right">
                <div class="inline-flex items-center gap-2">
                  <button
                    class="rounded-lg p-2 text-botica-700 transition hover:bg-botica-50 disabled:cursor-not-allowed disabled:opacity-40"
                    :disabled="!canSend(doc)"
                    :aria-busy="isSending(doc.id)"
                    :title="isSending(doc.id) ? 'Enviando a SUNAT…' : (isFinal(doc.sunatStatus) ? 'Ya aceptado por SUNAT' : 'Enviar a SUNAT')"
                    @click="sendToSunat(doc.id)"
                  >
                    <Loader2
                      v-if="isSending(doc.id)"
                      class="h-4 w-4 animate-spin"
                    />
                    <Send
                      v-else
                      class="h-4 w-4"
                    />
                  </button>
                  <button
                    class="rounded-lg p-2 text-texto-marca transition hover:bg-botica-50"
                    @click="downloadXml(doc.id)"
                  >
                    <FileDown class="h-4 w-4" />
                  </button>
                  <button
                    class="rounded-lg p-2 text-texto-secundario transition hover:bg-superficie-interactiva"
                    title="Descargar PDF"
                    @click="downloadPdf(doc.id)"
                  >
                    <FileText class="h-4 w-4" />
                  </button>
                  <button
                    class="rounded-lg p-2 text-texto-secundario transition hover:bg-superficie-interactiva"
                    title="Ver código QR SUNAT"
                    aria-label="Ver código QR SUNAT"
                    data-test="ver-qr"
                    @click="qrComprobanteId = doc.id"
                  >
                    <QrCode class="h-4 w-4" />
                  </button>
                  <button
                    v-if="!isSunatView"
                    class="rounded-lg p-2 text-botica-700 transition hover:bg-botica-50"
                    title="Registrar comision"
                    @click="registerCommission(doc)"
                  >
                    <BadgeDollarSign class="h-4 w-4" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Paginación -->
      <div class="flex flex-col items-center justify-between gap-3 border-t border-borde-sutil px-4 py-3 text-sm sm:flex-row">
        <div class="flex items-center gap-2 text-texto-secundario">
          <span data-test="facturacion-total">{{ totalDocs }} documento(s)</span>
          <label
            for="facturacion-por-pagina"
            class="sr-only"
          >Por página</label>
          <select
            id="facturacion-por-pagina"
            v-model.number="perPage"
            data-test="facturacion-por-pagina"
            class="h-8 rounded-lg border border-borde-base bg-superficie-hundida px-2 text-sm"
          >
            <option
              v-for="n in PER_PAGE_OPTIONS"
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
            data-test="facturacion-pagina-anterior"
            class="rounded-lg border border-borde-base px-3 py-1.5 disabled:opacity-40"
            :disabled="currentPage <= 1 || loading"
            @click="currentPage--"
          >
            Anterior
          </button>
          <span data-test="facturacion-pagina-actual">Página {{ currentPage }} de {{ lastPage }}</span>
          <button
            type="button"
            data-test="facturacion-pagina-siguiente"
            class="rounded-lg border border-borde-base px-3 py-1.5 disabled:opacity-40"
            :disabled="currentPage >= lastPage || loading"
            @click="currentPage++"
          >
            Siguiente
          </button>
        </div>
      </div>
    </div>

    <div
      v-if="!isSunatView"
      class="rounded-2xl bg-superficie-elevada p-6 shadow ring-1 ring-borde-sutil/80"
    >
      <div class="mb-4 flex items-center justify-between">
        <h2 class="text-lg font-bold text-texto-primario">
          Comisiones registradas
        </h2>
        <button
          class="inline-flex items-center rounded-lg bg-superficie-interactiva px-3 py-2 text-sm font-medium text-texto-secundario hover:bg-superficie-interactiva-activa"
          @click="loadCommissions"
        >
          <RefreshCw class="mr-2 h-4 w-4" /> Recargar
        </button>
      </div>

      <div
        v-if="commissions.length === 0"
        class="text-sm text-texto-terciario"
      >
        Sin comisiones por ahora.
      </div>

      <div
        v-else
        class="space-y-2"
      >
        <div
          v-for="commission in commissions"
          :key="commission.id"
          class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-borde-sutil px-4 py-3"
        >
          <div>
            <p class="text-sm font-semibold text-texto-primario">
              {{ commission.agente_nombre }} · {{ commission.tipo_agente }}
            </p>
            <p class="text-xs text-texto-terciario">
              Documento {{ commission.comprobante_number }} · {{ commission.porcentaje.toFixed(2) }}%
            </p>
          </div>
          <div class="flex items-center gap-3">
            <p class="text-sm font-semibold text-texto-primario">
              S/ {{ commission.monto.toFixed(2) }}
            </p>
            <button
              class="rounded-lg px-3 py-1 text-xs font-semibold"
              :class="commission.estado === 'liquidada' ? 'bg-exito-50 text-exito-700' : 'bg-alerta-50 text-alerta-700 hover:bg-alerta-50'"
              :disabled="commission.estado === 'liquidada'"
              @click="liquidateCommission(commission.id)"
            >
              {{ commission.estado === 'liquidada' ? 'Liquidada' : 'Liquidar' }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <div class="rounded-2xl border border-botica-200 bg-botica-50 p-4 text-sm text-botica-900">
      {{ isSunatView
        ? 'Vista SUNAT: enfoca estados, envio y XML de comprobantes electronicos.'
        : 'Fase 3 activa: facturacion conectada a API real del backend para generar comprobantes desde pedidos, enviar a SUNAT (simulado con trazabilidad) y descargar XML.' }}
    </div>
    <QrComprobante
      :comprobante-id="qrComprobanteId"
      @close="qrComprobanteId = null"
    />

    <RegistroVentasContable v-if="!isSunatView" />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { BadgeDollarSign, FileDown, FilePlus2, FileText, Loader2, QrCode, RefreshCw, Send } from 'lucide-vue-next'
import QrComprobante from '../components/QrComprobante.vue'
import RegistroVentasContable from '../components/RegistroVentasContable.vue'
import axios from 'axios'
import api from '@/services/api'
import { useAdminToast } from '../composables/useAdminToast'

interface BillingDoc {
  id: number
  orderId: number
  number: string
  type: 'boleta' | 'factura'
  customerName: string
  customerDoc: string
  total: number
  sunatStatus: 'pendiente' | 'aceptada' | 'observada' | 'rechazada'
  sunatCode?: string | null
  sunatTicket?: string | null
  sunatMessage?: string | null
  commissionAmount?: number
  commissionStatus?: 'sin_comision' | 'pendiente' | 'liquidada'
  issuedAt?: string | null
  sentAt?: string | null
}

interface BillingResumen {
  total: number
  aceptadas: number
  pendientes: number
  rechazadas: number
  observadas?: number
  en_proceso?: number
}

interface CommissionItem {
  id: number
  tipo_agente: 'medico' | 'vendedor' | 'referido'
  agente_nombre: string
  porcentaje: number
  monto: number
  estado: 'pendiente' | 'liquidada'
  comprobante_number: string
}

interface ApiCommissionRow {
  id: number
  tipo_agente: 'medico' | 'vendedor' | 'referido'
  agente_nombre: string
  porcentaje: number | string
  monto: number | string
  estado: 'pendiente' | 'liquidada'
  comprobante?: {
    serie?: string
    numero?: number | string
  }
}

const { notifySuccess, notifyError } = useAdminToast()
const route = useRoute()

const PER_PAGE_OPTIONS = [10, 25, 50] as const

const docs = ref<BillingDoc[]>([])
/* Comprobante cuyo QR se muestra; null = modal cerrado. */
const qrComprobanteId = ref<number | null>(null)
const loading = ref(false)
const search = ref('')
const docTypeFilter = ref<'all' | 'boleta' | 'factura'>('all')
const statusFilter = ref<'all' | 'pendiente' | 'aceptada' | 'rechazada'>('all')
const dateFrom = ref('')
const dateTo = ref('')
const currentPage = ref(1)
const perPage = ref<number>(10)
const totalDocs = ref(0)
const lastPage = ref(1)
const resumen = ref<BillingResumen | null>(null)
const commissions = ref<CommissionItem[]>([])
let docsRequestSeq = 0
let searchDebounce: ReturnType<typeof setTimeout> | undefined

const isSunatView = computed(() => route.path.endsWith('/billing/sunat'))

const hasActiveFilters = computed(() =>
  search.value.trim() !== '' ||
  docTypeFilter.value !== 'all' ||
  statusFilter.value !== 'all' ||
  dateFrom.value !== '' ||
  dateTo.value !== ''
)

const totalCount = computed(() => resumen.value ? resumen.value.total : totalDocs.value)
const acceptedCount = computed(() => resumen.value ? resumen.value.aceptadas : docs.value.filter(item => item.sunatStatus === 'aceptada').length)
const pendingCount = computed(() => resumen.value ? resumen.value.pendientes : docs.value.filter(item => item.sunatStatus === 'pendiente').length)
const rejectedCount = computed(() => resumen.value ? resumen.value.rechazadas : docs.value.filter(item => item.sunatStatus === 'rechazada').length)

const formatIssuedAt = (value: string) => {
  const datePart = value.slice(0, 10)
  const parts = datePart.split('-')
  if (parts.length === 3) {
    return `${parts[2]}/${parts[1]}/${parts[0]}`
  }
  return value
}

/* Envíos en vuelo, por comprobante. El botón se deshabilita en cuanto se
   pulsa, antes de que salga la petición: la B001-12 llegó tres veces a SUNAT
   por un doble clic. El backend también lo impide (responde 409), pero el
   botón no debe ni intentarlo. */
const sendingIds = ref<Set<number>>(new Set())

const isSending = (docId: number) => sendingIds.value.has(docId)

/* Observada es aceptada con reparos: SUNAT ya la tiene y reenviarla duplica. */
const isFinal = (status: BillingDoc['sunatStatus']) => status === 'aceptada' || status === 'observada'

const canSend = (doc: BillingDoc) => !isFinal(doc.sunatStatus) && !isSending(doc.id)

const statusClass = (status: BillingDoc['sunatStatus']) => {
  if (status === 'aceptada') return 'bg-exito-50 text-exito-700'
  if (status === 'observada') return 'bg-exito-50 text-exito-700'
  if (status === 'rechazada') return 'bg-peligro-50 text-peligro-700'
  return 'bg-alerta-50 text-alerta-700'
}

const loadDocuments = async () => {
  const seq = ++docsRequestSeq
  loading.value = true
  try {
    const response = await api.get('/facturacion/documentos', {
      params: {
        page: currentPage.value,
        per_page: perPage.value,
        tipo_comprobante: docTypeFilter.value,
        estado_sunat: statusFilter.value,
        q: search.value.trim() || undefined,
        desde: dateFrom.value || undefined,
        hasta: dateTo.value || undefined,
      }
    })
    if (seq !== docsRequestSeq) return

    const payload = response.data
    const rows = Array.isArray(payload) ? payload : (Array.isArray(payload?.data) ? payload.data : [])
    docs.value = rows
    totalDocs.value = Number(payload?.total ?? rows.length)
    lastPage.value = Math.max(1, Number(payload?.last_page ?? 1))

    if (payload && typeof payload === 'object' && payload.resumen) {
      resumen.value = {
        total: Number(payload.resumen.total ?? totalDocs.value),
        aceptadas: Number(payload.resumen.aceptadas ?? 0),
        pendientes: Number(payload.resumen.pendientes ?? 0),
        rechazadas: Number(payload.resumen.rechazadas ?? 0),
        observadas: Number(payload.resumen.observadas ?? 0),
        en_proceso: Number(payload.resumen.en_proceso ?? 0),
      }
    } else {
      resumen.value = null
    }
  } catch (error) {
    if (seq !== docsRequestSeq) return
    console.error('Error loading billing docs:', error)
    notifyError('Facturacion', 'No se pudieron cargar boletas/facturas.')
  } finally {
    if (seq === docsRequestSeq) {
      loading.value = false
    }
  }
}

const resetFilters = () => {
  clearTimeout(searchDebounce)
  search.value = ''
  docTypeFilter.value = 'all'
  statusFilter.value = 'all'
  dateFrom.value = ''
  dateTo.value = ''
  if (currentPage.value !== 1) {
    currentPage.value = 1
  } else {
    void loadDocuments()
  }
}

const generateDocuments = async () => {
  try {
    const response = await api.post('/facturacion/generar-desde-pedidos', { limit: 300 })
    notifySuccess('Facturacion', `${response.data.created || 0} comprobantes generados desde pedidos.`)
    await loadDocuments()
    await loadCommissions()
  } catch (error) {
    console.error('Error generating billing docs:', error)
    notifyError('Facturacion', 'No se pudieron generar comprobantes desde pedidos.')
  }
}

const replaceDoc = (updated: BillingDoc) => {
  const index = docs.value.findIndex(item => item.id === updated.id)
  if (index >= 0) {
    docs.value[index] = updated
  }
}

const sendToSunat = async (docId: number) => {
  const doc = docs.value.find(item => item.id === docId)
  if (!doc || !canSend(doc)) return

  // Set nuevo para que Vue detecte el cambio.
  sendingIds.value = new Set(sendingIds.value).add(docId)

  try {
    const response = await api.post(`/facturacion/documentos/${docId}/enviar-sunat`)
    const updated = response.data.documento as BillingDoc
    replaceDoc(updated)

    if (isFinal(updated.sunatStatus)) {
      notifySuccess('SUNAT', `Documento ${updated.number} ${updated.sunatStatus}.`)
    } else if (updated.sunatStatus === 'pendiente') {
      notifyError('SUNAT', `SUNAT no respondió para ${updated.number}; queda pendiente de reintento.`)
    } else {
      notifyError('SUNAT', `Documento ${updated.number} rechazado.`)
    }
    await loadCommissions()
  } catch (error) {
    // 409: otro envío del mismo comprobante sigue en curso (otra pestaña u otra caja).
    if (axios.isAxiosError(error) && error.response?.status === 409) {
      const updated = error.response.data?.documento as BillingDoc | undefined
      if (updated) replaceDoc(updated)
      notifyError('SUNAT', error.response.data?.message ?? 'El comprobante ya se está enviando a SUNAT.')
      return
    }
    console.error('Error sending to SUNAT:', error)
    notifyError('SUNAT', 'No se pudo enviar el documento a SUNAT.')
  } finally {
    const next = new Set(sendingIds.value)
    next.delete(docId)
    sendingIds.value = next
  }
}

const downloadXml = async (docId: number) => {
  const doc = docs.value.find(item => item.id === docId)
  if (!doc) return

  try {
    const response = await api.get(`/facturacion/documentos/${docId}/xml`, { responseType: 'blob' })
    const blob = new Blob([response.data], { type: 'application/xml' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `${doc.number}.xml`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
    notifySuccess('Descarga', `XML descargado para ${doc.number}.`)
  } catch (error) {
    console.error('Error downloading XML:', error)
    notifyError('Descarga', `No se pudo descargar el XML de ${doc.number}.`)
  }
}

const downloadPdf = async (docId: number) => {
  const doc = docs.value.find(item => item.id === docId)
  if (!doc) return

  try {
    const response = await api.get(`/facturacion/documentos/${docId}/pdf`, { responseType: 'blob' })
    const blob = new Blob([response.data], { type: 'application/pdf' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `${doc.number}.pdf`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
    notifySuccess('Descarga', `PDF descargado para ${doc.number}.`)
  } catch (error) {
    console.error('Error downloading PDF:', error)
    notifyError('Descarga', `No se pudo descargar el PDF de ${doc.number}.`)
  }
}

const loadCommissions = async () => {
  try {
    const response = await api.get('/facturacion/comisiones', { params: { per_page: 50 } })
    const rows = (response.data.data || []) as ApiCommissionRow[]
    commissions.value = rows.map((item) => ({
      id: item.id,
      tipo_agente: item.tipo_agente,
      agente_nombre: item.agente_nombre,
      porcentaje: Number(item.porcentaje || 0),
      monto: Number(item.monto || 0),
      estado: item.estado,
      comprobante_number: `${item.comprobante?.serie || ''}-${String(item.comprobante?.numero || '').padStart(8, '0')}`
    }))
  } catch (error) {
    console.error('Error loading commissions:', error)
  }
}

const registerCommission = async (doc: BillingDoc) => {
  const nombre = window.prompt('Nombre del agente de comision (medico/vendedor/referido):')
  if (!nombre) return

  const tipo = (window.prompt('Tipo de agente: medico, vendedor o referido', 'medico') || 'medico').trim()
  if (!['medico', 'vendedor', 'referido'].includes(tipo)) {
    notifyError('Comision', 'Tipo de agente invalido.')
    return
  }

  const porcentajeRaw = window.prompt('Porcentaje de comision (ej. 5):', '5')
  const porcentaje = Number(porcentajeRaw)
  if (!Number.isFinite(porcentaje) || porcentaje <= 0) {
    notifyError('Comision', 'Porcentaje invalido.')
    return
  }

  try {
    await api.post(`/facturacion/documentos/${doc.id}/comision`, {
      tipo_agente: tipo,
      agente_nombre: nombre,
      porcentaje
    })
    notifySuccess('Comision', `Comision registrada para ${doc.number}.`)
    await loadDocuments()
    await loadCommissions()
  } catch (error) {
    console.error('Error creating commission:', error)
    notifyError('Comision', 'No se pudo registrar la comision.')
  }
}

const liquidateCommission = async (id: number) => {
  try {
    await api.post(`/facturacion/comisiones/${id}/liquidar`)
    notifySuccess('Comision', 'Comision liquidada correctamente.')
    await loadCommissions()
    await loadDocuments()
  } catch (error) {
    console.error('Error liquidating commission:', error)
    notifyError('Comision', 'No se pudo liquidar la comision.')
  }
}

watch([docTypeFilter, statusFilter, dateFrom, dateTo, perPage], () => {
  if (currentPage.value !== 1) {
    currentPage.value = 1
  } else {
    void loadDocuments()
  }
})

watch(currentPage, () => {
  void loadDocuments()
})

watch(search, () => {
  clearTimeout(searchDebounce)
  searchDebounce = setTimeout(() => {
    if (currentPage.value !== 1) {
      currentPage.value = 1
    } else {
      void loadDocuments()
    }
  }, 250)
})

onBeforeUnmount(() => {
  clearTimeout(searchDebounce)
})

onMounted(async () => {
  await loadDocuments()
  await loadCommissions()
})
</script>
