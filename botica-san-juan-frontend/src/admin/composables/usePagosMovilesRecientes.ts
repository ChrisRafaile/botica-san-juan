/**
 * Vigila los avisos reales de Yape y Plin mientras la caja está abierta.
 * ---------------------------------------------------------------------------
 * - Pregunta al servidor cada `intervaloMs` (8 s por defecto).
 * - Se pausa cuando la pestaña no está visible: una caja minimizada no tiene
 *   por qué consultar, y al volver se pregunta en el acto.
 * - El tiempo transcurrido avanza solo, cada segundo, sin volver a preguntar.
 * - Un fallo de red se ignora en silencio. El cobro NUNCA depende de esto: si
 *   el celular se queda sin batería o sin datos, simplemente no hay avisos.
 */
import { computed, onMounted, onUnmounted, ref } from 'vue'

import {
  obtenerPagosMovilesRecientes,
  type PagoMovilReciente,
} from '../services/pagosMoviles'

export interface OpcionesVigilancia {
  intervaloMs?: number
  /** Inyectable en pruebas. */
  consultar?: () => Promise<PagoMovilReciente[]>
}

export function usePagosMovilesRecientes(opciones: OpcionesVigilancia = {}) {
  const intervaloMs = opciones.intervaloMs ?? 8_000
  const consultar = opciones.consultar ?? obtenerPagosMovilesRecientes

  const pagos = ref<PagoMovilReciente[]>([])
  /** Ids que el vendedor cerró en el aviso; siguen elegibles al cobrar. */
  const ocultos = ref<Set<number>>(new Set())
  const recibidosEn = ref(Date.now())
  const ahora = ref(Date.now())

  let temporizador: number | undefined
  let reloj: number | undefined
  let consultando = false

  async function refrescar(): Promise<void> {
    if (consultando) return
    consultando = true
    try {
      pagos.value = await consultar()
      recibidosEn.value = Date.now()
      ahora.value = recibidosEn.value
    } catch {
      /* Sin red o servidor dormido: se reintenta en el siguiente ciclo. */
    } finally {
      consultando = false
    }
  }

  function visible(): boolean {
    return typeof document === 'undefined' || document.visibilityState !== 'hidden'
  }

  function programar(): void {
    detener()
    if (!visible()) return
    temporizador = window.setInterval(() => void refrescar(), intervaloMs)
    reloj = window.setInterval(() => { ahora.value = Date.now() }, 1_000)
  }

  function detener(): void {
    if (temporizador) window.clearInterval(temporizador)
    if (reloj) window.clearInterval(reloj)
    temporizador = undefined
    reloj = undefined
  }

  function alCambiarVisibilidad(): void {
    if (visible()) {
      void refrescar()
      programar()
    } else {
      detener()
    }
  }

  /** Pagos con el tiempo transcurrido al día. */
  const conTiempo = computed(() => {
    const extra = Math.max(0, (ahora.value - recibidosEn.value) / 1000)
    return pagos.value.map((p) => ({ ...p, segundos_transcurridos: p.segundos_transcurridos + extra }))
  })

  /** Lo que se muestra en el aviso flotante: lo no cerrado, máximo 3. */
  const enAviso = computed(() => conTiempo.value.filter((p) => !ocultos.value.has(p.id)).slice(0, 3))

  function ocultar(id: number): void {
    ocultos.value = new Set(ocultos.value).add(id)
  }

  /** Tras cobrar o descartar: se quita ya, sin esperar al siguiente ciclo. */
  function quitar(id: number): void {
    pagos.value = pagos.value.filter((p) => p.id !== id)
  }

  onMounted(() => {
    document.addEventListener('visibilitychange', alCambiarVisibilidad)
    void refrescar()
    programar()
  })

  onUnmounted(() => {
    document.removeEventListener('visibilitychange', alCambiarVisibilidad)
    detener()
  })

  return { pagos: conTiempo, enAviso, refrescar, ocultar, quitar }
}
