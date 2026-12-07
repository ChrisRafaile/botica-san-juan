/**
 * Estándar de las fotos del catálogo: lienzo cuadrado de 600×600 px, fondo
 * blanco puro, la foto centrada y escalada para caber (sin deformar ni
 * recortar) y exportada como WebP con calidad 82 %.
 *
 * Se aplica en el navegador antes de enviar, así una foto de celular de 4 MB
 * viaja como un WebP de unas decenas de KB. El servidor repite la
 * estandarización si algo llega sin ella (ver EstandarizadorImagenProducto).
 *
 * «Quitar fondo» es una utilidad propia y ligera, no un modelo de IA: rellena
 * desde los bordes de la foto los píxeles parecidos al color del fondo y los
 * vuelve blancos. Lo que está dentro de la caja del medicamento no se toca,
 * porque el relleno solo avanza por píxeles conectados con el borde que se
 * parecen al fondo: textos, códigos y logos quedan intactos. Se descartó
 * @imgly/background-removal: es AGPL, descarga un modelo de ~80 MB desde su
 * CDN (bloqueado por la CSP de la app de escritorio) y puede comerse bordes
 * de la caja.
 */

export const LADO_ESTANDAR = 600
export const CALIDAD_WEBP = 0.82

/** Lado máximo con el que se trabaja al quitar el fondo (rendimiento). */
const LADO_TRABAJO = 1200

export interface Encuadre {
  x: number
  y: number
  ancho: number
  alto: number
}

/** Posición y tamaño de la foto dentro del lienzo cuadrado, sin deformarla. */
export function calcularEncuadre(ancho: number, alto: number, lado = LADO_ESTANDAR): Encuadre {
  const escala = Math.min(lado / ancho, lado / alto)
  const w = Math.max(1, Math.round(ancho * escala))
  const h = Math.max(1, Math.round(alto * escala))
  return { x: Math.floor((lado - w) / 2), y: Math.floor((lado - h) / 2), ancho: w, alto: h }
}

/**
 * Vuelve blanco el fondo conectado con los bordes de la imagen.
 *
 * El color de fondo es la mediana de los píxeles del borde; se rellena por
 * anchura desde cada píxel del borde que se le parezca (distancia RGB menor
 * que `tolerancia`). Devuelve el rectángulo que ocupa lo que queda (el
 * producto) o null si no hay un fondo uniforme que quitar, o si quitarlo se
 * llevaría casi toda la imagen: en ese caso no modifica nada.
 */
export function quitarFondoPixeles(
  datos: Uint8ClampedArray,
  ancho: number,
  alto: number,
  tolerancia = 42,
): Encuadre | null {
  const total = ancho * alto
  if (total === 0) return null

  const borde: number[] = []
  for (let x = 0; x < ancho; x++) borde.push(x, (alto - 1) * ancho + x)
  for (let y = 1; y < alto - 1; y++) borde.push(y * ancho, y * ancho + ancho - 1)

  const mediana = (canal: number) => {
    const valores = borde.map((p) => datos[p * 4 + canal]!).sort((a, b) => a - b)
    return valores[valores.length >> 1]!
  }
  const fondo = [mediana(0), mediana(1), mediana(2)] as const
  const limite = tolerancia * tolerancia

  const pareceFondo = (p: number) => {
    const i = p * 4
    if (datos[i + 3]! < 16) return true // transparente
    const dr = datos[i]! - fondo[0]
    const dg = datos[i + 1]! - fondo[1]
    const db = datos[i + 2]! - fondo[2]
    return dr * dr + dg * dg + db * db <= limite
  }

  /* Si el borde no es mayoritariamente de un color, no hay fondo uniforme. */
  const bordeFondo = borde.filter(pareceFondo).length
  if (bordeFondo < borde.length * 0.6) return null

  const esFondo = new Uint8Array(total)
  const cola = new Int32Array(total)
  let inicio = 0
  let fin = 0
  for (const p of borde) {
    if (!esFondo[p] && pareceFondo(p)) {
      esFondo[p] = 1
      cola[fin++] = p
    }
  }
  while (inicio < fin) {
    const p = cola[inicio++]!
    const x = p % ancho
    const vecinos = [x > 0 ? p - 1 : -1, x < ancho - 1 ? p + 1 : -1, p - ancho, p + ancho]
    for (const v of vecinos) {
      if (v >= 0 && v < total && !esFondo[v] && pareceFondo(v)) {
        esFondo[v] = 1
        cola[fin++] = v
      }
    }
  }

  /* Más del 97 % sería "borrar la foto", y menos del 3 % no es un fondo. */
  if (fin > total * 0.97 || fin < total * 0.03) return null

  let minX = ancho
  let minY = alto
  let maxX = -1
  let maxY = -1
  for (let p = 0; p < total; p++) {
    const i = p * 4
    if (esFondo[p]) {
      datos[i] = 255
      datos[i + 1] = 255
      datos[i + 2] = 255
      datos[i + 3] = 255
    } else {
      const x = p % ancho
      const y = (p - x) / ancho
      if (x < minX) minX = x
      if (x > maxX) maxX = x
      if (y < minY) minY = y
      if (y > maxY) maxY = y
    }
  }
  if (maxX < 0) return null

  return { x: minX, y: minY, ancho: maxX - minX + 1, alto: maxY - minY + 1 }
}

