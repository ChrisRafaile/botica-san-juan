/**
 * Detector de lector de código de barras USB.
 * ---------------------------------------------------------------------------
 * Un lector USB se presenta como un teclado: «teclea» el código entero en
 * pocos milisegundos y termina con Enter. Una persona no escribe así: entre
 * tecla y tecla pasan 80-200 ms. Esa diferencia es lo único que distingue una
 * lectura de algo escrito a mano, y es lo que mide este detector.
 *
 * No interfiere con lo que se escribe a mano:
 * - Dentro de un `<input>`, `<textarea>`, `<select>` o zona editable no hace
 *   nada, salvo que el campo lo pida con el atributo `data-lector-codigo`
 *   (el buscador del POS y el del catálogo, donde la lectura cae a menudo
 *   porque tienen el foco).
 * - Solo se queda con el Enter cuando lo anterior fue una ráfaga de lector;
 *   un Enter tecleado por una persona sigue su camino normal.
 *
 * El escuchador va en fase de captura para quedarse con el Enter de la
 * lectura antes que los atajos de la pantalla (que agregarían el producto
 * marcado en una lista de resultados todavía desactualizada).
 */
import { onMounted, onUnmounted } from 'vue'

export interface OpcionesLector {
  /** Largo mínimo de un código. Por omisión 4. */
  minLargo?: number
  /** Pausa máxima entre teclas de una misma lectura. Por omisión 50 ms. */
  maxIntervaloMs?: number
  /** Si devuelve false, el detector descansa (cobro abierto, modales...). */
  activo?: () => boolean
}

export interface DetalleLectura {
  /** Campo con foco donde cayeron los caracteres, si lo había. */
  campo: HTMLElement | null
}

/** Lo que recibe quien escucha: el código y dónde cayó. */
// eslint-disable-next-line no-unused-vars -- la regla base de JS no entiende firmas de tipo
export type AlLeerCodigo = (codigo: string, detalle: DetalleLectura) => void

const ATRIBUTO_PERMITIR = 'data-lector-codigo'

function esEditable(el: EventTarget | null): el is HTMLElement {
  if (!(el instanceof HTMLElement)) return false
  if (el.isContentEditable) return true
  return el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT'
}

/**
 * La lógica sin Vue, para poder probarla con eventos sintéticos.
 */
export function crearDetectorLector(
  alLeer: AlLeerCodigo,
  opciones: OpcionesLector = {},
) {
  const minLargo = opciones.minLargo ?? 4
  const maxIntervalo = opciones.maxIntervaloMs ?? 50

  let bufer = ''
  let ultimo = 0

  function reiniciar(): void {
    bufer = ''
    ultimo = 0
  }

  function manejar(evento: KeyboardEvent): void {
    if (opciones.activo && !opciones.activo()) {
      reiniciar()
      return
    }

    if (evento.ctrlKey || evento.altKey || evento.metaKey) {
      reiniciar()
      return
    }

    const objetivo = evento.target
    const editable = esEditable(objetivo)
    if (editable && !objetivo.hasAttribute(ATRIBUTO_PERMITIR)) {
      reiniciar()
      return
    }

    const ahora = evento.timeStamp

    if (evento.key === 'Enter') {
      const esLectura = bufer.length >= minLargo && ahora - ultimo <= maxIntervalo
      const codigo = bufer
      reiniciar()

      if (!esLectura) return

      evento.preventDefault()
      evento.stopImmediatePropagation()
      alLeer(codigo, { campo: editable ? objetivo : null })
      return
    }

    // Shift, CapsLock, etc. llegan entre caracteres en códigos con letras.
    if (evento.key.length !== 1) return

    if (bufer && ahora - ultimo > maxIntervalo) bufer = ''
    bufer += evento.key
    ultimo = ahora
  }

  return { manejar, reiniciar }
}

/** Escucha el teclado mientras el componente está montado. */
export function useLectorCodigoBarras(
  alLeer: AlLeerCodigo,
  opciones: OpcionesLector = {},
) {
  const detector = crearDetectorLector(alLeer, opciones)

  onMounted(() => window.addEventListener('keydown', detector.manejar, true))
  onUnmounted(() => window.removeEventListener('keydown', detector.manejar, true))

  return detector
}
