<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useAdminToast } from '../composables/useAdminToast'
import {
  ArrowDownCircle,
  ArrowUpCircle,
  Ban,
  Calculator,
  History,
  Lock,
  LockOpen,
  Pencil,
  Printer,
  RefreshCw,
  Wallet,
  X,
} from 'lucide-vue-next'
import DialogoConfirmacion from '@/components/DialogoConfirmacion.vue'
import BoticaBadge from '../components/ui/BoticaBadge.vue'
import BoticaButton from '../components/ui/BoticaButton.vue'
import BoticaEstadoVacio from '../components/ui/BoticaEstadoVacio.vue'
import BoticaStat from '../components/ui/BoticaStat.vue'
import { imprimirCierreTermico, type DatosCierreCaja } from '../utils/ticketCierre'
import { mensajeDeError } from '@/services/impresionNativa'

interface MovimientoCaja {
  id: number
  tipo: 'venta_efectivo' | 'ingreso' | 'egreso'
  monto: number
  motivo: string
  referencia: string | null
  pedido_id: number | null
  created_at: string | null
}

interface SesionCaja {
  id: number
  usuario_id: number
  cajero: string | null
  estado: 'abierta' | 'cerrada' | 'anulada'
  monto_inicial: number
  ventas_efectivo: number
  total_ingresos: number
  total_egresos: number
  monto_esperado: number | null
  monto_contado: number | null
  diferencia: number | null
  observacion_apertura: string | null
  observacion_cierre: string | null
  abierta_en: string | null
  cerrada_en: string | null
  anulada_en?: string | null
  movimientos?: MovimientoCaja[]
}

interface ArqueoCaja {
  monto_inicial: number
  ventas_efectivo: number
  ingresos: number
  egresos: number
  monto_esperado: number
  movimientos_count: number
}

interface HistorialKpis {
  total_sesiones: number
  total_ventas_efectivo: number
  diferencia_acumulada: number
}

const { notifyError, notifySuccess } = useAdminToast()
const authStore = useAuthStore()

/** Corregir el monto inicial o anular una apertura es cosa del administrador. */
const esAdministrador = computed(() => authStore.user?.rol === 'administrador')

const tab = ref<'actual' | 'historial'>('actual')
const cargando = ref(false)
const enviando = ref(false)

const sesion = ref<SesionCaja | null>(null)
const arqueo = ref<ArqueoCaja | null>(null)
const historial = ref<SesionCaja[]>([])
const historialKpis = ref<HistorialKpis>({
  total_sesiones: 0,
  total_ventas_efectivo: 0,
  diferencia_acumulada: 0,
})

// Formulario de apertura
const montoInicial = ref<string>('100.00')
const observacionApertura = ref('')

// Formulario de movimiento manual
const tipoMovimiento = ref<'ingreso' | 'egreso'>('ingreso')
const montoMovimiento = ref<string>('')
const motivoMovimiento = ref('')

// Formulario de cierre
const montoContado = ref<string>('')
const observacionCierre = ref('')

const diferenciaPreview = computed<number | null>(() => {
  if (!arqueo.value || montoContado.value === '') return null
  const contado = Number(montoContado.value)
  if (Number.isNaN(contado)) return null
  return Math.round((contado - arqueo.value.monto_esperado) * 100) / 100
})

function soles(valor: number | null | undefined): string {
  const num = Number(valor ?? 0)
  return `S/ ${num.toFixed(2)}`
}

function formatoFecha(iso: string | null): string {
  if (!iso) return '—'
  return new Date(iso).toLocaleString('es-PE', {
    dateStyle: 'short',
    timeStyle: 'short',
  })
}

async function cargarActual() {
  cargando.value = true
  try {
    const { data } = await api.get<{ sesion: SesionCaja | null; arqueo: ArqueoCaja | null }>('/caja/actual')
    sesion.value = data.sesion
    arqueo.value = data.arqueo
    if (data.arqueo && montoContado.value === '') {
      montoContado.value = data.arqueo.monto_esperado.toFixed(2)
    }
  } catch {
    notifyError('No se pudo cargar el estado de caja.')
  } finally {
    cargando.value = false
  }
}

async function cargarHistorial() {
  cargando.value = true
  try {
    const { data } = await api.get<{ kpis: HistorialKpis; sesiones: SesionCaja[] }>('/caja/historial')
    historialKpis.value = data.kpis
    historial.value = data.sesiones
  } catch {
    notifyError('No se pudo cargar el historial de caja.')
  } finally {
    cargando.value = false
  }
}

