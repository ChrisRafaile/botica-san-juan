/**
 * useBandejaNotificaciones · la campanita
 * ---------------------------------------------------------------------------
 * Bandeja de notificaciones del usuario con sesión (personal o cliente). Antes
 * el botón de la campana no hacía nada y el número del badge no salía de
 * ningún sitio.
 *
 * Estado compartido: la campana del panel, la del portal y cualquier otro
 * componente que la use ven la misma lista y el mismo contador, y el sondeo
 * se hace una sola vez aunque haya varios componentes montados.
 *
 * Cómo se mantiene al día sin molestar:
 *
 * - Cada 60 s se pregunta solo el contador (`/notificaciones/no-leidas`, una
 *   consulta ligera). La lista completa se pide al abrir el panel o cuando el
 *   contador cambia.
 * - Con la pestaña oculta no se sondea; al volver (visibilidad o foco) se
 *   refresca enseguida, sin esperar al siguiente ciclo.
 * - Al cambiar de pantalla se consulta el contador, como mucho una vez cada
 *   20 s (navegar rápido por el menú no dispara una ráfaga).
 * - Tras una operación que puede generar avisos (venta, compra, caja,
 *   inventario, facturación, pedidos) se refresca 1,5 s después; varias
 *   seguidas se juntan en una sola consulta. `api.ts` las anuncia con el
 *   evento `botica:operacion`, para no importar este módulo desde el cliente
 *   HTTP.
 * - Sin sesión no se consulta nada: un visitante del catálogo no tiene bandeja
 *   y cada 401 sería ruido.
 * - Marcar una o todas es optimista: el número baja al instante y, si el
 *   servidor falla, se vuelve atrás.
 * - Las peticiones van con `X-Silenciar-Aviso`: si el sondeo falla, se muestra
 *   en el propio panel, no con un aviso rojo a pantalla completa cada minuto.
 */

import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'

export type NivelNotificacion = 'info' | 'aviso' | 'critico'

export interface Notificacion {
  id: number | string
  tipo: string
  titulo: string
  mensaje: string
  enlace: string | null
  nivel: NivelNotificacion
  leida: boolean
  creada_en: string
}

/** Cada cuánto se pregunta el contador con la pestaña visible. */
export const INTERVALO_BANDEJA_MS = 60_000
/** Mínimo entre dos refrescos por cambio de pantalla. */
export const ESPERA_NAVEGACION_MS = 20_000
/** Pausa tras una operación, para juntar varias en una consulta. */
export const ESPERA_OPERACION_MS = 1_500
/** Evento que `api.ts` emite tras una escritura que puede generar avisos. */
export const EVENTO_OPERACION = 'botica:operacion'
export const LIMITE_BANDEJA = 20

const SILENCIAR = { 'X-Silenciar-Aviso': '1' }
const NIVELES: NivelNotificacion[] = ['info', 'aviso', 'critico']

/* ---- Estado compartido (módulo) ---- */
const notificaciones = ref<Notificacion[]>([])
const noLeidas = ref(0)
const cargando = ref(false)
const error = ref<string | null>(null)
const cargadaUnaVez = ref(false)

let suscriptores = 0
let temporizador: number | undefined
let temporizadorOperacion: number | undefined
let ultimoRefrescoNavegacion = 0
let cargaEnCurso: Promise<void> | null = null
let consultarSesion: () => boolean = () => false

function haySesion(): boolean {
  try {
    return consultarSesion()
  } catch {
    return false
  }
}

function normalizar(cruda: unknown): Notificacion | null {
  if (!cruda || typeof cruda !== 'object') return null
  const n = cruda as Record<string, unknown>
  if (n.id === undefined || n.id === null) return null
  const nivel = NIVELES.includes(n.nivel as NivelNotificacion) ? (n.nivel as NivelNotificacion) : 'info'
  return {
    id: n.id as number | string,
    tipo: String(n.tipo ?? ''),
    titulo: String(n.titulo ?? 'Notificación'),
    mensaje: String(n.mensaje ?? ''),
    enlace: typeof n.enlace === 'string' && n.enlace.trim() !== '' ? n.enlace : null,
    nivel,
    leida: Boolean(n.leida),
    creada_en: String(n.creada_en ?? ''),
  }
}

function contarNoLeidas(): number {
  return notificaciones.value.filter((n) => !n.leida).length
}

function aNumero(valor: unknown): number | null {
  const n = Number(valor)
  return typeof valor !== 'boolean' && valor !== null && valor !== '' && Number.isFinite(n) && n >= 0 ? n : null
}

function limpiar(): void {
  notificaciones.value = []
  noLeidas.value = 0
  error.value = null
  cargadaUnaVez.value = false
}

/** Pide la lista completa (últimas 20) y el contador. */
async function cargar(): Promise<void> {
  if (!haySesion()) {
    limpiar()
    return
  }
  if (cargaEnCurso) return cargaEnCurso

  cargando.value = true
  cargaEnCurso = (async () => {
    try {
      const { data } = await api.get('/notificaciones', {
        params: { limite: LIMITE_BANDEJA },
        headers: SILENCIAR,
      })
      const lista = Array.isArray((data as { data?: unknown })?.data) ? (data as { data: unknown[] }).data : []
      notificaciones.value = lista.map(normalizar).filter((n): n is Notificacion => n !== null)
      noLeidas.value = aNumero((data as { no_leidas?: unknown })?.no_leidas) ?? contarNoLeidas()
      error.value = null
      cargadaUnaVez.value = true
    } catch {
      error.value = 'No se pudieron cargar las notificaciones.'
    } finally {
      cargando.value = false
      cargaEnCurso = null
    }
  })()
  return cargaEnCurso
}

