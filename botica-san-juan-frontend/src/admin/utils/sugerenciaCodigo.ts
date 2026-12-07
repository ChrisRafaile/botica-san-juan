import api from '@/services/api'

/**
 * Sugerencia de nombre y marca para un código de barras que aún no está en
 * el catálogo. La API la busca en Open Food/Beauty/Products Facts y
 * UPCitemdb, y solo acepta coincidencias exactas del código.
 */
export interface SugerenciaCodigo {
  encontrado: boolean
  codigo: string
  nombre?: string
  marca?: string | null
  fuente?: string
}

/** Tope de espera: la sugerencia es opcional, el formulario no la necesita. */
const ESPERA_MAXIMA_MS = 8000

export async function buscarSugerenciaCodigo(codigo: string, signal?: AbortSignal): Promise<SugerenciaCodigo> {
  const { data } = await api.get<SugerenciaCodigo>(
    `/productos/sugerencia-codigo/${encodeURIComponent(codigo.trim())}`,
    { signal, timeout: ESPERA_MAXIMA_MS },
  )
  return data
}
