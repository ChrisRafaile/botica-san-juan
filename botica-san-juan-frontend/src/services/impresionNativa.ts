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
  /** Solo web: HTML del ticket para imprimirlo sin el resto de la pantalla. */
  html?: string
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
 * En escritorio los errores se propagan tal cual (vienen redactados en
 * castellano desde Rust: «No se encontró la impresora…»): quien llama decide
 * si avisa al cajero o reintenta. NO se cae en silencio a `window.print()`,
 * porque un ticket que no sale por la ticketera tiene que notarse.
 */
export async function imprimirTicketTermico(
  ticket: TicketTermico,
  opciones: OpcionesImpresion = {},
): Promise<'nativo' | 'navegador'> {
  if (esEscritorio()) {
    await invocar<void>('imprimir_ticket_termico', {
      impresora: opciones.impresora ?? null,
      ticket,
    })
    return 'nativo'
  }

  if (opciones.html) {
    await imprimirHtmlAislado(opciones.html)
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