/**
 * Consulta ligera del contador. Si cambió (o la lista aún no se ha pedido),
 * se trae la lista para que el panel no muestre datos viejos al abrirlo.
 */
async function refrescar(): Promise<void> {
  if (!haySesion()) {
    limpiar()
    return
  }
  if (!cargadaUnaVez.value) return cargar()

  try {
    const { data } = await api.get('/notificaciones/no-leidas', { headers: SILENCIAR })
    const contador = aNumero((data as { no_leidas?: unknown })?.no_leidas)
    if (contador === null) return
    if (contador !== noLeidas.value) {
      noLeidas.value = contador
      await cargar()
    }
  } catch {
    /* Un fallo del sondeo no borra lo que ya se ve; el siguiente ciclo lo reintenta. */
  }
}

async function marcarLeida(id: Notificacion['id']): Promise<void> {
  const notificacion = notificaciones.value.find((n) => n.id === id)
  if (!notificacion || notificacion.leida) return

  notificacion.leida = true
  const anterior = noLeidas.value
  noLeidas.value = Math.max(0, anterior - 1)

  try {
    const { data } = await api.patch(`/notificaciones/${id}/leida`, undefined, { headers: SILENCIAR })
    const contador = aNumero((data as { no_leidas?: unknown })?.no_leidas)
    if (contador !== null) noLeidas.value = contador
  } catch {
    notificacion.leida = false
    noLeidas.value = anterior
  }
}

async function marcarTodas(): Promise<void> {
  const pendientes = notificaciones.value.filter((n) => !n.leida)
  if (pendientes.length === 0 && noLeidas.value === 0) return

  const anterior = noLeidas.value
  pendientes.forEach((n) => { n.leida = true })
  noLeidas.value = 0

  try {
    const { data } = await api.post('/notificaciones/leer-todas', undefined, { headers: SILENCIAR })
    const contador = aNumero((data as { no_leidas?: unknown })?.no_leidas)
    if (contador !== null) noLeidas.value = contador
  } catch {
    pendientes.forEach((n) => { n.leida = false })
    noLeidas.value = anterior
  }
}

/* ---- Sondeo ---- */
function detenerSondeo(): void {
  if (temporizador !== undefined) {
    window.clearInterval(temporizador)
    temporizador = undefined
  }
}

function programarSondeo(): void {
  detenerSondeo()
  if (typeof document !== 'undefined' && document.hidden) return
  temporizador = window.setInterval(() => {
    if (typeof document !== 'undefined' && document.hidden) return
    void refrescar()
  }, INTERVALO_BANDEJA_MS)
}

function alCambiarVisibilidad(): void {
  if (document.hidden) {
    detenerSondeo()
    return
  }
  void refrescar()
  programarSondeo()
}

function alRecuperarFoco(): void {
  if (document.hidden) return
  void refrescar()
}

function alOperar(): void {
  if (temporizadorOperacion !== undefined) window.clearTimeout(temporizadorOperacion)
  temporizadorOperacion = window.setTimeout(() => {
    temporizadorOperacion = undefined
    void refrescar()
  }, ESPERA_OPERACION_MS)
}

/** Al cambiar de pantalla: refresca si pasó la espera mínima desde el último. */
function refrescarPorNavegacion(): void {
  if (!cargadaUnaVez.value || (typeof document !== 'undefined' && document.hidden)) return
  const ahora = Date.now()
  if (ahora - ultimoRefrescoNavegacion < ESPERA_NAVEGACION_MS) return
  ultimoRefrescoNavegacion = ahora
  void refrescar()
}

function arrancar(): void {
  document.addEventListener('visibilitychange', alCambiarVisibilidad)
  window.addEventListener('focus', alRecuperarFoco)
  window.addEventListener(EVENTO_OPERACION, alOperar)
  ultimoRefrescoNavegacion = Date.now()
  void cargar()
  programarSondeo()
}

function parar(): void {
  detenerSondeo()
  if (temporizadorOperacion !== undefined) {
    window.clearTimeout(temporizadorOperacion)
    temporizadorOperacion = undefined
  }
  document.removeEventListener('visibilitychange', alCambiarVisibilidad)
  window.removeEventListener('focus', alRecuperarFoco)
  window.removeEventListener(EVENTO_OPERACION, alOperar)
}

/** Solo para pruebas: deja el módulo como recién cargado. */
export function reiniciarBandejaNotificaciones(): void {
  parar()
  suscriptores = 0
  ultimoRefrescoNavegacion = 0
  cargaEnCurso = null
  cargando.value = false
  consultarSesion = () => false
  limpiar()
}

export function useBandejaNotificaciones() {
  const auth = useAuthStore()
  consultarSesion = () => auth.isAuthenticated

  onMounted(() => {
    suscriptores++
    if (suscriptores === 1) arrancar()
  })

  onUnmounted(() => {
    suscriptores = Math.max(0, suscriptores - 1)
    if (suscriptores === 0) parar()
  })

  /* Al entrar o salir de la sesión, la bandeja cambia de dueño. */
  const pararVigilancia = watch(
    () => auth.isAuthenticated,
    (conSesion) => {
      if (conSesion) void cargar()
      else limpiar()
    },
  )
  onUnmounted(pararVigilancia)

  return {
    notificaciones: computed(() => notificaciones.value),
    noLeidas: computed(() => noLeidas.value),
    cargando: computed(() => cargando.value),
    error: computed(() => error.value),
    cargadaUnaVez: computed(() => cargadaUnaVez.value),
    cargar,
    refrescar,
    refrescarPorNavegacion,
    marcarLeida,
    marcarTodas,
  }
}
