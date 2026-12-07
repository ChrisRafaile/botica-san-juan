import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import EscanerCamara from '../components/EscanerCamara.vue'
import ProductModal from '../components/ProductModal.vue'

/* Lecturas que devolverá el decodificador simulado, una por fotograma. */
let lecturas: (string | null)[] = []
vi.mock('../utils/decodificadorCodigos', () => ({
  crearDecodificador: async () => ({
    motor: 'zxing',
    leer: async () => (lecturas.length ? lecturas.shift()! : null),
  }),
}))

function camaraSimulada() {
  const pista = { stop: vi.fn() }
  vi.stubGlobal('navigator', { ...navigator, mediaDevices: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [pista] }) } })
  vi.stubGlobal('isSecureContext', true)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined)
  /* El escáner solo analiza un video con datos (readyState ≥ 2). */
  vi.spyOn(HTMLMediaElement.prototype, 'readyState', 'get').mockReturnValue(4)
}

/** Avanza un fotograma de análisis (la pausa entre cuadros es de 150 ms). */
async function siguienteFotograma() {
  await vi.advanceTimersByTimeAsync(160)
  await flushPromises()
}

beforeEach(() => {
  setActivePinia(createPinia())
  lecturas = []
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('EscanerCamara: consenso de 3 lecturas', () => {
  it('no entrega el código hasta leerlo igual 3 veces y muestra «Confirmando…» mientras tanto', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
    camaraSimulada()
    lecturas = ['7751234567890', null, '7751234567890', '7751234567890']

    const w = mount(EscanerCamara, { props: { abierto: true }, global: { stubs: { Teleport: true } } })
    await flushPromises()

    /* Primer fotograma: una lectura, racha 1/3. */
    expect(w.emitted('leido')).toBeUndefined()
    expect(w.find('[data-prueba="confirmando-lectura"]').text()).toContain('1/3')

    await siguienteFotograma() // sin lectura: no reinicia
    expect(w.find('[data-prueba="confirmando-lectura"]').text()).toContain('1/3')
    await siguienteFotograma()
    expect(w.find('[data-prueba="confirmando-lectura"]').text()).toContain('2/3')
    expect(w.emitted('leido')).toBeUndefined()

    await siguienteFotograma()
    expect(w.emitted('leido')?.[0]).toEqual(['7751234567890'])
  })

  it('una lectura distinta reinicia la racha', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
    camaraSimulada()
    lecturas = ['111', '111', '222', '111', '111']

    const w = mount(EscanerCamara, { props: { abierto: true }, global: { stubs: { Teleport: true } } })
    await flushPromises()
    for (let i = 0; i < 4; i++) await siguienteFotograma()

    expect(w.emitted('leido')).toBeUndefined()
    expect(w.find('[data-prueba="confirmando-lectura"]').text()).toContain('2/3')
  })
})

const productoConCodigo = {
  id: 3,
  nombre: 'PARACETAMOL 500MG',
  concentracion: '500 mg',
  adicional: '',
  laboratorio: 'PORTUGAL',
  presentacion: 'Caja x 100',
  tipo: 'CAJA',
  categoria_id: null,
  subcategoria_id: null,
  requiere_receta: false,
  venta_fraccionada: false,
  stock: 12,
  precio: '8.50',
  codigo_barras: '7751234567890',
  imagen: 'images/default_image.png',
}

describe('ProductModal: botón Re-escanear', () => {
  it('vacía el código y abre el escáner de cámara del modal', async () => {
    const w = mount(ProductModal, {
      props: {
        isOpen: true,
        categories: [],
        subcategories: [],
        product: productoConCodigo as never,
      },
      global: { stubs: { Teleport: true, PhotoCapture: true, EscanerCamara: true } },
    })
    await flushPromises()

    const campo = w.find<HTMLInputElement>('[data-prueba="campo-codigo-barras"]')
    expect(campo.element.value).toBe('7751234567890')
    expect(w.findComponent(EscanerCamara).props('abierto')).toBe(false)

    await w.find('[data-prueba="reescanear-codigo"]').trigger('click')

    expect(campo.element.value).toBe('')
    expect(w.findComponent(EscanerCamara).props('abierto')).toBe(true)
    /* Sin código ya no hay nada que re-escanear. */
    expect(w.find('[data-prueba="reescanear-codigo"]').exists()).toBe(false)
  })

  it('en solo lectura no aparece', async () => {
    const w = mount(ProductModal, {
      props: {
        isOpen: true,
        readonly: true,
        categories: [],
        subcategories: [],
        product: productoConCodigo as never,
      },
      global: { stubs: { Teleport: true, PhotoCapture: true, EscanerCamara: true } },
    })
    await flushPromises()
    expect(w.find('[data-prueba="reescanear-codigo"]').exists()).toBe(false)
  })
})
