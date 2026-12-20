<?php

use App\Http\Controllers\Auth\ContrasenaController;
use App\Http\Controllers\AlertaVencimientoController;
use App\Http\Controllers\AsistenteController;
use App\Http\Controllers\AsistenteImportacionController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\Auth\VerificacionController;
use App\Http\Controllers\CarritoController;
use App\Http\Controllers\CatalogoPublicoController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\CompraController;
use App\Http\Controllers\ComisionController;
use App\Http\Controllers\ComprobanteClienteController;
use App\Http\Controllers\FacturacionController;
use App\Http\Controllers\DigemidCatalogoController;
use App\Http\Controllers\EventoOperacionController;
use App\Http\Controllers\CarritoPublicoController;
use App\Http\Controllers\ContactoController;
use App\Http\Controllers\ReporteContableController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\ReporteInventarioController;
use App\Http\Controllers\PagoController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\ConteoController;
use App\Http\Controllers\ConfiguracionFiscalController;
use App\Http\Controllers\MediosPagoQrController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PagoMovilPosController;
use App\Http\Controllers\PagoMovilWebhookController;
use App\Support\PatronesRuta;
use App\Http\Controllers\SincronizacionController;
use App\Http\Controllers\PedidoDetalleController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProveedorController;
use App\Http\Controllers\RecetaController;
use App\Http\Controllers\SubcategoriaController;
use App\Http\Controllers\TableroController;
use App\Http\Controllers\IndicadoresController;
use App\Http\Controllers\InteraccionesController;
use App\Http\Controllers\PerfilController;
use App\Http\Controllers\UsuarioController;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user()->conAvatar();
})->middleware('auth:sanctum')->name('sistema.usuario');

/* Ruta de diagnostico, SOLO en local.
   Estaba publica en produccion devolviendo "API is working". No filtra datos,
   pero un endpoint de depuracion accesible desde fuera es superficie que no
   hace falta: para saber si el servicio responde ya esta /api/salud, que ademas
   comprueba la base. */
if (app()->environment('local')) {
    Route::get('/test', fn () => response()->json(['message' => 'API is working']))->name('sistema.prueba');
}

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'botica-san-juan-backend',
        'timestamp' => now()->toIso8601String(),
    ]);
})->name('sistema.health');

Route::get('/health/db', function () {
    try {
        DB::connection()->getPdo();

        return response()->json([
            'status' => 'ok',
            'database' => 'connected',
            'timestamp' => now()->toIso8601String(),
        ]);
    } catch (\Throwable $e) {
        return response()->json([
            'status' => 'error',
            'database' => 'disconnected',
            'message' => 'No se pudo conectar a la base de datos.',
            'timestamp' => now()->toIso8601String(),
        ], 503);
    }
})->name('sistema.health_db');

// Public routes (no authentication required)

/*
| Latido del servicio.
|
| Existe para que el panel sepa si el sistema responde, no para adornar. En un
| mostrador importa de verdad: si la API se cae a media mañana, el vendedor
| tiene que enterarse en ese momento y no cuando intente cobrar y se le quede
| la venta a medias.
|
| Va sin autenticación a propósito —un chequeo de vida que exige sesión no
| sirve cuando lo que falla es la sesión— y no expone nada: sólo confirma que
| el proceso está en pie y que la base responde.
*/
Route::get('/salud', function () {
    $baseViva = true;

    try {
        DB::connection()->getPdo();
    } catch (\Throwable) {
        $baseViva = false;
    }

    /* Un correo con más de diez minutos en cola delata que nadie la atiende.
       Se informa SIN cambiar el código: Render usa esta misma ruta como
       healthCheckPath, y un 503 reiniciaría la API por un correo atrasado.
       Better Stack lo vigila por palabra clave (`"cola":true`). */
    $colaAlDia = null;

    if ($baseViva && config('queue.default') === 'database') {
        try {
            $colaAlDia = ! DB::table(config('queue.connections.database.table'))
                ->where('queue', \App\Jobs\EnviarCorreoTransaccional::COLA)
                ->where('created_at', '<', now()->subMinutes(10)->timestamp)
                ->exists();
        } catch (\Throwable) {
            $colaAlDia = false;
        }
    }

    return response()->json([
        'ok'      => $baseViva,
        'base'    => $baseViva,
        'cola'    => $colaAlDia,
        'version' => (string) config('scramble.info.version'),
        'hora'    => now()->toIso8601String(),
    ], $baseViva ? 200 : 503)->header('Cache-Control', 'no-store');
})->middleware('throttle:api')->name('sistema.salud');

/*
| Latido mínimo: sólo dice que el proceso PHP está en pie.
|
| A diferencia de /api/salud no toca la base de datos, y por eso va sin
| `throttle`: el limitador guarda sus contadores en la caché, que en Render
| vive en PostgreSQL. Sirve para vigilar el servidor sin despertar a Neon;
| para saber si la base y la cola responden, /api/salud.
*/
Route::get('/vivo', fn () => response()->json(['ok' => true])
    ->header('Cache-Control', 'no-store'))->name('sistema.vivo');

// Authentication routes
Route::post('/login', [UsuarioController::class, 'login'])->middleware('throttle:login');
Route::post('/register', [UsuarioController::class, 'register'])->middleware('throttle:register');

