<script setup lang="ts">
/**
 * Configuración de las exportaciones para el contador (por equipo).
 *
 * Solo tiene efecto en la app de escritorio: la carpeta donde se guardan los
 * Excel del mes y la generación automática del 1ro de cada mes. Se guarda al
 * cambiar, en este equipo; no depende del botón «Guardar cambios», que es
 * para los datos fiscales del servidor.
 */
import { reactive, watch } from 'vue'
import { Calculator, FolderOpen } from 'lucide-vue-next'
import BoticaButton from './ui/BoticaButton.vue'
import { useAdminToast } from '../composables/useAdminToast'
import { esEscritorio, mensajeDeError } from '@/services/impresionNativa'
import {
  abrirCarpetaContable,
  guardarConfiguracionContable,
  leerConfiguracionContable,
} from '../services/exportacionContable'

const escritorio = esEscritorio()
const { notifyError } = useAdminToast()

const configuracion = reactive(leerConfiguracionContable())

watch(configuracion, (valor) => guardarConfiguracionContable(valor), { deep: true })

const abrir = async () => {
  try {
    await abrirCarpetaContable()
  } catch (e) {
    notifyError('Carpeta contable', mensajeDeError(e) || 'No se pudo abrir el Explorador.')
  }
}
</script>

<template>
  <section
    class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80"
    data-test="config-contabilidad"
  >
    <h2 class="mb-1 flex items-center text-xl font-bold text-texto-primario">
      <Calculator class="mr-2 h-6 w-6 text-texto-marca" /> Contabilidad
    </h2>
    <p class="mb-4 text-sm text-texto-terciario">
      Excel de ventas que se pasa al contador el 1ro de cada mes.
      <template v-if="!escritorio">
        Estas opciones solo funcionan en la app de escritorio de la caja; en el navegador los archivos van a Descargas.
      </template>
      <template v-else>
        Se guarda en este equipo al cambiar.
      </template>
    </p>

    <div class="space-y-4">
      <div class="flex items-center justify-between gap-4 rounded-2xl bg-superficie-hundida px-4 py-4">
        <div>
          <p class="font-semibold text-texto-primario">
            Generar automáticamente el Excel de ventas del mes anterior el 1ro de cada mes
          </p>
          <p class="text-sm text-texto-terciario">
            Al iniciar sesión en un mes nuevo, si Registro_Ventas del mes anterior no está en la carpeta, se descarga y se guarda solo.
          </p>
        </div>
        <label class="relative inline-flex shrink-0 cursor-pointer items-center">
          <input
            v-model="configuracion.autoGenerar"
            type="checkbox"
            class="sr-only peer"
            :disabled="!escritorio"
            data-test="config-auto-generar"
            aria-label="Generar automáticamente el Excel de ventas del mes anterior"
          />
          <div class="peer h-6 w-11 rounded-full bg-superficie-interactiva-activa after:absolute after:left-[2px] after:top-[2px] after:h-5 after:w-5 after:rounded-full after:bg-superficie-elevada after:transition-all after:content-[''] peer-checked:bg-botica-600 peer-checked:after:translate-x-full peer-disabled:opacity-50"></div>
        </label>
      </div>

      <div>
        <label
          for="config-carpeta-contable"
          class="mb-2 block text-sm font-medium text-texto-secundario"
        >Carpeta base</label>
        <div class="flex flex-col gap-3 sm:flex-row">
          <input
            id="config-carpeta-contable"
            v-model="configuracion.carpetaBase"
            type="text"
            :disabled="!escritorio"
            data-test="config-carpeta-base"
            placeholder="Documentos\Botica San Juan\Contabilidad (por defecto)"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20 disabled:opacity-60"
          />
          <BoticaButton
            v-if="escritorio"
            :icono="FolderOpen"
            data-test="config-abrir-carpeta"
            @click="abrir"
          >
            Abrir
          </BoticaButton>
        </div>
        <p class="mt-2 text-xs text-texto-terciario">
          Vacío usa Documentos\Botica San Juan\Contabilidad. Para respaldar en la nube, pega una ruta completa de OneDrive, por ejemplo C:\Users\Botica\OneDrive\Contabilidad. Dentro se crea una carpeta por año y mes: 2026\11-Noviembre.
        </p>
      </div>
    </div>
  </section>
</template>
