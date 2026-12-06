<template>
  <div class="space-y-6 p-4 sm:p-6 lg:p-8">
    <div class="flex flex-col gap-2">
      <h1 class="text-3xl font-bold text-texto-primario">
        Mi Perfil
      </h1>
      <p class="text-texto-secundario">
        Actualiza tus datos personales del panel administrativo.
      </p>
    </div>

    <!-- Foto. Mismo componente que usa el portal del cliente: las reglas de
         tamaño y los mensajes de error no pueden divergir entre los dos
         roles, porque el servidor los valida con una sola regla. -->
    <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
      <h2 class="mb-4 text-lg font-semibold text-texto-primario">
        Foto de perfil
      </h2>
      <ZonaDeFoto
        :usuario="authStore.user"
        :subiendo="subiendoFoto"
        @seleccionar="alSeleccionarFoto"
        @eliminar="alQuitarFoto"
      />
    </section>

    <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
      <div class="grid gap-4 md:grid-cols-2">
        <div>
          <label class="mb-2 block text-sm font-medium text-texto-secundario">Nombre</label>
          <input
            v-model="form.nombre"
            type="text"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>

        <div>
          <label class="mb-2 block text-sm font-medium text-texto-secundario">DNI</label>
          <input
            v-model="form.dni"
            type="text"
            maxlength="8"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>

        <div>
          <label class="mb-2 block text-sm font-medium text-texto-secundario">Email</label>
          <input
            v-model="form.email"
            type="email"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>

        <div>
          <label class="mb-2 block text-sm font-medium text-texto-secundario">Telefono</label>
          <input
            v-model="form.telefono"
            type="text"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
        </div>
      </div>

      <div class="mt-6 flex justify-end">
        <button
          class="inline-flex items-center justify-center rounded-xl bg-botica-700 px-4 py-3 text-white shadow-lg shadow-botica-700/20 transition hover:bg-botica-800 disabled:cursor-not-allowed disabled:opacity-70"
          :disabled="saving"
          @click="saveProfile"
        >
          {{ saving ? 'Guardando...' : 'Guardar perfil' }}
        </button>
      </div>
    </section>

    <!-- Cambiar contraseña. Pide la vigente aunque la sesión esté abierta:
         un mostrador desatendido no debe bastar para quedarse con la cuenta. -->
    <section
      class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80"
      aria-labelledby="titulo-clave"
    >
      <h2 id="titulo-clave" class="text-lg font-semibold text-texto-primario">
        Cambiar contraseña
      </h2>
      <p class="mt-1 text-sm text-texto-secundario">
        Mínimo 8 caracteres. Al cambiarla se cierran tus sesiones en otros equipos.
      </p>

      <form class="mt-4 grid gap-4 md:grid-cols-3" novalidate @submit.prevent="guardarClave">
        <div>
          <label for="clave-actual" class="mb-2 block text-sm font-medium text-texto-secundario">Contraseña actual</label>
          <input
            id="clave-actual"
            v-model="clave.contrasena_actual"
            type="password"
            autocomplete="current-password"
            :aria-invalid="!!erroresClave.contrasena_actual"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
          <p v-if="erroresClave.contrasena_actual" class="mt-1 text-xs text-peligro-600">
            {{ erroresClave.contrasena_actual }}
          </p>
        </div>

        <div>
          <label for="clave-nueva" class="mb-2 block text-sm font-medium text-texto-secundario">Nueva contraseña</label>
          <input
            id="clave-nueva"
            v-model="clave.contrasena"
            type="password"
            autocomplete="new-password"
            minlength="8"
            :aria-invalid="!!erroresClave.contrasena"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
          <p v-if="erroresClave.contrasena" class="mt-1 text-xs text-peligro-600">
            {{ erroresClave.contrasena }}
          </p>
        </div>

        <div>
          <label for="clave-confirmacion" class="mb-2 block text-sm font-medium text-texto-secundario">Confirmar nueva contraseña</label>
          <input
            id="clave-confirmacion"
            v-model="clave.contrasena_confirmation"
            type="password"
            autocomplete="new-password"
            :aria-invalid="!!erroresClave.contrasena_confirmation"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
          />
          <p v-if="erroresClave.contrasena_confirmation" class="mt-1 text-xs text-peligro-600">
            {{ erroresClave.contrasena_confirmation }}
          </p>
        </div>

        <div class="flex justify-end md:col-span-3">
          <button
            type="submit"
            data-prueba="guardar-clave"
            class="inline-flex items-center justify-center rounded-xl bg-botica-700 px-4 py-3 text-white shadow-lg shadow-botica-700/20 transition hover:bg-botica-800 disabled:cursor-not-allowed disabled:opacity-70"
            :disabled="guardandoClave"
          >
            {{ guardandoClave ? 'Guardando...' : 'Cambiar contraseña' }}
          </button>
        </div>
      </form>
    </section>
  </div>
