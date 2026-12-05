import { describe, expect, it } from 'vitest'
import { motivoNoEmitible, puedeFactura, tieneRuc } from '../comprobante'

const base = { tipoDocumento: 'sin_documento', documento: '', nombre: '', total: 10 }

describe('reglas de comprobante del POS', () => {
  it('boleta sin documento es válida hasta S/ 700', () => {
    expect(motivoNoEmitible({ ...base, tipo: 'boleta', total: 700 })).toBeNull()
  })

  it('boleta de más de S/ 700 exige documento', () => {
    expect(motivoNoEmitible({ ...base, tipo: 'boleta', total: 700.01 })).toMatch(/exige el documento/)
    expect(motivoNoEmitible({ ...base, tipo: 'boleta', total: 900, tipoDocumento: 'dni', documento: '45678912' })).toBeNull()
  })

  it('factura exige RUC de 11 dígitos y razón social', () => {
    expect(motivoNoEmitible({ ...base, tipo: 'factura' })).toMatch(/RUC/)
    expect(motivoNoEmitible({ ...base, tipo: 'factura', tipoDocumento: 'ruc', documento: '20123456789' }))
      .toMatch(/razón social/)
    expect(motivoNoEmitible({
      ...base, tipo: 'factura', tipoDocumento: 'ruc', documento: '20123456789', nombre: 'CLINICA SAC',
    })).toBeNull()
  })

  it('un DNI o C.E. con 11 caracteres no cuentan como RUC', () => {
    expect(tieneRuc('dni', '20123456789')).toBe(false)
    expect(tieneRuc('ce', '20123456789')).toBe(false)
    expect(tieneRuc('ruc', '20123456789')).toBe(true)
    expect(tieneRuc('ruc', '2012345678')).toBe(false)
  })

  it('el botón Factura solo se habilita con RUC y nombre', () => {
    expect(puedeFactura({ tipoDocumento: 'ruc', documento: '20123456789', nombre: '' })).toBe(false)
    expect(puedeFactura({ tipoDocumento: 'ruc', documento: '20123456789', nombre: 'X SAC' })).toBe(true)
  })
})
