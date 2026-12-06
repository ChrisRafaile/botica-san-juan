import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

const { cambiarContrasena } = vi.hoisted(() => ({ cambiarContrasena: vi.fn() }))
vi.mock('@/services/perfil', () => ({
  cambiarContrasena,
  eliminarFoto: vi.fn(),
  subirFoto: vi.fn(),
}))
vi.mock('@/services/api', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn() } }))

import AdminProfileView from '../views/AdminProfileView.vue'

function montar() {
  return mount(AdminProfileView, { global: { stubs: { ZonaDeFoto: true } } })
}

async function llenar(w: ReturnType<typeof montar>, actual: string, nueva: string, confirmacion: string) {
  await w.find('#clave-actual').setValue(actual)
  await w.find('#clave-nueva').setValue(nueva)
  await w.find('#clave-confirmacion').setValue(confirmacion)
  await w.find('form').trigger('submit.prevent')
  await flushPromises()
}

describe('Mi Perfil: cambiar contraseña', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    cambiarContrasena.mockReset()
  })

  it('exige mínimo 8 caracteres y que la confirmación coincida antes de llamar al servidor', async () => {
    const w = montar()
    await llenar(w, 'actual-123', 'corta', 'otra')
    expect(cambiarContrasena).not.toHaveBeenCalled()
    expect(w.text()).toContain('al menos 8 caracteres')
    expect(w.text()).toContain('La confirmación no coincide')
  })

  it('envía actual, nueva y confirmación, y limpia el formulario', async () => {
    cambiarContrasena.mockResolvedValue(undefined)
    const w = montar()
    await llenar(w, 'actual-123', 'NuevaClave-9', 'NuevaClave-9')
    expect(cambiarContrasena).toHaveBeenCalledOnce()
    expect(cambiarContrasena).toHaveBeenCalledWith({
      contrasena_actual: 'actual-123',
      contrasena: 'NuevaClave-9',
      contrasena_confirmation: 'NuevaClave-9',
    })
    expect((w.find('#clave-nueva').element as HTMLInputElement).value).toBe('')
  })

  it('muestra bajo el campo el error del servidor si la contraseña actual no es correcta', async () => {
    cambiarContrasena.mockRejectedValue({
      response: { status: 422, data: { errors: { contrasena_actual: ['La contraseña actual no es correcta.'] } } },
    })
    const w = montar()
    await llenar(w, 'equivocada', 'NuevaClave-9', 'NuevaClave-9')
    expect(w.text()).toContain('La contraseña actual no es correcta.')
  })
})
