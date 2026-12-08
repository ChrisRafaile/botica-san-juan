import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import api from '@/services/api'
import ProductModal from '../components/ProductModal.vue'
import * as imagenProducto from '../utils/imagenProducto'

const CODIGO = '7751271000017'

function webp(nombre = 'producto.webp') {
  return new File(['webp-600'], nombre, { type: 'image/webp' })
}

function montar(props: Record<string, unknown> = {}) {
  return mount(ProductModal, {
    props: { isOpen: false, categories: [], subcategories: [], ...props },
    global: { stubs: { Teleport: true, PhotoCapture: true, EscanerCamara: true } },
  })
}

/** El modal reacciona al abrirse, como en el catálogo. */
async function abrir(w: ReturnType<typeof montar>) {
  await w.setProps({ isOpen: true })
  await flushPromises()
}

async function llenarObligatorios(w: ReturnType<typeof montar>) {
  await w.find('input[placeholder="Ej: Paracetamol 500mg"]').setValue('Producto de prueba')
  await w.find('input[placeholder="Ej: Pfizer"]').setValue('Laboratorio')
  await w.find('input[placeholder="Ej: Tabletas"]').setValue('Caja')
  await w.find('[data-test="tipo-venta"]').setValue('CAJA')
  await w.find('input[placeholder="0.00"]').setValue('5')
}

beforeEach(() => setActivePinia(createPinia()))
afterEach(() => vi.restoreAllMocks())

describe('ProductModal: foto estandarizada a WebP 600×600', () => {
  it('la imagen elegida se envía ya estandarizada', async () => {
    const estandarizada = webp()
    const estandarizar = vi.spyOn(imagenProducto, 'estandarizarImagen')
      .mockResolvedValue({ archivo: estandarizada, fondoQuitado: false })
    vi.spyOn(api, 'get').mockResolvedValue({ data: { encontrado: false, codigo: '' } })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 1 } })

    const w = montar()
    await abrir(w)
    await llenarObligatorios(w)

    const foto = new File(['jpg-grande'], 'celular.jpg', { type: 'image/jpeg' })
    await w.find('[data-prueba="zona-imagen"]').trigger('drop', { dataTransfer: { files: [foto] } })
    await flushPromises()

    expect(estandarizar).toHaveBeenCalledWith(foto, { quitarFondo: false, nombre: 'celular.jpg' })

    await w.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()
    expect((post.mock.calls[0]![1] as FormData).get('imagen')).toBe(estandarizada)
  })

  it('una foto de hasta 10 MB se acepta porque se reduce antes de enviar', async () => {
    vi.spyOn(imagenProducto, 'estandarizarImagen').mockResolvedValue({ archivo: webp(), fondoQuitado: false })
    const w = montar()
    await abrir(w)

    const pesada = new File([new Uint8Array(5 * 1024 * 1024)], 'foto.jpg', { type: 'image/jpeg' })
    await w.find('[data-prueba="zona-imagen"]').trigger('drop', { dataTransfer: { files: [pesada] } })
    await flushPromises()
    expect(w.text()).not.toContain('no puede superar')

    const enorme = new File([new Uint8Array(11 * 1024 * 1024)], 'foto.jpg', { type: 'image/jpeg' })
    await w.find('[data-prueba="zona-imagen"]').trigger('drop', { dataTransfer: { files: [enorme] } })
    expect(w.text()).toContain('no puede superar los 10 MB')
  })

  it('«Quitar fondo» reprocesa el original y se puede deshacer', async () => {
    const estandarizar = vi.spyOn(imagenProducto, 'estandarizarImagen')
      .mockResolvedValueOnce({ archivo: webp('normal.webp'), fondoQuitado: false })
      .mockResolvedValueOnce({ archivo: webp('sin-fondo.webp'), fondoQuitado: true })
      .mockResolvedValueOnce({ archivo: webp('normal.webp'), fondoQuitado: false })
    const w = montar()
    await abrir(w)

    const foto = new File(['jpg'], 'caja.jpg', { type: 'image/jpeg' })
    await w.find('[data-prueba="zona-imagen"]').trigger('drop', { dataTransfer: { files: [foto] } })
    await flushPromises()

    const boton = () => w.find('[data-prueba="quitar-fondo"]')
    expect(boton().text()).toContain('Quitar fondo')

    await boton().trigger('click')
    await flushPromises()
    expect(estandarizar).toHaveBeenLastCalledWith(foto, { quitarFondo: true, nombre: 'caja.jpg' })
    expect(boton().text()).toContain('Restaurar fondo')

    await boton().trigger('click')
    await flushPromises()
    expect(estandarizar).toHaveBeenLastCalledWith(foto, { quitarFondo: false, nombre: 'caja.jpg' })
    expect(boton().text()).toContain('Quitar fondo')
  })

  it('la foto tomada en el escáner llega precargada', async () => {
    const estandarizada = webp()
    vi.spyOn(imagenProducto, 'estandarizarImagen').mockResolvedValue({ archivo: estandarizada, fondoQuitado: false })
    const foto = new File(['jpg'], 'foto-producto.jpg', { type: 'image/jpeg' })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 1 } })

    const w = montar({ fotoInicial: foto })
    await abrir(w)
    await llenarObligatorios(w)
    expect(w.find('[data-prueba="quitar-fondo"]').exists()).toBe(true)

    await w.find('form#formulario-producto').trigger('submit.prevent')
    await flushPromises()
    expect((post.mock.calls[0]![1] as FormData).get('imagen')).toBe(estandarizada)
  })
})

