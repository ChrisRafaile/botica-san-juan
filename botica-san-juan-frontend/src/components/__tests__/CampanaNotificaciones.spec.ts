import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { reiniciarBandejaNotificaciones } from '@/composables/useBandejaNotificaciones'
import CampanaNotificaciones from '../CampanaNotificaciones.vue'
import AdminTopbar from '@/admin/components/AdminTopbar.vue'
import { reiniciarEstadoConexion } from '@/admin/composables/useEstadoConexion'

vi.mock('@/services/api', () => ({
  default: { get: vi.fn(), patch: vi.fn(), post: vi.fn() },
}))

const hace5min = new Date(Date.now() - 5 * 60_000).toISOString()

function respuestas(data: unknown[], noLeidas: number) {
  vi.mocked(api.get).mockImplementation(async (url: string) => {
    if (url === '/notificaciones') return { data: { data, no_leidas: noLeidas } }
    if (url === '/notificaciones/no-leidas') return { data: { no_leidas: noLeidas } }
    if (url === '/salud') return { data: { ok: true, base: true, cola: null, version: '1.0.2', hora: '' } }
    return { data: {} }
  })
}

function crearRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<p>Inicio</p>' } },
      { path: '/admin/inventory', component: { template: '<p>Inventario</p>' } },
    ],
  })
}

beforeEach(() => {
  setActivePinia(createPinia())
  reiniciarBandejaNotificaciones()
  vi.clearAllMocks()
  useAuthStore().setUser({ id: 1, nombre: 'Ana', email: 'a@b.pe', dni: '12345678', rol: 'administrador' } as never)
})

afterEach(() => {
  reiniciarBandejaNotificaciones()
  reiniciarEstadoConexion()
  document.body.innerHTML = ''
})

describe('CampanaNotificaciones', () => {
  it('muestra el contador, abre el panel con la lista y el tiempo relativo en español', async () => {
    respuestas([
      { id: 1, tipo: 'stock', titulo: 'Stock bajo', mensaje: 'Quedan 2 cajas de Paracetamol', enlace: '/admin/inventory', nivel: 'aviso', leida: false, creada_en: hace5min },
      { id: 2, tipo: 'info', titulo: 'Cierre listo', mensaje: '', enlace: null, nivel: 'info', leida: true, creada_en: hace5min },
    ], 1)
    const router = crearRouter()
    await router.push('/')
    const w = mount(CampanaNotificaciones, { global: { plugins: [router] }, attachTo: document.body })
    await flushPromises()

    const boton = w.find('[data-prueba="boton-campana"]')
    expect(w.find('[data-prueba="badge-campana"]').text()).toBe('1')
    expect(boton.attributes('aria-label')).toBe('Notificaciones: 1 sin leer')
    expect(boton.attributes('aria-expanded')).toBe('false')

    await boton.trigger('click')
    await flushPromises()
    expect(boton.attributes('aria-expanded')).toBe('true')
    const panel = w.find('[data-prueba="panel-notificaciones"]')
    expect(panel.text()).toContain('Stock bajo')
    expect(panel.text()).toContain('Quedan 2 cajas de Paracetamol')
    expect(panel.text()).toContain('hace 5 minutos')
    expect(panel.text()).toContain('Marcar todas como leídas')

    /* Escape cierra y devuelve el foco a la campana. */
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(w.find('[data-prueba="panel-notificaciones"]').exists()).toBe(false)
    expect(document.activeElement).toBe(boton.element)
    w.unmount()
  })

  it('al pulsar una notificación la marca leída y navega a su enlace', async () => {
    respuestas([
      { id: 9, tipo: 'stock', titulo: 'Stock bajo', mensaje: '', enlace: '/admin/inventory', nivel: 'critico', leida: false, creada_en: hace5min },
    ], 1)
    vi.mocked(api.patch).mockResolvedValue({ data: { ok: true, no_leidas: 0 } })
    const router = crearRouter()
    await router.push('/')
    const w = mount(CampanaNotificaciones, { global: { plugins: [router] }, attachTo: document.body })
    await flushPromises()

    await w.find('[data-prueba="boton-campana"]').trigger('click')
    await flushPromises()
    await w.find('[data-prueba="notificacion-9"]').trigger('click')
    await flushPromises()

    expect(api.patch).toHaveBeenCalledWith('/notificaciones/9/leida', undefined, expect.anything())
    expect(router.currentRoute.value.path).toBe('/admin/inventory')
    expect(w.find('[data-prueba="badge-campana"]').exists()).toBe(false)
    w.unmount()
  })

  it('sin notificaciones muestra el estado vacío y se cierra con clic fuera', async () => {
    respuestas([], 0)
    const router = crearRouter()
    await router.push('/')
    const w = mount(CampanaNotificaciones, { global: { plugins: [router] }, attachTo: document.body })
    await flushPromises()

    expect(w.find('[data-prueba="badge-campana"]').exists()).toBe(false)
    await w.find('[data-prueba="boton-campana"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-prueba="sin-notificaciones"]').text()).toContain('No tienes notificaciones')
    expect(w.find('[data-prueba="marcar-todas"]').exists()).toBe(false)

    document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await flushPromises()
    expect(w.find('[data-prueba="panel-notificaciones"]').exists()).toBe(false)
    w.unmount()
  })

  it('si falla la carga, lo dice en el panel y permite reintentar', async () => {
    vi.mocked(api.get).mockRejectedValue(new Error('caída'))
    const router = crearRouter()
    await router.push('/')
    const w = mount(CampanaNotificaciones, { global: { plugins: [router] }, attachTo: document.body })
    await flushPromises()

    await w.find('[data-prueba="boton-campana"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-prueba="error-notificaciones"]').text()).toContain('No se pudieron cargar')
    w.unmount()
  })
})

