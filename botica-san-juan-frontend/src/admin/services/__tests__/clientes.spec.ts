import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@/services/api', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { consultarDocumento, mensajeConsulta, rucValido, tipoConsultable } from '../clientes'

describe('clientes de mostrador', () => {
  beforeEach(() => get.mockReset())

  it('8 dígitos es DNI, 11 es RUC, lo demás no se consulta', () => {
    expect(tipoConsultable('4567 8912')).toBe('dni')
    expect(tipoConsultable('20100070970')).toBe('ruc')
    expect(tipoConsultable('1234567')).toBeNull()
  })

  it('valida el dígito verificador del RUC', () => {
    expect(rucValido('20100070970')).toBe(true)
    expect(rucValido('20100070971')).toBe(false)
    expect(rucValido('30100070970')).toBe(false)
  })

  it('consulta por el backend y sin avisos globales', async () => {
    get.mockResolvedValue({ data: { data: { numero_documento: '20100070970', nombre: 'X SAC', fuente: 'sunat' } } })

    const r = await consultarDocumento('ruc', '20100070970')

    expect(get).toHaveBeenCalledWith('/clientes/consultar/ruc/20100070970', { headers: { 'X-Silenciar-Aviso': '1' } })
    expect(r.nombre).toBe('X SAC')
  })

  it('el mensaje del servidor llega tal cual (p. ej. falta el token)', () => {
    const error = { response: { status: 503, data: { message: 'La consulta a RENIEC / SUNAT no está configurada (falta DECOLECTA_TOKEN).' } } }
    expect(mensajeConsulta(error)).toContain('DECOLECTA_TOKEN')
    expect(mensajeConsulta(new Error('red'))).toContain('Sin conexión')
  })
})
