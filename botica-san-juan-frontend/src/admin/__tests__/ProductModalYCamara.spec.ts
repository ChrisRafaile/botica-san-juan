import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import api from '@/services/api'
import ProductModal from '../components/ProductModal.vue'
import PhotoCapture from '@/components/PhotoCapture.vue'

const producto = {
  id: 7,
  nombre: 'JARABE PARA LA TOS 120ML',
  concentracion: '15 mg/5 mL',
  adicional: '',
  laboratorio: 'PORTUGAL',
  presentacion: 'Frasco 120 mL',
  tipo: 'FRASCO',
  categoria_id: null,
  subcategoria_id: null,
  requiere_receta: false,
  venta_fraccionada: false,
  stock: 12,
  precio: '8.50',
  imagen: 'images/default_image.png',
}

const montarModal = (prod: Record<string, unknown> = producto) => mount(ProductModal, {
  props: { isOpen: true, product: prod as never, categories: [], subcategories: [] },
  global: { stubs: { Teleport: true, PhotoCapture: true } },
})

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('ProductModal: tipo de venta y FormData', () => {
  it('precarga el tipo guardado y no repite las opciones de categoría', async () => {
    const wrapper = montarModal()
    await flushPromises()

    const select = wrapper.find<HTMLSelectElement>('[data-test="tipo-venta"]')
    expect(select.element.value).toBe('FRASCO')
    expect(wrapper.findAll('[data-test="tipo-venta"]')).toHaveLength(1)
    expect(select.text()).not.toContain('Suplementos')
    expect(wrapper.text()).not.toContain('Tipo de Producto')
  })

  it('un tipo fuera de la lista también se precarga', async () => {
    const wrapper = montarModal({ ...producto, tipo: 'latas ' })
    await flushPromises()

    expect(wrapper.find<HTMLSelectElement>('[data-test="tipo-venta"]').element.value).toBe('LATAS')

    const raro = montarModal({ ...producto, tipo: 'GALONERA' })
    await flushPromises()
    expect(raro.find<HTMLSelectElement>('[data-test="tipo-venta"]').element.value).toBe('GALONERA')
  })

  it('envía los booleanos como 1/0 en el FormData', async () => {
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: producto } as never)
    const wrapper = montarModal({ ...producto, requiere_receta: true })
    await flushPromises()

    await wrapper.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()

    const datos = post.mock.calls[0]![1] as FormData
    expect(datos.get('requiere_receta')).toBe('1')
    expect(datos.get('venta_fraccionada')).toBe('0')
    expect(datos.get('tipo')).toBe('FRASCO')
  })
})

describe('PhotoCapture', () => {
  it('abre la cámara sola al montarse y muestra la vista previa', async () => {
    const pista = { stop: vi.fn() }
    const getUserMedia = vi.fn().mockResolvedValue({ getTracks: () => [pista] })
    vi.stubGlobal('navigator', { ...navigator, mediaDevices: { getUserMedia } })
    vi.stubGlobal('isSecureContext', true)
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined)

    const wrapper = mount(PhotoCapture)
    await flushPromises()

    expect(getUserMedia).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="vista-camara"]').isVisible()).toBe(true)
    expect(wrapper.find('[data-test="capturar"]').exists()).toBe(true)

    wrapper.unmount()
    expect(pista.stop).toHaveBeenCalled()
  })

  it('con el permiso negado explica en pantalla y ofrece elegir archivo, sin alert()', async () => {
    const alerta = vi.spyOn(window, 'alert').mockImplementation(() => {})
    const negado = Object.assign(new Error('denied'), { name: 'NotAllowedError' })
    const getUserMedia = vi.fn().mockRejectedValue(negado)
    vi.stubGlobal('navigator', { ...navigator, mediaDevices: { getUserMedia } })
    vi.stubGlobal('isSecureContext', true)

    const wrapper = mount(PhotoCapture)
    await flushPromises()

    /* Un permiso negado no se reintenta con otra configuración. */
    expect(getUserMedia).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="mensaje-camara"]').text()).toContain('No hay permiso')
    expect(wrapper.emitted('error')).toHaveLength(1)
    expect(alerta).not.toHaveBeenCalled()

    const respaldo = wrapper.find('[data-test="respaldo-archivo"]')
    expect(respaldo.attributes('accept')).toBe('image/*')
    expect(respaldo.attributes('capture')).toBe('environment')
    expect(wrapper.find('[data-test="elegir-archivo"]').exists()).toBe(true)
  })

  it('sin API de cámara usa el respaldo y emite la foto elegida', async () => {
    vi.stubGlobal('navigator', { ...navigator, mediaDevices: undefined })

    const wrapper = mount(PhotoCapture)
    await flushPromises()
    expect(wrapper.find('[data-test="mensaje-camara"]').exists()).toBe(true)

    const archivo = new File([new Uint8Array([1, 2, 3])], 'caja.jpg', { type: 'image/jpeg' })
    const entrada = wrapper.find('[data-test="respaldo-archivo"]')
    Object.defineProperty(entrada.element, 'files', { value: [archivo], configurable: true })
    await entrada.trigger('change')
    await vi.waitFor(() => expect(wrapper.find('[data-test="vista-foto"]').exists()).toBe(true))

    await wrapper.find('[data-test="confirmar-foto"]').trigger('click')
    const emitida = wrapper.emitted('photoCaptured')?.[0]?.[0] as string
    expect(emitida.startsWith('data:image/jpeg')).toBe(true)
  })
})