/*
|--------------------------------------------------------------------------
| Correo transaccional: verificacion de cuenta y recuperacion de contrasena
|--------------------------------------------------------------------------
|
| Las tres primeras son PUBLICAS por necesidad, no por descuido:
|
|   - quien verifica su correo llega desde el buzon, a menudo en otro
|     dispositivo, y no tiene sesion abierta. Lo que autentica el enlace es la
|     firma temporal (`signed`), no una sesion;
|   - quien ha olvidado su contrasena no puede iniciar sesion por definicion.
|
| La cuarta —reenviar la verificacion— SI exige sesion: aceptando un correo
| arbitrario seria un motor de envio gratuito contra terceros.
|
| Las cuatro llevan limitador. Cada peticion aceptada escribe en el buzon de
| alguien, y el buzon no siempre es de quien pulsa el boton.
*/
/* Sin el middleware `signed`: la firma se comprueba dentro del controlador
   para poder redirigir al portal en vez de escupir la pagina de error de
   Laravel a alguien que viene de su bandeja de entrada. */
Route::get('/email/verificar/{id}/{hash}', [VerificacionController::class, 'verificar'])
    ->middleware('throttle:6,1')
    ->name('verificacion.verificar');

Route::post('/password/olvide', [ContrasenaController::class, 'solicitar'])
    ->middleware('throttle:correo-contrasena');

/* Este NO comparte limitador con el anterior, y la diferencia importa: aqui
   no se envia ningun correo, y una contrasena rechazada por la validacion
   —demasiado corta, confirmacion que no coincide— consumiria cupo. Con el
   limite de envio, tres tecleos torpes dejarian a la persona fuera de su
   propio restablecimiento. Lo que protege este punto es el token: de un solo
   uso, guardado como hash y con caducidad. */
Route::post('/password/restablecer', [ContrasenaController::class, 'restablecer'])
    ->middleware('throttle:restablecer-contrasena');

/* El formulario de contacto del portal es PUBLICO: exigir sesion para
   escribir a la botica deja fuera justo a quien todavia no es cliente, que es
   la mitad del sentido de tener un formulario de contacto.

   Lleva su propio limitador porque un buzon abierto sin limite es un buzon de
   spam. La LECTURA de los mensajes sigue siendo del administrador. */
Route::post('/contacto', [ContactoController::class, 'store'])->middleware('throttle:contacto');

/* Cotizacion del carrito del portal. PUBLICA a proposito: el carrito se arma
   antes de tener cuenta, y obligar a registrarse para ver el precio y el stock
   es perder al visitante justo cuando ya habia elegido.

   No escribe nada —no reserva stock ni crea pedido— asi que el unico riesgo es
   el abuso, y para eso lleva el limitador general. */
Route::post('/carrito/cotizar', [CarritoPublicoController::class, 'cotizar'])
    ->middleware('throttle:api');

/* Confirmacion del pedido del portal: crea el pedido, su detalle por lote y
   descuenta el stock dentro de una unica transaccion (RF06 / RF07 / RNF06).

   NO EXIGE SESION, Y ES UNA DECISION DE NEGOCIO
   ---------------------------------------------
   Antes vivia dentro del grupo `auth:sanctum`, de modo que encargar obligaba a
   registrarse. En una botica de barrio eso es perder al cliente en el ultimo
   paso: ya eligio, ya sabe cuanto cuesta, y se le pide crear una cuenta.

   El control sigue existiendo, solo que donde corresponde: el invitado tiene
   que dar nombre, DNI o RUC y telefono —lo minimo para entregar el pedido y
   para emitir el comprobante—, y el servidor vuelve a validar stock y precios.
   Si el token viene en la cabecera, `auth('sanctum')` lo resuelve y el pedido
   queda ligado a esa cuenta; si no viene, es un encargo de invitado.

   Lleva su propio limitador: un endpoint publico que escribe en la base y
   descuenta inventario no puede quedar bajo el limite general. */
Route::post('/pedidos/confirmar', [PedidoController::class, 'confirmar'])
    ->middleware(['throttle:checkout', 'idempotencia']);
/*
|--------------------------------------------------------------------------
| Consultor de interacciones
|--------------------------------------------------------------------------
|
| Publico a proposito: el carrito del portal funciona sin cuenta, y exigir
| sesion dejaria sin aviso justo al visitante que compra sin registrarse. No
| lee ni escribe datos del cliente; recibe identificadores de producto.
|
| Limitador propio porque recorre catalogo y reglas en cada llamada.
*/
Route::post('/interacciones/evaluar', [InteraccionesController::class, 'evaluar'])
    ->middleware('throttle:contacto');

Route::post('/logout', [UsuarioController::class, 'logout'])->middleware(['auth:sanctum', 'throttle:api']);

/*
|--------------------------------------------------------------------------
| Perfil de la cuenta en sesion
|--------------------------------------------------------------------------
|
| Ninguna de estas rutas lleva identificador: siempre operan sobre quien
| presenta el token. Por eso valen igual para cliente y administrador y no
| necesitan el middleware `admin`.
|
| La subida tiene su propio limitador. El general permite 120 peticiones por
| minuto, que para un formulario de texto esta bien y para un canal que acepta
| archivos de 2 MB es una invitacion a llenar el disco.
*/
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('perfil')->group(function () {
    Route::get('/', [PerfilController::class, 'mostrar']);
    Route::put('/', [PerfilController::class, 'actualizar']);
    Route::put('/contrasena', [PerfilController::class, 'cambiarContrasena']);
    Route::delete('/foto', [PerfilController::class, 'eliminarFoto']);

    /* Desvincular Google. DELETE porque quita algo, y sin identificador
       porque siempre opera sobre quien presenta el token.

       El controlador comprueba que quede otra via de acceso antes de hacerlo.
       Esa comprobacion NO puede vivir aqui: depende del estado de la cuenta
       —contrasena propia y correo verificado—, no de la ruta. */
    Route::delete('/google', [PerfilController::class, 'desvincularGoogle']);
});

