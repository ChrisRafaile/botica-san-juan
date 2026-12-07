/**
 * Consenso de lectura para el escáner por cámara.
 * ---------------------------------------------------------------------------
 * Un solo fotograma no basta para dar un código por bueno. Con la cámara en
 * movimiento, el decodificador a veces devuelve un EAN-13 con un dígito
 * cambiado que, por mala suerte, cuadra con el dígito de control. Ese código
 * fantasma acababa asignado al producto o buscado en el punto de venta.
 *
 * La regla: se acepta un código solo cuando `n` fotogramas decodificados
 * seguidos devuelven exactamente el mismo texto.
 *
 * - Un código distinto reinicia la racha (empieza una nueva con él).
 * - Un fotograma sin lectura NO reinicia: con la mano temblando es normal que
 *   un cuadro salga borroso entre dos buenos.
 * - Pero la racha caduca si pasan más de `caducidadMs` sin repetir el código:
 *   dos lecturas iguales separadas por medio minuto no son una confirmación.
 *
 * Es una función pura (sin Vue ni DOM) para poder probarla con tiempos
 * inventados.
 */

export interface ResultadoConsenso {
  /** El código confirmado en este fotograma, o null si aún no lo hay. */
  aceptado: string | null
  /** Código de la racha en curso (null si no hay ninguna). */
  candidato: string | null
  /** Cuántas lecturas iguales lleva la racha en curso. */
  racha: number
}

export interface Consenso {
  /**
   * Registra el resultado de un fotograma: el texto leído o null si no se
   * leyó nada. `ahora` en milisegundos; por omisión, `Date.now()`.
   */
  // eslint-disable-next-line no-unused-vars -- la regla base de JS no entiende firmas de tipo
  registrar(lectura: string | null, ahora?: number): ResultadoConsenso
  /** Estado actual sin registrar nada (sirve para el indicador «confirmando…»). */
  // eslint-disable-next-line no-unused-vars -- la regla base de JS no entiende firmas de tipo
  estado(ahora?: number): ResultadoConsenso
  reiniciar(): void
}

/** Lecturas iguales y seguidas necesarias para aceptar un código. */
export const LECTURAS_PARA_CONSENSO = 3

/** Tiempo máximo entre dos lecturas iguales para que la racha siga viva. */
export const CADUCIDAD_RACHA_MS = 1500

export function crearConsenso(
  n: number = LECTURAS_PARA_CONSENSO,
  caducidadMs: number = CADUCIDAD_RACHA_MS,
): Consenso {
  const necesarias = Math.max(1, Math.floor(n))
  let candidato: string | null = null
  let racha = 0
  let ultimaCoincidencia = 0

  function reiniciar(): void {
    candidato = null
    racha = 0
    ultimaCoincidencia = 0
  }

  function caducada(ahora: number): boolean {
    return candidato !== null && ahora - ultimaCoincidencia > caducidadMs
  }

  function estado(ahora: number = Date.now()): ResultadoConsenso {
    if (caducada(ahora)) reiniciar()
    return { aceptado: null, candidato, racha }
  }

  function registrar(lectura: string | null, ahora: number = Date.now()): ResultadoConsenso {
    if (caducada(ahora)) reiniciar()

    const texto = lectura?.trim() || null

    /* Fotograma sin lectura: no suma ni resta; solo la caducidad lo limpia. */
    if (texto === null) return { aceptado: null, candidato, racha }

    if (texto === candidato) {
      racha++
    } else {
      candidato = texto
      racha = 1
    }
    ultimaCoincidencia = ahora

    if (racha >= necesarias) {
      const aceptado = candidato
      reiniciar()
      return { aceptado, candidato: null, racha: 0 }
    }

    return { aceptado: null, candidato, racha }
  }

  return { registrar, estado, reiniciar }
}
