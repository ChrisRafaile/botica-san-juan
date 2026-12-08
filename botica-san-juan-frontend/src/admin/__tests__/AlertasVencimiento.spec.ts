import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PanelAlertasVencimiento from '../components/PanelAlertasVencimiento.vue'
import { etiquetaVencimiento, tonoVencimiento } from '../utils/vencimientos'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
  },
}))

const respuestaMock = {
  resumen: {
    total: 1113,
    vencido: 12,
    '<=30': 40,
    '<=60': 61,
    '<=90': 100,
    vigente: 900,
    valor_en_riesgo_90d: 145.5,
    valor_vencido: 32.0,
  },
  lotes: [
    {
      id: 1,
      producto_id: 10,
      codigo_lote: 'AMOX-001',
      fecha_vencimiento: '2026-11-10',
      dias_para_vencer: -8,
      bucket: 'vencido',
      nivel_vencimiento: 'vencido',
      cantidad_actual: 16,
      costo_unitario: 2.0,
      valor_en_riesgo: 32.0,
      estado: 'activo',
      producto: {
        id: 10,
        nombre: 'Amoxicilina 500mg',
        concentracion: '500mg',
        presentacion: 'Cápsula',
        laboratorio: 'Portugal',
        codigo_barras: '7750000000010',
      },
    },
    {
      id: 2,
      producto_id: 11,
      codigo_lote: 'PARA-018',
      fecha_vencimiento: '2026-12-06',
      dias_para_vencer: 18,
      bucket: '<=30',
      nivel_vencimiento: 'critico',
      cantidad_actual: 20,
      costo_unitario: 5.0,
      valor_en_riesgo: 100.0,
      estado: 'activo',
      producto: {
        id: 11,
        nombre: 'Paracetamol 500mg',
        concentracion: '500mg',
        presentacion: 'Tableta',
        laboratorio: 'Genfar',
        codigo_barras: '7750000000011',
      },
    },
  ],
  paginacion: {
    current_page: 1,
    last_page: 45,
    per_page: 25,
    total: 1113,
    from: 1,
    to: 25,
  },
}

describe('Alertas de vencimiento (P1 + buscador y paginación)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers()
    vi.mocked(api.get).mockResolvedValue({ data: respuestaMock })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('mapea días y niveles al semáforo de vencimiento', () => {
    expect(etiquetaVencimiento(-2)).toBe('VENCIDO')
    expect(etiquetaVencimiento(18)).toBe('18d')
    expect(tonoVencimiento(-2, 'vencido')).toBe('vence-critico')
    expect(tonoVencimiento(18, 'critico')).toBe('vence-critico')
    expect(tonoVencimiento(44, 'alto')).toBe('vence-alto')
    expect(tonoVencimiento(76, 'medio')).toBe('vence-medio')
    expect(tonoVencimiento(180, 'vigente')).toBe('vigente')
  })

  it('muestra KPI Valor en riesgo, badges y filtra al hacer clic en un bucket', async () => {
    const wrapper = mount(PanelAlertasVencimiento)
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/inventario/vencimientos', {
      params: { page: 1, per_page: 25 },
    })
    expect(wrapper.text()).toContain('Valor en riesgo (90d)')
    expect(wrapper.text()).toContain('S/ 145.50')
    expect(wrapper.text()).toContain('VENCIDO')
    expect(wrapper.text()).toContain('18d')
    expect(wrapper.text()).toContain('Amoxicilina 500mg')
    expect(wrapper.text()).toContain('Mostrando 1–25 de 1113 lotes')

    const tab30 = wrapper.findAll('[role="tab"]').find((el) => el.text().includes('≤ 30 días'))
    expect(tab30).toBeDefined()
    await tab30!.trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenLastCalledWith('/inventario/vencimientos', {
      params: { bucket: '<=30', page: 1, per_page: 25 },
    })
  })

  it('permite buscar por producto, código o lote y cambiar de página y tamaño (10, 25, 50)', async () => {
    const wrapper = mount(PanelAlertasVencimiento)
    await flushPromises()

    // Búsqueda con rebote
    const inputBusqueda = wrapper.find('[data-prueba="buscar-vencimientos"]')
    await inputBusqueda.setValue('AMOX-001')
    vi.advanceTimersByTime(310)
    await flushPromises()

    expect(api.get).toHaveBeenLastCalledWith('/inventario/vencimientos', {
      params: { page: 1, per_page: 25, q: 'AMOX-001' },
    })

    // Cambiar tamaño de página a 50
    const selectPorPagina = wrapper.find('[data-prueba="por-pagina-vencimientos"]')
    const opciones = selectPorPagina.findAll('option').map((o) => Number(o.element.value))
    expect(opciones).toEqual([10, 25, 50])

    await selectPorPagina.setValue('50')
    await flushPromises()

    expect(api.get).toHaveBeenLastCalledWith('/inventario/vencimientos', {
      params: { page: 1, per_page: 50, q: 'AMOX-001' },
    })

    // Avanzar a página 2
    const botonSiguiente = wrapper
      .find('[data-prueba="paginacion-vencimientos"]')
      .findAll('button')
      .find((b) => b.text().includes('Siguiente'))
    expect(botonSiguiente).toBeDefined()
    await botonSiguiente!.trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenLastCalledWith('/inventario/vencimientos', {
      params: { page: 2, per_page: 50, q: 'AMOX-001' },
    })
  })
})
