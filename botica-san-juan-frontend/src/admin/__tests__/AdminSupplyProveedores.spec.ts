import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AdminSupplyView from '../views/AdminSupplyView.vue'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
  },
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ name: 'admin-supply-suppliers', path: '/admin/supply/suppliers', query: {}, params: {} }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

const mockSuppliers = [
  {
    id: 1,
    nombre: 'Drogueria Andina SAC',
    ruc: '20123456789',
    contacto: 'Maria Lopez',
    telefono: '999111222',
    email: 'ventas@andina.pe',
    direccion: 'Av. Lima 123',
    dias_credito: 30,
    activo: true,
  },
  {
    id: 2,
    nombre: 'Farma Sur EIRL',
    ruc: '20987654321',
    contacto: 'Carlos Perez',
    telefono: '999333444',
    email: 'contacto@farmasur.pe',
    direccion: 'Jr. Cusco 456',
    dias_credito: 0,
    activo: false,
  },
]

function setupApiMock(paginatedResponse?: {
  data: typeof mockSuppliers
  current_page: number
  last_page: number
  per_page: number
  total: number
}) {
  vi.mocked(api.get).mockImplementation(async (url: string, config?: { params?: unknown }) => {
    const params = (config?.params ?? undefined) as Record<string, unknown> | undefined
    if (url === '/proveedores') {
      if (params && ('page' in params || 'per_page' in params)) {
        return {
          data: paginatedResponse ?? {
            data: mockSuppliers,
            current_page: Number(params.page ?? 1),
            last_page: 13,
            per_page: Number(params.per_page ?? 10),
            total: 121,
          },
        }
      }
      return { data: mockSuppliers }
    }
    if (url === '/compras') return { data: { data: [], total: 469 } }
    if (url === '/digemid-catalogo') return { data: [] }
    if (url === '/digemid-catalogo/alertas-cumplimiento') {
      return {
        data: {
          summary: { missing_code: 0, code_not_found: 0, price_exceeded: 0, missing_fields: 0 },
          alerts: { missing_code: [], code_not_found: [], price_exceeded: [], missing_fields: [] },
        },
      }
    }
    return { data: [] }
  })
}

function getPaginatedSupplierCalls() {
  return vi.mocked(api.get).mock.calls.filter(
    ([url, config]) =>
      url === '/proveedores' &&
      Boolean((config as { params?: Record<string, unknown> } | undefined)?.params?.per_page),
  )
}

describe('AdminSupplyView: Proveedores filtros y paginación', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setupApiMock()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('carga proveedores paginados por defecto (10 por página) y muestra controles de 10/25/50', async () => {
    const wrapper = mount(AdminSupplyView)
    await flushPromises()

    const calls = getPaginatedSupplierCalls()
    expect(calls).toHaveLength(1)
    expect(calls[0]?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 10,
        estado: 'todos',
        condicion_credito: 'todos',
        q: undefined,
      },
    })

    expect(wrapper.find('[data-test="proveedores-total"]').text()).toContain('121 proveedor(es)')
    expect(wrapper.find('[data-test="proveedores-pagina-actual"]').text()).toBe('Página 1 de 13')
    expect(wrapper.findAll('[data-test="fila-proveedor"]')).toHaveLength(2)

    const options = wrapper.findAll('[data-test="proveedores-por-pagina"] option').map(o => Number(o.element.getAttribute('value')))
    expect(options).toEqual([10, 25, 50])
  })

  it('filtra por estado (Todos, Activos, Inactivos) y condición de crédito (Todos, Con crédito, Sin crédito)', async () => {
    const wrapper = mount(AdminSupplyView)
    await flushPromises()

    await wrapper.find('[data-test="proveedores-estado"]').setValue('activos')
    await flushPromises()

    let calls = getPaginatedSupplierCalls()
    expect(calls.at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 10,
        estado: 'activos',
        condicion_credito: 'todos',
        q: undefined,
      },
    })

    await wrapper.find('[data-test="proveedores-credito"]').setValue('con_credito')
    await flushPromises()

    calls = getPaginatedSupplierCalls()
    expect(calls.at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 10,
        estado: 'activos',
        condicion_credito: 'con_credito',
        q: undefined,
      },
    })

    await wrapper.find('[data-test="proveedores-estado"]').setValue('inactivos')
    await wrapper.find('[data-test="proveedores-credito"]').setValue('sin_credito')
    await flushPromises()

    calls = getPaginatedSupplierCalls()
    expect(calls.at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 10,
        estado: 'inactivos',
        condicion_credito: 'sin_credito',
        q: undefined,
      },
    })
  })

  it('mantiene la búsqueda por nombre, RUC o contacto y reinicia la página al cambiar filtros', async () => {
    vi.useFakeTimers()
    const wrapper = mount(AdminSupplyView)
    await flushPromises()

    // Avanzar a página 2
    await wrapper.find('[data-test="proveedores-pagina-siguiente"]').trigger('click')
    await flushPromises()
    expect(getPaginatedSupplierCalls().at(-1)?.[1]).toMatchObject({ params: { page: 2, per_page: 10 } })

    // Cambiar cantidad por página a 25 -> vuelve a página 1
    await wrapper.find('[data-test="proveedores-por-pagina"]').setValue('25')
    await flushPromises()
    expect(getPaginatedSupplierCalls().at(-1)?.[1]).toMatchObject({ params: { page: 1, per_page: 25 } })

    // Buscar por RUC/nombre con debounce
    await wrapper.find('[data-test="proveedores-busqueda"]').setValue('20123456789')
    vi.advanceTimersByTime(300)
    await flushPromises()

    expect(getPaginatedSupplierCalls().at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 25,
        estado: 'todos',
        condicion_credito: 'todos',
        q: '20123456789',
      },
    })

    // Limpiar filtros
    await wrapper.find('[data-test="proveedores-limpiar-filtros"]').trigger('click')
    await flushPromises()

    expect(getPaginatedSupplierCalls().at(-1)?.[1]).toEqual({
      params: {
        page: 1,
        per_page: 25,
        estado: 'todos',
        condicion_credito: 'todos',
        q: undefined,
      },
    })
  })
})
