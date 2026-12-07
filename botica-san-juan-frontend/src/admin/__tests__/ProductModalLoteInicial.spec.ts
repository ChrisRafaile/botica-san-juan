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

async function llenarObligatorios(w: ReturnType<typeof montar>, stock: number) {
  await w.find('input[placeholder="Ej: Paracetamol 500mg"]').setValue('AMOXICILINA')
  await w.find('input[placeholder="Ej: Pfizer"]').setValue('GENFAR')
  await w.find('input[placeholder="Ej: Tabletas"]').setValue('Caja')
  await w.find('#tipo-venta').setValue('CAJA')
  await w.find('input[placeholder="0.00"]').setValue('0.80')
  await w.find('[data-prueba="producto-stock"]').setValue(String(stock))
}

beforeEach(() => setActivePinia(createPinia()))
afterEach(() => vi.restoreAllMocks())

describe('ProductModal: lote y vencimiento inicial', () => {
  it('al crear con stock envía el lote, su vencimiento y su costo', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: { encontrado: false, codigo: '' } })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 9001 } })

    const w = montar()
    await abrir(w)
    expect(w.find('[data-prueba="lote-inicial"]').exists()).toBe(true)

    await llenarObligatorios(w, 28)
    await w.find('[data-prueba="lote-inicial-codigo"]').setValue('me25j022')
    await w.find('[data-prueba="lote-inicial-vencimiento"]').setValue('2027-10-31')
    await w.find('[data-prueba="lote-inicial-costo"]').setValue('0.35')

    await w.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()

    expect(post.mock.calls[0]![0]).toBe('/productos')
    const enviado = post.mock.calls[0]![1] as FormData
    expect(enviado.get('stock')).toBe('28')
    expect(enviado.get('lote_inicial_codigo')).toBe('ME25J022')
    expect(enviado.get('lote_inicial_vencimiento')).toBe('2027-10-31')
    expect(enviado.get('lote_inicial_costo')).toBe('0.35')
  })

  it('sin stock no envía datos de lote', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: { encontrado: false, codigo: '' } })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 9002 } })

    const w = montar()
    await abrir(w)
    await llenarObligatorios(w, 0)
    await w.find('[data-prueba="lote-inicial-codigo"]').setValue('L1')
    await w.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()

    const enviado = post.mock.calls[0]![1] as FormData
    expect(enviado.has('lote_inicial_codigo')).toBe(false)
  })

  it('al editar un producto no aparece la sección de lote inicial', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: { encontrado: false, codigo: '' } })
    const w = montar({
      product: { id: 1, nombre: 'X', concentracion: '', laboratorio: 'L', presentacion: 'P', tipo: 'UNIDAD', stock: 3, precio: '1.00' },
    })
    await abrir(w)
    expect(w.find('[data-prueba="lote-inicial"]').exists()).toBe(false)
  })
})
