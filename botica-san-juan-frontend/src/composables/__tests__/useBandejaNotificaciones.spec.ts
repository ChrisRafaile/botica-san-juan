import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import {
  ESPERA_NAVEGACION_MS,
  ESPERA_OPERACION_MS,
  EVENTO_OPERACION,
  INTERVALO_BANDEJA_MS,
  reiniciarBandejaNotificaciones,
  useBandejaNotificaciones,
} from '../useBandejaNotificaciones'

vi.mock('@/services/api', () => ({
  default: { get: vi.fn(), patch: vi.fn(), post: vi.fn() },
}))

const lista = () => ({
  data: [
    { id: 1, tipo: 'stock', titulo: 'Stock bajo', mensaje: 'Paracetamol', enlace: '/admin/inventory', nivel: 'aviso', leida: false, creada_en: '2026-12-06T10:00:00Z' },
    { id: 2, tipo: 'sunat', titulo: 'SUNAT', mensaje: 'Pendientes', enlace: null, nivel: 'critico', leida: false, creada_en: '2026-12-06T09:00:00Z' },
    { id: 3, tipo: 'info', titulo: 'Bienvenido', mensaje: '', enlace: null, nivel: 'info', leida: true, creada_en: '2026-12-05T09:00:00Z' },
  ],
  no_leidas: 2,
})

function montarConsumidor() {
  let bandeja!: ReturnType<typeof useBandejaNotificaciones>
  const Consumidor = defineComponent({
    setup() {
      bandeja = useBandejaNotificaciones()
      return () => h('div')
    },
  })
  const w = mount(Consumidor)
  return { w, bandeja: () => bandeja }
}

function conSesion() {
  useAuthStore().setUser({ id: 5, nombre: 'Ana', email: 'a@b.pe', dni: '12345678', rol: 'administrador' } as never)
}

function respuestas(contador: () => number) {
  vi.mocked(api.get).mockImplementation(async (url: string) => {
    if (url === '/notificaciones') return { data: lista() }
    if (url === '/notificaciones/no-leidas') return { data: { no_leidas: contador() } }
    return { data: {} }
  })
}

beforeEach(() => {
  setActivePinia(createPinia())
  reiniciarBandejaNotificaciones()
  vi.clearAllMocks()
})

afterEach(() => {
  reiniciarBandejaNotificaciones()
  vi.useRealTimers()
})