export interface ResultadoEstandarizacion {
  archivo: File
  /** true si se pidió quitar el fondo y se pudo. */
  fondoQuitado: boolean
}

function lienzo(ancho: number, alto: number): [HTMLCanvasElement, CanvasRenderingContext2D] {
  const canvas = document.createElement('canvas')
  canvas.width = ancho
  canvas.height = alto
  const ctx = canvas.getContext('2d', { willReadFrequently: true })
  if (!ctx) throw new Error('Este navegador no permite procesar imágenes.')
  return [canvas, ctx]
}

function aBlob(canvas: HTMLCanvasElement): Promise<Blob> {
  return new Promise((resolver, rechazar) => {
    canvas.toBlob(
      (blob) => (blob && blob.type === 'image/webp' ? resolver(blob) : rechazar(new Error('Sin soporte para WebP.'))),
      'image/webp',
      CALIDAD_WEBP,
    )
  })
}

function nombreWebp(nombre: string | undefined): string {
  const base = (nombre || 'producto').replace(/\.[^.]+$/, '').replace(/[^\w.-]+/g, '-').slice(0, 60)
  return `${base || 'producto'}.webp`
}

/**
 * Convierte la foto al estándar del catálogo. Lanza un error si el navegador
 * no puede procesarla (sin canvas o sin WebP): quien llama decide si envía el
 * original y deja que el servidor la estandarice.
 */
export async function estandarizarImagen(
  origen: Blob,
  opciones: { quitarFondo?: boolean; nombre?: string } = {},
): Promise<ResultadoEstandarizacion> {
  if (typeof createImageBitmap !== 'function') {
    throw new Error('Este navegador no permite procesar imágenes.')
  }

  /* `from-image` aplica la orientación EXIF de las fotos de celular. */
  const mapa = await createImageBitmap(origen, { imageOrientation: 'from-image' })
  try {
    let fuente: CanvasImageSource = mapa
    let recorte: Encuadre = { x: 0, y: 0, ancho: mapa.width, alto: mapa.height }
    let fondoQuitado = false

    if (opciones.quitarFondo) {
      const escala = Math.min(1, LADO_TRABAJO / Math.max(mapa.width, mapa.height))
      const w = Math.max(1, Math.round(mapa.width * escala))
      const h = Math.max(1, Math.round(mapa.height * escala))
      const [trabajo, ctx] = lienzo(w, h)
      ctx.fillStyle = '#FFFFFF'
      ctx.fillRect(0, 0, w, h)
      ctx.drawImage(mapa, 0, 0, w, h)
      const pixeles = ctx.getImageData(0, 0, w, h)
      const producto = quitarFondoPixeles(pixeles.data, w, h)
      if (producto) {
        ctx.putImageData(pixeles, 0, 0)
        /* Un pequeño margen blanco alrededor de la caja, como en las fotos del catálogo. */
        const margen = Math.round(Math.max(producto.ancho, producto.alto) * 0.04)
        const x = Math.max(0, producto.x - margen)
        const y = Math.max(0, producto.y - margen)
        recorte = {
          x,
          y,
          ancho: Math.min(w, producto.x + producto.ancho + margen) - x,
          alto: Math.min(h, producto.y + producto.alto + margen) - y,
        }
        fuente = trabajo
        fondoQuitado = true
      }
    }

    const [final, ctx] = lienzo(LADO_ESTANDAR, LADO_ESTANDAR)
    ctx.fillStyle = '#FFFFFF'
    ctx.fillRect(0, 0, LADO_ESTANDAR, LADO_ESTANDAR)
    ctx.imageSmoothingEnabled = true
    ctx.imageSmoothingQuality = 'high'
    const destino = calcularEncuadre(recorte.ancho, recorte.alto)
    ctx.drawImage(fuente, recorte.x, recorte.y, recorte.ancho, recorte.alto, destino.x, destino.y, destino.ancho, destino.alto)

    const blob = await aBlob(final)
    return { archivo: new File([blob], nombreWebp(opciones.nombre), { type: 'image/webp' }), fondoQuitado }
  } finally {
    mapa.close()
  }
}
