import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import EscanerCamara from '../components/EscanerCamara.vue'

vi.mock('../utils/decodificadorCodigos', () => ({
  crearDecodificador: async () => ({ motor: 'zxing', leer: async () => null }),
}))

function camaraSimulada() {
  const pista = { stop: vi.fn() }
  vi.stubGlobal('navigator', { ...navigator, mediaDevices: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [pista] }) } })
  vi.stubGlobal('isSecureContext', true)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined)
}

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('EscanerCamara: capturar foto del producto', () => {
  it('sin permitirFoto no ofrece el botón (punto de venta)', async () => {
    camaraSimulada()
    const w = mount(EscanerCamara, { props: { abierto: true }, global: { stubs: { Teleport: true } } })
    await flushPromises()
    expect(w.find('[data-prueba="capturar-foto-producto"]').exists()).toBe(false)
  })

  it('emite la foto del fotograma actual y sigue escaneando', async () => {
    camaraSimulada()
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage: vi.fn() } as never)
    vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(function (cb) {
      cb(new Blob(['jpg'], { type: 'image/jpeg' }))
    })
    vi.stubGlobal('URL', { ...URL, createObjectURL: () => 'blob:foto', revokeObjectURL: vi.fn() })

    const w = mount(EscanerCamara, { props: { abierto: true, permitirFoto: true }, global: { stubs: { Teleport: true } } })
    await flushPromises()
    Object.defineProperty(w.find('video').element, 'videoWidth', { value: 1280 })
    Object.defineProperty(w.find('video').element, 'videoHeight', { value: 720 })

    await w.find('[data-prueba="capturar-foto-producto"]').trigger('click')
    await flushPromises()

    const foto = w.emitted('foto')?.[0]?.[0] as File
    expect(foto.type).toBe('image/jpeg')
    expect(foto.name).toBe('foto-producto.jpg')
    expect(w.find('[data-prueba="foto-capturada"]').exists()).toBe(true)
    expect(w.emitted('close')).toBeUndefined()
    expect(w.find('[data-prueba="capturar-foto-producto"]').exists()).toBe(true)
  })
})
