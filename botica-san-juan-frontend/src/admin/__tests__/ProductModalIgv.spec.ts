import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import api from '@/services/api'
import ProductModal from '../components/ProductModal.vue'

function montar(props: Record<string, unknown> = {}) {
  return mount(ProductModal, {
    props: { isOpen: false, categories: [], subcategories: [], ...props },
    global: { stubs: { Teleport: true, PhotoCapture: true, EscanerCamara: true } },
  })
}

async function abrir(w: ReturnType<typeof montar>) {
  await w.setProps({ isOpen: true })
  await flushPromises()
}

beforeEach(() => setActivePinia(createPinia()))
afterEach(() => vi.restoreAllMocks())

const jabon = {
  id: 4020, nombre: 'JABON MONCLER', concentracion: '', adicional: '', laboratorio: 'MONCLER',
  presentacion: 'Unidad', tipo: 'UNIDAD', stock: 5, precio: '3.50', codigo_barras: '7709658360179',
  tipo_afectacion_igv: '10' as const,
}

describe('ProductModal: afectación IGV y productos sin concentración', () => {
  it('un producto sin concentración se guarda y envía la afectación elegida', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: { encontrado: false, codigo: '' } })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 4020 } })

    const w = montar({ product: jabon })
    await abrir(w)

    const igv = w.find('[data-prueba="producto-igv"]')
    expect((igv.element as HTMLSelectElement).value).toBe('10')
    await igv.setValue('20')
    expect(w.text()).toContain('Confírmalo con el contador')

    await w.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()

    const enviado = post.mock.calls[0]![1] as FormData
    expect(post.mock.calls[0]![0]).toBe('/productos/4020')
    expect(enviado.get('tipo_afectacion_igv')).toBe('20')
    expect(enviado.get('concentracion')).toBe('')
  })

  it('un error del servidor en un campo sin mensaje propio no falla en silencio', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: { encontrado: false, codigo: '' } })
    vi.spyOn(api, 'post').mockRejectedValue({
      response: { data: { errors: { stock: ['Este producto tiene lotes: ajusta su stock desde Inventario.'] } } },
    })

    const w = montar({ product: jabon })
    await abrir(w)
    await w.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()

    expect(w.text()).toContain('ajusta su stock desde Inventario')
  })
})
