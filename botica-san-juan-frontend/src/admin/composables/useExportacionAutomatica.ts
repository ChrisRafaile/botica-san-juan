/**
 * Excel de ventas del mes anterior, generado solo al entrar en un mes nuevo.
 *
 * El contador lo recibe por WhatsApp el 1ro de cada mes. En la app de
 * escritorio, con la opción activa en Configuración, al iniciar sesión un
 * administrador se mira si `Registro_Ventas_{AAAA}-{MM}.xlsx` del mes anterior
 * ya está en la carpeta contable; si no, se descarga, se guarda y se avisa con
 * «Abrir carpeta» y «Copiar resumen».
 */
import { consultarRegistro, obtenerArchivoRegistro } from '../services/registroVentas'
import {
  copiarAlPortapapeles,
  estadoEnCarpetaContable,
  etiquetaPeriodo,
  guardarEnCarpetaContable,
  leerConfiguracionContable,
  mesAnteriorLima,
  mostrarEnExplorador,
  nombreExportacion,
  periodoLegible,
  registrarExportacion,
  resumenParaWhatsapp,
  type PeriodoExportacion,
} from '../services/exportacionContable'
import { esEscritorio, mensajeDeError } from '@/services/impresionNativa'
import { useAdminToast } from './useAdminToast'

export interface ExportacionAutomatica {
  periodo: PeriodoExportacion
  nombre: string
  ruta: string
}

/** Una sola revisión a la vez y una por mes en cada ejecución de la app. */
let enCurso: Promise<ExportacionAutomatica | null> | null = null
const revisados = new Set<string>()

/** Solo para las pruebas. */
export function reiniciarExportacionAutomatica(): void {
  enCurso = null
  revisados.clear()
}

/**
 * Genera el Excel oficial del mes anterior si hace falta. Devuelve lo que
 * guardó, o null si no correspondía (navegador, opción apagada o ya existe).
 */
export async function generarSiFalta(fecha = new Date()): Promise<ExportacionAutomatica | null> {
  if (!esEscritorio() || !leerConfiguracionContable().autoGenerar) return null
  const mes = mesAnteriorLima(fecha)
  if (revisados.has(mes)) return null
  if (enCurso) return enCurso

  enCurso = (async () => {
    const periodo: PeriodoExportacion = { mes }
    const nombre = nombreExportacion('xlsx', periodo)
    const estado = await estadoEnCarpetaContable(nombre, periodo)
    if (estado?.existe) {
      revisados.add(mes)
      return null
    }
    const { blob } = await obtenerArchivoRegistro('xlsx', periodo)
    const guardado = await guardarEnCarpetaContable(blob, nombre, periodo)
    registrarExportacion(etiquetaPeriodo(periodo), nombre, guardado.ruta)
    revisados.add(mes)
    return { periodo, nombre, ruta: guardado.ruta }
  })()

  try {
    return await enCurso
  } finally {
    enCurso = null
  }
}

export function useExportacionAutomatica() {
  const { notifySuccess, notifyError } = useAdminToast()

  const copiarResumen = async (periodo: PeriodoExportacion) => {
    try {
      const datos = await consultarRegistro(periodo)
      await copiarAlPortapapeles(resumenParaWhatsapp(periodo, datos.resumen))
      notifySuccess('Resumen copiado', 'Listo para pegar en WhatsApp junto al Excel.')
    } catch {
      notifyError('Resumen para WhatsApp', 'No se pudo preparar o copiar el resumen del periodo.')
    }
  }

  const revisar = async (fecha = new Date()) => {
    try {
      const hecho = await generarSiFalta(fecha)
      if (!hecho) return
      notifySuccess(`Excel de ventas de ${periodoLegible(hecho.periodo)} listo`, hecho.ruta, {
        duracionMs: 30000,
        acciones: [
          {
            etiqueta: 'Abrir carpeta',
            accion: async () => {
              try {
                await mostrarEnExplorador(hecho.ruta)
              } catch (e) {
                notifyError('Carpeta contable', mensajeDeError(e) || 'No se pudo abrir el Explorador.')
              }
            },
          },
          { etiqueta: 'Copiar resumen', accion: () => copiarResumen(hecho.periodo) },
        ],
      })
    } catch (e) {
      console.error('No se pudo generar el Excel de ventas del mes anterior:', e)
      notifyError(
        'Excel del mes anterior',
        `No se pudo generar automáticamente${mensajeDeError(e) ? `: ${mensajeDeError(e)}` : '.'} Descárgalo desde Facturación → Comprobantes.`,
      )
    }
  }

  return { revisar }
}
