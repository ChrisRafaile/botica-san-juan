<template>
  <header class="fixed top-0 w-full bg-superficie-elevada/95 backdrop-blur-md border-b border-borde-sutil/50 shadow-lg z-50">
    <nav class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
      <div class="flex justify-between items-center h-16">
        <!-- Logo -->
        <div class="flex items-center">
          <router-link
            to="/"
            class="flex items-center space-x-2 group"
          >
            <img
              src="@/assets/images/logo botica.jpg"
              alt="Botica San Juan Logo"
              class="h-10 w-auto transition-transform group-hover:scale-105"
            />
            <span class="text-xl font-bold text-texto-primario hidden sm:block">Botica San Juan</span>
          </router-link>
        </div>

        <!-- Desktop Navigation -->
        <div class="hidden lg:flex items-center space-x-4 flex-1 justify-center">
          <router-link
            v-for="item in navigation"
            :key="item.name"
            :to="item.href"
            class="text-texto-secundario hover:text-texto-marca px-2 py-2 text-sm font-medium transition-colors duration-200 relative group whitespace-nowrap"
            :class="{ 'text-texto-marca': $route.path === item.href }"
          >
            {{ item.name }}
            <span
              class="absolute -bottom-1 left-0 w-0 h-0.5 bg-botica-600 transition-all duration-200 group-hover:w-full"
              :class="{ 'w-full': $route.path === item.href }"
            />
          </router-link>
        </div>

        <!-- User Actions -->
        <div class="flex items-center space-x-3">
          <!-- Tema claro / oscuro / según el sistema -->
          <SelectorTema />

          <!-- Cart -->
          <router-link
            to="/cart"
            class="relative p-2 text-texto-secundario hover:text-texto-marca transition-colors duration-200 group"
          >
            <ShoppingCartIcon class="w-6 h-6" />
            <span
              v-if="cartItemCount > 0"
              class="absolute -top-1 -right-1 bg-botica-600 text-white text-xs rounded-full h-5 w-5 flex items-center justify-center"
            >
              {{ cartItemCount }}
            </span>
          </router-link>

          <!-- User Menu -->
          <div
            v-if="isAuthenticated"
            class="relative"
          >
            <button
              class="flex items-center space-x-2 p-2 rounded-lg hover:bg-superficie-interactiva transition-colors duration-200"
              @click="toggleUserMenu"
            >
              <AvatarUsuario
                :usuario="usuario"
                tamano="sm"
              />
              <ChevronDownIcon
                class="w-4 h-4 text-texto-terciario transition-transform"
                :class="{ 'rotate-180': showUserMenu }"
              />
            </button>

            <!-- Dropdown Menu -->
            <div
              v-if="showUserMenu"
              class="absolute right-0 mt-2 w-52 bg-superficie-elevada rounded-lg shadow-lg border border-borde-sutil py-1 z-50"
            >
              <!-- Volver al panel sin cerrar sesión: solo quien puede entrar a /admin. -->
              <template v-if="esAdministrador">
                <router-link
                  to="/admin"
                  data-prueba="ir-al-panel"
                  class="block px-4 py-2 text-sm font-medium text-texto-marca hover:bg-superficie-hundida transition-colors"
                  @click="showUserMenu = false"
                >
                  Panel administrativo
                </router-link>
                <hr class="my-1 border-borde-sutil" />
              </template>
              <router-link
                to="/client/perfil"
                class="block px-4 py-2 text-sm text-texto-secundario hover:bg-superficie-hundida transition-colors"
              >
                Mi Perfil
              </router-link>
              <router-link
                to="/client/home"
                class="block px-4 py-2 text-sm text-texto-secundario hover:bg-superficie-hundida transition-colors"
              >
                Mi Portal
              </router-link>
              <router-link
                to="/client/pedidos"
                class="block px-4 py-2 text-sm text-texto-secundario hover:bg-superficie-hundida transition-colors"
              >
                Mis Pedidos
              </router-link>
              <hr class="my-1 border-borde-sutil" />
              <button
                class="block w-full text-left px-4 py-2 text-sm text-texto-secundario hover:bg-superficie-hundida transition-colors"
                @click="pedirConfirmacion"
              >
                Cerrar Sesión
              </button>
            </div>
          </div>

          <!-- Login/Register -->
          <div
            v-if="!isAuthenticated"
            class="hidden lg:flex items-center space-x-3 ml-4"
          >
            <router-link
              to="/login"
              class="text-texto-secundario hover:text-texto-marca px-3 py-2 text-sm font-medium transition-colors duration-200"
            >
              Iniciar Sesión
            </router-link>
            <router-link
              to="/register"
              class="btn-primary text-sm"
            >
              Registrarse
            </router-link>
          </div>

          <!-- Mobile menu button -->
          <button
            class="lg:hidden p-2 rounded-lg text-texto-secundario hover:bg-superficie-interactiva transition-colors duration-200"
            @click="toggleMobileMenu"
          >
            <MenuIcon
              v-if="!showMobileMenu"
              class="w-6 h-6"
            />
            <XIcon
              v-else
              class="w-6 h-6"
            />
          </button>
        </div>
      </div>

      <!-- Mobile Navigation -->
      <div
        v-if="showMobileMenu"
        class="lg:hidden fixed inset-0 z-40 bg-black/50 backdrop-blur-sm"
        @click="closeMobileMenu"
      >
        <div class="bg-superficie-elevada shadow-lg border-t border-borde-sutil">
          <div class="flex flex-col space-y-2 py-4 px-4">
            <router-link
              v-for="item in navigation"
              :key="item.name"
              :to="item.href"
              class="text-texto-secundario hover:text-texto-marca px-3 py-3 text-base font-medium transition-colors duration-200 rounded-md hover:bg-superficie-hundida"
              :class="{ 'text-botica-600 bg-botica-50 dark:bg-botica-500/15 dark:text-botica-300': $route.path === item.href }"
              @click="closeMobileMenu"
            >
              {{ item.name }}
            </router-link>

            <router-link
              v-if="esAdministrador"
              to="/admin"
              class="px-3 py-3 text-base font-medium text-texto-marca transition-colors duration-200 rounded-md hover:bg-superficie-hundida"
              @click="closeMobileMenu"
            >
              Panel administrativo
            </router-link>

            <hr
              v-if="!isAuthenticated"
              class="my-2"
            />

            <div
              v-if="!isAuthenticated"
              class="flex flex-col space-y-2 pt-2"
            >
              <router-link
                to="/login"
                class="text-texto-secundario hover:text-texto-marca px-3 py-3 text-base font-medium transition-colors duration-200 rounded-md hover:bg-superficie-hundida"
                @click="closeMobileMenu"
              >
                Iniciar Sesión
              </router-link>
              <router-link
                to="/register"
                class="btn-primary text-base text-center rounded-md py-3"
                @click="closeMobileMenu"
              >
                Registrarse
              </router-link>
            </div>
          </div>
        </div>
      </div>
    </nav>
  </header>
  <DialogoConfirmacion
    :abierto="confirmando"
    titulo="¿Cerrar sesión?"
    texto="Se cerrará tu sesión en este equipo. Tu carrito se conserva."
    etiqueta-confirmar="Cerrar sesión"
    etiqueta-cancelar="Seguir trabajando"
    peligroso
    id="salir"
    @confirmar="salir"
    @cancelar="confirmando = false"
  />
