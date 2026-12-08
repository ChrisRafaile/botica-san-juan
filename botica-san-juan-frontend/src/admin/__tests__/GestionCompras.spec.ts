import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import api from '@/services/api'
import GestionCompras from '../components/GestionCompras.vue'
import { calcularLinea, totalesCompra } from '../utils/compras'

const proveedores = [
  { id: 1, nombre: 'Droguería Alfa', ruc: '20100000001', activo: true },
  { id: 2, nombre: 'Distribuidora Beta', ruc: null, activo: true },
]

function pagina(data: unknown[], total: number, last = 1) {
  return { data: { data, total, last_page: last, current_page: 1 } }
}

const fila = (id: number, extra: Record<string, unknown> = {}) => ({
  id, numero_compra: `SYSV-${id}`, fecha_compra: '2026-11-20', estado: 'recibida', total: '10.00',
  proveedor: { id: 1, nombre: 'Droguería Alfa' }, detalles_count: 0, lotes_count: 2, ...extra,
})

beforeEach(() => {
  setActivePinia(createPinia())
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
})
afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
})

describe('calcularLinea (misma aritmética que CompraService)', () => {
  it('sin IGV agrega el 18 % y reparte el costo entre las unidades de la caja', () => {
    const l = calcularLinea({ cantidad: 2, factor: 28, costo: 50, descuentoPct: 10, conIgv: false, gravado: true })
    expect(l).toEqual({ unidades: 56, valor: 90, igv: 16.2, importe: 106.2, costoUnitarioBase: 1.8964 })
  })

  it('con IGV separa la base del importe digitado; un exonerado no lleva IGV', () => {
    expect(calcularLinea({ cantidad: 1, factor: 1, costo: 118, descuentoPct: 0, conIgv: true, gravado: true }))
      .toMatchObject({ valor: 100, igv: 18, importe: 118 })
    const ex = calcularLinea({ cantidad: 1, factor: 1, costo: 20, descuentoPct: 0, conIgv: false, gravado: false })
    expect(ex).toMatchObject({ valor: 20, igv: 0, importe: 20 })
    expect(totalesCompra([ex, ex])).toEqual({ subtotal: 40, igv: 0, total: 40, unidades: 2 })
  })
})

