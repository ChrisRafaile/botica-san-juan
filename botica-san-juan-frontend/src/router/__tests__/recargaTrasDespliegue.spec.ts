import { describe, expect, it, vi } from 'vitest'

import { esErrorDeCargaDePantalla, recargarUnaVez } from '../recargaTrasDespliegue'

function almacenEnMemoria() {
  const datos = new Map<string, string>()
  return {
    getItem: (k: string) => datos.get(k) ?? null,
    setItem: (k: string, v: string) => void datos.set(k, v),
  }
}

describe('recarga tras despliegue', () => {
  it('reconoce el error de Sentry BOTICA-FRONTEND-2 y sus variantes', () => {
    expect(esErrorDeCargaDePantalla(new TypeError(
      'Failed to fetch dynamically imported module: https://botica-san-juan.vercel.app/assets/LogoutView-BPvJ8pjq.js',
    ))).toBe(true)
    expect(esErrorDeCargaDePantalla(new TypeError('error loading dynamically imported module'))).toBe(true)
    expect(esErrorDeCargaDePantalla(new TypeError('Importing a module script failed.'))).toBe(true)
    expect(esErrorDeCargaDePantalla(new Error('Unable to preload CSS for /assets/x.css'))).toBe(true)
  })

  it('no confunde otros errores con un archivo que ya no existe', () => {
    expect(esErrorDeCargaDePantalla(new Error('Network Error'))).toBe(false)
    expect(esErrorDeCargaDePantalla(undefined)).toBe(false)
  })

  it('recarga una sola vez hacia la ruta pedida y no entra en bucle', () => {
    let reloj = 1_000_000
    const ir = vi.fn()
    const recargar = vi.fn()
    const entorno = { ahora: () => reloj, almacen: almacenEnMemoria(), ir, recargar }

    expect(recargarUnaVez('/logout', entorno)).toBe(true)
    expect(ir).toHaveBeenCalledWith('/logout')

    reloj += 5_000
    expect(recargarUnaVez('/logout', entorno)).toBe(false)
    expect(ir).toHaveBeenCalledTimes(1)

    /* Pasada la espera, un despliegue posterior vuelve a poder recargar. */
    reloj += 60_000
    expect(recargarUnaVez(undefined, entorno)).toBe(true)
    expect(recargar).toHaveBeenCalledTimes(1)
  })

  it('sin almacenamiento disponible no recarga, para no arriesgar un bucle', () => {
    const ir = vi.fn()
    expect(recargarUnaVez('/x', { ahora: () => 1, almacen: null, ir, recargar: vi.fn() })).toBe(false)
    expect(ir).not.toHaveBeenCalled()
  })
})
