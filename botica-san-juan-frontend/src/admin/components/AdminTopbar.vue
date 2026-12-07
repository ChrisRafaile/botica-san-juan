<script setup lang="ts">
/**
 * AdminTopbar · Botica San Juan
 * ---------------------------------------------------------------------------
 * Barra superior del panel: control de la lateral, migas de pan, buscador,
 * selector de tema, notificaciones y menú de usuario.
 *
 * Detalles que importan:
 * - El menú de usuario se cierra con Escape y al hacer clic fuera, y devuelve
 *   el foco al botón que lo abrió. Sin esto, quien navega con teclado queda
 *   atrapado al final del documento.
 * - El selector de tema ofrece los tres estados reales (claro, oscuro,
 *   sistema), no un interruptor de dos posiciones que ignora la preferencia
 *   del sistema operativo.
 * - `sticky` con `backdrop-blur` para que el contenido se desplace por debajo
 *   sin que la barra pierda legibilidad.
 * - La campana abre la bandeja real (`CampanaNotificaciones`); el contador sale
 *   del servidor, ya no de una prop que nadie pasaba.
 * - El indicador «En línea · sincronizado» reutiliza `useEstadoConexion` (el
 *   mismo sondeo que la barra lateral) y explica que web y escritorio usan la
 *   misma API y la misma base de datos en la nube.
 */

import { ref, computed, onMounted, onUnmounted, useTemplateRef } from 'vue'
import {
  PanelLeft,
  Search,
  Cloud,
  CloudOff,
  Sun,
  Moon,
  Monitor,
  LogOut,
  User as IconoUsuario,
  Settings as IconoAjustes,
} from 'lucide-vue-next'
import AdminBreadcrumbs from './AdminBreadcrumbs.vue'
import AvatarUsuario from '@/components/AvatarUsuario.vue'
import CampanaNotificaciones from '@/components/CampanaNotificaciones.vue'
import { useTheme, type PreferenciaTema } from '../../composables/useTheme'
import { useEstadoConexion } from '../composables/useEstadoConexion'
import { esEscritorio } from '@/services/impresionNativa'

defineProps<{
  rutaActual: string
  colapsada: boolean
  usuario?: {
    nombre?: string
    rol?: string
    avatar_data?: string | null
    avatar_oauth_url?: string | null
    foto_perfil?: string | null
    foto?: string | null
  } | null
}>()

const emit = defineEmits<{
  alternarLateral: []
  irPerfil: []
  irAjustes: []
  cerrarSesion: []
}>()

const { preferencia, esOscuro, establecerTema } = useTheme()

/* ---- Estado de la conexión ---- */
const {
  estado: estadoConexion,
  detalle: detalleConexion,
  versionApi,
  hostApi,
} = useEstadoConexion()

const plataforma = esEscritorio() ? 'aplicación de escritorio' : 'versión web'

const textoConexion = computed(() => {
  switch (estadoConexion.value) {
    case 'en-linea':
      return 'En línea · sincronizado'
    case 'lenta':
      return 'En línea · conexión lenta'
    case 'sin-conexion':
      return 'Sin conexión'
    default:
      return 'Verificando…'
  }
})

/** Explicación completa para el tooltip y los lectores de pantalla. */
const explicacionConexion = computed(() => {
  const servidor = hostApi ? ` (${hostApi}${versionApi.value ? ` · API ${versionApi.value}` : ''})` : ''
  const base = `La web y la aplicación de escritorio usan la misma API y la misma base de datos en la nube${servidor}.`
  if (estadoConexion.value === 'sin-conexion') {
    return `${detalleConexion.value} ${base} Mientras no haya conexión, los cambios no llegan a los demás equipos.`
  }
  if (estadoConexion.value === 'verificando') return `Comprobando el servidor… ${base}`
  return `Estás en la ${plataforma}. ${base} Lo que registres aquí se ve al instante en los demás equipos. ${detalleConexion.value}.`
})

const claseConexion = computed(() => {
  switch (estadoConexion.value) {
    case 'en-linea':
      return { pastilla: 'border-exito-500/30 bg-exito-50 text-exito-700 dark:bg-exito-500/15 dark:text-exito-500', punto: 'bg-exito-600' }
    case 'lenta':
      return { pastilla: 'border-alerta-500/30 bg-alerta-50 text-alerta-700 dark:bg-alerta-500/15 dark:text-alerta-500', punto: 'bg-alerta-600' }
    case 'sin-conexion':
      return { pastilla: 'border-peligro-500/30 bg-peligro-50 text-peligro-700 dark:bg-peligro-500/15 dark:text-peligro-500', punto: 'bg-peligro-600' }
    default:
      return { pastilla: 'border-borde-sutil bg-superficie-hundida text-texto-secundario', punto: 'bg-neutro-400' }
  }
})