Route::post('/perfil/foto', [PerfilController::class, 'subirFoto'])
    ->middleware(['auth:sanctum', 'throttle:subida-foto']);

/*
|--------------------------------------------------------------------------
| Bandeja interna de avisos (campanita)
|--------------------------------------------------------------------------
|
| Para CUALQUIER cuenta con sesion, cliente o personal: cada uno ve solo las
| suyas porque ninguna ruta recibe usuario_id, todo sale del token. Por eso
| no llevan el middleware `admin`.
*/
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('notificaciones')->group(function () {
    Route::get('/', [NotificacionController::class, 'index']);
    Route::get('/no-leidas', [NotificacionController::class, 'noLeidas']);
    Route::patch('/{id}/leida', [NotificacionController::class, 'marcarLeida'])->whereNumber('id');
    Route::post('/leer-todas', [NotificacionController::class, 'leerTodas']);
});

/*
|--------------------------------------------------------------------------
| Asistente IA de Botica
|--------------------------------------------------------------------------
| Disponible para cualquier usuario autenticado (cliente, farmacéutico o
| administrador). Las herramientas disponibles se filtran por rol en el agente
| y se revalidan dentro de cada herramienta.
*/
Route::middleware('auth:sanctum')->prefix('asistente')->group(function () {
    Route::get('/estado', [AsistenteController::class, 'estado'])->middleware('throttle:api');
    Route::post('/mensajes', [AsistenteController::class, 'responder'])->middleware('throttle:asistente');

    Route::middleware('admin')->prefix('importaciones')->group(function () {
        Route::post('/previsualizar', [AsistenteImportacionController::class, 'previsualizar'])->middleware('throttle:asistente');
        Route::post('/confirmar', [AsistenteImportacionController::class, 'confirmar'])->middleware('throttle:asistente');
        Route::post('/cancelar', [AsistenteImportacionController::class, 'cancelar'])->middleware('throttle:api');
    });
});

/*
|--------------------------------------------------------------------------
| Acceso con Google (OAuth 2.0)
|--------------------------------------------------------------------------
|
| Las tres son PUBLICAS por necesidad: quien entra con Google todavia no
| tiene sesion, que es justamente lo que viene a conseguir.
|
| Lo que las protege no es la autenticacion sino el flujo: el parametro
| `state` ata la vuelta con la ida, y el codigo del intercambio es de un
| solo uso y vive 60 segundos.
|
| `callback` NO lleva limitador: lo invoca el navegador de la persona al
| volver de Google, una sola vez por intento, y un 429 ahi dejaria a alguien
| fuera de su propia sesion por culpa del trafico de otro en la misma IP.
| Lo que si se limita es pedir la URL y canjear el codigo.
*/
/* Sin el limitador de acceso: es una lectura de configuracion que hace cada
   visita a la pantalla de entrada, y no debe gastar el cupo de quien entra. */
Route::get('/auth/google/disponible', [GoogleController::class, 'disponible']);

Route::get('/auth/google/redirect', [GoogleController::class, 'redirigir'])
    ->middleware('throttle:acceso-google');

Route::get('/auth/google/callback', [GoogleController::class, 'callback'])
    ->name('google.callback');

Route::post('/auth/google/intercambio', [GoogleController::class, 'intercambiar'])
    ->middleware('throttle:acceso-google');

/*
|--------------------------------------------------------------------------
| Recetas medicas
|--------------------------------------------------------------------------
|
| Todas exigen sesion, y ademas comprobacion de propiedad DENTRO del
| controlador: exigir identidad no es exigir propiedad. Esa distincion es la
| que falto en las descargas de comprobantes (defecto D-05) y dejo los
| documentos de todos abiertos a cualquier cuenta autenticada.
|
| El archivo NO se sirve desde /storage. Vive en el disco privado y sale por
| su propia ruta, que vuelve a comprobar quien pide en cada peticion.
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/pedidos/{pedido}/receta', [RecetaController::class, 'mostrar'])
        ->middleware('throttle:api');

    Route::get('/pedidos/{pedido}/receta/archivo', [RecetaController::class, 'archivo'])
        ->middleware('throttle:api');

    /* Limitador propio: acepta archivos de 8 MB, diez veces el tamano que
       admite la foto de perfil. Con el limite general —120 por minuto— una
       sola cuenta podria escribir casi un gigabyte por minuto en el disco. */
    Route::post('/pedidos/{pedido}/receta', [RecetaController::class, 'subir'])
        ->middleware('throttle:subida-receta');

    Route::put('/pedidos/{pedido}/receta/revision', [RecetaController::class, 'revisar'])
        ->middleware(['admin', 'throttle:api']);

    Route::get('/recetas/pendientes', [RecetaController::class, 'pendientes'])
        ->middleware(['admin', 'throttle:api']);
});

