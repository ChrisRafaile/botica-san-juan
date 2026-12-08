/**
 * Clientes de mostrador y consulta de DNI (RENIEC) / RUC (SUNAT).
 *
 * La consulta la hace el backend (la API externa no admite llamadas desde el
 * navegador y el token no debe salir del servidor). Primero mira los clientes
 * ya guardados; solo si no está, gasta una consulta.
 */
import api from '@/services/api'

export type TipoDocumentoCliente = 'dni' | 'ruc' | 'ce'

export interface ClienteMostrador {
  id?: number
  tipo_documento: TipoDocumentoCliente
  numero_documento: string
  nombre: string
  direccion?: string | null
  distrito?: string | null
  provincia?: string | null
  departamento?: string | null
  ubigeo?: string | null
  telefono?: string | null
  correo?: string | null
  estado_sunat?: string | null
  condicion_sunat?: string | null
}

export interface ResultadoConsulta extends ClienteMostrador {
  fuente: 'clientes' | 'reniec' | 'sunat'
  cliente_id: number | null
}

/** 8 dígitos → DNI, 11 → RUC; cualquier otra cosa no se puede consultar. */
export function tipoConsultable(numero: string): 'dni' | 'ruc' | null {
  const limpio = numero.replace(/\D/g, '')
  if (limpio.length === 8) return 'dni'
  if (limpio.length === 11) return 'ruc'
  return null
}

/** Dígito verificador del RUC (módulo 11 de SUNAT). */
export function rucValido(ruc: string): boolean {
  if (!/^(10|15|16|17|20)\d{9}$/.test(ruc)) return false
  const pesos = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2]
  const suma = pesos.reduce((acc, peso, i) => acc + Number(ruc[i]) * peso, 0)
  let digito = 11 - (suma % 11)
  if (digito === 10) digito = 0
  if (digito === 11) digito = 1
  return digito === Number(ruc[10])
}

export async function consultarDocumento(tipo: 'dni' | 'ruc', numero: string): Promise<ResultadoConsulta> {
  const { data } = await api.get<{ data: ResultadoConsulta }>(
    `/clientes/consultar/${tipo}/${numero.replace(/\D/g, '')}`,
    { headers: { 'X-Silenciar-Aviso': '1' } },
  )
  return data.data
}

export async function guardarCliente(cliente: ClienteMostrador): Promise<ClienteMostrador> {
  const { data } = await api.post<{ data: ClienteMostrador }>('/clientes', cliente)
  return data.data
}

export async function actualizarCliente(id: number, cliente: ClienteMostrador): Promise<ClienteMostrador> {
  const { data } = await api.put<{ data: ClienteMostrador }>(`/clientes/${id}`, cliente)
  return data.data
}

export async function eliminarCliente(id: number): Promise<void> {
  await api.delete(`/clientes/${id}`)
}

export async function buscarClientes(q: string, page = 1, perPage = 20) {
  const { data } = await api.get<{
    data: ClienteMostrador[]
    current_page: number
    last_page: number
    total: number
  }>('/clientes', { params: { q: q || undefined, page, per_page: perPage } })
  return data
}

/** Mensaje legible de un error de la consulta (sin token, no encontrado…). */
export function mensajeConsulta(error: unknown): string {
  const r = (error as { response?: { status?: number; data?: { message?: string } } })?.response
  if (r?.data?.message) return r.data.message
  if (!r) return 'Sin conexión: digita los datos a mano.'
  return 'No se pudo consultar el documento.'
}
