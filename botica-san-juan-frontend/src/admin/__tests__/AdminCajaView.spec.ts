import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import AdminCajaView from '../views/AdminCajaView.vue'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'

const imprimirCierreTermico = vi.fn(async () => 'nativo' as const)
vi.mock('../utils/ticketCierre', () => ({
  imprimirCierreTermico: (...args: unknown[]) => imprimirCierreTermico(...(args as [])),
}))

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
  },
}))

describe('AdminCajaView (P2)', () => {
  beforeEach(() => {
    /* La vista lee el rol del store de sesión (editar monto / anular). */
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('permite abrir caja, registrar movimiento y calcular diferencia al cerrar', async () => {
    vi.mocked(api.get).mockImplementation(async (url: string) => {
      if (url === '/caja/actual') {
        return { data: { sesion: null, arqueo: null } }
      }
      if (url === '/caja/historial') {
        return {
          data: {
            kpis: { total_sesiones: 1, total_ventas_efectivo: 20, diferencia_acumulada: -5 },
            sesiones: [
              {
                id: 1,
                usuario_id: 1,
                cajero: 'María López',
                estado: 'cerrada',
                monto_inicial: 100,
                ventas_efectivo: 20,
                total_ingresos: 30,
                total_egresos: 15,
                monto_esperado: 135,
                monto_contado: 130,
                diferencia: -5,
                observacion_apertura: null,
                observacion_cierre: null,
                abierta_en: '2026-11-18T08:00:00Z',
                cerrada_en: '2026-11-18T18:00:00Z',
              },
            ],
          },
        }
      }
      return { data: {} }
    })

    const sesionAbierta = {
      id: 1,
      usuario_id: 1,
      cajero: 'María López',
      estado: 'abierta',
      monto_inicial: 100,
      ventas_efectivo: 20,
      total_ingresos: 0,
      total_egresos: 0,
      monto_esperado: null,
      monto_contado: null,
      diferencia: null,
      observacion_apertura: 'Turno mañana',
      observacion_cierre: null,
      abierta_en: '2026-11-18T08:00:00Z',
      cerrada_en: null,
      movimientos: [],
    }

    vi.mocked(api.post).mockImplementation(async (url: string) => {
      if (url === '/caja/abrir') {
        return {
          data: {
            sesion: sesionAbierta,
            arqueo: {
              monto_inicial: 100,
              ventas_efectivo: 20,
              ingresos: 0,
              egresos: 0,
              monto_esperado: 120,
              movimientos_count: 1,
            },
          },
        }
      }
      return { data: {} }
    })

    const wrapper = mount(AdminCajaView)
    await flushPromises()

    expect(wrapper.text()).toContain('Abrir sesión de caja')
    /* Un BoticaButton sin type="submit" no envía el formulario al pulsarlo. */
    expect(wrapper.find('form button[type="submit"]').exists()).toBe(true)

    await wrapper.find('#monto-inicial').setValue('100')
    await wrapper.find('form').trigger('submit.prevent')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith('/caja/abrir', {
      monto_inicial: 100,
      observacion_apertura: null,
    })
    expect(wrapper.text()).toContain('Esperado en caja')
    expect(wrapper.text()).toContain('S/ 120.00')

    // Simular monto contado menor -> diferencia negativa en vivo
    await wrapper.find('#monto-contado').setValue('115')
    expect(wrapper.text()).toContain('S/ -5.00')

    // Cambiar a historial
    const tabHistorial = wrapper.findAll('[role="tab"]').find((el) => el.text().includes('Historial'))
    await tabHistorial!.trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/caja/historial')
    expect(wrapper.text()).toContain('María López')

    // Imprimir el cierre térmico de un turno del historial
    vi.mocked(api.get).mockResolvedValueOnce({ data: { sesion: { id: 1 } } })
    await wrapper.find('[data-prueba="imprimir-cierre-1"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/caja/1/cierre')
    expect(imprimirCierreTermico).toHaveBeenCalledWith({ sesion: { id: 1 } }, expect.objectContaining({ alUsarRespaldo: expect.any(Function) }))
  })
})

describe('AdminCajaView: corregir monto inicial y anular apertura', () => {
  const sesionBase = {
    id: 7,
    usuario_id: 1,
    cajero: 'Admin',
    estado: 'abierta',
    monto_inicial: 100,
    ventas_efectivo: 20,
    total_ingresos: 5,
    total_egresos: 0,
    monto_esperado: null,
    monto_contado: null,
    diferencia: null,
    observacion_apertura: null,
    observacion_cierre: null,
    abierta_en: '2026-12-06T08:00:00Z',
    cerrada_en: null,
    movimientos: [{ id: 1, tipo: 'venta_efectivo', monto: 20, motivo: 'Venta', referencia: null, pedido_id: 3, created_at: null }],
  }
  const arqueoBase = {
    monto_inicial: 100,
    ventas_efectivo: 20,
    ingresos: 5,
    egresos: 0,
    monto_esperado: 125,
    movimientos_count: 2,
  }

  function comoRol(rol: string) {
    setActivePinia(createPinia())
    useAuthStore().setUser({ id: 1, nombre: 'Admin', email: 'a@b.pe', dni: '12345678', rol } as never)
  }

  function cajaActual(sesion: unknown, arqueo: unknown) {
    vi.mocked(api.get).mockImplementation(async (url: string) => {
      if (url === '/caja/actual') return { data: { sesion, arqueo } }
      return { data: {} }
    })
  }

  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('el administrador corrige el monto con motivo obligatorio y el esperado se actualiza', async () => {
    comoRol('administrador')
    cajaActual(sesionBase, arqueoBase)
    /* Como el backend real: con la caja abierta, monto_esperado llega en null. */
    vi.mocked(api.patch).mockImplementation(async () => {
      cajaActual({ ...sesionBase, monto_inicial: 150 }, { ...arqueoBase, monto_inicial: 150, monto_esperado: 175 })
      return { data: { sesion: { ...sesionBase, monto_inicial: 150, monto_esperado: null } } }
    })

    const w = mount(AdminCajaView, { global: { stubs: { Teleport: true } } })
    await flushPromises()
    expect(w.find('[data-prueba="stat-esperado"]').text()).toContain('S/ 125.00')

    await w.find('[data-prueba="editar-monto-inicial"]').trigger('click')
    expect(w.find('[data-prueba="dialogo-monto-inicial"]').exists()).toBe(true)

    await w.find('[data-prueba="campo-nuevo-monto"]').setValue('150')
    /* Sin motivo (o demasiado corto) no se puede guardar. */
    await w.find('[data-prueba="campo-motivo-ajuste"]').setValue('mal')
    expect(w.find('[data-prueba="guardar-monto-inicial"]').attributes('disabled')).toBeDefined()
    await w.find('[data-prueba="dialogo-monto-inicial"] form').trigger('submit.prevent')
    expect(api.patch).not.toHaveBeenCalled()
    expect(w.find('[data-prueba="error-ajuste-monto"]').text()).toContain('obligatorio')

    await w.find('[data-prueba="campo-motivo-ajuste"]').setValue('  Se contó mal el sencillo  ')
    expect(w.find('[data-prueba="guardar-monto-inicial"]').attributes('disabled')).toBeUndefined()
    await w.find('[data-prueba="dialogo-monto-inicial"] form').trigger('submit.prevent')
    await flushPromises()

    expect(api.patch).toHaveBeenCalledWith('/caja/7/monto-inicial', {
      monto_inicial: 150,
      motivo: 'Se contó mal el sencillo',
    }, expect.anything())
    expect(w.find('[data-prueba="dialogo-monto-inicial"]').exists()).toBe(false)
    expect(w.find('[data-prueba="stat-monto-inicial"]').text()).toContain('S/ 150.00')
    /* 150 + 20 ventas + 5 ingresos − 0 egresos */
    expect(w.find('[data-prueba="stat-esperado"]').text()).toContain('S/ 175.00')
    expect((w.find('#monto-contado').element as HTMLInputElement).value).toBe('175.00')
    /* Y se confirma con el arqueo oficial. */
    expect(api.get).toHaveBeenLastCalledWith('/caja/actual')
  })

  it('un cajero no ve el lápiz de edición ni la anulación', async () => {
    comoRol('cajero')
    cajaActual({ ...sesionBase, movimientos: [] }, { ...arqueoBase, ventas_efectivo: 0, ingresos: 0, movimientos_count: 0 })

    const w = mount(AdminCajaView, { global: { stubs: { Teleport: true } } })
    await flushPromises()
    expect(w.find('[data-prueba="editar-monto-inicial"]').exists()).toBe(false)
    expect(w.find('[data-prueba="anular-apertura"]').exists()).toBe(false)
  })

  it('con ventas o movimientos no ofrece anular la apertura', async () => {
    comoRol('administrador')
    cajaActual(sesionBase, arqueoBase)

    const w = mount(AdminCajaView, { global: { stubs: { Teleport: true } } })
    await flushPromises()
    expect(w.find('[data-prueba="editar-monto-inicial"]').exists()).toBe(true)
    expect(w.find('[data-prueba="anular-apertura"]').exists()).toBe(false)
  })

  it('sin ventas ni movimientos anula la apertura tras confirmar y deja lista la apertura', async () => {
    comoRol('administrador')
    cajaActual(
      { ...sesionBase, ventas_efectivo: 0, total_ingresos: 0, movimientos: [] },
      { ...arqueoBase, ventas_efectivo: 0, ingresos: 0, monto_esperado: 100, movimientos_count: 0 },
    )
    vi.mocked(api.delete).mockResolvedValue({ data: { ok: true } })

    const w = mount(AdminCajaView, { global: { stubs: { Teleport: true } } })
    await flushPromises()

    await w.find('[data-prueba="anular-apertura"]').trigger('click')
    await flushPromises()
    /* No se borra nada sin confirmar. */
    expect(api.delete).not.toHaveBeenCalled()
    const confirmar = w.findAll('button').find((b) => b.text().includes('Sí, anular apertura'))
    expect(confirmar).toBeDefined()
    await confirmar!.trigger('click')
    await flushPromises()

    expect(api.delete).toHaveBeenCalledWith('/caja/7', expect.anything())
    expect(w.text()).toContain('Abrir sesión de caja')
    expect(w.find('#monto-inicial').exists()).toBe(true)
  })

  it('el historial rotula las aperturas anuladas y no ofrece imprimir su cierre', async () => {
    comoRol('administrador')
    const fila = {
      ...sesionBase,
      movimientos: undefined,
      monto_esperado: null,
      monto_contado: null,
      diferencia: null,
    }
    vi.mocked(api.get).mockImplementation(async (url: string) => {
      if (url === '/caja/actual') return { data: { sesion: null, arqueo: null } }
      if (url === '/caja/historial') {
        return {
          data: {
            kpis: { total_sesiones: 1, total_ventas_efectivo: 0, diferencia_acumulada: 0 },
            sesiones: [
              { ...fila, id: 8, estado: 'anulada', anulada_en: '2026-12-06T08:05:00Z' },
              { ...fila, id: 9, estado: 'cerrada', cerrada_en: '2026-12-06T18:00:00Z' },
            ],
          },
        }
      }
      return { data: {} }
    })

    const w = mount(AdminCajaView, { global: { stubs: { Teleport: true } } })
    await flushPromises()
    const tabHistorial = w.findAll('[role="tab"]').find((el) => el.text().includes('Historial'))
    await tabHistorial!.trigger('click')
    await flushPromises()

    expect(w.text()).toContain('Anulada')
    expect(w.find('[data-prueba="imprimir-cierre-8"]').exists()).toBe(false)
    expect(w.find('[data-prueba="imprimir-cierre-9"]').exists()).toBe(true)
  })
})
