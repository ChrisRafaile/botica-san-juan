import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AdminBillingView from '../views/AdminBillingView.vue'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
  },
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ name: 'admin-billing-sunat', path: '/admin/billing/sunat', query: {}, params: {} }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

const doc = (sunatStatus: string) => ({
  id: 12,
  orderId: 13,
  number: 'B001-00000012',
  type: 'boleta',
  customerName: 'Cliente',
  customerDoc: 'Sin documento',
  total: 8,
  sunatStatus,
})

const botonEnviar = (wrapper: ReturnType<typeof mount>) =>
  wrapper.find('button[title="Enviar a SUNAT"], button[title="Enviando a SUNAT…"], button[title="Ya aceptado por SUNAT"]')

describe('AdminBillingView: envío a SUNAT', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(api.get).mockImplementation(async (url: string) => {
      if (url === '/facturacion/documentos') return { data: { data: [doc('pendiente')] } }
      return { data: { data: [] } }
    })
  })

  it('un doble clic envía una sola vez y muestra estado de carga', async () => {
    type Resolver<T> = Parameters<ConstructorParameters<typeof Promise<T>>[0]>[0]
    let resolver!: Resolver<{ data: unknown }>
    vi.mocked(api.post).mockReturnValue(new Promise<{ data: unknown }>((r) => { resolver = r }))

    const wrapper = mount(AdminBillingView)
    await flushPromises()

    const boton = botonEnviar(wrapper)
    await boton.trigger('click')
    await boton.trigger('click')

    expect(api.post).toHaveBeenCalledTimes(1)
    expect(botonEnviar(wrapper).attributes('disabled')).toBeDefined()
    expect(botonEnviar(wrapper).attributes('aria-busy')).toBe('true')
    expect(botonEnviar(wrapper).find('.animate-spin').exists()).toBe(true)

    resolver({ data: { documento: doc('aceptada') } })
    await flushPromises()

    // Aceptada: el botón queda deshabilitado para siempre, sin spinner.
    expect(botonEnviar(wrapper).attributes('disabled')).toBeDefined()
    expect(botonEnviar(wrapper).attributes('title')).toBe('Ya aceptado por SUNAT')
    expect(botonEnviar(wrapper).find('.animate-spin').exists()).toBe(false)
  })

  it('si el backend responde 409 no lo trata como error de envío y libera el botón', async () => {
    vi.mocked(api.post).mockRejectedValue(Object.assign(new Error('409'), {
      isAxiosError: true,
      response: { status: 409, data: { message: 'El comprobante ya se esta enviando a SUNAT.', documento: doc('pendiente') } },
    }))

    const wrapper = mount(AdminBillingView)
    await flushPromises()

    await botonEnviar(wrapper).trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenCalledTimes(1)
    expect(botonEnviar(wrapper).attributes('disabled')).toBeUndefined()
  })
})