describe('GestionCompras', () => {
  it('pagina en el servidor y manda los filtros de proveedor, estado, fechas y búsqueda', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue(pagina([fila(1), fila(2)], 469, 47))
    const w = mount(GestionCompras, { props: { proveedores } })
    await flushPromises()

    expect(get).toHaveBeenLastCalledWith('/compras', { params: { page: 1, per_page: 10 } })
    expect(w.findAll('[data-prueba="fila-compra"]')).toHaveLength(2)
    expect(w.find('[data-prueba="total-compras"]').text()).toContain('469')
    expect(w.find('[data-prueba="pagina-actual"]').text()).toContain('Página 1 de 47')

    await w.find('[data-prueba="pagina-siguiente"]').trigger('click')
    await flushPromises()
    expect(get).toHaveBeenLastCalledWith('/compras', { params: { page: 2, per_page: 10 } })

    await w.find('[data-prueba="por-pagina"]').setValue('25')
    await flushPromises()
    expect(get).toHaveBeenLastCalledWith('/compras', { params: { page: 1, per_page: 25 } })

    await w.find('[data-prueba="filtro-proveedor"]').setValue('2')
    await w.find('[data-prueba="filtro-estado"]').setValue('borrador')
    await w.find('[data-prueba="filtro-desde"]').setValue('2026-11-01')
    await w.find('[data-prueba="filtro-hasta"]').setValue('2026-11-30')
    await flushPromises()
    await w.find('[data-prueba="filtro-q"]').setValue(' F002-00018744 ')
    vi.advanceTimersByTime(350)
    await flushPromises()

    expect(get).toHaveBeenLastCalledWith('/compras', {
      params: { page: 1, per_page: 25, q: 'F002-00018744', proveedor_id: 2, estado: 'borrador', desde: '2026-11-01', hasta: '2026-11-30' },
    })
  })

  it('una compra recibida no se puede editar; un borrador se puede recibir', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(pagina([fila(1), fila(2, { estado: 'borrador', numero_compra: 'OC-000002' })], 2))
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: {} })
    vi.spyOn(window, 'confirm').mockReturnValue(true)

    const w = mount(GestionCompras, { props: { proveedores } })
    await flushPromises()

    expect(w.find('[aria-label="Editar compra SYSV-1"]').exists()).toBe(false)
    expect(w.find('[aria-label="Editar compra OC-000002"]').exists()).toBe(true)

    await w.find('[aria-label="Recibir compra OC-000002"]').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/compras/2/recibir')
  })

  it('el detalle de una compra histórica muestra los lotes que ingresaron', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/compras/1') {
        return { data: { ...fila(1), proveedor_id: 1, editable: false, detalles: [], lotes: [
          { id: 7, codigo_lote: 'H1', fecha_vencimiento: '2027-03-31', cantidad_inicial: 20, cantidad_actual: 12, costo_unitario: 1.5, producto: { id: 3, nombre: 'PARACETAMOL', precio: 1 } },
        ] } }
      }
      return pagina([fila(1)], 1)
    })
    const w = mount(GestionCompras, { props: { proveedores } })
    await flushPromises()

    await w.find('[aria-label="Ver compra SYSV-1"]').trigger('click')
    await flushPromises()
    const d = w.find('[data-prueba="detalle-compra"]')
    expect(d.text()).toContain('PARACETAMOL')
    expect(d.text()).toContain('H1')
    expect(d.text()).not.toContain('Marcar como recibida')
  })

  it('la factura convierte cajas en unidades, calcula el total y envía lote, vencimiento y precio nuevo', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/pos/productos') {
        return { data: { data: [{ id: 4020, nombre: 'AMOXICILINA', concentracion: '500 mg', presentacion: 'Caja', precio: 2, tipo_afectacion_igv: '10' }] } }
      }
      return pagina([], 0)
    })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 1 } })
    vi.spyOn(window, 'confirm').mockReturnValue(true)

    const w = mount(GestionCompras, { props: { proveedores } })
    await flushPromises()
    await w.find('[data-prueba="nueva-compra"]').trigger('click')

    await w.find('[data-prueba="compra-proveedor"]').setValue('1')
    await w.find('[data-prueba="compra-factura"]').setValue('f002-00018744')
    await w.find('[data-prueba="compra-guia"]').setValue('T002-00020763')
    await w.find('[data-prueba="compra-condicion"]').setValue('credito')
    await w.find('[data-prueba="compra-sin-igv"]').trigger('click')

    await w.find('[data-prueba="buscar-producto-compra"]').setValue('amoxi')
    vi.advanceTimersByTime(300)
    await flushPromises()
    await w.find('[data-prueba="resultado-producto-compra"]').trigger('click')

    await w.find('[data-prueba="item-cantidad"]').setValue('2')
    await w.find('[data-prueba="item-factor"]').setValue('28')
    await w.find('[data-prueba="item-lote"]').setValue('me25j022')
    await w.find('[data-prueba="item-vence"]').setValue('2027-10-31')
    await w.find('[data-prueba="item-costo"]').setValue('50')
    await w.find('[data-prueba="item-descuento"]').setValue('10')
    await w.find('[data-prueba="item-precio-venta"]').setValue('2.5')

    expect(w.text()).toContain('= 56 und')
    expect(w.find('[data-prueba="item-importe"]').text()).toBe('S/ 106.20')
    expect(w.find('[data-prueba="total-factura"]').text()).toBe('S/ 106.20')

    await w.find('[data-prueba="guardar-recibir"]').trigger('click')
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/compras', expect.objectContaining({
      proveedor_id: 1,
      numero_factura: 'F002-00018744',
      guia_remision: 'T002-00020763',
      condicion_pago: 'credito',
      precios_incluyen_igv: false,
      estado: 'recibida',
      items: [{
        producto_id: 4020, cantidad: 2, factor: 28, codigo_lote: 'ME25J022', fecha_vencimiento: '2027-10-31',
        costo_unitario: 50, descuento_pct: 10, precio_venta: 2.5,
      }],
    }))
  })

  it('paridad con SYSVGES: tipo de documento, ingreso, descuento, percepción, flete y utilidad', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/pos/productos') {
        return { data: { data: [{ id: 4028, nombre: 'BONACOXIB', concentracion: '120 mg', presentacion: 'Caja x 7', precio: 3, tipo_afectacion_igv: '10' }] } }
      }
      return pagina([], 0)
    })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { id: 1 } })

    const w = mount(GestionCompras, { props: { proveedores } })
    await flushPromises()
    await w.find('[data-prueba="nueva-compra"]').trigger('click')

    await w.find('[data-prueba="compra-tipo-documento"]').setValue('boleta')
    await w.find('[data-prueba="compra-proveedor"]').setValue('1')
    await w.find('[data-prueba="compra-emision"]').setValue('2026-12-08')
    await w.find('[data-prueba="compra-ingreso"]').setValue('2026-12-09')

    await w.find('[data-prueba="buscar-producto-compra"]').setValue('bona')
    vi.advanceTimersByTime(300)
    await flushPromises()
    await w.find('[data-prueba="resultado-producto-compra"]').trigger('click')

    /* 1 caja × 7 a S/ 14 con IGV: S/ 2.00 por unidad. */
    await w.find('[data-prueba="item-factor"]').setValue('7')
    await w.find('[data-prueba="item-costo"]').setValue('14')
    expect((w.find('[data-prueba="item-utilidad"]').element as HTMLInputElement).value).toBe('50')

    /* Utilidad 75 % → precio S/ 3.50. */
    const utilidad = w.find('[data-prueba="item-utilidad"]')
    await utilidad.setValue('75')
    await utilidad.trigger('change')
    expect((w.find('[data-prueba="item-precio-venta"]').element as HTMLInputElement).value).toBe('3.5')

    await w.find('[data-prueba="compra-descuento-tipo"]').setValue('monto')
    await w.find('[data-prueba="compra-descuento-valor"]').setValue('4')
    await w.find('[data-prueba="compra-percepcion"]').setValue('2')
    await w.find('[data-prueba="compra-flete"]').setValue('5')

    /* 14 − 4 = 10; percepción 2 % = 0.20; + flete 5 = 15.20 */
    expect(w.find('[data-prueba="compra-percepcion-monto"]').text()).toBe('S/ 0.20')
    expect(w.find('[data-prueba="total-factura"]').text()).toBe('S/ 15.20')

    await w.find('[data-prueba="form-compra"]').trigger('submit')
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/compras', expect.objectContaining({
      tipo_documento: 'boleta',
      fecha_compra: '2026-12-08',
      fecha_ingreso: '2026-12-09',
      descuento_tipo: 'monto',
      descuento_valor: 4,
      percepcion_pct: 2,
      flete: 5,
      items: [expect.objectContaining({ producto_id: 4028, factor: 7, costo_unitario: 14, precio_venta: 3.5 })],
    }))
  })

  it('el ingreso de mercadería no puede ser anterior a la emisión', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(pagina([], 0))
    const post = vi.spyOn(api, 'post')

    const w = mount(GestionCompras, { props: { proveedores } })
    await flushPromises()
    await w.find('[data-prueba="nueva-compra"]').trigger('click')
    await w.find('[data-prueba="compra-proveedor"]').setValue('1')
    await w.find('[data-prueba="compra-emision"]').setValue('2026-12-08')
    await w.find('[data-prueba="compra-ingreso"]').setValue('2026-12-01')
    await w.find('[data-prueba="form-compra"]').trigger('submit')
    await flushPromises()

    expect(post).not.toHaveBeenCalled()
  })
})
