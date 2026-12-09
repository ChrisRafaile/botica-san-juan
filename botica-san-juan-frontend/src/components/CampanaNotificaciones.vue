<script setup lang="ts">
/**
 * CampanaNotificaciones · botón de campana + panel desplegable
 * ---------------------------------------------------------------------------
 * Lo usan la barra del panel administrativo y la cabecera del portal del
 * cliente. Los datos vienen de `useBandejaNotificaciones` (estado compartido,
 * sondeo cada 60 s, al cambiar de pantalla y tras ventas, compras o ajustes).
 *
 * - El badge suma las no leídas y, si se pasa, un `extra` (en el portal: los
 *   pedidos con pago pendiente, que se muestran en el slot `antes`, fijo arriba
 *   de la lista).
 * - Accesible: `aria-expanded` y `aria-controls` en el botón, el panel es una
 *   región con nombre, Escape y clic fuera lo cierran devolviendo el foco a la
 *   campana, y al abrir el foco entra en el panel.
 * - Clic en una notificación: se marca leída y, si trae `enlace`, se navega con
 *   el router (o en pestaña nueva si es una URL externa).
 * - El contenido del servidor se pinta como texto, nunca con v-html.
 */
import { computed, nextTick, onMounted, onUnmounted, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  Bell,
  BellOff,
  CheckCheck,
  Info,
  OctagonAlert,
  RefreshCw,
  TriangleAlert,
} from 'lucide-vue-next'
import {
  useBandejaNotificaciones,
  type NivelNotificacion,
  type Notificacion,
} from '@/composables/useBandejaNotificaciones'
import { tiempoRelativo } from '@/utils/tiempoRelativo'

const props = withDefaults(
  defineProps<{
    /** Elementos ajenos a la bandeja que también cuentan en el badge. */
    extra?: number
    /** Etiqueta accesible del botón; por omisión se arma con el contador. */
    etiqueta?: string
    /** Clases del botón, para encajar con la barra de cada zona. */
    claseBoton?: string
    /** Color del badge. */
    claseBadge?: string
  }>(),
  {
    extra: 0,
    etiqueta: undefined,
    claseBoton:
      'relative grid size-9 place-items-center rounded-lg text-texto-secundario transition-colors hover:bg-superficie-interactiva hover:text-texto-primario focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco',
    claseBadge: 'bg-venc-critico',
  },
)

const emit = defineEmits<{ abrir: []; cerrar: [] }>()

const {
  notificaciones,
  noLeidas,
  cargando,
  error,
  cargadaUnaVez,
  cargar,
  refrescarPorNavegacion,
  marcarLeida,
  marcarTodas,
} = useBandejaNotificaciones()

const router = useRouter()
const route = useRoute()

const abierto = ref(false)
const contenedor = ref<HTMLElement | null>(null)
const boton = ref<HTMLButtonElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const idPanel = `panel-notificaciones-${useId()}`

const total = computed(() => noLeidas.value + Math.max(0, props.extra))

const etiquetaBoton = computed(() => {
  if (props.etiqueta) return props.etiqueta
  return noLeidas.value > 0 ? `Notificaciones: ${noLeidas.value} sin leer` : 'Notificaciones'
})

const ESTILO_NIVEL: Record<NivelNotificacion, { icono: typeof Info; chip: string; nombre: string }> = {
  info: {
    icono: Info,
    chip: 'bg-clinico-50 text-clinico-700 dark:bg-clinico-500/15 dark:text-clinico-400',
    nombre: 'Información',
  },
  aviso: {
    icono: TriangleAlert,
    chip: 'bg-alerta-50 text-alerta-700 dark:bg-alerta-500/15 dark:text-alerta-500',
    nombre: 'Aviso',
  },
  critico: {
    icono: OctagonAlert,
    chip: 'bg-peligro-50 text-peligro-600 dark:bg-peligro-500/15 dark:text-peligro-500',
    nombre: 'Crítico',
  },
}

async function abrir(): Promise<void> {
  abierto.value = true
  emit('abrir')
  void cargar()
  await nextTick()
  panel.value?.focus()
}

function cerrar(devolverFoco = false): void {
  if (!abierto.value) return
  abierto.value = false
  emit('cerrar')
  if (devolverFoco) nextTick(() => boton.value?.focus())
}

function alternar(): void {
  if (abierto.value) cerrar()
  else void abrir()
}

async function abrirNotificacion(n: Notificacion): Promise<void> {
  void marcarLeida(n.id)
  if (!n.enlace) return
  cerrar()
  if (/^https?:\/\//i.test(n.enlace)) {
    window.open(n.enlace, '_blank', 'noopener,noreferrer')
    return
  }
  if (router) {
    try {
      await router.push(n.enlace)
    } catch {
      /* Navegación cancelada o duplicada: no es un error para el usuario. */
    }
  } else {
    window.location.assign(n.enlace)
  }
}

function alClicFuera(evento: MouseEvent): void {
  if (!abierto.value) return
  if (!contenedor.value?.contains(evento.target as Node)) cerrar()
}

function alPulsarTecla(evento: KeyboardEvent): void {
  if (evento.key === 'Escape' && abierto.value) cerrar(true)
}

/* Al cambiar de pantalla el panel se cierra: dejarlo tapando la vista nueva
   es el error clásico de los desplegables. */
watch(
  () => route?.fullPath,
  () => {
    cerrar()
    refrescarPorNavegacion()
  },
)

onMounted(() => {
  document.addEventListener('click', alClicFuera)
  document.addEventListener('keydown', alPulsarTecla)
})

onUnmounted(() => {
  document.removeEventListener('click', alClicFuera)
  document.removeEventListener('keydown', alPulsarTecla)
})

defineExpose({ cerrar, abrir })
</script>

