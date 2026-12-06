import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
const buscarEnCatalogoLocal = vi.fn()

vi.mock('@/services/api', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))
vi.mock('@/offline/catalogo', () => ({ buscarEnCatalogoLocal: (...a: unknown[]) => buscarEnCatalogoLocal(...a) }))

import { usePuntoVenta } from '../usePuntoVenta'

const producto = (id: number, codigo: string | null) => ({ id, nombre: `P${id}`, codigo_barras: codigo })

describe('usePuntoVenta.buscarPorCodigo', () => {
  beforeEach(() => {
    get.mockReset()
    buscarEnCatalogoLocal.mockReset()
    localStorage.clear()
  })

  it('pide al servidor la coincidencia exacta del código', async () => {
    get.mockResolvedValue({ data: { data: [producto(7, '7750182000123')] } })
    const { buscarPorCodigo } = usePuntoVenta()

    const hallado = await buscarPorCodigo(' 7750182000123 ')

    expect(get).toHaveBeenCalledWith('/pos/productos', {
      params: { codigo: '7750182000123', q: '7750182000123', limit: 50 },
    })
    expect(hallado?.id).toBe(7)
  })

  it('con un servidor antiguo descarta lo que solo coincide por nombre', async () => {
    get.mockResolvedValue({ data: { data: [producto(4, '111'), producto(5, '7750182000123')] } })
    const { buscarPorCodigo } = usePuntoVenta()

    expect((await buscarPorCodigo('7750182000123'))?.id).toBe(5)
  })

  it('devuelve null si el código no está registrado', async () => {
    get.mockResolvedValue({ data: { data: [] } })
    const { buscarPorCodigo } = usePuntoVenta()

    expect(await buscarPorCodigo('0000')).toBeNull()
  })

  it('sin red usa el catálogo local con coincidencia exacta', async () => {
    get.mockRejectedValue(new Error('Network Error'))
    buscarEnCatalogoLocal.mockResolvedValue([producto(1, '77501820001234'), producto(2, '7750182000123')])
    const { buscarPorCodigo } = usePuntoVenta()

    expect((await buscarPorCodigo('7750182000123'))?.id).toBe(2)
  })

  it('con preferirLocal no consulta al servidor', async () => {
    buscarEnCatalogoLocal.mockResolvedValue([producto(3, '123456')])
    const { buscarPorCodigo } = usePuntoVenta()

    expect((await buscarPorCodigo('123456', true))?.id).toBe(3)
    expect(get).not.toHaveBeenCalled()
  })

  it('un error del servidor (sesión, permisos) no se tapa con el catálogo local', async () => {
    get.mockRejectedValue({ response: { status: 401 } })
    const { buscarPorCodigo } = usePuntoVenta()

    await expect(buscarPorCodigo('123456')).rejects.toEqual({ response: { status: 401 } })
    expect(buscarEnCatalogoLocal).not.toHaveBeenCalled()
  })
})