/* Reenvio del correo de verificacion. Aqui si hace falta sesion: el destino
   no lo elige quien llama, sale de la cuenta autenticada. */
Route::post('/email/verificacion/reenviar', [VerificacionController::class, 'reenviar'])
    ->middleware(['auth:sanctum', 'throttle:correo-verificacion']);

// API Routes for resources (protected)
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::apiResource('carrito', CarritoController::class);

    // Mismo motivo que en productos/resumen: si fuera despues del apiResource,
    // la ruta pedidos/{pedido} capturaria "resumen" como si fuera un id.
    /* ANTES del apiResource, y no es cosmetico: `pedidos/{pedido}` casa con
       `pedidos/mi-resumen` tomando «mi-resumen» por un identificador, y como
       ese recurso exige rol administrador, un cliente recibia 403 en su
       propio resumen. Laravel resuelve por orden de declaracion. */
    Route::get('pedidos/mi-resumen', [PedidoController::class, 'miResumen']);

    Route::get('pedidos/resumen', [PedidoController::class, 'resumen'])->middleware('admin');
    Route::apiResource('pedidos', PedidoController::class)->middleware('admin');
    Route::apiResource('pedido-detalles', PedidoDetalleController::class)->middleware('admin');
    /* Enviar un mensaje es PUBLICO y se declara fuera de este grupo. Aqui
       quedan solo la lectura y la gestion de los mensajes recibidos, que son
       datos del negocio: nombres, correos y consultas de clientes. */
    Route::apiResource('contacto', ContactoController::class)
        ->except(['store'])
        ->middleware('admin');
    // Tablero: todas las cifras se calculan en la base, no en el navegador.
    Route::get('tablero', [TableroController::class, 'index'])->middleware('admin');

    /* Indicadores gerenciales. Van aparte del tablero a proposito: este
       recorre el historico y es mas caro, y separarlos deja que la pantalla
       pinte lo urgente sin esperar a los graficos. */
    Route::get('tablero/indicadores', [IndicadoresController::class, 'index'])->middleware('admin');

    /* Bitacora de operacion. SOLO LECTURA y solo administracion: no hay forma
       de crear, editar ni borrar un evento desde la interfaz, porque una
       bitacora que se puede editar deja de servir como evidencia de lo que
       paso. Los eventos los escribe el codigo que los provoca.

       Exige rol de administrador porque la bitacora enlaza usuarios con
       pedidos y con dispositivos de caja: es un mapa de quien hizo que.

       `resumen` va antes que el listado y en su propia ruta: responde otra
       pregunta —cuanto de cada cosa, no que paso— y se consulta primero. */
    Route::get('eventos/resumen', [EventoOperacionController::class, 'resumen'])->middleware('admin');
    Route::get('eventos', [EventoOperacionController::class, 'index'])->middleware('admin');

    Route::get('reportes/ventas', [ReporteController::class, 'ventas'])->middleware('admin');

    // Registro de ventas para el contador. Reemplaza el Excel que hoy se llena
    // a mano cada noche y se envia por correo.
    Route::get('reportes/registro-ventas', [ReporteContableController::class, 'index'])->middleware('admin');
    Route::get('reportes/registro-ventas/csv', [ReporteContableController::class, 'csv'])->middleware('admin');
    Route::get('reportes/registro-ventas/xlsx', [ReporteContableController::class, 'xlsx'])->middleware('admin');
    Route::get('reportes/registro-ventas/paquete', [ReporteContableController::class, 'paquete'])->middleware('admin');
    Route::get('reportes/gerencial', [ReporteController::class, 'gerencial'])->middleware('admin');

    // Inventario por producto cruzado con lotes: estado (vigente, por vencer,
    // vencido, agotado) resuelto en SQL sobre el catalogo completo, y su CSV.
    Route::get('reportes/inventario', [ReporteInventarioController::class, 'index'])->middleware('admin');
    Route::get('reportes/inventario/exportar', [ReporteInventarioController::class, 'exportar'])->middleware('admin');

    /* `pedidos/confirmar` se declara FUERA de este grupo, mas abajo: admite
       tanto al cliente con sesion como al invitado del checkout rapido. */

    // Cobro y lectura de pedido del propio cliente. El importe lo toma del pedido, nunca de la peticion.
    Route::get('pedidos/{pedido}/mi-pedido', [PedidoController::class, 'miPedido']);
    Route::post('pedidos/{pedido}/cancelar', [PedidoController::class, 'cancelar'])
        ->whereNumber('pedido')
        ->middleware(['throttle:pagos', 'idempotencia']);
    Route::post('pedidos/{pedido}/pago', [PagoController::class, 'iniciar'])
        ->whereNumber('pedido')
        ->middleware(['throttle:pagos', 'idempotencia']);
    Route::get('pagos/{referencia}/estado', [PagoController::class, 'estado']);
    if (! app()->isProduction()) {
        Route::post('pagos/{referencia}/simular', [PagoController::class, 'simular'])
            ->middleware(['throttle:pagos', 'idempotencia']);
    }
    Route::post('pagos/validar-retorno', [PagoController::class, 'validarRetorno'])
        ->middleware('throttle:pagos');

    // Additional routes for cart by user
    Route::get('carrito/usuario/{usuarioId}', [CarritoController::class, 'getByUser']);

    // Additional routes for orders by user
    Route::get('pedidos/usuario/{usuarioId}', [PedidoController::class, 'getByUser']);
});

