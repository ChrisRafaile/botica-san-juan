import { describe, expect, it } from 'vitest'
import { calcularEncuadre, estandarizarImagen, quitarFondoPixeles } from '../imagenProducto'

/** Imagen RGBA de `ancho`×`alto` con un color por píxel según `pintar`. */
// eslint-disable-next-line no-unused-vars -- nombre de parámetro en un tipo
type Pintor = (x: number, y: number) => [number, number, number]

function imagen(ancho: number, alto: number, pintar: Pintor) {
  const datos = new Uint8ClampedArray(ancho * alto * 4)
  for (let y = 0; y < alto; y++) {
    for (let x = 0; x < ancho; x++) {
      const [r, g, b] = pintar(x, y)
      const i = (y * ancho + x) * 4
      datos.set([r, g, b, 255], i)
    }
  }
  return datos
}

const pixel = (datos: Uint8ClampedArray, ancho: number, x: number, y: number) =>
  Array.from(datos.slice((y * ancho + x) * 4, (y * ancho + x) * 4 + 3))

describe('calcularEncuadre', () => {
  it('una foto apaisada se centra con franjas arriba y abajo, sin deformarse', () => {
    expect(calcularEncuadre(800, 400)).toEqual({ x: 0, y: 150, ancho: 600, alto: 300 })
  })

  it('una foto vertical se centra con franjas a los lados', () => {
    expect(calcularEncuadre(300, 900)).toEqual({ x: 200, y: 0, ancho: 200, alto: 600 })
  })

  it('una foto pequeña también se escala al lienzo de 600', () => {
    expect(calcularEncuadre(150, 150)).toEqual({ x: 0, y: 0, ancho: 600, alto: 600 })
  })
})

describe('quitarFondoPixeles', () => {
  /* Fondo gris de mesa (180), caja azul de 20..79 × 30..69 con un texto
     blanco dentro (40..59 × 45..54) que NO debe tocarse. */
  const ANCHO = 100
  const ALTO = 100
  const escena = () =>
    imagen(ANCHO, ALTO, (x, y) => {
      const enCaja = x >= 20 && x < 80 && y >= 30 && y < 70
      const enTexto = x >= 40 && x < 60 && y >= 45 && y < 55
      if (enTexto) return [182, 182, 182] // parecido al fondo, pero dentro de la caja
      if (enCaja) return [20, 40, 160]
      return [180 + ((x + y) % 5), 180, 178] // fondo con algo de ruido
    })

  it('vuelve blanco el fondo y devuelve el rectángulo de la caja', () => {
    const datos = escena()
    const caja = quitarFondoPixeles(datos, ANCHO, ALTO)

    expect(caja).toEqual({ x: 20, y: 30, ancho: 60, alto: 40 })
    expect(pixel(datos, ANCHO, 2, 2)).toEqual([255, 255, 255])
    expect(pixel(datos, ANCHO, 95, 90)).toEqual([255, 255, 255])
    expect(pixel(datos, ANCHO, 25, 35)).toEqual([20, 40, 160])
  })

  it('no toca lo que hay dentro de la caja aunque se parezca al fondo', () => {
    const datos = escena()
    quitarFondoPixeles(datos, ANCHO, ALTO)
    expect(pixel(datos, ANCHO, 50, 50)).toEqual([182, 182, 182])
  })

  it('sin un fondo uniforme en el borde no modifica nada', () => {
    const datos = imagen(ANCHO, ALTO, (x, y) => [(x * 37) % 256, (y * 91) % 256, (x * y) % 256])
    const copia = datos.slice()

    expect(quitarFondoPixeles(datos, ANCHO, ALTO)).toBeNull()
    expect(datos).toEqual(copia)
  })

  it('una imagen de un solo color no se borra entera', () => {
    const datos = imagen(ANCHO, ALTO, () => [200, 200, 200])
    expect(quitarFondoPixeles(datos, ANCHO, ALTO)).toBeNull()
  })
})

describe('estandarizarImagen', () => {
  it('sin createImageBitmap avisa con un error para que se envíe el original', async () => {
    await expect(estandarizarImagen(new Blob(['x'], { type: 'image/png' }))).rejects.toThrow()
  })
})
