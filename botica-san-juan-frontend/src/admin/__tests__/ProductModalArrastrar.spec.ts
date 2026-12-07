import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import api from '@/services/api'
import ProductModal from '../components/ProductModal.vue'

const producto = {
  id: 4571, nombre: 'ROXTIL B CREMA X10GR', concentracion: '10GR', adicional: '', laboratorio: 'ROXFARMA',
  presentacion: 'Caja', tipo: 'CREMA', categoria_id: 1, categoria: { id: 1, nombre: 'Dermatológicos' },
  subcategoria_id: null, subcategoria: null, stock: 5, stock_minimo: 1, precio: '12.00',
  imagen: 'images/default_image.png', codigo_barras: null,
}

function montar() {
  return mount(ProductModal, {
    props: { isOpen: true, product: producto, categories: [{ id: 1, name: 'Dermatológicos' }], subcategories: [] },
    global: { stubs: { Teleport: true, PhotoCapture: true } },
  })
}

describe('ProductModal: arrastrar y soltar la imagen', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.restoreAllMocks()
  })

  it('una imagen soltada se envía al guardar con _method=PUT', async () => {
    const postSpy = vi.spyOn(api, 'post').mockResolvedValue({ data: { data: producto } })
    const w = montar()
    await flushPromises()

    const zona = w.find('[data-prueba="zona-imagen"]')
    await zona.trigger('dragenter')
    expect(zona.classes()).toContain('border-botica-500')

    const imagen = new File(['webp'], 'roxtil-b.webp', { type: 'image/webp' })
    await zona.trigger('drop', { dataTransfer: { files: [imagen] } })
    expect(zona.classes()).not.toContain('border-botica-500')
    /* En jsdom no hay canvas: se envía el original y el servidor lo estandariza. */
    await flushPromises()

    await w.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()

    const [url, cuerpo] = postSpy.mock.calls[0]!
    expect(url).toBe('/productos/4571')
    expect((cuerpo as FormData).get('_method')).toBe('PUT')
    expect((cuerpo as FormData).get('imagen')).toBe(imagen)
  })

  it('un archivo que no es imagen se rechaza en la zona', async () => {
    const w = montar()
    await flushPromises()
    await w.find('[data-prueba="zona-imagen"]').trigger('drop', {
      dataTransfer: { files: [new File(['x'], 'lista.pdf', { type: 'application/pdf' })] },
    })
    expect(w.text()).toContain('Formato no compatible')
  })
})
