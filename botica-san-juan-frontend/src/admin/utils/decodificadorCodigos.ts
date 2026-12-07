/**
 * Lectura de códigos de barras desde la cámara o una foto.
 *
 * 1. `BarcodeDetector` nativo cuando existe (Chromium en Android, macOS y
 *    ChromeOS). Es rápido y no descarga nada.
 * 2. Si no, ZXing en JavaScript puro. Chromium y WebView2 en Windows NO traen
 *    `BarcodeDetector`, así que en la caja y en las laptops este es el camino
 *    habitual. Se importa bajo demanda: no pesa en el paquete de quien nunca
 *    abre la cámara, y no necesita red (sirve en la app de escritorio).
 */

/**
 * Formatos que se aceptan por cámara: EAN/UPC de los envases y Code 128 de
 * las etiquetas internas. Nada más, a propósito.
 *
 * Antes se aceptaban también Code 39, ITF y QR. Cada formato extra es una
 * forma más de «leer» algo que no es el código del producto: el texto de un
 * QR de la caja, o un ITF fantasma sacado de las rayas de un fondo. Ninguna
 * pantalla usa esos formatos por cámara (el lector USB del mostrador va por
 * teclado y no pasa por aquí).
 */
export const FORMATOS_NATIVOS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128']

type Fuente = HTMLVideoElement | HTMLCanvasElement | HTMLImageElement

export interface Decodificador {
  motor: 'nativo' | 'zxing'
  /** Devuelve el texto del código, o null si en esta imagen no hay ninguno. */
  // eslint-disable-next-line no-unused-vars -- la regla base de JS no entiende firmas de tipo
  leer(fuente: Fuente): Promise<string | null>
}

interface BarcodeDetectorNativo {
  // eslint-disable-next-line no-unused-vars -- la regla base de JS no entiende firmas de tipo
  detect(fuente: Fuente): Promise<{ rawValue: string }[]>
}
interface ConstructorBarcodeDetector {
  // eslint-disable-next-line no-unused-vars -- la regla base de JS no entiende firmas de tipo
  new (opciones?: { formats?: string[] }): BarcodeDetectorNativo
  getSupportedFormats?: () => Promise<string[]>
}

async function detectorNativo(): Promise<Decodificador | null> {
  const Constructor = (globalThis as { BarcodeDetector?: ConstructorBarcodeDetector }).BarcodeDetector
  if (!Constructor) return null

  try {
    const soportados = (await Constructor.getSupportedFormats?.()) ?? FORMATOS_NATIVOS
    const formatos = FORMATOS_NATIVOS.filter((f) => soportados.includes(f))
    if (!formatos.includes('ean_13')) return null

    const detector = new Constructor({ formats: formatos })
    return {
      motor: 'nativo',
      async leer(fuente) {
        const hallados = await detector.detect(fuente)
        return hallados[0]?.rawValue?.trim() || null
      },
    }
  } catch {
    return null
  }
}

/** Ancho al que se reduce cada cuadro: de sobra para un EAN-13 y rápido. */
const ANCHO_ANALISIS = 800

async function detectorZxing(): Promise<Decodificador> {
  const {
    BarcodeFormat, BinaryBitmap, DecodeHintType, HTMLCanvasElementLuminanceSource,
    HybridBinarizer, MultiFormatReader,
  } = await import('@zxing/library')

  const lector = new MultiFormatReader()
  const pistas = new Map<number, unknown>()
  pistas.set(DecodeHintType.POSSIBLE_FORMATS, [
    BarcodeFormat.EAN_13, BarcodeFormat.EAN_8, BarcodeFormat.UPC_A, BarcodeFormat.UPC_E,
    BarcodeFormat.CODE_128,
  ])
  pistas.set(DecodeHintType.TRY_HARDER, true)
  lector.setHints(pistas as Map<never, unknown>)

  const lienzo = document.createElement('canvas')
  const contexto = lienzo.getContext('2d', { willReadFrequently: true })

  return {
    motor: 'zxing',
    async leer(fuente) {
      const anchoOriginal = fuente instanceof HTMLVideoElement ? fuente.videoWidth
        : fuente instanceof HTMLImageElement ? fuente.naturalWidth : fuente.width
      const altoOriginal = fuente instanceof HTMLVideoElement ? fuente.videoHeight
        : fuente instanceof HTMLImageElement ? fuente.naturalHeight : fuente.height
      if (!contexto || !anchoOriginal || !altoOriginal) return null

      const escala = Math.min(1, ANCHO_ANALISIS / anchoOriginal)
      lienzo.width = Math.round(anchoOriginal * escala)
      lienzo.height = Math.round(altoOriginal * escala)
      contexto.drawImage(fuente, 0, 0, lienzo.width, lienzo.height)

      try {
        const mapa = new BinaryBitmap(new HybridBinarizer(new HTMLCanvasElementLuminanceSource(lienzo)))
        return lector.decodeWithState(mapa).getText().trim() || null
      } catch {
        // NotFoundException y compañía: en este cuadro no hay código legible.
        return null
      } finally {
        lector.reset()
      }
    },
  }
}

export async function crearDecodificador(): Promise<Decodificador> {
  return (await detectorNativo()) ?? detectorZxing()
}