// Notificacion servidor a servidor de la pasarela de pagos.
//
// No puede exigir token porque quien la invoca es el proveedor, no un usuario.
// Su proteccion son el segmento secreto de la ruta, la firma HMAC-SHA-256 del
// mensaje y, en modo real, la reconsulta del estado contra la API.
Route::post(
    'pagos/notificacion/{secreto}',
    [PagoController::class, 'notificacion']
)->where('secreto', '[A-Za-z0-9\-_]{8,120}')
 ->middleware('throttle:api');

// Avisos de Yape y Plin reenviados por el celular de la botica (MacroDroid).
// Sin sesion por necesidad; lo protege el secreto de X-Webhook-Token, que el
// controlador compara con hash_equals. Ver PagoMovilWebhookController.
Route::post('webhooks/pagos-moviles', [PagoMovilWebhookController::class, 'recibir'])
    ->middleware('throttle:webhook-pagos-moviles');

// Documentos tributarios: exponen nombre y documento de identidad del cliente,
// de modo que su lectura exige identidad. Antes eran de acceso anonimo.
//
// EXIGIR SESION NO ERA SUFICIENTE. El listado llevaba `middleware('admin')`,
// pero la descarga del XML y la del PDF no llevaban nada: los controladores
// hacian `findOrFail($id)` y devolvian el documento a cualquier cuenta con
// sesion iniciada. Recorriendo identificadores, un cliente podia descargarse
// los comprobantes de los demas con su nombre, su DNI o RUC, los productos
// comprados y el importe.
//
// Es el mismo defecto que D-05 del APF2, reaparecido en otro endpoint porque
// la regla estaba escrita a mano dentro de un controlador. Ahora la decide
// `ComprobanteElectronicoPolicy`, que es tambien la que usa el portal del
// cliente: una sola regla, en un solo sitio.
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('facturacion/documentos', [FacturacionController::class, 'index'])->middleware('admin');

    Route::get('facturacion/documentos/{comprobante}/xml', [FacturacionController::class, 'descargarXml'])
        ->can('view', 'comprobante');
    Route::get('facturacion/documentos/{comprobante}/pdf', [FacturacionController::class, 'descargarPdf'])
        ->can('view', 'comprobante');
    Route::get('facturacion/documentos/{comprobante}/qr', [FacturacionController::class, 'datosQr'])
        ->can('view', 'comprobante');
    /* Lo que necesita el ticket térmico (emisor, ítems, totales, QR, ancho e
       impresora), con la misma regla de propiedad que el PDF. */
    Route::get('facturacion/documentos/{comprobante}/ticket', [FacturacionController::class, 'datosTicket'])
        ->can('view', 'comprobante');
    /* La constancia de recepcion se entrega integra y con la misma regla de
       propiedad que el XML y el PDF: es un documento del titular, no un dato
       publico del sistema. */
    Route::get('facturacion/documentos/{comprobante}/cdr', [FacturacionController::class, 'descargarCdr'])
        ->can('view', 'comprobante');

    Route::get('facturacion/comisiones', [ComisionController::class, 'index'])->middleware('admin');

    // Comprobantes del cliente que pregunta. No reciben `usuario_id`: lo
    // deducen del token, de modo que no hay nada que un consumidor pueda
    // falsear para pedir los de otra persona.
    Route::get('comprobantes/mios', [ComprobanteClienteController::class, 'index']);
    Route::get('comprobantes/{comprobante}', [ComprobanteClienteController::class, 'show']);
});

/*
|--------------------------------------------------------------------------
| Catalogo publico · fachada para consumo externo (SOA)
|--------------------------------------------------------------------------
|
| Solo lectura y SIN token, a proposito: el curso de Arquitectura Orientada a
| Servicios pide que otros proyectos puedan consumir estos datos igual que se
| consume PokeAPI.
|
| NO es un alias de /api/productos. Aquel devuelve la fila entera —stock,
| stock minimo, unidades por blister— y puede cambiar de forma cuando cambie
| el modelo. Este es un CONTRATO: forma corta, estable y sin datos internos,
| fijada campo a campo por CatalogoPublicoTest.
|
| El orden de las rutas importa: `destacados` va ANTES de `{producto}`, y
| ademas el parametro esta restringido a digitos. Sin las dos cosas, la
| palabra «destacados» se tomaria como identificador y PostgreSQL devolveria
| un 500 al intentar convertirla en entero. Es exactamente lo que pasaba en
| /api/productos/destacados antes de este bloque.
|
| El limitador es `publico` y no `api`: aqui no hay usuario, asi que se cuenta
| por IP y con un tope mas alto, porque quien consume es un programa que
| pagina y no una persona pulsando botones.
*/
Route::middleware('throttle:publico')->prefix('catalogo')->group(function () {
    Route::get('/', [CatalogoPublicoController::class, 'index']);
    Route::get('destacados', [CatalogoPublicoController::class, 'destacados']);
    Route::get('{producto}', [CatalogoPublicoController::class, 'show'])->where('producto', PatronesRuta::ID);
});