const menuAbierto = ref(false)
const contenedorMenu = useTemplateRef<HTMLElement>('contenedorMenu')
const botonMenu = useTemplateRef<HTMLButtonElement>('botonMenu')

const opcionesTema: { valor: PreferenciaTema; etiqueta: string; icono: typeof Sun }[] = [
  { valor: 'claro', etiqueta: 'Claro', icono: Sun },
  { valor: 'oscuro', etiqueta: 'Oscuro', icono: Moon },
  { valor: 'sistema', etiqueta: 'Sistema', icono: Monitor },
]

function cerrarMenu(devolverFoco = false) {
  if (!menuAbierto.value) return
  menuAbierto.value = false
  if (devolverFoco) botonMenu.value?.focus()
}

function alClicFuera(evento: MouseEvent) {
  if (!menuAbierto.value) return
  if (!contenedorMenu.value?.contains(evento.target as Node)) {
    cerrarMenu()
  }
}

function alPulsarTecla(evento: KeyboardEvent) {
  if (evento.key === 'Escape') cerrarMenu(true)
}

onMounted(() => {
  document.addEventListener('click', alClicFuera)
  document.addEventListener('keydown', alPulsarTecla)
})

onUnmounted(() => {
  document.removeEventListener('click', alClicFuera)
  document.removeEventListener('keydown', alPulsarTecla)
})
</script>

