import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import api from '@/services/api'
import ClientePosPanel from '../components/ClientePosPanel.vue'

type Cliente = { nombre: string; documento: string; tipo_documento: 'dni' | 'ruc' | 'ce' | 'sin_documento' }

function montar(inicial: Partial<Cliente> = {}) {
  const valor: Cliente = { nombre: '', documento: '', tipo_documento: 'sin_documento', ...inicial }
  const w = mount(ClientePosPanel, {
    props: {
      modelValue: valor,
      'onUpdate:modelValue': (v: Cliente) => w.setProps({ modelValue: v }),
    },
  })
  return w
}

beforeEach(() => vi.restoreAllMocks())
afterEach(() => vi.restoreAllMocks())

describe('ClientePosPanel', () => {
  it('al completar un RUC consulta SUNAT y rellena razón social y dirección', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue({
      data: { data: {
        tipo_documento: 'ruc', numero_documento: '20100070970', nombre: 'DROGUERIA EJEMPLO S.A.C.',
        direccion: 'AV. LOS OLIVOS 123', distrito: 'LOS OLIVOS', provincia: 'LIMA', departamento: 'LIMA',
        fuente: 'sunat', cliente_id: null, estado_sunat: 'ACTIVO',
      } },
    })
    const w = montar()

    await w.find('[data-prueba="cliente-documento"]').setValue('20100070970')
    await flushPromises()

    expect(get).toHaveBeenCalledWith('/clientes/consultar/ruc/20100070970', expect.anything())
    const v = w.props('modelValue') as Cliente
    expect(v.tipo_documento).toBe('ruc')
    expect(v.nombre).toBe('DROGUERIA EJEMPLO S.A.C.')
    expect((w.find('[data-prueba="cliente-direccion"]').element as HTMLInputElement).value).toBe('AV. LOS OLIVOS 123')
    expect(w.find('[data-prueba="cliente-aviso"]').text()).toContain('SUNAT')
  })

  it('un RUC con dígito verificador errado no gasta consulta', async () => {
    const get = vi.spyOn(api, 'get')
    const w = montar()

    await w.find('[data-prueba="cliente-documento"]').setValue('20100070971')
    await flushPromises()

    expect(get).not.toHaveBeenCalled()
  })

  it('sin token lo dice y deja escribir el nombre a mano', async () => {
    vi.spyOn(api, 'get').mockRejectedValue({
      response: { status: 503, data: { message: 'La consulta a RENIEC / SUNAT no está configurada (falta DECOLECTA_TOKEN).' } },
    })
    const w = montar()

    await w.find('[data-prueba="cliente-documento"]').setValue('45678912')
    await flushPromises()

    expect(w.find('[data-prueba="cliente-aviso"]').text()).toContain('DECOLECTA_TOKEN')
    await w.find('[data-prueba="cliente-nombre"]').setValue('JUAN PEREZ')
    expect((w.props('modelValue') as Cliente).nombre).toBe('JUAN PEREZ')
  })

  it('guardar y asignar crea el cliente y lo deja en la venta', async () => {
    const post = vi.spyOn(api, 'post').mockResolvedValue({
      data: { data: { id: 7, tipo_documento: 'dni', numero_documento: '45678912', nombre: 'JUAN PEREZ' } },
    })
    vi.spyOn(api, 'get').mockRejectedValue({ response: { status: 404, data: { message: 'No encontrado' } } })
    const w = montar({ tipo_documento: 'dni', documento: '45678912', nombre: 'JUAN PEREZ' })

    await w.find('[data-prueba="cliente-guardar"]').trigger('click')
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/clientes', expect.objectContaining({ tipo_documento: 'dni', numero_documento: '45678912', nombre: 'JUAN PEREZ' }))
    expect(w.find('[data-prueba="cliente-aviso"]').text()).toContain('asignado')
  })
})
