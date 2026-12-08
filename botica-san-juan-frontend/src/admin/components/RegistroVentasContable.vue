<script setup lang="ts">
/**
 * Registro de ventas para el contador.
 *
 * Se elige un mes (o un rango), se revisa el resumen y los avisos, y se
 * descarga en Excel, en CSV o como paquete ZIP con el Excel, los XML firmados
 * y las constancias CDR del periodo. Se usa en Reportes y en Facturación.
 */
import { computed, ref } from 'vue'
import { FileArchive, FileSpreadsheet, FileText, RefreshCw, TriangleAlert } from 'lucide-vue-next'
import BoticaButton from './ui/BoticaButton.vue'
import { useAdminToast } from '../composables/useAdminToast'
import {
  consultarRegistro,
  descargarRegistro,
  type FormatoRegistro,
  type PeriodoRegistro,
  type RespuestaRegistro,
} from '../services/registroVentas'

const { notifySuccess, notifyError } = useAdminToast()

const mesActualLima = (fecha = new Date()): string => {
  const partes = new Intl.DateTimeFormat('en-US', {
    timeZone: 'America/Lima',
    year: 'numeric',
    month: '2-digit',
  }).formatToParts(fecha)
  const anio = partes.find((p) => p.type === 'year')?.value ?? String(fecha.getFullYear())
  const numeroMes = partes.find((p) => p.type === 'month')?.value ?? String(fecha.getMonth() + 1).padStart(2, '0')
  return `${anio}-${numeroMes}`
}

const modo = ref<'mes' | 'rango'>('mes')
const mes = ref(mesActualLima())
const desde = ref('')
const hasta = ref('')
const incluirNotasVenta = ref(false)

const registro = ref<RespuestaRegistro | null>(null)
const consultando = ref(false)
const descargando = ref<FormatoRegistro | null>(null)

const periodo = computed<PeriodoRegistro>(() =>
  modo.value === 'mes'
    ? { mes: mes.value, incluir_notas_venta: incluirNotasVenta.value }
    : { desde: desde.value, hasta: hasta.value || undefined, incluir_notas_venta: incluirNotasVenta.value },
)
const periodoValido = computed(() => (modo.value === 'mes' ? /^\d{4}-\d{2}$/.test(mes.value) : desde.value !== ''))

const soles = (n: number) => `S/ ${n.toFixed(2)}`

const revisar = async () => {
  if (!periodoValido.value) return
  consultando.value = true
  try {
    registro.value = await consultarRegistro(periodo.value)
  } catch (e) {
    console.error('Error consultando el registro de ventas:', e)
    notifyError('Registro de ventas', 'No se pudo consultar el registro del periodo.')
  } finally {
    consultando.value = false
  }
}

const ETIQUETAS: Record<FormatoRegistro, string> = { xlsx: 'Excel', csv: 'CSV', paquete: 'Paquete contable' }

const descargar = async (formato: FormatoRegistro) => {
  if (!periodoValido.value) return
  descargando.value = formato
  try {
    const nombre = await descargarRegistro(formato, periodo.value)
    notifySuccess(`${ETIQUETAS[formato]} descargado`, nombre)
  } catch (e) {
    console.error(`Error descargando ${formato}:`, e)
    notifyError('Descarga', `No se pudo descargar el ${ETIQUETAS[formato].toLowerCase()}.`)
  } finally {
    descargando.value = null
  }
}
</script>

