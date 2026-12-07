import { describe, expect, it } from 'vitest'
import { encabezadoEmisor, lineasEncabezadoNativo } from '../comprobante'

const EMISOR = {
  ruc: '10075148297',
  razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
  nombre_comercial: 'BOTICAS SAN JUAN',
  direccion: 'AV. SANTA ROSA 103 URB. LOS PINOS S.J.L. LIMA LIMA',
  telefono: '963341343',
  email: 'boticassanjuan16@gmail.com',
}

const ORDEN_SYSVGES = [
  'BOTICAS SAN JUAN',
  'Venta de Productos Farmacéuticos y de Tocador de Calidad y Garantía',
  'RAFAILE ORUE RUTHERFORD LINCOLN',
  'AV. SANTA ROSA 103 URB. LOS PINOS S.J.L. LIMA LIMA',
  'Telefono: 963341343 Correo: boticassanjuan16@gmail.com',
  'R.U.C.: 10075148297',
]

describe('encabezado del ticket igual a SYSVGES', () => {
  it('imprime las seis líneas en el orden del sistema anterior', () => {
    expect(encabezadoEmisor(EMISOR).map((l) => l.texto)).toEqual(ORDEN_SYSVGES)
  })

  it('sin correo deja solo el teléfono y sin datos cae a los oficiales', () => {
    expect(encabezadoEmisor({ ...EMISOR, email: '' })[4]?.texto).toBe('Telefono: 963341343')
    const minimo = encabezadoEmisor({}).map((l) => l.texto)
    expect(minimo[0]).toBe('BOTICAS SAN JUAN')
    expect(minimo.at(-1)).toBe('R.U.C.: 10075148297')
  })

  it('en ESC/POS el nombre va a doble ancho y el resto centrado, en el mismo orden', () => {
    const lineas = lineasEncabezadoNativo(EMISOR, 48)
    expect(lineas[0]).toMatchObject({ texto: 'BOTICAS SAN JUAN', doble: true, negrita: true })
    const unidas = lineas.map((l) => l.texto).join(' ')
    let desde = 0
    for (const parte of ORDEN_SYSVGES.slice(1)) {
      const primeraPalabra = parte.split(' ')[0] ?? ''
      const pos = unidas.indexOf(primeraPalabra, desde)
      expect(pos).toBeGreaterThanOrEqual(desde)
      desde = pos
    }
    expect(lineas.every((l) => l.alineacion === 'centro')).toBe(true)
  })
})