</template>

<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import api from '@/services/api'
import { cambiarContrasena, eliminarFoto, subirFoto } from '@/services/perfil'
import { erroresPorCampo } from '@/utils/validacionServidor'
import ZonaDeFoto from '@/components/ZonaDeFoto.vue'
import { useAdminToast } from '../composables/useAdminToast'

const authStore = useAuthStore()
const { notifyError, notifySuccess } = useAdminToast()

const subiendoFoto = ref(false)

async function alSeleccionarFoto(archivo: File) {
  subiendoFoto.value = true
  try {
    authStore.setUser(await subirFoto(archivo))
    notifySuccess('Perfil', 'Foto actualizada.')
  } catch (error) {
    notifyError('Perfil', erroresPorCampo(error).foto ?? 'No se pudo subir la foto.')
  } finally {
    subiendoFoto.value = false
  }
}

async function alQuitarFoto() {
  subiendoFoto.value = true
  try {
    authStore.setUser(await eliminarFoto())
    notifySuccess('Perfil', authStore.user?.avatar_oauth_url ? 'Volviste a tu foto de Google.' : 'Foto eliminada.')
  } catch {
    notifyError('Perfil', 'No se pudo eliminar la foto.')
  } finally {
    subiendoFoto.value = false
  }
}

const form = reactive({
  nombre: authStore.user?.nombre ?? '',
  dni: authStore.user?.dni ?? '',
  email: authStore.user?.email ?? '',
  telefono: authStore.user?.telefono ?? ''
})

const saving = ref(false)

watch(
  () => authStore.user,
  (user) => {
    if (!user) return
    form.nombre = user.nombre ?? ''
    form.dni = user.dni ?? ''
    form.email = user.email ?? ''
    form.telefono = user.telefono ?? ''
  },
  { immediate: true }
)

/* ---- Cambiar contraseña ---- */
const MINIMO_CLAVE = 8
const clave = reactive({ contrasena_actual: '', contrasena: '', contrasena_confirmation: '' })
const erroresClave = reactive<Record<'contrasena_actual' | 'contrasena' | 'contrasena_confirmation', string>>({
  contrasena_actual: '',
  contrasena: '',
  contrasena_confirmation: '',
})
const guardandoClave = ref(false)

/** Las mismas reglas que el servidor, para avisar sin esperar la respuesta. */
function validarClave(): boolean {
  erroresClave.contrasena_actual = clave.contrasena_actual ? '' : 'Escribe tu contraseña actual.'
  erroresClave.contrasena = clave.contrasena.length >= MINIMO_CLAVE
    ? ''
    : `La nueva contraseña debe tener al menos ${MINIMO_CLAVE} caracteres.`
  erroresClave.contrasena_confirmation = clave.contrasena_confirmation === clave.contrasena
    ? ''
    : 'La confirmación no coincide con la nueva contraseña.'
  return !erroresClave.contrasena_actual && !erroresClave.contrasena && !erroresClave.contrasena_confirmation
}

async function guardarClave() {
  if (!validarClave()) return
  guardandoClave.value = true
  try {
    await cambiarContrasena({ ...clave })
    clave.contrasena_actual = ''
    clave.contrasena = ''
    clave.contrasena_confirmation = ''
    notifySuccess('Contraseña actualizada', 'Se cerraron tus sesiones en otros equipos.')
  } catch (error) {
    // Los mensajes por campo vienen en el cuerpo del 422, no en el error de axios.
    const errores = erroresPorCampo((error as { response?: { data?: unknown } })?.response?.data)
    erroresClave.contrasena_actual = errores.contrasena_actual ?? ''
    erroresClave.contrasena = errores.contrasena ?? ''
    notifyError('Contraseña', errores.contrasena_actual ?? errores.contrasena ?? 'No se pudo cambiar la contraseña.')
  } finally {
    guardandoClave.value = false
  }
}

const saveProfile = async () => {
  if (!authStore.user?.id) {
    notifyError('Perfil', 'No se encontro usuario autenticado.')
    return
  }

  if (!form.nombre.trim() || !form.email.trim() || !form.dni.trim()) {
    notifyError('Perfil', 'Nombre, DNI y email son obligatorios.')
    return
  }

  saving.value = true
  try {
    await api.put(`/usuarios/${authStore.user.id}`, {
      nombre: form.nombre.trim(),
      dni: form.dni.trim(),
      email: form.email.trim(),
      telefono: form.telefono.trim() || null
    })

    await authStore.checkAuth()
    notifySuccess('Perfil', 'Datos de perfil actualizados correctamente.')
  } catch (error) {
    console.error('Error saving profile:', error)
    notifyError('Perfil', 'No se pudo actualizar el perfil.')
  } finally {
    saving.value = false
  }
}
</script>
