<template>
  <section class="py-24 bg-superficie-hundida">
    <div class="container mx-auto px-6">
      <div class="text-center mb-16">
        <div class="inline-flex items-center gap-2 bg-clinico-100 text-clinico-700 px-4 py-2 rounded-full text-sm font-medium mb-6">
          <MapPin class="w-4 h-4" />
          Contáctanos
        </div>
        <h2 class="text-4xl md:text-5xl font-bold text-texto-primario mb-6">
          Estamos aquí para ti
        </h2>
        <p class="text-xl text-texto-secundario max-w-3xl mx-auto">
          Visítanos en nuestra tienda física o contáctanos para cualquier consulta sobre salud
        </p>
      </div>

      <div class="grid lg:grid-cols-2 gap-12">
        <!-- Contact Information -->
        <div class="contact-info space-y-8">
          <!-- Store Location -->
          <div class="contact-card bg-superficie-elevada rounded-3xl p-8 shadow-lg border border-borde-sutil">
            <div class="flex items-start gap-4">
              <div class="w-12 h-12 bg-clinico-100 rounded-2xl flex items-center justify-center shrink-0">
                <MapPin class="w-6 h-6 text-texto-acento" />
              </div>
              <div>
                <h3 class="text-xl font-bold text-texto-primario mb-2">
                  Tienda Física
                </h3>
                <p class="text-texto-secundario mb-4">
                  {{ DIRECCION.calle }}<br />
                  {{ DIRECCION.distrito }}<br />
                  {{ DIRECCION.ciudad }}, {{ DIRECCION.pais }}
                </p>
                <div class="flex flex-col sm:flex-row gap-4">
                  <button class="bg-clinico-700 text-white px-6 py-3 rounded-xl font-semibold hover:bg-clinico-700 transition-colors">
                    Cómo Llegar
                  </button>
                  <button class="border-2 border-borde-control text-texto-acento px-6 py-3 rounded-xl font-semibold hover:bg-clinico-50 transition-colors">
                    Ver en Maps
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- Contact Details -->
          <div class="grid md:grid-cols-2 gap-6">
            <!-- Phone -->
            <div class="contact-card bg-superficie-elevada rounded-3xl p-6 shadow-lg border border-borde-sutil">
              <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-botica-100 rounded-2xl flex items-center justify-center">
                  <Phone class="w-6 h-6 text-botica-600" />
                </div>
                <div>
                  <div class="font-semibold text-texto-primario">
                    Teléfono
                  </div>
                  <div class="text-texto-acento font-medium">
                    (01) 677-2892
                  </div>
                </div>
              </div>
            </div>

            <!-- Email -->
            <div class="contact-card bg-superficie-elevada rounded-3xl p-6 shadow-lg border border-borde-sutil">
              <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-clinico-100 rounded-2xl flex items-center justify-center">
                  <Mail class="w-6 h-6 text-texto-acento" />
                </div>
                <div>
                  <div class="font-semibold text-texto-primario">
                    Email
                  </div>
                  <div class="text-texto-acento font-medium">
                    info@boticasan-juan.com
                  </div>
                </div>
              </div>
            </div>

            <!-- Hours -->
            <div class="contact-card bg-superficie-elevada rounded-3xl p-6 shadow-lg border border-borde-sutil">
              <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-clinico-100 rounded-2xl flex items-center justify-center">
                  <Clock class="w-6 h-6 text-texto-acento" />
                </div>
                <div>
                  <div>
                    Horarios
                  </div>
                  <div class="text-texto-secundario text-sm">
                    Lun-Vie: 7:00 - 22:00<br />
                    Sáb: 8:00 - 21:00<br />
                    Dom: 9:00 - 18:00
                  </div>
                </div>
              </div>
            </div>

            <!-- Emergency -->
            <div class="contact-card bg-superficie-elevada rounded-3xl p-6 shadow-lg border border-borde-sutil">
              <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-peligro-50 rounded-2xl flex items-center justify-center">
                  <AlertTriangle class="w-6 h-6 text-peligro-600" />
                </div>
                <div>
                  <div>
                    Emergencias
                  </div>
                  <div>
                    24/7 Disponible
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Quick Actions -->
          <div class="bg-clinico-700 rounded-3xl p-8 text-white">
            <!-- El color va explicito: el design system fija
                 `h1..h6 { color: var(--texto-primario) }` de forma global, y
                 sin esto el encabezado sale oscuro sobre la tarjeta azul. -->
            <h3 class="text-2xl font-bold mb-4 text-white">
              ¿Necesitas ayuda inmediata?
            </h3>
            <p class="mb-6 opacity-90">
              Nuestro equipo de farmacéuticos está disponible para consultas urgentes
              sobre medicamentos y salud.
            </p>
            <div class="flex flex-col sm:flex-row gap-4">
              <button class="bg-white text-clinico-700 px-6 py-3 rounded-xl font-semibold hover:bg-superficie-interactiva transition-colors">
                Llamar Ahora
              </button>
              <button class="border-2 border-white text-white px-6 py-3 rounded-xl font-semibold hover:bg-white/10 transition-colors">
                Chat en Línea
              </button>
            </div>
          </div>
        </div>

        <!-- Map Section -->
        <div class="map-section">
          <div class="bg-superficie-elevada rounded-3xl p-8 shadow-lg border border-borde-sutil h-full">
            <h3>
              Nuestra Ubicación
            </h3>

            <!-- Map Placeholder -->
            <div class="relative bg-superficie-interactiva rounded-2xl h-96 mb-6 overflow-hidden">
              <!-- Google Maps Embed -->
              <iframe
                :src="MAPA_EMBED"
                title="Ubicación de Botica San Juan en el mapa"
                width="100%"
                height="100%"
                style="border:0;"
                allowfullscreen
                loading="lazy"
                referrerpolicy="no-referrer-when-downgrade"
              ></iframe>
            </div>

            <!-- Location Details -->
            <div class="space-y-4">
              <div class="flex items-start gap-3">
                <Navigation class="w-5 h-5 text-texto-acento mt-0.5" />
                <div>
                  <div>
                    Dirección
                  </div>
                  <div>
                    {{ DIRECCION.completa }}
                  </div>
                </div>
              </div>

              <div class="flex items-start gap-3">
                <Car class="w-5 h-5 text-texto-acento mt-0.5" />
                <div>
                  <div>
                    Estacionamiento
                  </div>
                  <div>
                    Zona de estacionamiento gratuito disponible
                  </div>
                </div>
              </div>

              <div class="flex items-start gap-3">
                <Bus class="w-5 h-5 text-texto-acento mt-0.5" />
                <div>
                  <div>
                    Transporte Público
                  </div>
                  <div>
                    Metro: Estación Santa Rosa (Línea 1) - 10 min
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<script setup lang="ts">
import { onMounted } from 'vue'
import { gsap } from 'gsap'
import { MapPin, Phone, Mail, Clock, AlertTriangle, Navigation, Car, Bus } from 'lucide-vue-next'
import { prefiereMenosMovimiento } from '@/utils/motion'
import { DIRECCION, MAPA_EMBED } from '@/datos/botica'

onMounted(() => {
  /* Si la persona pidió reducir el movimiento, no se anima: el contenido ya
     está en su estado final y visible, que es justamente lo que se quiere. */
  if (prefiereMenosMovimiento()) return
  // Animate contact cards with stagger
  gsap.from('.contact-card', {
    duration: 0.8,
    y: 30,
    opacity: 0,
    stagger: 0.1,
    ease: 'power3.out'
  })

  // Animate map section
  gsap.from('.map-section', {
    duration: 1,
    x: 30,
    opacity: 0,
    ease: 'power3.out',
    delay: 0.3
  })
})
</script>

<style scoped>
/* Component styles */
</style>