import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AdminReportsInventoryView from '../views/AdminReportsInventoryView.vue'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
  },
}))

const notifyError = vi.fn()
const notifySuccess = vi.fn()
vi.mock('../composables/useAdminToast', () => ({
  useAdminToast: () => ({ notifyError, notifySuccess }),
}))

const fila = (id: number, estado = 'vigente') => ({
  id,
  nombre: `Producto ${id}`,
  concentracion: '500 mg',
  presentacion: 'Caja',
  laboratorio: 'Lab',
  categoria: 'General',
  codigo_barras: null,
  codigo_digemid: null,
  stock: 10,
  stock_minimo: 5,
  estado,
  proximo_vencimiento: '2027-01-15',
  cantidad_por_vencer: 0,
  cantidad_vencida: 0,
  valor_costo: 25,
})

const pagina = (params: Record<string, unknown> = {}) => {
  const actual = Number(params.page ?? 1)
  return {
    data: [fila(actual * 10), fila(actual * 10 + 1, 'por_vencer')],
    current_page: actual,
    last_page: 3,
    per_page: Number(params.per_page ?? 25),
    total: 60,
    from: (actual - 1) * 25 + 1,
    to: actual * 25,
    conteos: { todos: 60, vigente: 40, por_vencer: 12, vencido: 3, agotado: 5 },
    filtros: { q: params.q ?? '', estado: params.estado ?? 'todos' },
    umbral_dias_por_vencer: 90,
    fecha_corte: '2026-12-04',
  }
}

/** Parámetros de la última llamada al listado (no a la exportación). */
const ultimosParametrosDelListado = () => {
  const llamadas = vi.mocked(api.get).mock.calls.filter(([url]) => url === '/reportes/inventario')
  return (llamadas.at(-1)?.[1] as { params: Record<string, unknown> }).params
}

const llamadasAlListado = () =>
  vi.mocked(api.get).mock.calls.filter(([url]) => url === '/reportes/inventario').length

