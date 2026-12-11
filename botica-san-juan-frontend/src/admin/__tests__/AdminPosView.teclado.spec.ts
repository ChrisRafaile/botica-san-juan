/**
 * POS 100 % teclado (1.0.12): Enter → cantidad → Enter, Esc, F7 y flechas
 * con desplazamiento. Observaciones de la prueba en mostrador del 11-dic.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { reactive } from 'vue'
import type { AxiosRequestConfig } from 'axios'

vi.mock('@/services/api', () => ({
  default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))

const offline = reactive({
  enLinea: true,
  sincronizando: false,
  pendientes: [] as unknown[],
  horasDeAtraso: 0,
  nivelDeAtraso: 'ok',
  almacenamientoDegradado: false,
  iniciar: vi.fn(async () => {}),
  vigilar: vi.fn(() => () => {}),
  sincronizar: vi.fn(async () => {}),
  cobrar: vi.fn(),
})
vi.mock('@/stores/offline', () => ({ useOfflineStore: () => offline }))
vi.mock('@/offline/notaContingencia', () => ({
  reconciliarCorrelativo: vi.fn(async () => {}),
  siguienteNotaContingencia: vi.fn(),
}))
vi.mock('@/offline/catalogo', () => ({
  sincronizarCatalogo: vi.fn(async () => {}),
  buscarEnCatalogoLocal: vi.fn(async () => []),
}))
vi.mock('../services/ticketComprobante', () => ({
  imprimirTicketDeComprobante: vi.fn(),
  imprimirTicketDeNotaVenta: vi.fn(),
}))
vi.mock('@/services/impresionNativa', () => ({
  mensajeDeError: vi.fn(() => ''),
  esEscritorio: vi.fn(() => false),
}))
vi.mock('../services/mediosPagoQr', () => ({
  cobrosConQr: vi.fn(() => []),
  obtenerMediosQr: vi.fn(async () => null),
}))

import api from '@/services/api'
import AdminPosView from '../views/AdminPosView.vue'
import { usePuntoVenta } from '../composables/usePuntoVenta'

function producto(id: number, nombre: string) {
  return {
    id,
    nombre,
    concentracion: null,
    presentacion: 'Caja x100',
    laboratorio: null,
    imagen: null,
    requiere_receta: false,
    tipo_afectacion_igv: '10',
    afectacion: 'Gravado',
    stock_disponible: 80,
    dias_para_vencer: null,
    formas_venta: [
      { unidad_venta: 'unidad', factor_unidades: 1, precio: 0.5, maximo_vendible: 80, disponible: true },
    ],
  }
}

const RESULTADOS = Array.from({ length: 8 }, (_, i) => producto(100 + i, `AMPICILINA ${i + 1}`))

let wrapper: VueWrapper | null = null
const scrollIntoView = vi.fn()

function pulsar(key: string) {
  const objetivo = (document.activeElement as HTMLElement | null) ?? document.body
  objetivo.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
}

function campoBusqueda(): HTMLInputElement {
  return wrapper!.find<HTMLInputElement>('input[placeholder^="Buscar producto"]').element
}

function campoCantidad(): HTMLInputElement | null {
  return document.querySelector<HTMLInputElement>('[data-prueba="cantidad-pendiente"]')
}

async function montarConResultados() {
  wrapper = mount(AdminPosView, {
    attachTo: document.body,
    global: {
      stubs: {
        ClientePosPanel: true,
        EstadoConexionCaja: true,
        TicketContingencia: true,
        QrComprobante: true,
        EscanerCamara: true,
        ImagenConRespaldo: true,
        Teleport: true,
      },
    },
  })
  await flushPromises()

  await wrapper.find('input[placeholder^="Buscar producto"]').setValue('ampic')
  await vi.advanceTimersByTimeAsync(300)
  await flushPromises()
}

describe('AdminPosView · flujo 100 % teclado', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    localStorage.clear()
    usePuntoVenta().vaciar()
    vi.useFakeTimers()
    vi.clearAllMocks()
    Element.prototype.scrollIntoView = scrollIntoView

    vi.mocked(api.get).mockImplementation(async (url: string, config?: AxiosRequestConfig) => {
      const q = (config?.params as { q?: string } | undefined)?.q
      if (url === '/pos/productos' && q) return { data: { data: RESULTADOS } }
      return { data: { data: [] } }
    })
    vi.mocked(api.post).mockResolvedValue({ data: { data: [] } })
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.useRealTimers()
  })

  it('Enter abre la cantidad con el 1 seleccionado; Enter agrega y vuelve al buscador limpio', async () => {
    await montarConResultados()

    pulsar('Enter')
    await flushPromises()

    const cantidad = campoCantidad()
    expect(cantidad).not.toBeNull()
    expect(cantidad!.value).toBe('1')
    expect(document.activeElement).toBe(cantidad)
    expect(cantidad!.selectionStart).toBe(0)
    expect(cantidad!.selectionEnd).toBe(1)
    /* Abrir el paso no agrega nada todavía. */
    expect(usePuntoVenta().lineas.value).toHaveLength(0)

    cantidad!.value = '4'
    cantidad!.dispatchEvent(new Event('input'))
    pulsar('Enter')
    await flushPromises()

    const lineas = usePuntoVenta().lineas.value
    expect(lineas).toHaveLength(1)
    expect(lineas[0]!.producto.id).toBe(100)
    expect(lineas[0]!.cantidad).toBe(4)
    expect(campoCantidad()).toBeNull()
    expect(campoBusqueda().value).toBe('')
    expect(document.activeElement).toBe(campoBusqueda())
  })

  it('Esc descarta la cantidad sin agregar y devuelve el foco al buscador', async () => {
    await montarConResultados()

    pulsar('Enter')
    await flushPromises()
    expect(campoCantidad()).not.toBeNull()

    pulsar('Escape')
    await flushPromises()

    expect(campoCantidad()).toBeNull()
    expect(usePuntoVenta().lineas.value).toHaveLength(0)
    expect(document.activeElement).toBe(campoBusqueda())
  })

  it('rechaza una cantidad que no es un entero entre 1 y 999 (p. ej. un código leído ahí)', async () => {
    await montarConResultados()

    pulsar('Enter')
    await flushPromises()

    const cantidad = campoCantidad()!
    cantidad.value = '7750215005767'
    cantidad.dispatchEvent(new Event('input'))
    pulsar('Enter')
    await flushPromises()

    expect(usePuntoVenta().lineas.value).toHaveLength(0)
    expect(campoCantidad()).not.toBeNull()
    expect(document.activeElement).toBe(campoCantidad())
  })

  it('↓ y ↑ mueven la marca, la resaltan y la llevan a la vista', async () => {
    await montarConResultados()

    pulsar('ArrowDown')
    pulsar('ArrowDown')
    await flushPromises()

    const filas = wrapper!.findAll('[role="option"]')
    expect(filas[2]!.attributes('aria-selected')).toBe('true')
    expect(filas[2]!.classes()).toContain('bg-superficie-seleccionada')
    expect(filas[2]!.attributes('class')).toContain('var(--marco-seleccionado)')
    expect(filas[0]!.classes()).not.toContain('bg-superficie-seleccionada')
    expect(scrollIntoView).toHaveBeenLastCalledWith({ block: 'nearest' })
    expect(scrollIntoView.mock.contexts.at(-1)).toBe(filas[2]!.element)

    pulsar('ArrowUp')
    await flushPromises()
    expect(scrollIntoView.mock.contexts.at(-1)).toBe(filas[1]!.element)

    /* Enter toma el producto marcado, no el primero. */
    pulsar('Enter')
    await flushPromises()
    pulsar('Enter')
    await flushPromises()
    expect(usePuntoVenta().lineas.value[0]!.producto.id).toBe(101)
  })

  it('el contenedor de resultados deja visible la barra de desplazamiento', async () => {
    await montarConResultados()

    const lista = wrapper!.find('[role="listbox"]')
    expect(lista.classes()).toContain('scroll-fino')
    expect(lista.classes()).toContain('[scrollbar-gutter:stable]')
  })

  it('F7 cobra igual que F4', async () => {
    await montarConResultados()
    pulsar('Enter')
    await flushPromises()
    pulsar('Enter')
    await flushPromises()

    expect(wrapper!.find('[data-prueba="boton-cobrar"]').text()).toContain('F4 / F7')

    pulsar('F7')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/pos/verificar', { items: [{ producto_id: 100, unidad_venta: 'unidad', cantidad: 1 }] })
  })
})