</template>

<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import { useCartStore } from '@/stores/carrito'
import { useAuthStore } from '@/stores/auth'
import {
  ShoppingCartIcon,
  UserIcon,
  ChevronDownIcon,
  MenuIcon,
  XIcon
} from 'lucide-vue-next'

import SelectorTema from './SelectorTema.vue'
import DialogoConfirmacion from './DialogoConfirmacion.vue'
import AvatarUsuario from '@/components/AvatarUsuario.vue'
const router = useRouter()
const cartStore = useCartStore()
const authStore = useAuthStore()

const showUserMenu = ref(false)
const showMobileMenu = ref(false)

const navigation = [
  { name: 'Inicio', href: '/' },
  { name: 'Productos', href: '/products' },
  { name: 'Servicios', href: '/services' },
  { name: 'Sobre Nosotros', href: '/about' },
  { name: 'Contacto', href: '/contact' },
  { name: 'Zonas de Cobertura', href: '/coverage' }
]

/* Unidades, no lineas: con 3 cajas de un mismo producto el contador decia "1",
   que no es lo que nadie espera de la insignia de un carrito. */
const cartItemCount = computed(() => cartStore.totalUnidades)
const isAuthenticated = computed(() => authStore.isAuthenticated)

/* Cliente autenticado: el portal mostraba un icono genérico, de modo que la
   foto que la persona acababa de subir en su perfil no aparecía en ningún
   sitio del portal. Se reutiliza el mismo avatar del panel para que la cara
   sea la misma en los dos lados y el respaldo a iniciales se comporte igual. */
const usuario = computed(() => authStore.user)
/* Mismo criterio que la guarda de /admin (meta.role: 'administrador'). */
const esAdministrador = computed(() => isAuthenticated.value && authStore.user?.rol === 'administrador')

const toggleUserMenu = () => {
  showUserMenu.value = !showUserMenu.value
}

const toggleMobileMenu = () => {
  showMobileMenu.value = !showMobileMenu.value
}

const closeMobileMenu = () => {
  showMobileMenu.value = false
}

/* Antes esto cerraba la sesión en el acto y mandaba al inicio, saltándose la
   pantalla de despedida que sí usan el panel de administración y el portal
   del cliente. Tres puertas de salida con tres comportamientos distintos. Las
   tres pasan ahora por /logout, que es donde vive el cierre de sesión. */
const confirmando = ref(false)

const pedirConfirmacion = () => {
  showUserMenu.value = false
  confirmando.value = true
}

const salir = () => {
  confirmando.value = false
  router.push('/logout')
}

// Close menus when clicking outside
const handleClickOutside = (event: Event) => {
  const target = event.target as HTMLElement
  if (!target.closest('.relative')) {
    showUserMenu.value = false
  }
}

onMounted(() => {
  document.addEventListener('click', handleClickOutside)
})

onUnmounted(() => {
  document.removeEventListener('click', handleClickOutside)
})
</script>