<template>
  <section
    class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80"
    data-test="registro-ventas"
  >
    <div class="flex flex-col gap-1">
      <h2 class="text-xl font-bold text-texto-primario">
        Registro de ventas para el contador
      </h2>
      <p class="text-sm text-texto-terciario">
        Comprobantes emitidos con tipo, serie, número, documento del cliente, base gravada, exonerado, inafecto, IGV, total y estado SUNAT.
      </p>
    </div>

    <div class="mt-5 grid gap-4 md:grid-cols-4">
      <div>
        <label
          class="mb-2 block text-sm font-medium text-texto-secundario"
          for="registro-modo"
        >Periodo</label>
        <select
          id="registro-modo"
          v-model="modo"
          class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
        >
          <option value="mes">
            Mes
          </option>
          <option value="rango">
            Rango de fechas
          </option>
        </select>
      </div>
      <div v-if="modo === 'mes'">
        <label
          class="mb-2 block text-sm font-medium text-texto-secundario"
          for="registro-mes"
        >Mes</label>
        <input
          id="registro-mes"
          v-model="mes"
          type="month"
          data-test="registro-mes"
          class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
        />
      </div>
      <template v-else>
        <div>
          <label
            class="mb-2 block text-sm font-medium text-texto-secundario"
            for="registro-desde"
          >Desde</label>
          <input
            id="registro-desde"
            v-model="desde"
            type="date"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>
        <div>
          <label
            class="mb-2 block text-sm font-medium text-texto-secundario"
            for="registro-hasta"
          >Hasta</label>
          <input
            id="registro-hasta"
            v-model="hasta"
            type="date"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>
      </template>
      <label class="flex items-center gap-2 self-end pb-3 text-sm text-texto-secundario">
        <input
          v-model="incluirNotasVenta"
          type="checkbox"
          class="h-4 w-4 rounded border-borde-sutil"
        />
        Incluir notas de venta
      </label>
    </div>

    <div class="mt-5 flex flex-wrap gap-3">
      <BoticaButton
        :icono="RefreshCw"
        :cargando="consultando"
        :disabled="!periodoValido"
        data-test="registro-revisar"
        @click="revisar"
      >
        Revisar
      </BoticaButton>
      <BoticaButton
        :icono="FileSpreadsheet"
        :cargando="descargando === 'xlsx'"
        :disabled="!periodoValido || descargando !== null"
        data-test="registro-xlsx"
        @click="descargar('xlsx')"
      >
        Excel (.xlsx)
      </BoticaButton>
      <BoticaButton
        :icono="FileText"
        :cargando="descargando === 'csv'"
        :disabled="!periodoValido || descargando !== null"
        data-test="registro-csv"
        @click="descargar('csv')"
      >
        CSV
      </BoticaButton>
      <BoticaButton
        variante="primario"
        :icono="FileArchive"
        :cargando="descargando === 'paquete'"
        :disabled="!periodoValido || descargando !== null"
        data-test="registro-paquete"
        @click="descargar('paquete')"
      >
        Descargar paquete contable (ZIP)
      </BoticaButton>
    </div>

    <div
      v-if="registro"
      class="mt-6 space-y-4"
      data-test="registro-resumen"
    >
      <div class="grid gap-3 sm:grid-cols-3 xl:grid-cols-6">
        <div class="rounded-xl bg-superficie-hundida px-4 py-3">
          <p class="text-xs text-texto-terciario">
            Comprobantes
          </p>
          <p class="text-lg font-semibold text-texto-primario">
            {{ registro.resumen.comprobantes }}
          </p>
        </div>
        <div
          v-for="[etiqueta, valor] in [
            ['Base gravada', registro.resumen.base_gravada],
            ['Exonerado', registro.resumen.exonerado],
            ['Inafecto', registro.resumen.inafecto],
            ['IGV', registro.resumen.igv],
            ['Total', registro.resumen.total],
          ] as const"
          :key="etiqueta"
          class="rounded-xl bg-superficie-hundida px-4 py-3"
        >
          <p class="text-xs text-texto-terciario">
            {{ etiqueta }}
          </p>
          <p class="text-lg font-semibold text-texto-primario">
            {{ soles(valor) }}
          </p>
        </div>
      </div>

      <ul
        v-if="registro.avisos.length"
        class="space-y-2"
      >
        <li
          v-for="aviso in registro.avisos"
          :key="aviso"
          class="flex items-start gap-2 rounded-xl bg-alerta-50 px-4 py-3 text-sm text-alerta-700"
        >
          <TriangleAlert
            class="mt-0.5 h-4 w-4 shrink-0"
            aria-hidden="true"
          />
          {{ aviso }}
        </li>
      </ul>

      <div
        v-if="registro.data.length"
        class="max-h-96 overflow-auto rounded-xl ring-1 ring-borde-sutil"
      >
        <table class="min-w-full divide-y divide-borde-sutil text-sm">
          <thead class="sticky top-0 bg-superficie-hundida text-left text-xs uppercase tracking-wider text-texto-terciario">
            <tr>
              <th class="px-3 py-2">
                Fecha
              </th>
              <th class="px-3 py-2">
                Tipo
              </th>
              <th class="px-3 py-2">
                Serie-Número
              </th>
              <th class="px-3 py-2">
                Cliente
              </th>
              <th class="px-3 py-2 text-right">
                Gravada
              </th>
              <th class="px-3 py-2 text-right">
                Exon./Inaf.
              </th>
              <th class="px-3 py-2 text-right">
                IGV
              </th>
              <th class="px-3 py-2 text-right">
                Total
              </th>
              <th class="px-3 py-2">
                SUNAT
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-borde-sutil">
            <tr
              v-for="fila in registro.data"
              :key="`${fila.tipo_comprobante}-${fila.serie}-${fila.numero}`"
            >
              <td class="px-3 py-2 whitespace-nowrap">
                {{ fila.fecha_emision }}
              </td>
              <td class="px-3 py-2">
                {{ fila.tipo_comprobante }}
              </td>
              <td class="px-3 py-2 whitespace-nowrap">
                {{ fila.serie }}-{{ fila.numero }}
              </td>
              <td class="px-3 py-2">
                <span class="text-texto-terciario">{{ fila.tipo_documento_cliente }} {{ fila.numero_documento_cliente }}</span>
                · {{ fila.cliente }}
              </td>
              <td class="px-3 py-2 text-right">
                {{ fila.base_gravada.toFixed(2) }}
              </td>
              <td class="px-3 py-2 text-right">
                {{ (fila.exonerado + fila.inafecto).toFixed(2) }}
              </td>
              <td class="px-3 py-2 text-right">
                {{ fila.igv.toFixed(2) }}
              </td>
              <td class="px-3 py-2 text-right font-semibold">
                {{ fila.total.toFixed(2) }}
              </td>
              <td class="px-3 py-2">
                {{ fila.estado_sunat }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p
        v-else
        class="text-sm text-texto-terciario"
      >
        No hay comprobantes en el periodo.
      </p>
    </div>
  </section>
</template>
