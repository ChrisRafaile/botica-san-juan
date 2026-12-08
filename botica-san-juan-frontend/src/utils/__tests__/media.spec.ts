import { describe, expect, it } from 'vitest'
import { ORIGEN_API_PRODUCCION, esEntornoTauri, origenDeLaApi, urlDeMedia } from '../media'

describe('urlDeMedia', () => {
  it('trata images/default_image.png como ausencia de foto para evitar 404 en el catálogo', () => {
    expect(urlDeMedia('images/default_image.png')).toBeNull()
    expect(urlDeMedia('/images/default_image.png')).toBeNull()
    expect(urlDeMedia('  IMAGES/default_image.png  ')).toBeNull()
    expect(urlDeMedia('default_image.png')).toBeNull()
  })

  it('devuelve null ante valores vacíos o nulos', () => {
    expect(urlDeMedia(null)).toBeNull()
    expect(urlDeMedia(undefined)).toBeNull()
    expect(urlDeMedia('   ')).toBeNull()
  })

  it('conserva URLs absolutas ya resueltas', () => {
    expect(urlDeMedia('https://cdn.ejemplo.pe/productos/amoxicilina.webp')).toBe(
      'https://cdn.ejemplo.pe/productos/amoxicilina.webp',
    )
    expect(urlDeMedia('data:image/webp;base64,AAA')).toBe('data:image/webp;base64,AAA')
  })

  it('normaliza rutas relativas de storage/productos sin duplicar barras', () => {
    const resuelta = urlDeMedia('/storage/productos/38530.webp')
    expect(resuelta).toBeTruthy()
    expect(resuelta).toMatch(/\/storage\/productos\/38530\.webp$/)
    expect(urlDeMedia('storage/productos/38530.webp')).toBe(resuelta)
  })

  it('resuelve rutas relativas contra el backend de Render en Tauri (tauri.localhost y tauri:)', () => {
    const locTauriHttp = { protocol: 'http:', hostname: 'tauri.localhost' }
    const locTauriProto = { protocol: 'tauri:', hostname: 'localhost' }

    expect(esEntornoTauri(locTauriHttp)).toBe(true)
    expect(esEntornoTauri(locTauriProto)).toBe(true)

    expect(
      urlDeMedia('/storage/productos/38530.webp', { apiUrl: '/api', ubicacion: locTauriHttp, esProduccion: false }),
    ).toBe(`${ORIGEN_API_PRODUCCION}/storage/productos/38530.webp`)

    expect(
      urlDeMedia('storage/productos/38530.webp', { apiUrl: '/api', ubicacion: locTauriProto, esProduccion: false }),
    ).toBe(`${ORIGEN_API_PRODUCCION}/storage/productos/38530.webp`)
  })

  it('resuelve rutas relativas contra el backend de Render en producción web aunque VITE_API_URL sea relativa', () => {
    const locVercel = { protocol: 'https:', hostname: 'botica-san-juan.vercel.app' }

    expect(
      origenDeLaApi({ apiUrl: '/api', ubicacion: locVercel, esProduccion: true }),
    ).toBe(ORIGEN_API_PRODUCCION)

    expect(
      urlDeMedia('/storage/productos/amox.webp', { apiUrl: '/api', ubicacion: locVercel, esProduccion: true }),
    ).toBe(`${ORIGEN_API_PRODUCCION}/storage/productos/amox.webp`)
  })

  it('reescribe URLs de localhost/127.0.0.1 apuntando a /storage cuando corre en Tauri o producción', () => {
    const locTauri = { protocol: 'http:', hostname: 'tauri.localhost' }

    expect(
      urlDeMedia('http://127.0.0.1:8083/storage/productos/42.webp', {
        apiUrl: `${ORIGEN_API_PRODUCCION}/api`,
        ubicacion: locTauri,
        esProduccion: true,
      }),
    ).toBe(`${ORIGEN_API_PRODUCCION}/storage/productos/42.webp`)
  })
})