Route::middleware('throttle:api')->group(function () {
    // Read-only catalog and reporting endpoints
    //
    // El resumen va ANTES del apiResource: si fuera despues, la ruta
    // productos/{producto} capturaria "resumen" como si fuera un id.
    Route::get('productos/resumen', [ProductoController::class, 'resumen'])->middleware(['auth:sanctum', 'admin']);
    Route::get('productos/sugerencia-codigo/{codigo}', [ProductoController::class, 'sugerenciaCodigo'])
        ->where('codigo', '[0-9]{4,20}')
        ->middleware(['auth:sanctum', 'admin']);
    /* Facetas del catalogo: publicas, porque las necesita el buscador del
       portal. Solo devuelven valores de filtro y recuentos, nada sensible.
       Va ANTES del apiResource por el mismo motivo que resumen: si no,
       productos/{producto} capturaria "facetas" como si fuera un id. */
    Route::get('productos/facetas', [ProductoController::class, 'facetas']);

    /* La restriccion numerica no es cosmetica. Sin ella, CUALQUIER segmento que no sea un
       id cae aqui: `/api/productos/destacados` llegaba a `show('destacados')`,
       PostgreSQL intentaba convertir esa palabra en entero y la respuesta era
       un 500 «Server Error» en una ruta publica. Con la restriccion, lo que
       no es un numero simplemente no casa con esta ruta y devuelve 404, que
       es la verdad: ese producto no existe. Y lleva tope de 18 cifras
       (PatronesRuta::ID): `whereNumber` dejaba pasar un id de 20 cifras que
       desbordaba el bigint de PostgreSQL y tambien terminaba en 500. */
    Route::apiResource('productos', ProductoController::class)
        ->only(['index', 'show'])
        ->where(['producto' => PatronesRuta::ID]);
    Route::apiResource('categorias', CategoriaController::class)->only(['index', 'show'])
        ->where(['categoria' => PatronesRuta::ID]);
    Route::apiResource('subcategorias', SubcategoriaController::class)->only(['index', 'show'])
        ->where(['subcategoria' => PatronesRuta::ID]);
    Route::apiResource('proveedores', ProveedorController::class)->only(['index', 'show'])->middleware(['auth:sanctum', 'admin']);
    Route::apiResource('compras', CompraController::class)->only(['index', 'show'])->middleware(['auth:sanctum', 'admin']);
    Route::get('digemid-catalogo/alertas-cumplimiento', [DigemidCatalogoController::class, 'alertasCumplimiento']);
    Route::apiResource('digemid-catalogo', DigemidCatalogoController::class)->only(['index', 'show'])
        ->where(['digemid_catalogo' => PatronesRuta::ID]);

});

