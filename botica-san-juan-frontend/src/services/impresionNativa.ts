/**
 * Puente de impresión entre el POS y la aplicación de escritorio.
 * ---------------------------------------------------------------------------
 * POR QUÉ EXISTE
 *
 * En el navegador, imprimir un ticket pasa por `window.print()`: diálogo,
 * márgenes de página y un controlador que rasteriza HTML para un rollo de
 * 80 mm. Sale, pero lento, con el QR borroso y sin corte de papel.
 *
 * En la app de escritorio (Tauri) el ticket se manda a la ticketera en bytes
 * ESC/POS, en modo RAW y sin diálogo: letra de la impresora, QR nativo y
 * corte. Este módulo decide cuál de los dos caminos tomar, de modo que el POS
 * llame siempre a la misma función y funcione igual en Vercel y en la caja.
 *
 * El contrato `TicketTermico` está duplicado en Rust
 * (`src-tauri/src/impresion/escpos.rs`). Cambiar un campo aquí sin cambiarlo
 * allí rompe la deserialización y el comando devuelve error.
 */

export type AlineacionTicket = 'izquierda' | 'centro' | 'derecha'

export interface LineaTicket {
  texto: string
  alineacion?: AlineacionTicket
  negrita?: boolean
  doble?: boolean
}

export interface TicketTermico {
  ancho: '80mm' | '58mm'
  /** 48 para 80 mm (576 puntos / 12), 32 para 58 mm (384 puntos). */
  columnas: number
  /** Ya cortadas a `columnas`: Rust no vuelve a partir el texto. */
  lineas: LineaTicket[]
  /** Cadena SUNAT; la impresora dibuja el QR centrado. */
  qr?: string | null
  /** Se imprime después del QR. */
  pie?: LineaTicket[]
  /** Por omisión true. */
  cortar?: boolean
}

export interface ImpresorasDisponibles {
  nombres: string[]
  predeterminada: string | null
}

export interface OpcionesImpresion {
  /** Cola de Windows. Sin ella se usa la predeterminada del equipo. */
  impresora?: string | null
  /**
   * HTML del ticket para imprimirlo sin el resto de la pantalla. En el
   * navegador es el camino normal; en escritorio, el respaldo cuando la
   * ticketera falla. Puede ser una función para no armarlo (QR incluido) si
   * no hace falta.
   */
  html?: string | (() => string | Promise<string>)
  /**
   * En escritorio, si la ticketera falla y hay `html`, se abre la vista de
   * impresión y se llama con el mensaje exacto del error para avisarlo.
   */
  // eslint-disable-next-line no-unused-vars
  alUsarRespaldo?: (motivo: string) => void
}

/** `nativo`: ticketera. `navegador`: diálogo web. `respaldo`: falló la ticketera y se abrió el diálogo. */
export type ViaImpresion = 'nativo' | 'navegador' | 'respaldo'

/**
 * Texto legible de un error de impresión. `invoke` de Tauri rechaza con el
 * texto que devolvió Rust, no con un `Error`, así que `error.message` no sirve.
 */
export function mensajeDeError(error: unknown): string {
  if (typeof error === 'string') return error
  if (error instanceof Error) return error.message
  const respuesta = (error as { response?: { data?: { message?: unknown } } } | null)?.response?.data?.message
  if (typeof respuesta === 'string') return respuesta
  const mensaje = (error as { message?: unknown } | null)?.message
  return typeof mensaje === 'string' ? mensaje : ''
}

/**
 * ¿Corre dentro de la app de escritorio?
 *
 * Tauri inyecta `__TAURI_INTERNALS__` antes de que cargue la página. Se mira
 * eso y no el user agent porque el WebView2 de Windows se presenta como un
 * Edge cualquiera.
 */
export function esEscritorio(): boolean {
  return typeof window !== 'undefined' && '__TAURI_INTERNALS__' in window
}

/**
 * `invoke` se importa bajo demanda: en el navegador el módulo de Tauri no
 * sirve de nada y así no entra en el paquete que descarga cada visitante.
 */
async function invocar<T>(comando: string, argumentos?: Record<string, unknown>): Promise<T> {
  const { invoke } = await import('@tauri-apps/api/core')
  return invoke<T>(comando, argumentos)
}

/** Colas de impresión del equipo. En el navegador no hay forma de saberlo. */
export async function listarImpresoras(): Promise<ImpresorasDisponibles> {
  if (!esEscritorio()) return { nombres: [], predeterminada: null }

  const lista = await invocar<{ nombres: string[]; predeterminada?: string | null }>('listar_impresoras')
  return { nombres: lista.nombres, predeterminada: lista.predeterminada ?? null }
}

/**
 * Imprime el ticket por el mejor camino disponible y dice cuál usó.
 *
 * En escritorio, si la ticketera falla (por ejemplo, la cola configurada no
 * está instalada en este equipo) y hay `html`, se abre la vista de impresión
 * para previsualizarlo o guardarlo en PDF, y `alUsarRespaldo` recibe el
 * mensaje exacto de Rust. Nunca en silencio: un ticket que no sale por la
 * ticketera tiene que notarse. Sin `html`, el error se propaga tal cual.
 */
export async function imprimirTicketTermico(
  ticket: TicketTermico,
  opciones: OpcionesImpresion = {},
): Promise<ViaImpresion> {
  if (esEscritorio()) {
    try {
      await invocar<void>('imprimir_ticket_termico', {
        impresora: opciones.impresora ?? null,
        ticket,
      })
      return 'nativo'
    } catch (error) {
      if (!opciones.html) throw error
      opciones.alUsarRespaldo?.(mensajeDeError(error) || 'La ticketera no respondió.')
      const html = typeof opciones.html === 'function' ? await opciones.html() : opciones.html
      await imprimirHtmlAislado(html)
      return 'respaldo'
    }
  }

  if (opciones.html) {
    // Un HTML ya armado se imprime sin esperar: el iframe entra en el mismo turno.
    await imprimirHtmlAislado(typeof opciones.html === 'function' ? await opciones.html() : opciones.html)
  } else {
    window.print()
  }
  return 'navegador'
}


/**
 * Imprime un HTML suelto en un iframe oculto.
 *
 * Así el diálogo muestra solo el ticket y no la pantalla del POS detrás, sin
 * abrir ventanas emergentes que el navegador podría bloquear.
 */
function imprimirHtmlAislado(html: string): Promise<void> {
  return new Promise((resolver, rechazar) => {
    const marco = document.createElement('iframe')
    marco.setAttribute('aria-hidden', 'true')
    marco.tabIndex = -1
    marco.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden'

    const retirar = () => setTimeout(() => marco.remove(), 1000)

    marco.onload = () => {
      // Algunos navegadores disparan `load` dos veces (primero el
      // about:blank inicial y luego el srcdoc): sin esto el cajero vería el
      // diálogo de impresión repetido.
      marco.onload = null
      const ventana = marco.contentWindow
      if (!ventana) {
        marco.remove()
        rechazar(new Error('No se pudo preparar la impresión del ticket.'))
        return
      }
      try {
        ventana.focus()
        // `print()` bloquea hasta que se cierra el diálogo en casi todos los
        // navegadores; se retira el marco un poco después por los que no.
        ventana.print()
        resolver()
      } catch (error) {
        rechazar(error instanceof Error ? error : new Error(String(error)))
      } finally {
        retirar()
      }
    }

    marco.srcdoc = html
    document.body.appendChild(marco)
  })
}
