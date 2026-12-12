import { createRouter, createWebHistory } from 'vue-router'
import { activarRecargaTrasDespliegue } from './recargaTrasDespliegue'
import { useAuthStore } from '../stores/auth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/',
      name: 'home',
      component: () => import('../client/HomeView.vue'),
    },
    {
      /* El menu del portal enlazaba /products desde el principio, pero la ruta
         no estaba declarada: el enlace principal del catalogo llevaba a una
         pantalla en blanco. La vista existia y estaba terminada. */
      path: '/products',
      name: 'products',
      component: () => import('../client/ProductsView.vue'),
    },
    {
      /* La cabecera enlaza el icono del carrito a /cart desde el principio,
         pero la ruta nunca se declaro: el boton llevaba a "pagina no
         encontrada". Mismo fallo, y misma causa, que tuvo /products. */
      path: '/cart',
      name: 'cart',
      component: () => import('../client/CartView.vue'),
    },
    {
      path: '/about',
      name: 'about',
      component: () => import('../client/AboutView.vue'),
    },
    {
      path: '/contact',
      name: 'contact',
      component: () => import('../client/ContactView.vue'),
    },
    {
      path: '/services',
      name: 'services',
      component: () => import('../client/ServicesView.vue'),
    },
    {
      path: '/coverage',
      name: 'coverage',
      component: () => import('../client/CoverageView.vue'),
    },
    {
      /* Libro de Reclamaciones virtual, exigido por la normativa peruana INDECOPI. */
      path: '/libro-de-reclamaciones',
      name: 'libro-de-reclamaciones',
      component: () => import('../client/LibroReclamacionesView.vue'),
    },
    {
      /* Ficha de detalle de producto en /catalogo/:id */
      path: '/catalogo/:id',
      name: 'catalogo-detalle',
      component: () => import('../client/ProductoDetalleView.vue'),
    },
    {
      /* Redirección o alias para enlaces que provengan de /products/:id */
      path: '/products/:id',
      redirect: (to) => `/catalogo/${to.params.id}`,
    },
    /* `/perfil` es la ruta que usaba el retorno de Google antes de existir el
       portal: un enlace guardado o un despliegue a medias no debe dar 404. */
    {
      path: '/perfil',
      redirect: '/client/perfil',
    },
    /* El menú de usuario antiguo enlazaba aquí; se redirige al nuevo portal. */
    {
      path: '/profile',
      name: 'profile',
      redirect: '/client/perfil',
    },
    /* Acceso y registro comparten pantalla: AuthView desliza un panel entre
       los dos formularios segun la ruta activa. Se mantienen las dos rutas
       para que los enlaces externos y el boton atras sigan funcionando. */
    {
      path: '/login',
      name: 'login',
      component: () => import('../auth/AuthView.vue'),
    },
    {
      path: '/register',
      name: 'register',
      component: () => import('../auth/AuthView.vue'),
    },
    {
      path: '/forgot-password',
      name: 'forgot-password',
      component: () => import('../auth/ForgotPasswordView.vue'),
    },
    /* Las dos pantallas de correo son PUBLICAS por necesidad: a una se llega
       desde el buzon recien registrado, a otra precisamente porque no se puede
       iniciar sesion. Exigir sesion aqui dejaria los enlaces del correo sin
       destino util. */
    {
      path: '/verificar-correo',
      name: 'verificar-correo',
      component: () => import('../auth/VerificarCorreoView.vue'),
    },
    {
      path: '/restablecer-contrasena',
      name: 'restablecer-contrasena',
      component: () => import('../auth/RestablecerContrasenaView.vue'),
    },
    /* Aterrizaje del retorno de Google. Publica por la misma razon que las
       dos de arriba: quien llega todavia no tiene sesion, que es justamente
       lo que viene a conseguir. */
    {
      path: '/auth/google',
      name: 'auth-google',
      component: () => import('../auth/GoogleCallbackView.vue'),
    },
    {
      path: '/logout',
      name: 'logout',
      component: () => import('../auth/LogoutView.vue'),
    },
    // Checkout. Las pantallas de resultado no deciden nada por si mismas:
    // cada una consulta al backend el estado real del pago y, si no coincide
    // con la ruta, redirige a la que corresponde. Navegar a mano a
    // /checkout/exitoso no convierte un pedido en pagado.
    {
      path: '/checkout/pago',
      name: 'checkout-pago',
      component: () => import('../client/checkout/CheckoutPagoView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/checkout/procesando',
      name: 'checkout-procesando',
      component: () => import('../client/checkout/CheckoutProcesandoView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/checkout/exitoso',
      name: 'checkout-exitoso',
      component: () => import('../client/checkout/CheckoutResultadoView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/checkout/error',
      name: 'checkout-error',
      component: () => import('../client/checkout/CheckoutResultadoView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/checkout/cancelado',
      name: 'checkout-cancelado',
      component: () => import('../client/checkout/CheckoutResultadoView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/checkout/pendiente',
      name: 'checkout-pendiente',
      component: () => import('../client/checkout/CheckoutResultadoView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/client',
      component: () => import('../client/layouts/ClientLayout.vue'),
      meta: { requiresAuth: true, role: 'cliente' },
      children: [
        {
          path: '',
          redirect: '/client/home',
        },
        {
          path: 'home',
          name: 'client-home',
          component: () => import('../client/ClientHomeView.vue'),
          meta: { titulo: 'Inicio' },
        },
        {
          path: 'pedidos',
          name: 'client-pedidos',
          component: () => import('../client/ClientPedidosView.vue'),
          meta: { titulo: 'Mis Pedidos' },
        },
        {
          path: 'comprobantes',
          name: 'client-comprobantes',
          component: () => import('../client/ClientComprobantesView.vue'),
          meta: { titulo: 'Mis Comprobantes' },
        },
        {
          path: 'perfil',
          name: 'client-perfil',
          component: () => import('../client/ProfileView.vue'),
          meta: { titulo: 'Mi Perfil y Direcciones' },
        },
      ],
    },
    {
      path: '/admin',
      component: () => import('../admin/layouts/AdminLayout.vue'),
      meta: { requiresAuth: true, role: 'administrador' },
      children: [
        {
          path: '',
          redirect: '/admin/home'
        },
        {
          // Punto de venta de mostrador. Es la pantalla mas usada del sistema:
          // se abre al empezar el turno y se cierra al terminarlo.
          path: 'pos',
          name: 'admin-pos',
          component: () => import('../admin/views/AdminPosView.vue')
        },
        {
          path: 'caja',
          name: 'admin-caja',
          component: () => import('../admin/views/AdminCajaView.vue'),
        },
        {
          path: 'home',
          name: 'admin-home',
          component: () => import('../admin/AdminHomeView.vue'),
        },
        {
          /* Panel gerencial. Separado del tablero porque responde otra
             pregunta: el tablero dice como va el dia, este dice como va el
             negocio. */
          path: 'indicadores',
          name: 'admin-indicadores',
          component: () => import('../admin/views/AdminIndicadoresView.vue'),
        },
        {
          /* Bitacora de operacion. Responde una tercera pregunta, distinta de
             las otras dos pantallas de arriba: el tablero dice como va el
             dia, indicadores dice como va el negocio, y esta dice que esta
             haciendo el sistema. Se abre cuando algo va mal. */
          path: 'eventos',
          name: 'admin-eventos',
          component: () => import('../admin/views/AdminEventosView.vue'),
        },
        {
          path: 'products',
          name: 'admin-products',
          component: () => import('../admin/views/AdminProductsView.vue'),
        },
        {
          path: 'products/add',
          name: 'admin-products-add',
          component: () => import('../admin/views/AdminProductsView.vue'),
        },
        {
          path: 'products/categories',
          name: 'admin-products-categories',
          component: () => import('../admin/views/AdminProductsView.vue'),
        },
        {
          path: 'products/subcategories',
          name: 'admin-products-subcategories',
          component: () => import('../admin/views/AdminProductsView.vue'),
        },
        {
          path: 'products/bulk-upload',
          name: 'admin-products-bulk-upload',
          component: () => import('../admin/views/AdminBulkUploadView.vue'),
        },
        {
          path: 'clients',
          name: 'admin-clients',
          component: () => import('../admin/views/AdminClientsView.vue'),
        },
        {
          path: 'clients/add',
          name: 'admin-clients-add',
          component: () => import('../admin/views/AdminClientsView.vue'),
        },
        {
          path: 'orders',
          name: 'admin-orders',
          component: () => import('../admin/views/AdminOrdersView.vue'),
        },
        {
          path: 'billing',
          name: 'admin-billing',
          component: () => import('../admin/views/AdminBillingView.vue'),
        },
        {
          path: 'billing/sunat',
          name: 'admin-billing-sunat',
          component: () => import('../admin/views/AdminBillingView.vue'),
        },
        {
          path: 'supply/suppliers',
          name: 'admin-suppliers',
          component: () => import('../admin/views/AdminSupplyView.vue'),
        },
        {
          path: 'supply/purchases',
          name: 'admin-purchases',
          component: () => import('../admin/views/AdminSupplyView.vue'),
        },
        {
          path: 'supply/digemid',
          name: 'admin-digemid',
          component: () => import('../admin/views/AdminSupplyView.vue'),
        },
        {
          path: 'reports',
          name: 'admin-reports',
          component: () => import('../admin/views/AdminReportsView.vue'),
        },
        {
          path: 'reports/sales',
          name: 'admin-reports-sales',
          component: () => import('../admin/views/AdminReportsView.vue'),
        },
        {
          path: 'reports/inventory',
          name: 'admin-reports-inventory',
          component: () => import('../admin/views/AdminReportsInventoryView.vue'),
        },
        {
          path: 'inventory',
          name: 'admin-inventory',
          component: () => import('../admin/views/AdminInventoryView.vue'),
        },
        {
          path: 'inventory/stock',
          name: 'admin-inventory-stock',
          component: () => import('../admin/views/AdminInventoryView.vue'),
        },
        {
          path: 'inventory/alerts',
          name: 'admin-inventory-alerts',
          component: () => import('../admin/views/AdminInventoryView.vue'),
        },
        {
          // Conteo fisico por ciclos. Es lo que va poblando los lotes y las
          // fechas de vencimiento reales que hoy le faltan al FEFO.
          path: 'inventory/conteo',
          name: 'admin-inventory-conteo',
          component: () => import('../admin/views/AdminConteoView.vue'),
        },
        {
          path: 'profile',
          name: 'admin-profile',
          component: () => import('../admin/views/AdminProfileView.vue'),
        },
        {
          path: 'settings',
          name: 'admin-settings',
          component: () => import('../admin/views/AdminSettingsView.vue'),
        },
      ],
    },
    {
      /* Comodin, SIEMPRE la ultima: vue-router evalua en orden y esta
         capturaria cualquier ruta declarada despues.

         Sin ella, una direccion equivocada no mostraba un error sino una
         pantalla vacia, que para quien llega desde un enlace viejo es
         indistinguible de un sistema caido. */
      path: '/:rutaInexistente(.*)*',
      name: 'no-encontrada',
      component: () => import('../client/NotFoundView.vue'),
    },
  ],
})

router.beforeEach((to, from, next) => {
  const authStore = useAuthStore()
  const isAuthenticated = authStore.isAuthenticated
  const userRole = authStore.user?.rol

  if (to.meta.requiresAuth && !isAuthenticated) {
    next('/login')
  } else if (to.meta.role && userRole !== to.meta.role) {
    next('/')
  } else {
    next()
  }
})

/* Tras un despliegue en Vercel, una pestaña abierta pide pantallas que ya no
   existen. Ver recargaTrasDespliegue.ts. */
activarRecargaTrasDespliegue(router)

export default router
