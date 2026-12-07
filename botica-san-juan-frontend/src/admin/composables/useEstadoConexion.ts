/**
 * useEstadoConexion · ¿el sistema está respondiendo?
 * ---------------------------------------------------------------------------
 * Un puntito verde que siempre está verde no informa de nada. Este mide algo
 * real: si el servidor contesta y en cuánto tiempo.
 *
 * Por qué importa aquí y no es adorno: la botica cobra en el mostrador con el
 * cliente delante. Si la API se cae a media mañana, el vendedor tiene que
 * enterarse en ese momento —y no al pulsar Cobrar y quedarse la venta a
 * medias—. Ese aviso a tiempo es la diferencia entre "espere un momento" y una
 * venta perdida.
 *
 * Tres detalles que evitan que moleste más de lo que ayuda:
 *
 * - `navigator.onLine` sólo se usa para dar por perdida la conexión al vuelo,
 *   nunca para darla por buena: el navegador dice "en línea" con sólo estar
 *   conectado al router, aunque no haya internet ni servidor detrás.
 * - Con la pestaña oculta no se consulta. Sondear un servidor que nadie está
 *   mirando es gastar batería y peticiones para nada.
 * - Hace falta fallar dos veces seguidas para declarar la caída. Un pico suelto
 *   no debería encender una alarma roja en mitad de una venta.
 *
 * Estado compartido: la barra lateral y la barra superior lo muestran a la vez,
 * pero el servidor se consulta una sola vez por ciclo (se cuenta cuántos
 * componentes lo usan y el sondeo vive mientras haya alguno).
 *
 * Qué se consulta: `/salud` (público), que además dice si la base de datos
 * responde (`base`) y la versión de la API; con la base caída contesta 503 y
 * el indicador lo explica en vez de decir solo «sin conexión». Web y escritorio (Tauri) usan la
 * misma API y la misma base de datos en la nube, así que «En línea» significa
 * lo mismo en los dos: lo que se registra aquí ya está sincronizado.
 */

import { computed, onMounted, onUnmounted, ref } from 'vue'
import api from '@/services/api'
import { prefiereMenosMovimiento } from '@/utils/motion'

export type EstadoConexion = 'en-linea' | 'lenta' | 'sin-conexion' | 'verificando'

/** Por encima de esto la conexión se marca lenta, no caída. */
const MS_LENTA = 1200

/** Cada cuánto se comprueba con la pestaña visible. */
const INTERVALO_MS = 30_000

/** Fallos seguidos antes de declarar la caída. */
const FALLOS_PARA_CAIDA = 2

/** El sondeo pregunta, no ejecuta: su fallo no debe disparar avisos globales. */
const SILENCIAR = { 'X-Silenciar-Aviso': '1' }

/**
 * Host de la API configurada, sin ruta ni credenciales: «botica-san-juan-api.onrender.com»
 * o, con la API en el mismo dominio (`/api`), el host de la página.
 */
export function hostDeLaApi(base: string | undefined = import.meta.env.VITE_API_URL ?? '/api'): string {
  try {
    const origen = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
    return new URL(base || '/api', origen).host
  } catch {
    return ''
  }
}

/* ---- Estado compartido (módulo) ---- */
const estado = ref<EstadoConexion>('verificando')
const latencia = ref<number | null>(null)
const ultimaComprobacion = ref<Date | null>(null)
/** null = desconocido (el backend no informa o aún no se consultó). */
const baseDatos = ref<boolean | null>(null)
const versionApi = ref<string | null>(null)

let temporizador: number | undefined
let fallosSeguidos = 0
let suscriptores = 0

/* La tolerancia a un fallo suelto protege un estado bueno ya conocido. Si
   todavía no ha habido ninguna respuesta correcta, no hay nada que proteger:
   el primer fallo se muestra al momento. De otro modo, abrir el panel con el
   servidor caído dejaría "Verificando…" medio minuto, que es peor que decir
   la verdad enseguida. */
let huboRespuestaBuena = false

const etiqueta = computed(() => {
  switch (estado.value) {
    case 'en-linea':
      return 'En línea'
    case 'lenta':
      return 'Conexión lenta'
    case 'sin-conexion':
      return 'Sin conexión'
    default:
      return 'Verificando…'
  }
})

const detalle = computed(() => {
  if (estado.value === 'sin-conexion') {
    if (baseDatos.value === false) {
      return 'El servidor responde, pero la base de datos no. Avisa antes de seguir vendiendo.'
    }
    return 'El sistema no responde. Avisa antes de seguir vendiendo.'
  }

  if (latencia.value === null) return 'Comprobando el servidor…'

  return `Servidor respondió en ${latencia.value} ms`
})

/** Para lectores de pantalla: sólo se anuncia lo que es un problema. */
const esProblema = computed(
  () => estado.value === 'sin-conexion' || estado.value === 'lenta',
)

