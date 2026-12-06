import { beforeAll, describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ZonaDeFoto from '../ZonaDeFoto.vue'

/*
 * En la app de escritorio, Tauri 2 se queda con los archivos arrastrados si
 * `dragDropEnabled` está activo y el `drop` nunca llega a Vue. Con la opción
 * apagada en tauri.conf.json, el WebView entrega el evento HTML5 igual que el
 * navegador; aquí se comprueba que la zona lo procesa.
 */
beforeAll(() => {
  URL.createObjectURL = () => 'blob:vista-previa'
  URL.revokeObjectURL = () => {}
})

function soltar(archivos: File[]) {
  const w = mount(ZonaDeFoto, { props: { usuario: null, subiendo: false }, global: { stubs: { AvatarUsuario: true } } })
  const zona = w.find('[class*="border-dashed"]')
  return { w, zona, evento: { dataTransfer: { files: archivos } } }
}

describe('ZonaDeFoto: soltar un archivo', () => {
  it('una imagen válida soltada se emite para subirla', async () => {
    const imagen = new File([new Uint8Array(1024)], 'foto.webp', { type: 'image/webp' })
    const { w, zona, evento } = soltar([imagen])

    await zona.trigger('dragenter')
    expect(zona.classes()).toContain('border-botica-500')
    await zona.trigger('drop', evento)

    expect(w.emitted('seleccionar')?.[0]).toEqual([imagen])
    expect(zona.classes()).not.toContain('border-botica-500')
  })

  it('un archivo que no es imagen se rechaza con un mensaje y no se emite', async () => {
    const pdf = new File(['x'], 'receta.pdf', { type: 'application/pdf' })
    const { w, zona, evento } = soltar([pdf])

    await zona.trigger('drop', evento)

    expect(w.emitted('seleccionar')).toBeUndefined()
    expect(w.text()).toContain('JPG, PNG o WEBP')
  })

  it('la configuración de escritorio deja pasar el arrastre HTML5', async () => {
    const conf = (await import('../../../src-tauri/tauri.conf.json')).default as { app: { windows: { dragDropEnabled?: boolean }[] } }
    expect(conf.app.windows[0]?.dragDropEnabled).toBe(false)
  })
})