describe('AdminReportsInventoryView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(api.get).mockImplementation(async (url: string, config?: { params?: unknown }) => {
      if (url === '/reportes/inventario') {
        return { data: pagina(config?.params as Record<string, unknown> | undefined) }
      }
      if (url === '/reportes/inventario/exportar') {
        return {
          data: new Blob(['id;producto']),
          headers: { 'content-disposition': 'attachment; filename="reporte-inventario-vencido-20261204.csv"' },
        }
      }
      return { data: {} }
    })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('carga la primera página con los filtros por defecto y pinta los contadores reales', async () => {
    const wrapper = mount(AdminReportsInventoryView)
    await flushPromises()

    expect(ultimosParametrosDelListado()).toEqual({ q: undefined, estado: 'todos', page: 1, per_page: 25 })
    expect(wrapper.findAll('[data-test="fila"]')).toHaveLength(2)
    expect(wrapper.get('[data-test="chip-por_vencer"]').text()).toContain('12')
    expect(wrapper.get('[data-test="chip-vencido"]').text()).toContain('3')
    expect(wrapper.get('[data-test="chip-todos"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.get('[data-test="resumen-paginacion"]').text()).toContain('de 60 productos')
  })

  it('espera 300 ms tras la última tecla y consulta una sola vez desde la página 1', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    const wrapper = mount(AdminReportsInventoryView)
    await flushPromises()

    await wrapper.get('[data-test="siguiente"]').trigger('click')
    await flushPromises()
    expect(ultimosParametrosDelListado().page).toBe(2)
    const antes = llamadasAlListado()

    const buscador = wrapper.get('[data-test="buscador"]')
    await buscador.setValue('ami')
    vi.advanceTimersByTime(150)
    await buscador.setValue('amoxi')
    vi.advanceTimersByTime(299)
    expect(llamadasAlListado()).toBe(antes)

    vi.advanceTimersByTime(1)
    await flushPromises()

    expect(llamadasAlListado()).toBe(antes + 1)
    expect(ultimosParametrosDelListado()).toMatchObject({ q: 'amoxi', estado: 'todos', page: 1 })
  })

  it('al cambiar de chip filtra por ese estado y vuelve a la página 1', async () => {
    const wrapper = mount(AdminReportsInventoryView)
    await flushPromises()
    await wrapper.get('[data-test="siguiente"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="chip-vencido"]').trigger('click')
    await flushPromises()

    expect(ultimosParametrosDelListado()).toMatchObject({ estado: 'vencido', page: 1 })
    expect(wrapper.get('[data-test="chip-vencido"]').attributes('aria-pressed')).toBe('true')
  })

  it('pagina en el servidor y respeta el tamaño de página elegido', async () => {
    const wrapper = mount(AdminReportsInventoryView)
    await flushPromises()
    expect(wrapper.get('[data-test="anterior"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-test="siguiente"]').trigger('click')
    await flushPromises()
    expect(ultimosParametrosDelListado()).toMatchObject({ page: 2, per_page: 25 })

    await wrapper.get('[data-test="anterior"]').trigger('click')
    await flushPromises()
    expect(ultimosParametrosDelListado()).toMatchObject({ page: 1 })

    await wrapper.get('[data-test="por-pagina"]').setValue('100')
    await flushPromises()
    expect(ultimosParametrosDelListado()).toMatchObject({ page: 1, per_page: 100 })
  })

  it('descarga el CSV autenticado como blob con los filtros activos', async () => {
    const crear = vi.fn(() => 'blob:csv')
    const revocar = vi.fn()
    Object.assign(URL, { createObjectURL: crear, revokeObjectURL: revocar })
    const clic = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    const wrapper = mount(AdminReportsInventoryView)
    await flushPromises()

    await wrapper.get('[data-test="buscador"]').setValue('  amoxi ')
    vi.advanceTimersByTime(300)
    await flushPromises()
    await wrapper.get('[data-test="chip-vencido"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="descargar-csv"]').trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/reportes/inventario/exportar', {
      params: { q: 'amoxi', estado: 'vencido' },
      responseType: 'blob',
    })
    expect(clic).toHaveBeenCalledTimes(1)
    expect((clic.mock.contexts[0] as HTMLAnchorElement).download).toBe('reporte-inventario-vencido-20261204.csv')
    expect(revocar).toHaveBeenCalledWith('blob:csv')
    expect(notifySuccess).toHaveBeenCalled()
    clic.mockRestore()
  })

  it('muestra el error con opción de reintentar si el listado falla', async () => {
    vi.mocked(api.get).mockRejectedValueOnce(new Error('caída'))
    vi.spyOn(console, 'error').mockImplementation(() => {})

    const wrapper = mount(AdminReportsInventoryView)
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain('No se pudo cargar')
    await wrapper.get('[role="alert"] button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-test="fila"]')).toHaveLength(2)
  })

  it('explica el vacío cuando la búsqueda no encuentra nada', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({
      data: { ...pagina(), data: [], total: 0, from: null, to: null, last_page: 1 },
    })

    const wrapper = mount(AdminReportsInventoryView)
    await flushPromises()

    expect(wrapper.get('[data-test="vacio"]').text()).toContain('No hay productos')
  })
  describe('gráficos restaurados', () => {
    const conVentas = (filas: Array<{ fecha: string; productos: number }>) => {
      const original = vi.mocked(api.get).getMockImplementation()!
      vi.mocked(api.get).mockImplementation(async (url: string, config?: { params?: unknown }) => {
        if (url === '/reportes/ventas') return { data: { daily_rows: filas } }
        return original(url, config)
      })
    }

    it('la dona usa los mismos contadores del servidor que los chips', async () => {
      const wrapper = mount(AdminReportsInventoryView)
      await flushPromises()

      const dona = wrapper.get('[data-test="grafico-distribucion"]')
      expect(dona.text()).toContain('60 productos')
      expect(wrapper.get('[data-test="leyenda-vencido"]').text()).toContain('3')
      expect(wrapper.get('[data-test="leyenda-agotado"]').text()).toContain('5')
      // 20 de 60 no están vigentes.
      expect(wrapper.get('[data-test="riesgo"]').text()).toBe('33%')
    })

    it('la leyenda filtra por estado como los chips', async () => {
      const wrapper = mount(AdminReportsInventoryView)
      await flushPromises()

      await wrapper.get('[data-test="leyenda-por_vencer"]').trigger('click')
      await flushPromises()

      expect(ultimosParametrosDelListado()).toMatchObject({ estado: 'por_vencer', page: 1 })
      expect(wrapper.get('[data-test="chip-por_vencer"]').attributes('aria-pressed')).toBe('true')
    })

    it('traza la tendencia de salida del mes con las filas diarias de ventas', async () => {
      conVentas([
        { fecha: '2026-12-01', productos: 4 },
        { fecha: '2026-12-02', productos: 9 },
        { fecha: '2026-12-03', productos: 12 },
      ])
      const wrapper = mount(AdminReportsInventoryView)
      await flushPromises()

      expect(api.get).toHaveBeenCalledWith('/reportes/ventas', { params: { period: 'month' } })
      const grafico = wrapper.get('[data-test="grafico-tendencia"]')
      expect(grafico.findAll('circle')).toHaveLength(3)
      expect(grafico.get('[data-test="tendencia"]').text()).toBe('Tendencia al alza')
      expect(grafico.text()).toContain('Máx: 12')
    })

    it('si la tendencia falla, el reporte sigue sin mostrar error', async () => {
      const original = vi.mocked(api.get).getMockImplementation()!
      vi.mocked(api.get).mockImplementation(async (url: string, config?: { params?: unknown }) => {
        if (url === '/reportes/ventas') throw new Error('caída')
        return original(url, config)
      })
      vi.spyOn(console, 'error').mockImplementation(() => {})

      const wrapper = mount(AdminReportsInventoryView)
      await flushPromises()

      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      expect(wrapper.findAll('[data-test="fila"]')).toHaveLength(2)
      expect(wrapper.get('[data-test="grafico-tendencia"]').text()).toContain('Sin suficiente data')
    })
  })
})
