import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AdminBillingView from '../views/AdminBillingView.vue'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
  },
}))

const currentRoute = { name: 'admin-billing-documents', path: '/admin/billing/documents', query: {}, params: {} }

vi.mock('vue-router', () => ({
  useRoute: () => currentRoute,
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

const mockDocs = [
  {
    id: 101,
    orderId: 501,
    number: 'B001-00000101',
    type: 'boleta' as const,
    customerName: 'Juan Perez',
    customerDoc: '12345678',
    total: 45.5,
    sunatStatus: 'aceptada' as const,
    issuedAt: '2026-04-10 14:20:00',
  },
  {
    id: 102,
    orderId: 502,
    number: 'F001-00000015',
    type: 'factura' as const,
    customerName: 'Botica Aliada SAC',
    customerDoc: '20112233445',
    total: 320.0,
    sunatStatus: 'pendiente' as const,
    issuedAt: '2026-04-12 09:15:00',
  },
]

function setupBillingApiMock() {
  vi.mocked(api.get).mockImplementation(async (url: string, config?: { params?: unknown }) => {
    const params = (config?.params ?? {}) as Record<string, unknown>
    if (url === '/facturacion/documentos') {
      return {
        data: {
          data: mockDocs,
          current_page: Number(params.page ?? 1),
          last_page: 5,
          per_page: Number(params.per_page ?? 10),
          total: 48,
          resumen: {
            total: 48,
            aceptadas: 30,
            pendientes: 15,
            rechazadas: 3,
          },
        },
      }
    }
    return { data: { data: [] } }
  })
}

function getDocsCalls() {
  return vi.mocked(api.get).mock.calls.filter(([url]) => url === '/facturacion/documentos')
}

describe('AdminBillingView: rango de fechas, paginación y mes actual del contador', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    currentRoute.name = 'admin-billing-documents'
    currentRoute.path = '/admin/billing/documents'
    setupBillingApiMock()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('carga comprobantes paginados (10/25/50), muestra KPIs del resumen y mes actual en RegistroVentasContable', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-04-15T15:00:00Z'))

    const wrapper = mount(AdminBillingView)
    await flushPromises()

    const calls = getDocsCalls()
    expect(calls).toHaveLength(1)
    expect(calls[0]?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 10,
        tipo_comprobante: 'all',
        estado_sunat: 'all',
        q: undefined,
        desde: undefined,
        hasta: undefined,
      },
    })

    // KPIs reflejan resumen completo del servidor, no solo los 2 ítems de la página
    expect(wrapper.find('[data-test="facturacion-kpi-total"]').text()).toBe('48')
    expect(wrapper.find('[data-test="facturacion-kpi-aceptadas"]').text()).toBe('30')
    expect(wrapper.find('[data-test="facturacion-kpi-pendientes"]').text()).toBe('15')
    expect(wrapper.find('[data-test="facturacion-kpi-rechazadas"]').text()).toBe('3')

    expect(wrapper.find('[data-test="facturacion-total"]').text()).toContain('48 documento(s)')
    expect(wrapper.find('[data-test="facturacion-pagina-actual"]').text()).toBe('Página 1 de 5')

    const perPageOptions = wrapper
      .findAll('[data-test="facturacion-por-pagina"] option')
      .map(o => Number(o.element.getAttribute('value')))
    expect(perPageOptions).toEqual([10, 25, 50])

    // Registro de ventas para el contador usa el mes actual (America/Lima)
    const inputMes = wrapper.find('[data-test="registro-mes"]').element as HTMLInputElement
    expect(inputMes.value).toBe('2026-04')
  })

  it('envía filtros Desde / Hasta junto con tipo, estado y búsqueda, y pagina en Comprobantes', async () => {
    vi.useFakeTimers()
    const wrapper = mount(AdminBillingView)
    await flushPromises()

    await wrapper.find('[data-test="facturacion-desde"]').setValue('2026-04-01')
    await wrapper.find('[data-test="facturacion-hasta"]').setValue('2026-04-30')
    await wrapper.find('[data-test="facturacion-tipo"]').setValue('factura')
    await wrapper.find('[data-test="facturacion-estado"]').setValue('pendiente')
    await flushPromises()

    expect(getDocsCalls().at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 10,
        tipo_comprobante: 'factura',
        estado_sunat: 'pendiente',
        q: undefined,
        desde: '2026-04-01',
        hasta: '2026-04-30',
      },
    })

    // Navegar a página 2
    await wrapper.find('[data-test="facturacion-pagina-siguiente"]').trigger('click')
    await flushPromises()
    expect(getDocsCalls().at(-1)?.[1]).toMatchObject({ params: { page: 2, per_page: 10 } })

    // Cambiar tamaño a 50 -> reinicia a página 1
    await wrapper.find('[data-test="facturacion-por-pagina"]').setValue('50')
    await flushPromises()
    expect(getDocsCalls().at(-1)?.[1]).toMatchObject({ params: { page: 1, per_page: 50 } })

    // Búsqueda con debounce
    await wrapper.find('[data-test="facturacion-busqueda"]').setValue('F001')
    vi.advanceTimersByTime(300)
    await flushPromises()
    expect(getDocsCalls().at(-1)?.[1]).toMatchObject({
      params: {
        page: 1,
        per_page: 50,
        q: 'F001',
        desde: '2026-04-01',
        hasta: '2026-04-30',
      },
    })

    // Limpiar filtros
    await wrapper.find('[data-test="facturacion-limpiar-filtros"]').trigger('click')
    await flushPromises()
    expect(getDocsCalls().at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 50,
        tipo_comprobante: 'all',
        estado_sunat: 'all',
        q: undefined,
        desde: undefined,
        hasta: undefined,
      },
    })
  })

  it('aplica rango de fechas y paginación también en la vista Envíos SUNAT (/admin/billing/sunat)', async () => {
    currentRoute.name = 'admin-billing-sunat'
    currentRoute.path = '/admin/billing/sunat'

    const wrapper = mount(AdminBillingView)
    await flushPromises()

    expect(wrapper.find('[data-test="registro-ventas"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="facturacion-desde"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="facturacion-hasta"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="facturacion-por-pagina"]').exists()).toBe(true)

    await wrapper.find('[data-test="facturacion-desde"]').setValue('2026-04-10')
    await wrapper.find('[data-test="facturacion-hasta"]').setValue('2026-04-12')
    await wrapper.find('[data-test="facturacion-por-pagina"]').setValue('25')
    await flushPromises()

    expect(getDocsCalls().at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 25,
        tipo_comprobante: 'all',
        estado_sunat: 'all',
        q: undefined,
        desde: '2026-04-10',
        hasta: '2026-04-12',
      },
    })
  })
})
