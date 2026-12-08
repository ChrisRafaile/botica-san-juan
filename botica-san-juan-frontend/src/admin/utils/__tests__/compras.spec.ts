import { describe, expect, it } from 'vitest'
import { precioPorUtilidad, totalesCabecera, utilidadPct } from '../compras'

/* Misma aritmética que CompraService::totalesCabecera() (CompraCabeceraTest). */
describe('totalesCabecera', () => {
  it('sin descuento, percepción ni flete el total es la suma de las líneas', () => {
    expect(totalesCabecera(118, 'pct', 0, 0, 0)).toEqual({ lineas: 118, descuento: 0, neto: 118, percepcion: 0, flete: 0, total: 118 })
  })

  it('descuento en %, percepción sobre el neto y flete aparte', () => {
    const t = totalesCabecera(200, 'pct', 10, 2, 15)
    expect(t.descuento).toBe(20)
    expect(t.neto).toBe(180)
    expect(t.percepcion).toBe(3.6)
    expect(t.total).toBe(198.6)
  })

  it('el descuento en soles nunca pasa del total de las líneas', () => {
    expect(totalesCabecera(50, 'monto', 80, 0, 0).descuento).toBe(50)
    expect(totalesCabecera(50, 'monto', 80, 0, 0).total).toBe(0)
  })

  it('valores vacíos o negativos cuentan como cero', () => {
    expect(totalesCabecera(100, 'pct', -5, Number.NaN, -3).total).toBe(100)
  })
})

describe('utilidad', () => {
  it('es el margen sobre el costo por unidad', () => {
    expect(utilidadPct(2, 3)).toBe(50)
    expect(utilidadPct(4, 3)).toBe(-25)
  })

  it('sin costo o sin precio no se puede calcular', () => {
    expect(utilidadPct(0, 3)).toBeNull()
    expect(utilidadPct(2, 0)).toBeNull()
  })

  it('en sentido inverso da el precio', () => {
    expect(precioPorUtilidad(2, 50)).toBe(3)
    expect(precioPorUtilidad(0.8547, 30)).toBe(1.11)
  })
})
