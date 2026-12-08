import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import AdminInventoryView from '../views/AdminInventoryView.vue'
import ModalLotesKardex from '../components/ModalLotesKardex.vue'
import api from '@/services/api'

const rutaActual = ref('/admin/inventory')

vi.mock('vue-router', () => ({
  useRoute: () => ({
    get path() {
      return rutaActual.value
    },
    query: {},
  }),
}))

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
  },
}))

const respuestaProductos = {
  data: [
    {
      id: 42,
      nombre: 'BONACOXIB X120MG',
      concentracion: '120mg',
      laboratorio: 'Medifarma',
      presentacion: 'Caja x 7 und',
      tipo: 'Tableta',
      codigo_barras: '7750123456789',
      stock: 26,
      stock_disponible: 26,
      stock_no_vendible: 0,
      stock_minimo: 5,
      stock_reposicion: 10,
      precio: '18.50',
      imagen: '/storage/productos/42.webp',
    },
  ],
  current_page: 1,
  last_page: 1,
  per_page: 10,
  total: 1,
}

const respuestaKardex = {
  producto: {
    id: 42,
    nombre: 'BONACOXIB X120MG',
    concentracion: '120mg',
    presentacion: 'Caja x 7 und',
    laboratorio: 'Medifarma',
    codigo_barras: '7750123456789',
    stock: 26,
  },
  lotes: [
    {
      id: 101,
      numero_lote: 'LOT-2026-A',
      codigo_lote: 'LOT-2026-A',
      fecha_vencimiento: '2027-08-30',
      dias_para_vencer: 400,
      stock_disponible: 20,
      cantidad_actual: 20,
      costo_unitario: 12.5,
      estado: 'Vigente',
      estado_codigo: 'vigente',
    },
    {
      id: 102,
      numero_lote: 'LOT-2026-B',
      codigo_lote: 'LOT-2026-B',
      fecha_vencimiento: '2026-12-28',
      dias_para_vencer: 20,
      stock_disponible: 6,
      cantidad_actual: 6,
      costo_unitario: 12.0,
      estado: 'Próximo a vencer',
      estado_codigo: 'proximo_a_vencer',
    },
    {
      id: 103,
      numero_lote: 'LOT-2025-V',
      codigo_lote: 'LOT-2025-V',
      fecha_vencimiento: '2025-10-01',
      dias_para_vencer: -120,
      stock_disponible: 0,
      cantidad_actual: 0,
      costo_unitario: 11.5,
      estado: 'Vencido',
      estado_codigo: 'vencido',
    },
  ],
  movimientos: [
    {
      id: 501,
      fecha_hora: '2026-12-07T15:30:00-05:00',
      tipo: 'entrada',
      tipo_etiqueta: 'Entrada',
      lote_id: 101,
      numero_lote: 'LOT-2026-A',
      cantidad: 20,
      referencia: 'Factura F002-000145',
      motivo: 'Compra OC-000469',
      usuario: 'Raúl Mendoza',
    },
    {
      id: 502,
      fecha_hora: '2026-12-07T17:45:00-05:00',
      tipo: 'venta',
      tipo_etiqueta: 'Venta',
      lote_id: 102,
      numero_lote: 'LOT-2026-B',
      cantidad: -2,
      referencia: 'Boleta B001-000892',
      motivo: 'Venta mostrador',
      usuario: 'Ana Quispe',
    },
  ],
}

describe('Visor de Lotes y Kardex del producto', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    rutaActual.value = '/admin/inventory'
    vi.mocked(api.get).mockImplementation(async (url: string) => {
      if (url === '/productos') return { data: respuestaProductos }
      if (url === '/inventario/productos/42/kardex') return { data: respuestaKardex }
      return { data: {} }
    })
  })

  it('muestra el botón con tooltip en Existencias y abre el modal de Lotes y Kardex', async () => {
    rutaActual.value = '/admin/inventory'
    const wrapper = mount(AdminInventoryView, {
      global: { stubs: { Teleport: true } },
    })
    await flushPromises()

    const botonesKardex = wrapper.findAll('[data-prueba="btn-ver-kardex"]')
    expect(botonesKardex.length).toBeGreaterThan(0)
    expect(botonesKardex[0]!.attributes('title')).toBe('Ver lotes y movimientos (Kardex)')

    await botonesKardex[0]!.trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/inventario/productos/42/kardex', { params: undefined })
    const modal = wrapper.find('[data-prueba="modal-lotes-kardex"]')
    expect(modal.exists()).toBe(true)
    expect(modal.text()).toContain('LOT-2026-A')
    expect(modal.text()).toContain('Vigente')
    expect(modal.text()).toContain('Próximo a vencer')
    expect(modal.text()).toContain('Vencido')
    expect(modal.text()).toContain('S/ 12.50')
  })

  it('también muestra el botón en Control de stock (/admin/inventory/stock)', async () => {
    rutaActual.value = '/admin/inventory/stock'
    const wrapper = mount(AdminInventoryView, {
      global: { stubs: { Teleport: true } },
    })
    await flushPromises()

    expect(wrapper.text()).toContain('Control de stock')
    const botonesKardex = wrapper.findAll('[data-prueba="btn-ver-kardex"]')
    expect(botonesKardex.length).toBeGreaterThan(0)
    expect(botonesKardex[0]!.attributes('title')).toBe('Ver lotes y movimientos (Kardex)')
  })

  it('muestra las dos pestañas (Lotes actuales y Kardex con fecha Lima, +/- cantidad, referencia y usuario)', async () => {
    const wrapper = mount(ModalLotesKardex, {
      props: {
        abierto: true,
        producto: { id: 42, nombre: 'BONACOXIB X120MG', codigo: '7750123456789' },
      },
      global: { stubs: { Teleport: true } },
    })
    await flushPromises()

    // Pestaña 1: Lotes actuales
    expect(wrapper.text()).toContain('N° Lote')
    expect(wrapper.text()).toContain('Fecha de vencimiento')
    expect(wrapper.text()).toContain('Stock disponible')
    expect(wrapper.text()).toContain('Costo unitario')
    expect(wrapper.text()).toContain('LOT-2026-A')
    expect(wrapper.text()).toContain('2027-08-30')

    // Cambiar a pestaña 2: Historial de movimientos (Kardex)
    await wrapper.find('[data-prueba="tab-historial-kardex"]').trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Historial de movimientos (Kardex)')
    expect(wrapper.text()).toContain('(-05:00)')
    expect(wrapper.text()).toContain('+20')
    expect(wrapper.text()).toContain('-2')
    expect(wrapper.text()).toContain('Factura F002-000145')
    expect(wrapper.text()).toContain('Boleta B001-000892')
    expect(wrapper.text()).toContain('Raúl Mendoza')
    expect(wrapper.text()).toContain('Ana Quispe')
  })
})
