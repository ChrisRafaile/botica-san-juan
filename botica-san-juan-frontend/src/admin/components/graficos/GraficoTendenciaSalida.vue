<script setup lang="ts">
/**
 * GraficoTendenciaSalida · Unidades vendidas por día en el mes en curso
 * ---------------------------------------------------------------------------
 * Restituye la línea de «Tendencia de salida» que tenía el reporte de
 * inventario antes de separarse del de ventas. Lee las filas diarias de
 * `/reportes/ventas?period=month`, las mismas del reporte de ventas.
 *
 * SVG a mano por las razones de GraficoSemaforo: el viewBox reserva el hueco
 * antes de que lleguen los datos y los colores salen de los tokens.
 */
import { computed, ref } from 'vue'

export interface PuntoTendencia {
  fecha: string
  unidades: number
}

const props = defineProps<{ puntos: PuntoTendencia[]; cargando?: boolean }>()

const ANCHO = 560
const ALTO = 150
const BASE = 180

const activo = ref<number | null>(null)

const valores = computed(() => props.puntos.map(p => p.unidades))

const coordenadas = computed(() => {
  if (valores.value.length < 2) return []
  const mayor = Math.max(...valores.value, 1)
  const paso = ANCHO / (valores.value.length - 1)
  return valores.value.map((v, i) => ({
    i,
    x: Number((i * paso).toFixed(2)),
    y: Number((ALTO - (v / mayor) * (ALTO - 12)).toFixed(2)),
  }))
})

const linea = computed(() =>
  coordenadas.value.length ? `M ${coordenadas.value.map(c => `${c.x},${c.y}`).join(' L ')}` : '',
)
const area = computed(() => (linea.value ? `${linea.value} L ${ANCHO},${BASE} L 0,${BASE} Z` : ''))

const resumen = computed(() => {
  if (!valores.value.length) return { min: 0, prom: 0, max: 0 }
  const suma = valores.value.reduce((a, b) => a + b, 0)
  return {
    min: Math.min(...valores.value),
    prom: Number((suma / valores.value.length).toFixed(1)),
    max: Math.max(...valores.value),
  }
})

/* Más salida es más reposición que planear: al alza se pinta de alerta. */
const tendencia = computed(() => {
  if (valores.value.length < 2) return { texto: 'Sin suficiente data', clase: 'bg-superficie-interactiva text-texto-secundario' }
  const primero = valores.value[0] ?? 0
  const ultimo = valores.value.at(-1) ?? 0
  if (ultimo > primero) return { texto: 'Tendencia al alza', clase: 'bg-alerta-50 text-alerta-700' }
  if (ultimo < primero) return { texto: 'Tendencia a la baja', clase: 'bg-exito-50 text-exito-700' }
  return { texto: 'Tendencia estable', clase: 'bg-superficie-interactiva text-texto-secundario' }
})

const formatoFecha = (valor: string) => {
  const [a, m, d] = valor.slice(0, 10).split('-').map(Number)
  return new Date(a ?? 0, (m ?? 1) - 1, d ?? 1).toLocaleDateString('es-PE', { day: '2-digit', month: 'short' })
}

const puntoActivo = computed(() => {
  if (activo.value === null) return null
  const c = coordenadas.value[activo.value]
  const p = props.puntos[activo.value]
  return c && p ? { ...c, ...p } : null
})
</script>

<template>
  <section
    class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80"
    data-test="grafico-tendencia"
  >
    <div class="flex items-start justify-between gap-4">
      <div>
        <h2 class="text-xl font-bold text-texto-primario">
          Tendencia de salida
        </h2>
        <p class="text-sm text-texto-terciario">
          Unidades vendidas por día (mes actual).
        </p>
      </div>
      <span
        class="rounded-full px-3 py-1 text-xs font-semibold"
        :class="tendencia.clase"
        data-test="tendencia"
      >{{ tendencia.texto }}</span>
    </div>

    <div class="mt-5">
      <svg
        :viewBox="`0 0 ${ANCHO} ${BASE}`"
        class="h-44 w-full"
        preserveAspectRatio="none"
        role="img"
        :aria-label="`Unidades por día: mínimo ${resumen.min}, promedio ${resumen.prom}, máximo ${resumen.max}`"
        :aria-busy="cargando || undefined"
      >
        <defs>
          <linearGradient
            id="relleno-tendencia-salida"
            x1="0"
            y1="0"
            x2="0"
            y2="1"
          >
            <stop
              offset="0%"
              stop-color="var(--color-botica-600)"
              stop-opacity="0.3"
            />
            <stop
              offset="100%"
              stop-color="var(--color-botica-600)"
              stop-opacity="0.02"
            />
          </linearGradient>
        </defs>
        <path
          v-if="area"
          :d="area"
          fill="url(#relleno-tendencia-salida)"
        />
        <path
          v-if="linea"
          :d="linea"
          fill="none"
          stroke="var(--color-botica-600)"
          stroke-width="3"
          stroke-linecap="round"
          stroke-linejoin="round"
          vector-effect="non-scaling-stroke"
        />
        <line
          v-if="puntoActivo"
          :x1="puntoActivo.x"
          :x2="puntoActivo.x"
          y1="0"
          :y2="BASE"
          stroke="var(--color-botica-600)"
          stroke-width="1.5"
          stroke-dasharray="4 4"
          opacity="0.6"
          vector-effect="non-scaling-stroke"
        />
        <circle
          v-for="c in coordenadas"
          :key="c.i"
          :cx="c.x"
          :cy="c.y"
          :r="activo === c.i ? 6.5 : 4.5"
          fill="var(--color-botica-600)"
          stroke="#ffffff"
          stroke-width="2"
          class="cursor-pointer transition-all duration-200"
          @mouseenter="activo = c.i"
          @mouseleave="activo = null"
        />
      </svg>

      <p
        class="mt-2 h-7 text-xs"
        aria-live="polite"
      >
        <span
          v-if="puntoActivo"
          class="inline-flex rounded-lg bg-neutro-900 px-3 py-1.5 text-white shadow-lg"
        >
          {{ formatoFecha(puntoActivo.fecha) }}: {{ puntoActivo.unidades }} unidades
        </span>
        <span
          v-else-if="!cargando && puntos.length < 2"
          class="text-texto-terciario"
        >Aún no hay ventas suficientes este mes para trazar la tendencia.</span>
      </p>

      <div class="mt-1 grid grid-cols-3 gap-2 text-xs text-texto-terciario">
        <div>Mín: <span class="font-semibold text-texto-secundario">{{ resumen.min }}</span></div>
        <div class="text-center">
          Prom: <span class="font-semibold text-texto-secundario">{{ resumen.prom }}</span>
        </div>
        <div class="text-right">
          Máx: <span class="font-semibold text-texto-secundario">{{ resumen.max }}</span>
        </div>
      </div>
    </div>
  </section>
</template>