function estadoDeHttp(error: unknown): number | undefined {
  return (error as { response?: { status?: number } })?.response?.status
}

/**
 * Hace la consulta de salud. Devuelve false si el servidor contesta pero
 * informa que la base de datos no está disponible.
 */
async function consultarServidor(): Promise<boolean> {
  try {
    const { data } = await api.get('/salud', { timeout: 5000, headers: SILENCIAR })
    leerSalud(data)
    return (data as { ok?: unknown })?.ok !== false && baseDatos.value !== false
  } catch (error) {
    /* 503 con cuerpo: el servidor contesta, pero la base de datos no. */
    const respuesta = (error as { response?: { status?: number; data?: unknown } })?.response
    if (estadoDeHttp(error) === 503 && respuesta?.data && typeof respuesta.data === 'object') {
      leerSalud(respuesta.data)
      if (baseDatos.value === false) return false
    }
    throw error
  }
}

/** `/salud` responde `{ ok, base, cola, version, hora }`. */
function leerSalud(data: unknown): void {
  const datos = (data ?? {}) as { base?: unknown; version?: unknown }
  baseDatos.value = typeof datos.base === 'boolean' ? datos.base : null
  versionApi.value = typeof datos.version === 'string' && datos.version !== '' ? datos.version : null
}

async function comprobar(): Promise<void> {
  /* Sin red no hay nada que preguntar: se ahorra la petición y el timeout. */
  if (typeof navigator !== 'undefined' && navigator.onLine === false) {
    fallosSeguidos = FALLOS_PARA_CAIDA
    estado.value = 'sin-conexion'
    latencia.value = null
    ultimaComprobacion.value = new Date()
    return
  }

  const inicio = performance.now()

  try {
    const sano = await consultarServidor()

    if (suscriptores === 0) return

    const ms = Math.round(performance.now() - inicio)

    if (!sano) {
      /* Responde, pero sin base de datos no se puede vender: es una caída. */
      fallosSeguidos = FALLOS_PARA_CAIDA
      latencia.value = ms
      estado.value = 'sin-conexion'
      return
    }

    fallosSeguidos = 0
    huboRespuestaBuena = true
    latencia.value = ms
    estado.value = ms > MS_LENTA ? 'lenta' : 'en-linea'
  } catch {
    if (suscriptores === 0) return

    fallosSeguidos++
    latencia.value = null

    /* Con un estado bueno previo, un fallo aislado no cambia nada hasta
       confirmarlo. Sin él, se informa al primer intento. */
    if (! huboRespuestaBuena || fallosSeguidos >= FALLOS_PARA_CAIDA) {
      estado.value = 'sin-conexion'
    }
  } finally {
    ultimaComprobacion.value = new Date()
  }
}

function detener(): void {
  if (temporizador) {
    window.clearInterval(temporizador)
    temporizador = undefined
  }
}

function programar(): void {
  detener()

  if (typeof document !== 'undefined' && document.hidden) return

  temporizador = window.setInterval(comprobar, INTERVALO_MS)
}

/** Al volver a la pestaña se comprueba ya, sin esperar al siguiente ciclo. */
function alCambiarVisibilidad(): void {
  if (document.hidden) {
    detener()
    return
  }

  comprobar()
  programar()
}

function alPerderRed(): void {
  fallosSeguidos = FALLOS_PARA_CAIDA
  estado.value = 'sin-conexion'
  latencia.value = null
}

function alRecuperarRed(): void {
  void comprobar()
}

/** Solo para pruebas: deja el módulo como recién cargado. */
export function reiniciarEstadoConexion(): void {
  detener()
  suscriptores = 0
  fallosSeguidos = 0
  huboRespuestaBuena = false
  estado.value = 'verificando'
  latencia.value = null
  ultimaComprobacion.value = null
  baseDatos.value = null
  versionApi.value = null
}

export function useEstadoConexion() {
  onMounted(() => {
    suscriptores++
    if (suscriptores > 1) return

    comprobar()
    programar()

    document.addEventListener('visibilitychange', alCambiarVisibilidad)
    window.addEventListener('offline', alPerderRed)
    window.addEventListener('online', alRecuperarRed)
  })

  onUnmounted(() => {
    suscriptores = Math.max(0, suscriptores - 1)
    if (suscriptores > 0) return

    detener()

    document.removeEventListener('visibilitychange', alCambiarVisibilidad)
    window.removeEventListener('offline', alPerderRed)
    window.removeEventListener('online', alRecuperarRed)
  })

  return {
    estado,
    etiqueta,
    detalle,
    latencia,
    esProblema,
    ultimaComprobacion,
    baseDatos,
    versionApi,
    hostApi: hostDeLaApi(),
    comprobar,
    /* La pulsación del indicador se apaga con movimiento reducido. */
    animar: !prefiereMenosMovimiento(),
  }
}