async function abrirCaja() {
  const monto = Number(montoInicial.value)
  if (Number.isNaN(monto) || monto < 0) {
    notifyError('Ingresa un monto inicial válido.')
    return
  }
  enviando.value = true
  try {
    const { data } = await api.post<{ sesion: SesionCaja; arqueo: ArqueoCaja }>('/caja/abrir', {
      monto_inicial: monto,
      observacion_apertura: observacionApertura.value.trim() || null,
    })
    sesion.value = data.sesion
    arqueo.value = data.arqueo
    montoContado.value = data.arqueo.monto_esperado.toFixed(2)
    observacionApertura.value = ''
    notifySuccess('Sesión de caja abierta.')
  } catch (err: unknown) {
    const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message
    notifyError(msg ?? 'No se pudo abrir la caja.')
  } finally {
    enviando.value = false
  }
}

async function registrarMovimiento() {
  const monto = Number(montoMovimiento.value)
  if (Number.isNaN(monto) || monto <= 0) {
    notifyError('Ingresa un monto mayor a cero.')
    return
  }
  if (motivoMovimiento.value.trim().length < 3) {
    notifyError('Indica el motivo del movimiento.')
    return
  }

  enviando.value = true
  try {
    await api.post('/caja/movimientos', {
      tipo: tipoMovimiento.value,
      monto,
      motivo: motivoMovimiento.value.trim(),
    })
    montoMovimiento.value = ''
    motivoMovimiento.value = ''
    notifySuccess('Movimiento registrado.')
    await cargarActual()
    if (arqueo.value) {
      montoContado.value = arqueo.value.monto_esperado.toFixed(2)
    }
  } catch (err: unknown) {
    const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message
    notifyError(msg ?? 'No se pudo registrar el movimiento.')
  } finally {
    enviando.value = false
  }
}

async function cerrarCaja() {
  if (!sesion.value) return
  const contado = Number(montoContado.value)
  if (Number.isNaN(contado) || contado < 0) {
    notifyError('Ingresa el monto contado en efectivo.')
    return
  }

  enviando.value = true
  try {
    const cerradaId = sesion.value.id
    await api.post(`/caja/${cerradaId}/cerrar`, {
      monto_contado: contado,
      observacion_cierre: observacionCierre.value.trim() || null,
    })
    sesion.value = null
    arqueo.value = null
    montoContado.value = ''
    observacionCierre.value = ''
    ultimoCierreId.value = cerradaId
    notifySuccess('Sesión de caja cerrada correctamente.')
    await cargarHistorial()
    tab.value = 'historial'
  } catch (err: unknown) {
    const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message
    notifyError(msg ?? 'No se pudo cerrar la caja.')
  } finally {
    enviando.value = false
  }
}

/* ---- Ticket térmico de cierre ---- */
/** Turno recién cerrado: se ofrece imprimir su cierre sin buscarlo en el historial. */
/* El historial también lista las aperturas anuladas: se rotulan como tales
   (no como «Cerrada») y no tienen ticket de cierre que imprimir. */
const ETIQUETA_ESTADO: Record<SesionCaja['estado'], string> = {
  abierta: 'Abierta',
  cerrada: 'Cerrada',
  anulada: 'Anulada',
}

function etiquetaEstado(estado: SesionCaja['estado']): string {
  return ETIQUETA_ESTADO[estado] ?? estado
}

const ultimoCierreId = ref<number | null>(null)
const imprimiendoCierre = ref<number | null>(null)

async function imprimirCierre(sesionId: number) {
  imprimiendoCierre.value = sesionId
  try {
    const { data } = await api.get<DatosCierreCaja>(`/caja/${sesionId}/cierre`)
    const via = await imprimirCierreTermico(data, {
      alUsarRespaldo: (motivo) =>
        notifyError('No se imprimió en la ticketera', `${motivo} Se abrió la vista de impresión para previsualizarlo o guardarlo en PDF.`),
    })
    if (via === 'nativo') notifySuccess('Cierre enviado a la ticketera.')
  } catch (err: unknown) {
    notifyError('No se pudo imprimir el cierre', mensajeDeError(err) || 'Revisa la conexión y vuelve a intentarlo.')
  } finally {
    imprimiendoCierre.value = null
  }
}

/** Mensaje que manda Laravel en la respuesta de error, si lo hay. */
function mensajeDelServidor(err: unknown): string | undefined {
  return (err as { response?: { data?: { message?: string } } })?.response?.data?.message
}

/* ---- Corregir el monto inicial ----
   Quien abrió la caja con S/ 100 y en la gaveta había S/ 150 tenía que cerrar
   con una diferencia falsa o anular el turno. Ahora el administrador lo corrige
   dejando el motivo por escrito (queda en la auditoría del backend). */
const MOTIVO_MIN = 5
const MOTIVO_MAX = 255