Route::middleware(['auth:sanctum', 'admin', 'throttle:api', 'audit.critical'])->group(function () {
    Route::post('mfa/setup', [UsuarioController::class, 'mfaSetup']);
    Route::post('mfa/enable', [UsuarioController::class, 'mfaEnable']);
    Route::post('mfa/disable', [UsuarioController::class, 'mfaDisable']);

    Route::apiResource('usuarios', UsuarioController::class);

    // Admin mutation routes
    Route::post('productos', [ProductoController::class, 'store']);
    /* Misma restriccion numerica que en las de lectura, y por dos motivos.
       El evidente: un identificador que no es un numero revienta el casteo de
       PostgreSQL con un 500 en lugar de devolver 404.
       El que no se ve: mientras ESTAS rutas acepten cualquier cadena, la URI
       `productos/destacados` sigue casando con alguna ruta, asi que un GET a
       esa direccion devuelve 405 «metodo no permitido» en vez del 404 que
       corresponde. Restringir solo las de lectura arreglaba el 500 y dejaba
       el 405. */
    Route::put('productos/{producto}', [ProductoController::class, 'update'])->where('producto', PatronesRuta::ID);
    Route::patch('productos/{producto}', [ProductoController::class, 'update'])->where('producto', PatronesRuta::ID);
    Route::delete('productos/{producto}', [ProductoController::class, 'destroy'])->where('producto', PatronesRuta::ID);
    Route::post('productos/bulk', [ProductoController::class, 'bulkStore']);

    Route::post('categorias', [CategoriaController::class, 'store']);
    Route::put('categorias/{categoria}', [CategoriaController::class, 'update'])->where('categoria', PatronesRuta::ID);
    Route::patch('categorias/{categoria}', [CategoriaController::class, 'update'])->where('categoria', PatronesRuta::ID);
    Route::delete('categorias/{categoria}', [CategoriaController::class, 'destroy'])->where('categoria', PatronesRuta::ID);

    Route::post('subcategorias', [SubcategoriaController::class, 'store']);
    Route::put('subcategorias/{subcategoria}', [SubcategoriaController::class, 'update'])->where('subcategoria', PatronesRuta::ID);
    Route::patch('subcategorias/{subcategoria}', [SubcategoriaController::class, 'update'])->where('subcategoria', PatronesRuta::ID);
    Route::delete('subcategorias/{subcategoria}', [SubcategoriaController::class, 'destroy'])->where('subcategoria', PatronesRuta::ID);

    Route::post('proveedores', [ProveedorController::class, 'store']);
    Route::put('proveedores/{proveedor}', [ProveedorController::class, 'update'])->whereNumber('proveedor');
    Route::patch('proveedores/{proveedor}', [ProveedorController::class, 'update'])->whereNumber('proveedor');
    Route::delete('proveedores/{proveedor}', [ProveedorController::class, 'destroy'])->whereNumber('proveedor');

    Route::post('compras', [CompraController::class, 'store']);
    Route::put('compras/{compra}', [CompraController::class, 'update'])->whereNumber('compra');
    Route::patch('compras/{compra}', [CompraController::class, 'update'])->whereNumber('compra');
    Route::delete('compras/{compra}', [CompraController::class, 'destroy'])->whereNumber('compra');
    /* Recibir ingresa los ítems al inventario por lote. Ver CompraService. */
    Route::post('compras/{compra}/recibir', [CompraController::class, 'recibir'])->whereNumber('compra');

    Route::post('digemid-catalogo/import', [DigemidCatalogoController::class, 'import']);
    Route::post('digemid-catalogo', [DigemidCatalogoController::class, 'store']);
    Route::put('digemid-catalogo/{digemid_catalogo}', [DigemidCatalogoController::class, 'update'])->where('digemid_catalogo', PatronesRuta::ID);
    Route::patch('digemid-catalogo/{digemid_catalogo}', [DigemidCatalogoController::class, 'update'])->where('digemid_catalogo', PatronesRuta::ID);
    Route::delete('digemid-catalogo/{digemid_catalogo}', [DigemidCatalogoController::class, 'destroy'])->where('digemid_catalogo', PatronesRuta::ID);

    // La exportacion consolida informacion comercial y financiera de toda la
    // botica: se restringe al rol administrador, no solo a estar autenticado.
    Route::get('reportes/gerencial/export/csv', [ReporteController::class, 'exportGerencialCsv']);
    Route::get('inventario/vencimientos', [AlertaVencimientoController::class, 'index']);

    Route::prefix('caja')->group(function () {
        Route::get('/actual', [CajaController::class, 'actual']);
        Route::get('/historial', [CajaController::class, 'historial']);
        Route::post('/abrir', [CajaController::class, 'abrir']);
        Route::post('/movimientos', [CajaController::class, 'registrarMovimiento']);
        Route::get('/{sesion}/cierre', [CajaController::class, 'cierre'])->whereNumber('sesion');
        Route::post('/{sesion}/cerrar', [CajaController::class, 'cerrar'])
            ->whereNumber('sesion')
            ->middleware('audit.critical');
        /* Corregir el monto inicial de una caja abierta. Lo mismo que cerrar:
           toca el efectivo esperado, asi que queda en la auditoria critica y en
           la bitacora con el valor anterior, el nuevo y el motivo. */
        Route::patch('/{sesion}/monto-inicial', [CajaController::class, 'editarMontoInicial'])
            ->whereNumber('sesion')
            ->middleware('audit.critical');
        /* Anular una apertura erronea. No borra la fila: la deja 'anulada'. */
        Route::delete('/{sesion}', [CajaController::class, 'anular'])
            ->whereNumber('sesion')
            ->middleware('audit.critical');
    });

    Route::post('facturacion/generar-desde-pedidos', [FacturacionController::class, 'generarDesdePedidos']);
    Route::post('facturacion/documentos/{id}/enviar-sunat', [FacturacionController::class, 'enviarSunat']);
    Route::post('facturacion/documentos/{id}/enviar-sunat-async', [FacturacionController::class, 'encolarEnvioSunat']);
    Route::post('facturacion/documentos/{id}/comision', [ComisionController::class, 'registrar']);
    Route::post('facturacion/comisiones/{id}/liquidar', [ComisionController::class, 'liquidar']);
});


/*
|--------------------------------------------------------------------------
| Punto de venta (mostrador)
|--------------------------------------------------------------------------
|
| Requieren sesion: toda venta queda atribuida a quien la registro, y todo
| ajuste de stock a quien lo hizo. Sin usuario identificado no hay
| responsabilidad posible sobre el inventario.
|
| El ajuste de lote pasa ademas por 'audit.critical' porque modifica
| inventario fuera del flujo normal de venta o compra.
*/
Route::middleware(['auth:sanctum', 'admin', 'throttle:api'])->prefix('pos')->group(function () {
    Route::get('/productos', [PosController::class, 'buscarProductos']);
    /* Catalogo completo para la caja sin conexion. Ver
       docs/ARQUITECTURA-OFFLINE.md, seccion 8. */
    Route::get('/catalogo', [PosController::class, 'catalogo']);
    Route::get('/productos/{producto}/lotes', [PosController::class, 'lotesDeProducto']);
    Route::post('/verificar', [PosController::class, 'verificar']);
    Route::post('/ventas', [PosController::class, 'registrarVenta']);
    Route::get('/ventas/{pedido}', [PosController::class, 'verVenta']);
    Route::get('/ventas/{pedido}/nota-venta/ticket', [PosController::class, 'ticketNotaVenta']);
    /* La caja lo pide al abrirse para despertar al firmante en Render antes
       del primer cobro. Ver SunatClient::precalentar. */
    Route::get('/precalentar-sunat', [PosController::class, 'precalentarSunat']);
    /* Avisos reales de Yape y Plin para vincular al cobro. Ver
       PagoMovilPosController. */
    Route::get('/pagos-moviles/recientes', [PagoMovilPosController::class, 'recientes']);
    Route::post('/pagos-moviles/{notificacion}/descartar', [PagoMovilPosController::class, 'descartar'])
        ->where('notificacion', PatronesRuta::ID);
});

