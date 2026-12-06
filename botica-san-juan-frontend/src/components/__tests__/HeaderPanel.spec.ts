import { describe, expect, it, beforeEach } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createRouter, createMemoryHistory } from 'vue-router'
import Header from '../Header.vue'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] })

async function abrirMenu(rol: string) {
  const auth = useAuthStore()
  auth.setUser({ id: 1, nombre: 'Prueba', rol } as never)
  const w = mount(Header, { global: { plugins: [router], stubs: { AvatarUsuario: true, SelectorTema: true, DialogoConfirmacion: true } } })
  await w.find('button[class*="space-x-2"]').trigger('click')
  return w
}

describe('Header público: acceso al panel', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('un administrador ve «Panel administrativo» que lleva a /admin', async () => {
    const w = await abrirMenu('administrador')
    const enlace = w.find('[data-prueba="ir-al-panel"]')
    expect(enlace.exists()).toBe(true)
    expect(enlace.attributes('href')).toBe('/admin')
  })

  it('un cliente no lo ve', async () => {
    const w = await abrirMenu('cliente')
    expect(w.find('[data-prueba="ir-al-panel"]').exists()).toBe(false)
    expect(w.text()).toContain('Mi Perfil')
  })
})
