import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@/services/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/offline/catalogo', () => ({ buscarEnCatalogoLocal: vi.fn() }))

import { usePuntoVenta, type FormaVenta, type ProductoPos } from '../usePuntoVenta'

const unidad: FormaVenta = { unidad_venta: 'unidad', factor_unidades: 1, precio: 1, maximo_vendible: 200, disponible: true }
const caja: FormaVenta = { unidad_venta: 'caja', factor_unidades: 33, precio: 33, maximo_vendible: 6, disponible: true }
const magnesol = { id: 4439, nombre: 'MAGNESOL NARANJA', formas_venta: [unidad, caja], stock_disponible: 200 } as unknown as ProductoPos

describe('línea del carrito: presentación y P.U.', () => {
  beforeEach(() => localStorage.clear())

  it('editar el P.U. cambia el importe y viaja al servidor', () => {
    const pv = usePuntoVenta()
    pv.vaciar()
    pv.agregar(magnesol, unidad, 3)
    const clave = pv.lineas.value[0]!.clave

    pv.cambiarPrecio(clave, 0.9)

    expect(pv.totales.value.total).toBeCloseTo(2.7)
    expect(pv.itemsParaApi.value).toEqual([{ producto_id: 4439, unidad_venta: 'unidad', cantidad: 3, precio_unitario: 0.9 }])
  })

  it('volver al precio de la ficha deja de mandarlo', () => {
    const pv = usePuntoVenta()
    pv.vaciar()
    pv.agregar(magnesol, unidad, 1)
    const clave = pv.lineas.value[0]!.clave

    pv.cambiarPrecio(clave, 0.9)
    pv.cambiarPrecio(clave, 1)

    expect(pv.itemsParaApi.value[0]).not.toHaveProperty('precio_unitario')
  })

  it('cambiar a caja conserva la cantidad y olvida el precio editado', () => {
    const pv = usePuntoVenta()
    pv.vaciar()
    pv.agregar(magnesol, unidad, 2)
    const clave = pv.lineas.value[0]!.clave
    pv.cambiarPrecio(clave, 0.8)

    pv.cambiarForma(clave, caja)

    expect(pv.lineas.value).toHaveLength(1)
    expect(pv.lineas.value[0]!.forma.unidad_venta).toBe('caja')
    expect(pv.lineas.value[0]!.cantidad).toBe(2)
    expect(pv.totales.value.total).toBe(66)
    expect(pv.itemsParaApi.value[0]).toEqual({ producto_id: 4439, unidad_venta: 'caja', cantidad: 2 })
  })

  it('si ya había una línea en caja, se suman', () => {
    const pv = usePuntoVenta()
    pv.vaciar()
    pv.agregar(magnesol, caja, 1)
    pv.agregar(magnesol, unidad, 2)
    const claveUnidad = pv.lineas.value.find((l) => l.forma.unidad_venta === 'unidad')!.clave

    pv.cambiarForma(claveUnidad, caja)

    expect(pv.lineas.value).toHaveLength(1)
    expect(pv.lineas.value[0]!.cantidad).toBe(3)
  })
})