const editandoMonto = ref(false)
const nuevoMontoInicial = ref('')
const motivoAjuste = ref('')
const errorAjuste = ref('')
const guardandoAjuste = ref(false)
const campoNuevoMonto = ref<HTMLInputElement | null>(null)
const botonEditarMonto = ref<HTMLButtonElement | null>(null)

const motivoAjusteValido = computed(() => {
  const largo = motivoAjuste.value.trim().length
  return largo >= MOTIVO_MIN && largo <= MOTIVO_MAX
})

async function abrirEdicionMonto() {
  nuevoMontoInicial.value = Number(arqueo.value?.monto_inicial ?? sesion.value?.monto_inicial ?? 0).toFixed(2)
  motivoAjuste.value = ''
  errorAjuste.value = ''
  editandoMonto.value = true
  await nextTick()
  campoNuevoMonto.value?.focus()
  campoNuevoMonto.value?.select()
}

function cerrarEdicionMonto() {
  if (guardandoAjuste.value) return
  editandoMonto.value = false
  nextTick(() => botonEditarMonto.value?.focus())
}

/**
 * Recalcula las tarjetas con la sesión que devuelve el backend. El esperado
 * se toma del servidor si lo trae; si no (turno abierto), se recalcula con la
 * misma fórmula que muestra la tarjeta.
 */
function aplicarSesionActualizada(nueva: SesionCaja) {
  sesion.value = { ...sesion.value, ...nueva, movimientos: nueva.movimientos ?? sesion.value?.movimientos }
  if (!arqueo.value) return
  const inicial = Number(nueva.monto_inicial)
  const ventas = Number(nueva.ventas_efectivo ?? arqueo.value.ventas_efectivo)
  const ingresos = Number(nueva.total_ingresos ?? arqueo.value.ingresos)
  const egresos = Number(nueva.total_egresos ?? arqueo.value.egresos)
  const esperado = nueva.monto_esperado ?? Math.round((inicial + ventas + ingresos - egresos) * 100) / 100
  arqueo.value = {
    ...arqueo.value,
    monto_inicial: inicial,
    ventas_efectivo: ventas,
    ingresos,
    egresos,
    monto_esperado: Number(esperado),
  }
  montoContado.value = arqueo.value.monto_esperado.toFixed(2)
}

async function guardarMontoInicial() {
  if (!sesion.value) return
  const monto = Number(nuevoMontoInicial.value)
  if (nuevoMontoInicial.value === '' || Number.isNaN(monto) || monto < 0) {
    errorAjuste.value = 'Ingresa un monto válido (cero o más).'
    return
  }
  if (!motivoAjusteValido.value) {
    errorAjuste.value = `El motivo es obligatorio: entre ${MOTIVO_MIN} y ${MOTIVO_MAX} caracteres.`
    return
  }

  errorAjuste.value = ''
  guardandoAjuste.value = true
  try {
    const { data } = await api.patch<{ sesion: SesionCaja; arqueo?: ArqueoCaja }>(
      `/caja/${sesion.value.id}/monto-inicial`,
      { monto_inicial: monto, motivo: motivoAjuste.value.trim() },
      /* El error se muestra en el propio diálogo y en un toast del panel; sin
         esto el aviso global lo repetiría. */
      { headers: { 'X-Silenciar-Aviso': '1' } },
    )
    aplicarSesionActualizada(data.sesion)
    if (data.arqueo) {
      arqueo.value = data.arqueo
      montoContado.value = data.arqueo.monto_esperado.toFixed(2)
    }
    guardandoAjuste.value = false
    cerrarEdicionMonto()
    notifySuccess('Monto inicial actualizado.', `Ahora es ${soles(monto)}. El esperado en caja se recalculó.`)
    /* Con la caja abierta el backend devuelve `monto_esperado` en null: las
       tarjetas ya se recalcularon aquí al instante, y se confirma con el
       arqueo oficial de /caja/actual. */
    void cargarActual().then(() => {
      if (arqueo.value) montoContado.value = arqueo.value.monto_esperado.toFixed(2)
    })
  } catch (err: unknown) {
    const msg = mensajeDelServidor(err) ?? 'No se pudo actualizar el monto inicial.'
    errorAjuste.value = msg
    notifyError('No se pudo corregir el monto inicial', msg)
  } finally {
    guardandoAjuste.value = false
  }
}

/* ---- Anular una apertura errónea ----
   Solo si el turno no tiene ni ventas ni movimientos: un turno con actividad
   se cierra con su arqueo, no se borra. El backend lo vuelve a comprobar. */