describe('AdminTopbar: campana e indicador de conexión', () => {
  it('la campana muestra el contador real y abre el panel; la barra indica «En línea · sincronizado»', async () => {
    respuestas([
      { id: 1, tipo: 'sunat', titulo: 'Envíos SUNAT pendientes', mensaje: '3 boletas', enlace: null, nivel: 'critico', leida: false, creada_en: hace5min },
      { id: 2, tipo: 'stock', titulo: 'Stock bajo', mensaje: '', enlace: null, nivel: 'aviso', leida: false, creada_en: hace5min },
    ], 2)
    const router = crearRouter()
    await router.push('/')
    const w = mount(AdminTopbar, {
      props: { rutaActual: '/admin/home', colapsada: false, usuario: { nombre: 'Ana', rol: 'administrador' } },
      global: { plugins: [router], stubs: { AdminBreadcrumbs: true } },
      attachTo: document.body,
    })
    await flushPromises()

    expect(w.find('[data-prueba="badge-campana"]').text()).toBe('2')
    await w.find('[data-prueba="boton-campana"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-prueba="panel-notificaciones"]').text()).toContain('Envíos SUNAT pendientes')

    const conexion = w.find('[data-prueba="estado-conexion-topbar"]')
    expect(api.get).toHaveBeenCalledWith('/salud', expect.anything())
    expect(conexion.text()).toContain('En línea · sincronizado')
    expect(conexion.attributes('title')).toContain('misma API y la misma base de datos en la nube')
    expect(conexion.attributes('title')).toContain('localhost')
    expect(conexion.attributes('title')).toContain('API 1.0.2')
    w.unmount()
  })

  it('si /salud responde 503 con la base caída, muestra «Sin conexión» y lo explica', async () => {
    vi.mocked(api.get).mockImplementation(async (url: string) => {
      if (url === '/salud') {
        throw Object.assign(new Error('503'), { response: { status: 503, data: { ok: false, base: false, cola: null, version: '1.0.2' } } })
      }
      if (url === '/notificaciones') return { data: { data: [], no_leidas: 0 } }
      return { data: {} }
    })
    const router = crearRouter()
    await router.push('/')
    const w = mount(AdminTopbar, {
      props: { rutaActual: '/admin/home', colapsada: false, usuario: null },
      global: { plugins: [router], stubs: { AdminBreadcrumbs: true } },
    })
    await flushPromises()

    const conexion = w.find('[data-prueba="estado-conexion-topbar"]')
    expect(conexion.text()).toContain('Sin conexión')
    expect(conexion.attributes('title')).toContain('la base de datos no')
    w.unmount()
  })

  it('sin respuesta del servidor muestra «Sin conexión»', async () => {
    vi.mocked(api.get).mockImplementation(async (url: string) => {
      if (url === '/notificaciones') return { data: { data: [], no_leidas: 0 } }
      throw new Error('Network Error')
    })
    const router = crearRouter()
    await router.push('/')
    const w = mount(AdminTopbar, {
      props: { rutaActual: '/admin/home', colapsada: false, usuario: null },
      global: { plugins: [router], stubs: { AdminBreadcrumbs: true } },
    })
    await flushPromises()

    expect(w.find('[data-prueba="estado-conexion-topbar"]').text()).toContain('Sin conexión')
    w.unmount()
  })
})