<template>
  <div
    ref="contenedor"
    class="relative"
  >
    <button
      ref="boton"
      type="button"
      :class="claseBoton"
      :aria-label="etiquetaBoton"
      :aria-expanded="abierto"
      :aria-controls="idPanel"
      aria-haspopup="true"
      data-prueba="boton-campana"
      @click="alternar"
    >
      <Bell
        class="size-[1.125rem]"
        aria-hidden="true"
      />
      <span
        v-if="total > 0"
        class="absolute right-1 top-1 grid min-w-4 place-items-center rounded-full px-1 text-[0.625rem] font-semibold leading-4 text-white"
        :class="claseBadge"
        aria-hidden="true"
        data-prueba="badge-campana"
      >{{ total > 9 ? '9+' : total }}</span>
    </button>

    <Transition
      enter-active-class="transition duration-150 ease-[cubic-bezier(0.22,1,0.36,1)]"
      enter-from-class="opacity-0 scale-95 -translate-y-1"
      leave-active-class="transition duration-100 ease-in"
      leave-to-class="opacity-0 scale-95"
    >
      <div
        v-if="abierto"
        :id="idPanel"
        ref="panel"
        role="region"
        aria-label="Notificaciones"
        tabindex="-1"
        class="absolute right-0 top-full z-50 mt-2 flex max-h-[min(32rem,80dvh)] w-[min(22rem,calc(100vw-2rem))] origin-top-right flex-col overflow-hidden rounded-xl border border-borde-sutil bg-superficie-flotante shadow-lg outline-none"
        data-prueba="panel-notificaciones"
      >
        <div class="flex items-center justify-between gap-2 border-b border-borde-sutil px-3 py-2.5">
          <p class="text-sm font-semibold text-texto-primario">
            Notificaciones
            <span
              v-if="noLeidas > 0"
              class="ml-1 text-xs font-medium text-texto-terciario"
            >· {{ noLeidas }} sin leer</span>
          </p>
          <button
            v-if="noLeidas > 0"
            type="button"
            class="inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-xs font-medium text-texto-marca transition-colors hover:bg-superficie-interactiva focus-visible:outline-2 focus-visible:outline-anillo-foco"
            data-prueba="marcar-todas"
            @click="marcarTodas"
          >
            <CheckCheck
              class="size-3.5"
              aria-hidden="true"
            />
            Marcar todas como leídas
          </button>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto">
          <!-- Sección fija de la zona (p. ej. pagos pendientes en el portal) -->
          <slot
            name="antes"
            :cerrar="cerrar"
          />

          <p
            v-if="cargando && !cargadaUnaVez"
            class="px-4 py-6 text-center text-sm text-texto-terciario"
            role="status"
          >
            Cargando notificaciones…
          </p>

          <div
            v-else-if="error && notificaciones.length === 0"
            class="flex flex-col items-center gap-2 px-4 py-6 text-center text-sm"
            role="alert"
            data-prueba="error-notificaciones"
          >
            <p class="text-texto-secundario">
              {{ error }}
            </p>
            <button
              type="button"
              class="inline-flex items-center gap-1.5 rounded-md border border-borde-base px-2.5 py-1 text-xs font-medium text-texto-secundario hover:bg-superficie-interactiva"
              @click="cargar"
            >
              <RefreshCw
                class="size-3.5"
                aria-hidden="true"
              />
              Reintentar
            </button>
          </div>

          <div
            v-else-if="notificaciones.length === 0"
            class="flex flex-col items-center gap-2 px-4 py-8 text-center"
            data-prueba="sin-notificaciones"
          >
            <BellOff
              class="size-6 text-texto-terciario"
              aria-hidden="true"
            />
            <p class="text-sm font-medium text-texto-secundario">
              No tienes notificaciones
            </p>
            <p class="text-xs text-texto-terciario">
              Aquí verás avisos de pedidos, stock, vencimientos y SUNAT.
            </p>
          </div>

          <ul
            v-else
            class="divide-y divide-borde-sutil"
          >
            <li
              v-for="n in notificaciones"
              :key="n.id"
            >
              <button
                type="button"
                class="flex w-full items-start gap-3 px-3 py-2.5 text-left transition-colors hover:bg-superficie-interactiva focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-anillo-foco"
                :class="n.leida ? '' : 'bg-botica-50/50 dark:bg-botica-500/5'"
                :data-prueba="`notificacion-${n.id}`"
                @click="abrirNotificacion(n)"
              >
                <span
                  class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-lg"
                  :class="ESTILO_NIVEL[n.nivel].chip"
                >
                  <component
                    :is="ESTILO_NIVEL[n.nivel].icono"
                    class="size-4"
                    aria-hidden="true"
                  />
                  <span class="sr-only">{{ ESTILO_NIVEL[n.nivel].nombre }}</span>
                </span>
                <span class="min-w-0 flex-1">
                  <span class="flex items-start justify-between gap-2">
                    <span
                      class="text-sm text-texto-primario"
                      :class="n.leida ? 'font-normal' : 'font-semibold'"
                    >{{ n.titulo }}</span>
                    <span
                      v-if="!n.leida"
                      class="mt-1.5 size-2 shrink-0 rounded-full bg-botica-600"
                      aria-hidden="true"
                    />
                  </span>
                  <span
                    v-if="n.mensaje"
                    class="mt-0.5 line-clamp-2 block text-xs text-texto-secundario"
                  >{{ n.mensaje }}</span>
                  <span class="mt-1 block text-2xs text-texto-terciario">
                    {{ tiempoRelativo(n.creada_en) }}
                    <span class="sr-only">{{ n.leida ? '· leída' : '· sin leer' }}</span>
                  </span>
                </span>
              </button>
            </li>
          </ul>
        </div>
      </div>
    </Transition>
  </div>
</template>