/* Clientes de mostrador (DNI / RUC / CE) con consulta a RENIEC / SUNAT. El
   POS los busca, los consulta y los guarda al asignarlos a la venta. */
Route::middleware(['auth:sanctum', 'admin', 'throttle:api'])->prefix('clientes')->group(function () {
    Route::get('/', [\App\Http\Controllers\ClienteController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\ClienteController::class, 'store']);
    Route::get('/consultar/{tipo}/{numero}', [\App\Http\Controllers\ClienteController::class, 'consultar'])
        ->whereIn('tipo', ['dni', 'ruc'])->where('numero', '[0-9]{8,11}')->middleware('throttle:30,1');
    Route::put('/{cliente}', [\App\Http\Controllers\ClienteController::class, 'update'])->whereNumber('cliente');
    Route::delete('/{cliente}', [\App\Http\Controllers\ClienteController::class, 'destroy'])->whereNumber('cliente');
});

/* Principios activos ya usados en el catálogo, para autocompletar la ficha. */
Route::middleware(['auth:sanctum', 'admin', 'throttle:api'])
    ->get('/productos-principios-activos', [\App\Http\Controllers\ProductoController::class, 'principiosActivos']);

/* QR de Yape y Plin: Configuración los sube y el POS los muestra al cobrar. */
Route::middleware(['auth:sanctum', 'admin', 'throttle:api'])->prefix('configuracion')->group(function () {
    Route::get('/medios-qr', [MediosPagoQrController::class, 'index']);
    Route::post('/medios-qr/{medio}', [MediosPagoQrController::class, 'update'])->whereIn('medio', MediosPagoQrController::MEDIOS);
    /* Datos fiscales del emisor y del ticket térmico. Ver DatosFiscales. */
    Route::get('/fiscal', [ConfiguracionFiscalController::class, 'show']);
    Route::put('/fiscal', [ConfiguracionFiscalController::class, 'update']);
});

Route::middleware(['auth:sanctum', 'admin', 'throttle:api', 'audit.critical'])->prefix('pos')->group(function () {
    Route::post('/lotes/{lote}/ajustar', [PosController::class, 'ajustarLote']);
});

/* Visor de lotes actuales y Kardex por producto. Solo lectura, solo admin. */
Route::middleware(['auth:sanctum', 'admin', 'throttle:api'])->prefix('inventario')->group(function () {
    Route::get('/productos/{producto}/kardex', [\App\Http\Controllers\KardexProductoController::class, 'show'])->whereNumber('producto');
});

/* Ajuste desde Inventario: reparte la diferencia entre los lotes y deja un
   movimiento por lote. Ver AjusteInventarioController. */
Route::middleware(['auth:sanctum', 'admin', 'throttle:api', 'audit.critical'])->prefix('inventario')->group(function () {
    Route::post('/productos/{producto}/ajustar', [\App\Http\Controllers\AjusteInventarioController::class, 'ajustar'])->whereNumber('producto');
});


/*
|--------------------------------------------------------------------------
| Sincronizacion de ventas cobradas sin conexion
|--------------------------------------------------------------------------
|
| La caja envia aqui su cola cuando recupera la red. El contrato completo
| esta en docs/ARQUITECTURA-OFFLINE.md.
|
| Va versionada bajo /v1 porque este endpoint lo consume una aplicacion
| instalada en el equipo de la botica, no el navegador: cuando el contrato
| cambie habra cajas con la version anterior todavia instalada, y romperles
| la sincronizacion significa dejarlas sin poder descargar sus ventas.
|
| Sin 'audit.critical' a proposito: la bitacora de este flujo la escribe el
| propio servicio en `eventos_operacion`, con el detalle por venta que el
| registro de auditoria generico no tiene.
*/
Route::middleware(['auth:sanctum', 'admin', 'throttle:api'])->prefix('v1')->group(function () {
    Route::post('/ventas/sincronizar', [SincronizacionController::class, 'ventas']);
});


/*
|--------------------------------------------------------------------------
| Conteo fisico por ciclos
|--------------------------------------------------------------------------
|
| Contar no altera nada: se anota lo que hay en el anaquel y punto. Por eso
| abrir una sesion y registrar lineas van con el resto de rutas de sesion.
|
| Cerrar es otra cosa: aplica ajustes de stock sobre el inventario real, igual
| que el ajuste manual de lote, asi que pasa por 'audit.critical'. Anular
| tambien, porque descarta trabajo ya hecho y conviene saber quien lo descarto.
*/
Route::middleware(['auth:sanctum', 'admin', 'throttle:api'])->prefix('conteos')->group(function () {
    Route::get('/', [ConteoController::class, 'index']);
    Route::get('/abierto', [ConteoController::class, 'abierto']);
    Route::post('/', [ConteoController::class, 'store']);
    Route::get('/{conteo}', [ConteoController::class, 'show']);
    Route::put('/{conteo}/detalles/{detalle}', [ConteoController::class, 'registrar']);
});

Route::middleware(['auth:sanctum', 'admin', 'throttle:api', 'audit.critical'])->prefix('conteos')->group(function () {
    Route::post('/{conteo}/cerrar', [ConteoController::class, 'cerrar']);
    Route::post('/{conteo}/anular', [ConteoController::class, 'anular']);
});