describe('ProductModal: sugerencia al crear con un código escaneado', () => {
  it('prellena nombre y laboratorio con una coincidencia exacta, todo editable', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue({
      data: { encontrado: true, codigo: CODIGO, nombre: 'Bloqueador Solar FPS 50', marca: 'Genfar', fuente: 'open_beauty_facts' },
    })
    const w = montar({ codigoInicial: CODIGO })
    await abrir(w)

    expect(get.mock.calls[0]![0]).toBe(`/productos/sugerencia-codigo/${CODIGO}`)
    const nombre = w.find<HTMLInputElement>('input[placeholder="Ej: Paracetamol 500mg"]')
    expect(nombre.element.value).toBe('Bloqueador Solar FPS 50')
    expect(nombre.element.disabled).toBe(false)
    expect(w.find<HTMLInputElement>('input[placeholder="Ej: Pfizer"]').element.value).toBe('Genfar')
    expect(w.find('[data-prueba="sugerencia-codigo"]').text()).toContain('Open Beauty Facts')
  })

  it('no pisa lo que la persona ya escribió mientras se buscaba', async () => {
    // eslint-disable-next-line no-unused-vars -- nombre de parámetro en un tipo
    let responder: (valor: unknown) => void = () => {}
    vi.spyOn(api, 'get').mockReturnValue(new Promise((r) => { responder = r }) as never)
    const w = montar({ codigoInicial: CODIGO })
    await abrir(w)

    expect(w.find('[data-prueba="sugerencia-codigo"]').text()).toContain('Buscando')
    await w.find('input[placeholder="Ej: Paracetamol 500mg"]').setValue('Mi nombre')

    responder({ data: { encontrado: true, codigo: CODIGO, nombre: 'Otro nombre', marca: 'Genfar', fuente: 'open_food_facts' } })
    await flushPromises()

    expect(w.find<HTMLInputElement>('input[placeholder="Ej: Paracetamol 500mg"]').element.value).toBe('Mi nombre')
    expect(w.find<HTMLInputElement>('input[placeholder="Ej: Pfizer"]').element.value).toBe('Genfar')
  })

  it('si la búsqueda falla, el formulario sigue funcionando y lo dice', async () => {
    vi.spyOn(api, 'get').mockRejectedValue(new Error('sin red'))
    const w = montar({ codigoInicial: CODIGO })
    await abrir(w)

    expect(w.find('[data-prueba="sugerencia-codigo"]').text()).toContain('no aparece en bases públicas')
    expect(w.find<HTMLInputElement>('#campo-codigo-barras').element.value).toBe(CODIGO)
  })

  it('al editar un producto existente no consulta nada', async () => {
    const get = vi.spyOn(api, 'get')
    const w = montar({
      codigoInicial: CODIGO,
      product: { id: 3, nombre: 'X', concentracion: '', adicional: '', laboratorio: 'Y', presentacion: 'Z', tipo: 'CAJA', stock: 1, precio: '2' },
    })
    await abrir(w)
    /* Solo pide su propia ficha (el costo de referencia para la utilidad);
       ninguna consulta del código de barras. */
    const urls = get.mock.calls.map((c) => String(c[0]))
    expect(urls.every((u) => u === '/productos/3')).toBe(true)
  })
})