describe('useBandejaNotificaciones', () => {
  it('sin sesión no consulta nada', async () => {
    respuestas(() => 0)
    const { bandeja, w } = montarConsumidor()
    await flushPromises()
    expect(api.get).not.toHaveBeenCalled()
    expect(bandeja().noLeidas.value).toBe(0)
    w.unmount()
  })

  it('con sesión carga la lista y el contador real (solo las últimas 20)', async () => {
    conSesion()
    respuestas(() => 2)
    const { bandeja, w } = montarConsumidor()
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/notificaciones', expect.objectContaining({ params: { limite: 20 } }))
    expect(bandeja().notificaciones.value).toHaveLength(3)
    expect(bandeja().noLeidas.value).toBe(2)
    w.unmount()
  })

  it('sondea el contador cada 60 s, recarga la lista si cambió y se pausa con la pestaña oculta', async () => {
    vi.useFakeTimers()
    conSesion()
    let contador = 2
    respuestas(() => contador)
    const { bandeja, w } = montarConsumidor()
    await flushPromises()
    vi.mocked(api.get).mockClear()

    await vi.advanceTimersByTimeAsync(INTERVALO_BANDEJA_MS)
    expect(api.get).toHaveBeenCalledWith('/notificaciones/no-leidas', expect.anything())
    /* Sin cambios: no hace falta volver a pedir la lista. */
    expect(api.get).not.toHaveBeenCalledWith('/notificaciones', expect.anything())

    contador = 5
    await vi.advanceTimersByTimeAsync(INTERVALO_BANDEJA_MS)
    expect(api.get).toHaveBeenCalledWith('/notificaciones', expect.anything())

    /* Pestaña oculta: el sondeo se detiene. */
    vi.mocked(api.get).mockClear()
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => true })
    document.dispatchEvent(new Event('visibilitychange'))
    await vi.advanceTimersByTimeAsync(INTERVALO_BANDEJA_MS * 3)
    expect(api.get).not.toHaveBeenCalled()

    /* Al volver se refresca al momento, sin esperar al siguiente ciclo. */
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => false })
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/notificaciones/no-leidas', expect.anything())
    expect(bandeja().noLeidas.value).toBe(2)

    w.unmount()
  })

  it('refresca al recuperar el foco de la ventana', async () => {
    conSesion()
    respuestas(() => 2)
    const { w } = montarConsumidor()
    await flushPromises()
    vi.mocked(api.get).mockClear()

    window.dispatchEvent(new Event('focus'))
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/notificaciones/no-leidas', expect.anything())
    w.unmount()
  })

  it('tras una operación clave refresca una sola vez, juntando las seguidas', async () => {
    vi.useFakeTimers()
    conSesion()
    let contador = 2
    respuestas(() => contador)
    const { bandeja, w } = montarConsumidor()
    await flushPromises()
    vi.mocked(api.get).mockClear()

    contador = 3
    window.dispatchEvent(new CustomEvent(EVENTO_OPERACION, { detail: { url: '/pos/ventas' } }))
    window.dispatchEvent(new CustomEvent(EVENTO_OPERACION, { detail: { url: '/caja/movimientos' } }))
    await vi.advanceTimersByTimeAsync(ESPERA_OPERACION_MS - 100)
    expect(api.get).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(200)
    const consultasContador = vi.mocked(api.get).mock.calls.filter(([url]) => url === '/notificaciones/no-leidas')
    expect(consultasContador).toHaveLength(1)
    /* El contador cambió: trae también la lista. */
    expect(api.get).toHaveBeenCalledWith('/notificaciones', expect.anything())
    expect(bandeja().noLeidas.value).toBe(2)
    w.unmount()
  })

  it('al cambiar de pantalla refresca como mucho una vez cada 20 s', async () => {
    vi.useFakeTimers()
    conSesion()
    respuestas(() => 2)
    const { bandeja, w } = montarConsumidor()
    await flushPromises()
    vi.mocked(api.get).mockClear()

    /* Recién cargada: navegar enseguida no repite la consulta. */
    bandeja().refrescarPorNavegacion()
    await flushPromises()
    expect(api.get).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(ESPERA_NAVEGACION_MS)
    vi.mocked(api.get).mockClear()
    bandeja().refrescarPorNavegacion()
    bandeja().refrescarPorNavegacion()
    await flushPromises()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(api.get).toHaveBeenCalledWith('/notificaciones/no-leidas', expect.anything())
    w.unmount()
  })

  it('marcar una es optimista y usa el contador del servidor', async () => {
    conSesion()
    respuestas(() => 2)
    // eslint-disable-next-line no-unused-vars -- nombre de parámetro en un tipo
    let resolver!: (valor: unknown) => void
    vi.mocked(api.patch).mockReturnValue(new Promise((r) => { resolver = r }) as never)
    const { bandeja, w } = montarConsumidor()
    await flushPromises()

    const promesa = bandeja().marcarLeida(1)
    /* Antes de que conteste el servidor, ya bajó. */
    expect(bandeja().noLeidas.value).toBe(1)
    expect(bandeja().notificaciones.value.find((n) => n.id === 1)?.leida).toBe(true)

    resolver({ data: { ok: true, no_leidas: 1 } })
    await promesa
    expect(api.patch).toHaveBeenCalledWith('/notificaciones/1/leida', undefined, expect.anything())
    expect(bandeja().noLeidas.value).toBe(1)
    w.unmount()
  })

  it('si marcar una falla, se revierte', async () => {
    conSesion()
    respuestas(() => 2)
    vi.mocked(api.patch).mockRejectedValue(new Error('caída'))
    const { bandeja, w } = montarConsumidor()
    await flushPromises()

    await bandeja().marcarLeida(2)
    expect(bandeja().noLeidas.value).toBe(2)
    expect(bandeja().notificaciones.value.find((n) => n.id === 2)?.leida).toBe(false)
    w.unmount()
  })

  it('marcar todas deja el contador en cero y avisa al servidor', async () => {
    conSesion()
    respuestas(() => 2)
    vi.mocked(api.post).mockResolvedValue({ data: { ok: true, no_leidas: 0 } })
    const { bandeja, w } = montarConsumidor()
    await flushPromises()

    await bandeja().marcarTodas()
    expect(api.post).toHaveBeenCalledWith('/notificaciones/leer-todas', undefined, expect.anything())
    expect(bandeja().noLeidas.value).toBe(0)
    expect(bandeja().notificaciones.value.every((n) => n.leida)).toBe(true)
    w.unmount()
  })

  it('al cerrar sesión se vacía la bandeja', async () => {
    conSesion()
    respuestas(() => 2)
    const { bandeja, w } = montarConsumidor()
    await flushPromises()
    expect(bandeja().noLeidas.value).toBe(2)

    useAuthStore().user = null
    await flushPromises()
    expect(bandeja().noLeidas.value).toBe(0)
    expect(bandeja().notificaciones.value).toHaveLength(0)
    w.unmount()
  })
})
