import { afterEach, describe, expect, it, vi } from 'vitest'
import type { InternalAxiosRequestConfig } from 'axios'
import api from '@/services/api'

/* Adaptador falso: responde 200 sin red. */
api.defaults.adapter = async (config: InternalAxiosRequestConfig) => ({
  data: {},
  status: 200,
  statusText: 'OK',
  headers: {},
  config,
})

describe('api · anuncio de operaciones para la campanita', () => {
  const escuchar = vi.fn()
  window.addEventListener('botica:operacion', escuchar)

  afterEach(() => escuchar.mockClear())

  it('anuncia una escritura en una ruta que puede generar avisos', async () => {
    await api.post('/pos/ventas', {})
    await api.patch('/caja/1/monto-inicial', {})
    expect(escuchar).toHaveBeenCalledTimes(2)
    expect((escuchar.mock.calls[0]?.[0] as CustomEvent).detail).toEqual({ url: '/pos/ventas' })
  })

  it('no anuncia lecturas, la propia bandeja ni rutas ajenas', async () => {
    await api.get('/pos/productos')
    await api.post('/notificaciones/leer-todas')
    await api.post('/auth/login', {})
    await api.post('/posiciones', {})
    expect(escuchar).not.toHaveBeenCalled()
  })
})
