import { afterEach, describe, expect, it, vi } from 'vitest'
import { crearConsenso } from '../consensoLectura'
import { crearDecodificador, FORMATOS_NATIVOS } from '../decodificadorCodigos'

describe('crearConsenso: confirmar un código antes de aceptarlo', () => {
  it('acepta solo con 3 lecturas iguales seguidas', () => {
    const c = crearConsenso(3, 1500)
    expect(c.registrar('7751234567890', 0).aceptado).toBeNull()
    expect(c.registrar('7751234567890', 100).aceptado).toBeNull()
    const r = c.registrar('7751234567890', 200)
    expect(r.aceptado).toBe('7751234567890')
    /* Tras aceptar, la racha vuelve a cero. */
    expect(c.estado(250)).toEqual({ aceptado: null, candidato: null, racha: 0 })
  })

  it('un código distinto reinicia la racha', () => {
    const c = crearConsenso(3, 1500)
    c.registrar('7751234567890', 0)
    c.registrar('7751234567890', 100)
    const distinto = c.registrar('7751234567896', 200)
    expect(distinto).toEqual({ aceptado: null, candidato: '7751234567896', racha: 1 })
    expect(c.registrar('7751234567890', 300).racha).toBe(1)
    expect(c.registrar('7751234567890', 400).aceptado).toBeNull()
    expect(c.registrar('7751234567890', 500).aceptado).toBe('7751234567890')
  })

  it('los fotogramas sin lectura no reinician la racha', () => {
    const c = crearConsenso(3, 1500)
    c.registrar('123', 0)
    c.registrar(null, 100)
    c.registrar('123', 200)
    c.registrar(null, 300)
    c.registrar('', 350)
    expect(c.registrar('123', 400).aceptado).toBe('123')
  })

  it('la racha caduca si pasan más de 1,5 s sin repetir el código', () => {
    const c = crearConsenso(3, 1500)
    c.registrar('123', 0)
    c.registrar('123', 1000)
    /* Fotogramas vacíos mientras tanto: no renuevan el plazo. */
    c.registrar(null, 2000)
    expect(c.estado(2600).racha).toBe(0)
    const tras = c.registrar('123', 2700)
    expect(tras).toEqual({ aceptado: null, candidato: '123', racha: 1 })
  })

  it('dentro del plazo la racha sigue viva y el estado la informa', () => {
    const c = crearConsenso(3, 1500)
    c.registrar('123', 0)
    c.registrar('123', 1400)
    expect(c.estado(1500)).toEqual({ aceptado: null, candidato: '123', racha: 2 })
    expect(c.registrar('123', 2800).aceptado).toBe('123')
  })

  it('reiniciar() descarta la racha en curso', () => {
    const c = crearConsenso(2, 1500)
    c.registrar('abc', 0)
    c.reiniciar()
    expect(c.registrar('abc', 10).aceptado).toBeNull()
    expect(c.registrar('abc', 20).aceptado).toBe('abc')
  })
})

describe('decodificador: solo formatos de envase', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('pide al BarcodeDetector nativo solo EAN-13, EAN-8, UPC-A, UPC-E y Code 128', async () => {
    expect(FORMATOS_NATIVOS).toEqual(['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128'])

    const opcionesRecibidas: { formats?: string[] }[] = []
    class DetectorFalso {
      static getSupportedFormats = async () => ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf', 'qr_code']
      constructor(opciones: { formats?: string[] }) {
        opcionesRecibidas.push(opciones)
      }
      async detect() {
        return [{ rawValue: ' 7751234567890 ' }]
      }
    }
    vi.stubGlobal('BarcodeDetector', DetectorFalso)

    const decodificador = await crearDecodificador()
    expect(decodificador.motor).toBe('nativo')
    expect(opcionesRecibidas[0]?.formats).toEqual(['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128'])
    expect(await decodificador.leer(document.createElement('canvas'))).toBe('7751234567890')
  })
})