<template>
  <header
    class="sticky top-0 z-30 flex h-16 shrink-0 items-center gap-3 border-b border-borde-sutil bg-superficie-base/85 px-4 backdrop-blur-md"
  >
    <!-- Control de la barra lateral -->
    <button
      type="button"
      class="grid size-9 shrink-0 place-items-center rounded-lg text-texto-secundario transition-colors hover:bg-superficie-interactiva hover:text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
      :aria-label="colapsada ? 'Expandir barra lateral' : 'Contraer barra lateral'"
      :aria-pressed="colapsada"
      @click="emit('alternarLateral')"
    >
      <PanelLeft
        class="size-[1.125rem]"
        aria-hidden="true"
      />
    </button>

    <div class="hidden min-w-0 md:block">
      <AdminBreadcrumbs :ruta-actual="rutaActual" />
    </div>

    <div class="flex-1" />

    <!-- Buscador -->
    <div class="relative hidden lg:block">
      <Search
        class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-texto-terciario"
        aria-hidden="true"
      />
      <input
        type="search"
        placeholder="Buscar producto, lote o comprobante…"
        class="h-9 w-72 rounded-lg border border-borde-sutil bg-superficie-hundida pl-9 pr-3 text-sm text-texto-primario placeholder:text-texto-terciario focus:border-borde-marca focus:outline-none focus:ring-2 focus:ring-botica-500/20"
        aria-label="Buscar en el panel"
      />
    </div>

    <!-- Selector de tema: grupo de tres opciones -->
    <div
      class="hidden items-center gap-0.5 rounded-lg border border-borde-sutil bg-superficie-hundida p-0.5 sm:flex"
      role="group"
      aria-label="Tema de la interfaz"
    >
      <button
        v-for="opcion in opcionesTema"
        :key="opcion.valor"
        type="button"
        class="grid size-7 place-items-center rounded-md transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
        :class="
          preferencia === opcion.valor
            ? 'bg-superficie-elevada text-texto-primario shadow-xs'
            : 'text-texto-terciario hover:text-texto-secundario'
        "
        :aria-pressed="preferencia === opcion.valor"
        :title="`Tema ${opcion.etiqueta.toLowerCase()}`"
        @click="establecerTema(opcion.valor)"
      >
        <component
          :is="opcion.icono"
          class="size-4"
          aria-hidden="true"
        />
        <span class="sr-only">Tema {{ opcion.etiqueta }}</span>
      </button>
    </div>

    <!-- Alterna claro/oscuro en pantallas pequeñas -->
    <button
      type="button"
      class="grid size-9 place-items-center rounded-lg text-texto-secundario transition-colors hover:bg-superficie-interactiva hover:text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco sm:hidden"
      :aria-label="esOscuro ? 'Cambiar a tema claro' : 'Cambiar a tema oscuro'"
      @click="establecerTema(esOscuro ? 'claro' : 'oscuro')"
    >
      <component
        :is="esOscuro ? Sun : Moon"
        class="size-[1.125rem]"
        aria-hidden="true"
      />
    </button>

    <!-- Estado de la conexión: misma API y base de datos para web y escritorio -->
    <div
      class="inline-flex shrink-0 cursor-default items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium"
      :class="claseConexion.pastilla"
      :title="explicacionConexion"
      data-prueba="estado-conexion-topbar"
    >
      <component
        :is="estadoConexion === 'sin-conexion' ? CloudOff : Cloud"
        class="size-3.5"
        aria-hidden="true"
      />
      <span
        class="size-1.5 rounded-full sm:hidden"
        :class="claseConexion.punto"
        aria-hidden="true"
      />
      <span
        class="hidden whitespace-nowrap sm:inline"
        aria-hidden="true"
      >{{ textoConexion }}</span>
      <!-- Solo el cambio de estado se anuncia; la explicación (con la latencia,
           que cambia cada ciclo) se lee al llegar al indicador. -->
      <span
        class="sr-only"
        aria-live="polite"
      >{{ textoConexion }}.</span>
      <span class="sr-only">{{ explicacionConexion }}</span>
    </div>

    <!-- Notificaciones -->
    <CampanaNotificaciones />

    <!-- Menú de usuario -->
    <div
      ref="contenedorMenu"
      class="relative"
    >
      <button
        ref="botonMenu"
        type="button"
        class="flex items-center gap-2 rounded-lg p-1 pr-2 transition-colors hover:bg-superficie-interactiva focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
        :aria-expanded="menuAbierto"
        aria-haspopup="menu"
        @click="menuAbierto = !menuAbierto"
      >
        <AvatarUsuario
          :usuario="usuario"
          tamano="sm"
        />
        <span class="hidden text-left leading-tight lg:block">
          <span class="block max-w-32 truncate text-sm font-medium text-texto-primario">
            {{ usuario?.nombre || 'Administrador' }}
          </span>
          <span class="block max-w-32 truncate text-2xs text-texto-terciario">
            {{ usuario?.rol || 'Sin rol' }}
          </span>
        </span>
      </button>

      <Transition
        enter-active-class="transition duration-150 ease-[cubic-bezier(0.22,1,0.36,1)]"
        enter-from-class="opacity-0 scale-95 -translate-y-1"
        leave-active-class="transition duration-100 ease-in"
        leave-to-class="opacity-0 scale-95"
      >
        <div
          v-if="menuAbierto"
          class="absolute right-0 top-full z-50 mt-2 w-56 origin-top-right overflow-hidden rounded-xl border border-borde-sutil bg-superficie-flotante shadow-lg"
          role="menu"
        >
          <div class="flex items-center gap-2.5 border-b border-borde-sutil px-3 py-2.5">
            <AvatarUsuario
              :usuario="usuario"
              tamano="md"
            />
            <div class="min-w-0">
              <p class="truncate text-sm font-medium text-texto-primario">
                {{ usuario?.nombre || 'Administrador' }}
              </p>
              <p class="truncate text-xs text-texto-terciario">
                {{ usuario?.rol || 'Sin rol asignado' }}
              </p>
            </div>
          </div>

          <div class="p-1">
            <button
              type="button"
              role="menuitem"
              class="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm text-texto-secundario transition-colors hover:bg-superficie-interactiva hover:text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-anillo-foco"
              @click="cerrarMenu(); emit('irPerfil')"
            >
              <IconoUsuario
                class="size-4"
                aria-hidden="true"
              />
              Mi perfil
            </button>
            <button
              type="button"
              role="menuitem"
              class="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm text-texto-secundario transition-colors hover:bg-superficie-interactiva hover:text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-anillo-foco"
              @click="cerrarMenu(); emit('irAjustes')"
            >
              <IconoAjustes
                class="size-4"
                aria-hidden="true"
              />
              Configuración
            </button>
          </div>

          <div class="border-t border-borde-sutil p-1">
            <button
              type="button"
              role="menuitem"
              class="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm text-peligro-600 transition-colors hover:bg-peligro-50 focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-anillo-foco dark:hover:bg-peligro-600/10"
              @click="cerrarMenu(); emit('cerrarSesion')"
            >
              <LogOut
                class="size-4"
                aria-hidden="true"
              />
              Cerrar sesión
            </button>
          </div>
        </div>
      </Transition>
    </div>
  </header>
</template>