const puedeAnularApertura = computed(() => {
  if (!esAdministrador.value || !sesion.value || sesion.value.estado !== 'abierta') return false
  const a = arqueo.value
  const sinMovimientos = (sesion.value.movimientos?.length ?? 0) === 0 && (a?.movimientos_count ?? 0) === 0
  const sinVentas = Number(a?.ventas_efectivo ?? sesion.value.ventas_efectivo ?? 0) === 0
  const sinIngresosNiEgresos = Number(a?.ingresos ?? 0) === 0 && Number(a?.egresos ?? 0) === 0
  return sinMovimientos && sinVentas && sinIngresosNiEgresos
})

const confirmandoAnulacion = ref(false)
const anulando = ref(false)

async function anularApertura() {
  if (!sesion.value) return
  confirmandoAnulacion.value = false
  anulando.value = true
  try {
    await api.delete(`/caja/${sesion.value.id}`, { headers: { 'X-Silenciar-Aviso': '1' } })
    sesion.value = null
    arqueo.value = null
    montoContado.value = ''
    observacionCierre.value = ''
    montoInicial.value = '100.00'
    notifySuccess('Apertura anulada.', 'Ya puedes abrir la caja de nuevo con el monto correcto.')
  } catch (err: unknown) {
    notifyError('No se pudo anular la apertura', mensajeDelServidor(err) ?? 'Inténtalo de nuevo.')
  } finally {
    anulando.value = false
  }
}

function cambiarTab(nuevo: 'actual' | 'historial') {
  tab.value = nuevo
  if (nuevo === 'historial') {
    void cargarHistorial()
  } else {
    void cargarActual()
  }
}

