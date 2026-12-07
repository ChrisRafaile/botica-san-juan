<template>
  <div class="p-4 sm:p-6 lg:p-8 space-y-6">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
      <div>
        <h1 class="text-3xl font-bold text-texto-primario">
          Reportes y Estadísticas
        </h1>
        <p class="mt-2 text-texto-secundario">
          Analítica de ventas, pedidos y productos desde datos reales.
        </p>
      </div>
      <div class="flex flex-col sm:flex-row gap-3">
        <button
          class="inline-flex items-center justify-center rounded-xl bg-botica-700 px-4 py-3 text-white shadow-lg shadow-botica-700/20 transition hover:bg-botica-800"
          @click="exportCsv"
        >
          <Download class="mr-2 h-5 w-5" /> Exportar CSV
        </button>
        <button
          class="inline-flex items-center justify-center rounded-xl bg-botica-700 px-4 py-3 text-white shadow-lg shadow-botica-700/20 transition hover:bg-botica-800"
          @click="refreshReports"
        >
          <RefreshCw class="mr-2 h-5 w-5" /> Actualizar
        </button>
      </div>
    </div>

    <div class="rounded-2xl bg-superficie-elevada p-4 shadow-lg ring-1 ring-borde-sutil/80 sm:p-6">
      <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl bg-botica-700 p-6 text-white">
          <p class="text-sm text-botica-100">
            Ventas
          </p>
          <p class="mt-2 text-3xl font-bold">
            S/ {{ summary.sales.toFixed(2) }}
          </p>
        </div>
        <div class="rounded-2xl bg-botica-700 p-6 text-white">
          <p class="text-sm text-botica-100">
            Pedidos
          </p>
          <p class="mt-2 text-3xl font-bold">
            {{ summary.orders }}
          </p>
        </div>
        <div class="rounded-2xl bg-botica-700 p-6 text-white">
          <p class="text-sm text-botica-100">
            Productos vendidos
          </p>
          <p class="mt-2 text-3xl font-bold">
            {{ summary.units }}
          </p>
        </div>
        <div class="rounded-2xl bg-alerta-700 p-6 text-white">
          <p class="text-sm text-alerta-50">
            Ticket promedio
          </p>
          <p class="mt-2 text-3xl font-bold">
            S/ {{ summary.average_ticket.toFixed(2) }}
          </p>
        </div>
      </div>
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
      <div class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
        <div class="flex items-center justify-between">
          <div>
            <h2 class="text-xl font-bold text-texto-primario">
              Filtros
            </h2>
            <p class="text-sm text-texto-terciario">
              Ajusta el rango y recalcula los datos.
            </p>
          </div>
          <button
            class="rounded-xl border border-borde-sutil px-4 py-2 text-sm font-semibold text-texto-secundario transition hover:bg-superficie-hundida"
            @click="clearFilters"
          >
            Limpiar
          </button>
        </div>

        <div class="mt-6 grid gap-4 md:grid-cols-3">
          <div>
            <label class="mb-2 block text-sm font-medium text-texto-secundario">Período</label>
            <select
              v-model="period"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            >
              <option value="month">
                Este mes
              </option>
              <option value="quarter">
                Trimestre
              </option>
              <option value="year">
                Año
              </option>
            </select>
          </div>
          <div>
            <label class="mb-2 block text-sm font-medium text-texto-secundario">Desde</label>
            <input
              v-model="fromDate"
              type="date"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>
          <div>
            <label class="mb-2 block text-sm font-medium text-texto-secundario">Hasta</label>
            <input
              v-model="toDate"
              type="date"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>
        </div>
      </div>

      <div class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
        <h2 class="text-xl font-bold text-texto-primario">
          Top productos
        </h2>
        <div
          v-if="topProducts.length === 0"
          class="py-10 text-center text-texto-terciario"
        >
          No hay información suficiente.
        </div>
        <div
          v-else
          class="mt-6 space-y-3"
        >
          <div
            v-for="item in topProducts"
            :key="item.nombre"
            class="flex items-center justify-between rounded-2xl bg-superficie-hundida px-4 py-3"
          >
            <div>
              <p class="font-semibold text-texto-primario">
                {{ item.nombre }}
              </p>
              <p class="text-sm text-texto-terciario">
                {{ item.cantidad }} unidades
              </p>
            </div>
            <span class="font-semibold text-exito-600">S/ {{ item.total.toFixed(2) }}</span>
          </div>
        </div>
      </div>
    </div>

    <RegistroVentasContable />

    <div class="overflow-hidden rounded-2xl bg-superficie-elevada shadow-lg ring-1 ring-borde-sutil/80">
      <div
        v-if="loading"
        class="flex items-center justify-center py-16 text-texto-secundario"
      >
        <div class="h-9 w-9 animate-spin rounded-full border-4 border-borde-sutil border-t-blue-600" />
        <span class="ml-3">Cargando reportes...</span>
      </div>
      <div
        v-else
        class="overflow-x-auto"
      >
        <table class="min-w-full divide-y divide-borde-sutil">
          <thead class="bg-superficie-hundida">
            <tr>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Fecha
              </th>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Pedidos
              </th>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Productos
              </th>
              <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-texto-terciario">
                Ingresos
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-borde-sutil bg-superficie-elevada">
            <tr
              v-for="row in reportRows"
              :key="row.fecha"
              class="hover:bg-superficie-hundida"
            >
              <td class="px-6 py-4 text-sm font-medium text-texto-primario">
                {{ formatDate(row.fecha) }}
              </td>
              <td class="px-6 py-4 text-sm text-texto-secundario">
                {{ row.pedidos }}
              </td>
              <td class="px-6 py-4 text-sm text-texto-secundario">
                {{ row.productos }}
              </td>
              <td class="px-6 py-4 text-sm font-semibold text-exito-600">
                S/ {{ row.ingresos.toFixed(2) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
/**
 * Reporte de ventas. El de inventario vive en AdminReportsInventoryView: antes
 * compartían este componente y la mitad del código se ocultaba con v-if según
 * la ruta, lo que hacía que cada cambio en uno arriesgara al otro.
 */
import { onMounted, ref, watch } from 'vue'
import api from '@/services/api'
import { useAdminToast } from '../composables/useAdminToast'
import RegistroVentasContable from '../components/RegistroVentasContable.vue'
import { Download, RefreshCw } from 'lucide-vue-next'

interface ReportRow {
  fecha: string
  pedidos: number
  productos: number
  ingresos: number
}

interface TopProduct {
  nombre: string
  cantidad: number
  total: number
}

interface SummaryData {
  sales: number
  orders: number
  units: number
  average_ticket: number
  customers: number
}

interface StatusBreakdown {
  estado: string
  pedidos: number
  total: number
}

interface ReportsResponse {
  filters: {
    period: string
    from: string
    to: string
  }
  summary: SummaryData
  daily_rows: ReportRow[]
  top_products: TopProduct[]
  status_breakdown: StatusBreakdown[]
}

const loading = ref(false)
const period = ref<'month' | 'quarter' | 'year'>('month')
const fromDate = ref('')
const toDate = ref('')
const reportRows = ref<ReportRow[]>([])
const topProducts = ref<TopProduct[]>([])
const statusBreakdown = ref<StatusBreakdown[]>([])
const summary = ref<SummaryData>({
  sales: 0,
  orders: 0,
  units: 0,
  average_ticket: 0,
  customers: 0
})
const { notifyError, notifySuccess } = useAdminToast()

const formatDate = (dateValue: string) => new Date(dateValue).toLocaleDateString('es-PE', {
  year: 'numeric',
  month: 'short',
  day: 'numeric'
})

const refreshReports = async () => {
  loading.value = true
  try {
    const response = await api.get<ReportsResponse>('/reportes/ventas', {
      params: {
        period: period.value,
        from: fromDate.value || undefined,
        to: toDate.value || undefined
      }
    })
    summary.value = response.data.summary
    reportRows.value = response.data.daily_rows
    topProducts.value = response.data.top_products
    statusBreakdown.value = response.data.status_breakdown
  } catch (error) {
    console.error('Error loading reports:', error)
    notifyError('Error de carga', 'No se pudieron cargar los reportes.')
  } finally {
    loading.value = false
  }
}

const clearFilters = () => {
  period.value = 'month'
  fromDate.value = ''
  toDate.value = ''
  refreshReports()
}

const exportCsv = () => {
  const rows = [
    'fecha,pedidos,productos,ingresos',
    ...reportRows.value.map(row => `${row.fecha},${row.pedidos},${row.productos},${row.ingresos.toFixed(2)}`)
  ]
  const blob = new Blob([rows.join('\n')], { type: 'text/csv;charset=utf-8;' })
  const link = document.createElement('a')
  link.href = URL.createObjectURL(blob)
  link.download = 'reportes.csv'
  link.click()
  URL.revokeObjectURL(link.href)
  notifySuccess('CSV exportado', 'El archivo de reportes fue descargado.')
}

watch([period, fromDate, toDate], () => refreshReports())
onMounted(refreshReports)
</script>