onMounted(() => {
  void cargarActual()
})
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight text-texto-primario">
          Control de caja
        </h1>
        <p class="mt-1 text-sm text-texto-secundario">
          Apertura de turno, movimientos de efectivo, arqueo y cierre diario.
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <BoticaButton
          :icono="RefreshCw"
          :cargando="cargando"
          @click="tab === 'actual' ? cargarActual() : cargarHistorial()"
        >
          Actualizar
        </BoticaButton>
      </div>
    </header>

    <div
      class="flex flex-wrap gap-2 border-b border-borde-sutil pb-3"
      role="tablist"
      aria-label="Secciones de caja"
    >
      <button
        type="button"
        role="tab"
        :aria-selected="tab === 'actual'"
        class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors"
        :class="tab === 'actual'
          ? 'bg-botica-700 text-white'
          : 'bg-superficie-elevada text-texto-secundario hover:text-texto-primario'"
        @click="cambiarTab('actual')"
      >
        <Wallet class="size-4" aria-hidden="true" />
        Turno actual
      </button>
      <button
        type="button"
        role="tab"
        :aria-selected="tab === 'historial'"
        class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors"
        :class="tab === 'historial'
          ? 'bg-botica-700 text-white'
          : 'bg-superficie-elevada text-texto-secundario hover:text-texto-primario'"
        @click="cambiarTab('historial')"
      >
        <History class="size-4" aria-hidden="true" />
        Historial
      </button>
    </div>

    <!-- Turno actual -->
    <template v-if="tab === 'actual'">
      <!-- Sin sesión abierta: Apertura -->
      <section
        v-if="!sesion"
        class="mx-auto max-w-lg rounded-xl border border-borde-sutil bg-superficie-elevada p-5 sm:p-6"
        aria-label="Apertura de caja"
      >
        <div class="flex items-center gap-3">
          <div class="flex size-10 items-center justify-center rounded-lg bg-botica-50 text-botica-700 dark:bg-botica-500/15 dark:text-botica-300">
            <LockOpen class="size-5" aria-hidden="true" />
          </div>
          <div>
            <h2 class="text-base font-semibold text-texto-primario">
              Abrir sesión de caja
            </h2>
            <p class="text-xs text-texto-secundario">
              Las ventas en efectivo del POS se vincularán automáticamente a este turno.
            </p>
          </div>
        </div>

        <form class="mt-5 space-y-4" @submit.prevent="abrirCaja">
          <div>
            <label for="monto-inicial" class="block text-xs font-medium text-texto-secundario">
              Monto inicial (S/)
            </label>
            <input
              id="monto-inicial"
              v-model="montoInicial"
              type="number"
              step="0.01"
              min="0"
              required
              class="mt-1.5 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
            />
          </div>

          <div>
            <label for="obs-apertura" class="block text-xs font-medium text-texto-secundario">
              Observación de apertura (opcional)
            </label>
            <input
              id="obs-apertura"
              v-model="observacionApertura"
              type="text"
              maxlength="500"
              placeholder="Ej. Turno mañana — sencillo completo"
              class="mt-1.5 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
            />
          </div>

          <BoticaButton
            type="submit"
            variante="primario"
            :icono="LockOpen"
            :cargando="enviando"
            class="w-full justify-center"
          >
            Abrir caja
          </BoticaButton>
        </form>
      </section>

      <!-- Con sesión abierta -->
      <div v-else class="space-y-6">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
          <div class="relative">
            <BoticaStat
              etiqueta="Monto inicial"
              :valor="soles(arqueo?.monto_inicial)"
              :icono="Wallet"
              tono="neutro"
              :detalle="`Abierta ${formatoFecha(sesion.abierta_en)}`"
              data-prueba="stat-monto-inicial"
            />
            <button
              v-if="esAdministrador && sesion.estado === 'abierta'"
              ref="botonEditarMonto"
              type="button"
              class="absolute bottom-3 right-3 grid size-8 place-items-center rounded-lg text-texto-terciario transition-colors hover:bg-superficie-interactiva hover:text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
              title="Corregir el monto inicial"
              aria-label="Corregir el monto inicial"
              aria-haspopup="dialog"
              data-prueba="editar-monto-inicial"
              @click="abrirEdicionMonto"
            >
              <Pencil
                class="size-4"
                aria-hidden="true"
              />
            </button>
          </div>
          <BoticaStat
            etiqueta="Ventas efectivo"
            :valor="soles(arqueo?.ventas_efectivo)"
            :icono="ArrowUpCircle"
            tono="exito"
            detalle="Vinculadas desde el POS"
          />
          <BoticaStat
            etiqueta="Otros ingresos"
            :valor="soles(arqueo?.ingresos)"
            :icono="ArrowUpCircle"
            tono="info"
          />
          <BoticaStat
            etiqueta="Egresos"
            :valor="soles(arqueo?.egresos)"
            :icono="ArrowDownCircle"
            tono="alerta"
          />
          <BoticaStat
            etiqueta="Esperado en caja"
            :valor="soles(arqueo?.monto_esperado)"
            :icono="Calculator"
            tono="marca"
            detalle="Inicial + ventas + ingresos - egresos"
            data-prueba="stat-esperado"
          />
        </div>

        <div
          v-if="puedeAnularApertura"
          class="flex flex-col gap-3 rounded-xl border border-borde-sutil bg-superficie-elevada px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
          data-prueba="aviso-anular-apertura"
        >
          <p class="text-texto-secundario">
            ¿Abriste la caja por error? Este turno aún no tiene ventas ni movimientos, así que puedes anularlo.
          </p>
          <BoticaButton
            variante="peligro"
            tamano="sm"
            :icono="Ban"
            :cargando="anulando"
            data-prueba="anular-apertura"
            @click="confirmandoAnulacion = true"
          >
            Anular apertura
          </BoticaButton>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
          <!-- Registrar ingreso/egreso -->
          <section
            class="rounded-xl border border-borde-sutil bg-superficie-elevada p-4 sm:p-5"
            aria-label="Registrar movimiento manual"
          >
            <h2 class="text-base font-semibold text-texto-primario">
              Registrar movimiento manual
            </h2>
            <form class="mt-4 space-y-3" @submit.prevent="registrarMovimiento">
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label for="tipo-mov" class="block text-xs font-medium text-texto-secundario">
                    Tipo
                  </label>
                  <select
                    id="tipo-mov"
                    v-model="tipoMovimiento"
                    class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca"
                  >
                    <option value="ingreso">Ingreso</option>
                    <option value="egreso">Egreso</option>
                  </select>
                </div>
                <div>
                  <label for="monto-mov" class="block text-xs font-medium text-texto-secundario">
                    Monto (S/)
                  </label>
                  <input
                    id="monto-mov"
                    v-model="montoMovimiento"
                    type="number"
                    step="0.01"
                    min="0.01"
                    required
                    class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca"
                  />
                </div>
              </div>
              <div>
                <label for="motivo-mov" class="block text-xs font-medium text-texto-secundario">
                  Motivo
                </label>
                <input
                  id="motivo-mov"
                  v-model="motivoMovimiento"
                  type="text"
                  required
                  minlength="3"
                  maxlength="255"
                  placeholder="Ej. Reposición de sencillo / Pago de delivery"
                  class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca"
                />
              </div>
              <BoticaButton
                type="submit"
                :cargando="enviando"
              >
                Registrar movimiento
              </BoticaButton>
            </form>
          </section>

          <!-- Arqueo y cierre -->
          <section
            class="rounded-xl border border-borde-sutil bg-superficie-elevada p-4 sm:p-5"
            aria-label="Arqueo y cierre de caja"
          >
            <h2 class="text-base font-semibold text-texto-primario">
              Arqueo y cierre de turno
            </h2>
            <form class="mt-4 space-y-3" @submit.prevent="cerrarCaja">
              <div>
                <label for="monto-contado" class="block text-xs font-medium text-texto-secundario">
                  Efectivo contado en gaveta (S/)
                </label>
                <input
                  id="monto-contado"
                  v-model="montoContado"
                  type="number"
                  step="0.01"
                  min="0"
                  required
                  class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca"
                />
              </div>

              <div
                v-if="diferenciaPreview !== null"
                class="flex items-center justify-between rounded-lg border border-borde-sutil bg-superficie-hundida px-3 py-2 text-sm"
              >
                <span class="text-texto-secundario">Diferencia calculada</span>
                <BoticaBadge
                  :tono="diferenciaPreview === 0 ? 'normal' : diferenciaPreview > 0 ? 'bajo' : 'critico'"
                >
                  {{ diferenciaPreview === 0 ? 'Cuadra exacto' : `${diferenciaPreview > 0 ? '+' : ''}${soles(diferenciaPreview)}` }}
                </BoticaBadge>
              </div>

              <div>
                <label for="obs-cierre" class="block text-xs font-medium text-texto-secundario">
                  Observación de cierre (opcional)
                </label>
                <input
                  id="obs-cierre"
                  v-model="observacionCierre"
                  type="text"
                  maxlength="500"
                  placeholder="Notas del arqueo"
                  class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca"
                />
              </div>

              <BoticaButton
                type="submit"
                variante="primario"
                :icono="Lock"
                :cargando="enviando"
              >
                Cerrar caja
              </BoticaButton>
              <BoticaButton
                :icono="Printer"
                :cargando="imprimiendoCierre === sesion?.id"
                data-prueba="imprimir-corte"
                @click="sesion && imprimirCierre(sesion.id)"
              >
                Imprimir cierre térmico (parcial)
              </BoticaButton>
            </form>
          </section>
        </div>

        <!-- Movimientos del turno -->
        <section
          class="overflow-hidden rounded-xl border border-borde-sutil bg-superficie-elevada"
          aria-label="Movimientos del turno"
        >
          <div class="border-b border-borde-sutil px-4 py-3">
            <h2 class="text-sm font-semibold text-texto-primario">
              Movimientos del turno ({{ sesion.movimientos?.length ?? 0 }})
            </h2>
          </div>

          <BoticaEstadoVacio
            v-if="!sesion.movimientos || sesion.movimientos.length === 0"
            :icono="Wallet"
            titulo="Sin movimientos aún"
            descripcion="Las ventas en efectivo y los ingresos o egresos manuales aparecerán aquí."
          />

          <ul v-else class="divide-y divide-borde-sutil">
            <li
              v-for="mov in sesion.movimientos"
              :key="mov.id"
              class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm"
            >
              <div class="min-w-0">
                <div class="flex items-center gap-2">
                  <BoticaBadge
                    :tono="mov.tipo === 'egreso' ? 'critico' : mov.tipo === 'ingreso' ? 'bajo' : 'normal'"
                  >
                    {{ mov.tipo === 'venta_efectivo' ? 'Venta efectivo' : mov.tipo === 'ingreso' ? 'Ingreso' : 'Egreso' }}
                  </BoticaBadge>
                  <span class="truncate font-medium text-texto-primario">{{ mov.motivo }}</span>
                </div>
                <p class="mt-0.5 text-xs text-texto-terciario">
                  {{ formatoFecha(mov.created_at) }}
                </p>
              </div>
              <span
                class="font-semibold tabular-nums"
                :class="mov.tipo === 'egreso' ? 'text-peligro-600 dark:text-peligro-500' : 'text-texto-primario'"
              >
                {{ mov.tipo === 'egreso' ? '−' : '+' }} {{ soles(mov.monto) }}
              </span>
            </li>
          </ul>
        </section>
      </div>
    </template>

    <!-- Historial -->
    <template v-else>
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <BoticaStat
          etiqueta="Total sesiones"
          :valor="historialKpis.total_sesiones"
          :icono="History"
          tono="neutro"
          :cargando="cargando"
        />
        <BoticaStat
          etiqueta="Ventas en efectivo"
          :valor="soles(historialKpis.total_ventas_efectivo)"
          :icono="Wallet"
          tono="exito"
          :cargando="cargando"
        />
        <BoticaStat
          etiqueta="Diferencia acumulada"
          :valor="soles(historialKpis.diferencia_acumulada)"
          :icono="Calculator"
          :tono="historialKpis.diferencia_acumulada === 0 ? 'marca' : 'alerta'"
          :cargando="cargando"
        />
      </div>

      <section
        class="overflow-hidden rounded-xl border border-borde-sutil bg-superficie-elevada"
        aria-label="Historial de sesiones de caja"
      >
        <div
          v-if="ultimoCierreId"
          class="flex flex-wrap items-center justify-between gap-3 border-b border-borde-sutil bg-botica-50 px-4 py-3 text-sm text-botica-800 dark:bg-botica-500/15 dark:text-botica-200"
          role="status"
        >
          <span>Turno #{{ ultimoCierreId }} cerrado. Imprime su cierre para archivarlo con el efectivo.</span>
          <BoticaButton
            variante="primario"
            tamano="sm"
            :icono="Printer"
            :cargando="imprimiendoCierre === ultimoCierreId"
            data-prueba="imprimir-cierre-reciente"
            @click="imprimirCierre(ultimoCierreId)"
          >
            Imprimir cierre térmico
          </BoticaButton>
        </div>

        <BoticaEstadoVacio
          v-if="historial.length === 0"
          :icono="History"
          titulo="Sin sesiones registradas"
          descripcion="Cuando abras y cierres un turno de caja, aparecerá en este historial."
        />

        <div v-else>
          <!-- Vista móvil (360 px) -->
          <ul class="divide-y divide-borde-sutil md:hidden">
            <li v-for="s in historial" :key="s.id" class="space-y-2 p-4 text-sm">
              <div class="flex items-center justify-between gap-2">
                <span class="font-medium text-texto-primario">{{ s.cajero ?? `Usuario #${s.usuario_id}` }}</span>
                <BoticaBadge :tono="s.estado === 'abierta' ? 'normal' : 'neutro'">
                  {{ etiquetaEstado(s.estado) }}
                </BoticaBadge>
              </div>
              <p class="text-xs text-texto-terciario">
                {{ formatoFecha(s.abierta_en) }}
              </p>
              <div class="flex justify-between text-xs text-texto-secundario">
                <span>Ventas: {{ soles(s.ventas_efectivo) }}</span>
                <span>Diferencia: {{ s.diferencia !== null ? soles(s.diferencia) : '—' }}</span>
              </div>
              <BoticaButton
                v-if="s.estado !== 'anulada'"
                tamano="sm"
                :icono="Printer"
                :cargando="imprimiendoCierre === s.id"
                @click="imprimirCierre(s.id)"
              >
                Imprimir cierre térmico
              </BoticaButton>
            </li>
          </ul>

          <!-- Vista escritorio -->
          <div class="hidden overflow-x-auto md:block">
            <table class="min-w-full divide-y divide-borde-sutil text-sm">
              <thead class="bg-superficie-hundida text-left text-xs font-medium uppercase tracking-wide text-texto-terciario">
                <tr>
                  <th class="px-4 py-3">Cajero</th>
                  <th class="px-4 py-3">Apertura</th>
                  <th class="px-4 py-3">Cierre</th>
                  <th class="px-4 py-3 text-right">Inicial</th>
                  <th class="px-4 py-3 text-right">Ventas ef.</th>
                  <th class="px-4 py-3 text-right">Esperado</th>
                  <th class="px-4 py-3 text-right">Contado</th>
                  <th class="px-4 py-3 text-right">Diferencia</th>
                  <th class="px-4 py-3 text-right">Estado</th>
                  <th class="px-4 py-3 text-right"><span class="sr-only">Imprimir</span></th>
                </tr>
              </thead>
              <tbody class="divide-y divide-borde-sutil">
                <tr v-for="s in historial" :key="s.id" class="hover:bg-superficie-interactiva/50">
                  <td class="px-4 py-3 font-medium text-texto-primario">
                    {{ s.cajero ?? `Usuario #${s.usuario_id}` }}
                  </td>
                  <td class="px-4 py-3 text-xs text-texto-secundario">{{ formatoFecha(s.abierta_en) }}</td>
                  <td class="px-4 py-3 text-xs text-texto-secundario">{{ formatoFecha(s.cerrada_en) }}</td>
                  <td class="px-4 py-3 text-right tabular-nums">{{ soles(s.monto_inicial) }}</td>
                  <td class="px-4 py-3 text-right tabular-nums">{{ soles(s.ventas_efectivo) }}</td>
                  <td class="px-4 py-3 text-right tabular-nums">{{ s.monto_esperado !== null ? soles(s.monto_esperado) : '—' }}</td>
                  <td class="px-4 py-3 text-right tabular-nums">{{ s.monto_contado !== null ? soles(s.monto_contado) : '—' }}</td>
                  <td class="px-4 py-3 text-right tabular-nums">{{ s.diferencia !== null ? soles(s.diferencia) : '—' }}</td>
                  <td class="px-4 py-3 text-right">
                    <BoticaBadge :tono="s.estado === 'abierta' ? 'normal' : 'neutro'">
                      {{ etiquetaEstado(s.estado) }}
                    </BoticaBadge>
                  </td>
                  <td class="px-4 py-3 text-right">
                    <BoticaButton
                      v-if="s.estado !== 'anulada'"
                      tamano="sm"
                      variante="fantasma"
                      :icono="Printer"
                      :cargando="imprimiendoCierre === s.id"
                      :etiqueta-accesible="`Imprimir cierre térmico del turno ${s.id}`"
                      :data-prueba="`imprimir-cierre-${s.id}`"
                      @click="imprimirCierre(s.id)"
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>
    </template>
      <!-- Corregir el monto inicial -->
    <Teleport to="body">
      <div
        v-if="editandoMonto"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-sm"
        @click.self="cerrarEdicionMonto"
      >
        <div
          role="dialog"
          aria-modal="true"
          aria-labelledby="titulo-ajuste-monto"
          aria-describedby="texto-ajuste-monto"
          class="w-full max-w-sm rounded-2xl border border-borde-sutil bg-superficie-elevada p-5 shadow-xl"
          data-prueba="dialogo-monto-inicial"
          @keydown.esc.prevent="cerrarEdicionMonto"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <h2
                id="titulo-ajuste-monto"
                class="text-base font-semibold text-texto-primario"
              >
                Corregir monto inicial
              </h2>
              <p
                id="texto-ajuste-monto"
                class="mt-1 text-xs text-texto-secundario"
              >
                Actual: {{ soles(arqueo?.monto_inicial) }}. El esperado en caja se recalcula al guardar y el cambio queda registrado con su motivo.
              </p>
            </div>
            <button
              type="button"
              class="grid size-8 shrink-0 place-items-center rounded-lg text-texto-terciario hover:bg-superficie-interactiva"
              aria-label="Cerrar"
              @click="cerrarEdicionMonto"
            >
              <X
                class="size-4"
                aria-hidden="true"
              />
            </button>
          </div>

          <form
            class="mt-4 space-y-3"
            novalidate
            @submit.prevent="guardarMontoInicial"
          >
            <div>
              <label
                for="nuevo-monto-inicial"
                class="block text-xs font-medium text-texto-secundario"
              >
                Nuevo monto inicial (S/)
              </label>
              <input
                id="nuevo-monto-inicial"
                ref="campoNuevoMonto"
                v-model="nuevoMontoInicial"
                type="number"
                step="0.01"
                min="0"
                required
                data-prueba="campo-nuevo-monto"
                class="mt-1 h-10 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 text-sm text-texto-primario outline-none focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
              />
            </div>
            <div>
              <label
                for="motivo-ajuste"
                class="block text-xs font-medium text-texto-secundario"
              >
                Motivo (obligatorio)
              </label>
              <textarea
                id="motivo-ajuste"
                v-model="motivoAjuste"
                rows="2"
                required
                :minlength="MOTIVO_MIN"
                :maxlength="MOTIVO_MAX"
                placeholder="Ej. Se contó mal el sencillo al abrir"
                data-prueba="campo-motivo-ajuste"
                aria-describedby="ayuda-motivo-ajuste"
                class="mt-1 w-full rounded-lg border border-borde-base bg-superficie-hundida px-3 py-2 text-sm text-texto-primario outline-none focus:border-borde-marca focus:ring-2 focus:ring-botica-500/20"
              />
              <p
                id="ayuda-motivo-ajuste"
                class="mt-1 text-right text-2xs text-texto-terciario"
              >
                {{ motivoAjuste.trim().length }}/{{ MOTIVO_MAX }} · mínimo {{ MOTIVO_MIN }}
              </p>
            </div>
            <p
              v-if="errorAjuste"
              class="rounded-lg bg-peligro-50 px-3 py-2 text-sm text-peligro-700 dark:bg-peligro-500/15 dark:text-peligro-400"
              role="alert"
              data-prueba="error-ajuste-monto"
            >
              {{ errorAjuste }}
            </p>
            <div class="flex justify-end gap-2 pt-1">
              <BoticaButton
                variante="fantasma"
                :disabled="guardandoAjuste"
                @click="cerrarEdicionMonto"
              >
                Cancelar
              </BoticaButton>
              <BoticaButton
                type="submit"
                variante="primario"
                :cargando="guardandoAjuste"
                :disabled="!motivoAjusteValido"
                data-prueba="guardar-monto-inicial"
              >
                Guardar
              </BoticaButton>
            </div>
          </form>
        </div>
      </div>
    </Teleport>

    <DialogoConfirmacion
      id="anular-apertura"
      :abierto="confirmandoAnulacion"
      titulo="¿Anular esta apertura de caja?"
      texto="El turno se eliminará como si no se hubiera abierto. Solo es posible porque no tiene ventas ni movimientos. Después podrás abrir la caja de nuevo."
      etiqueta-confirmar="Sí, anular apertura"
      etiqueta-cancelar="No, mantenerla"
      peligroso
      @confirmar="anularApertura"
      @cancelar="confirmandoAnulacion = false"
    />
  </div>
</template>
