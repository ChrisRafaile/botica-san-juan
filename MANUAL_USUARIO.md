# Manual de usuario · Botica San Juan

Versión 1.0.10 · diciembre de 2026

Este manual es para el dueño y para el personal de mostrador. Está ordenado
por tareas: busque lo que va a hacer y siga los pasos en orden.

> **Importante mientras dure la etapa de prueba.** La facturación está en
> **modo beta** de la SUNAT. Las boletas y facturas que se emiten ahora sirven
> para probar, pero **no tienen validez tributaria**. El sistema pasará a
> producción cuando llegue el certificado digital definitivo; hasta entonces,
> la boleta oficial sigue saliendo del sistema anterior (SYSVGES).

---

## Contenido

1. [App de escritorio y web en la nube](#1-app-de-escritorio-y-web-en-la-nube)
2. [Entrar, moverse y salir](#2-entrar-moverse-y-salir)
3. [Control de caja](#3-control-de-caja)
4. [Punto de venta](#4-punto-de-venta)
5. [Productos, inventario y escáner](#5-productos-inventario-y-escáner)
6. [Notificaciones y Asistente](#6-notificaciones-y-asistente)
7. [Facturación SUNAT y reportes para el contador](#7-facturación-sunat-y-reportes-para-el-contador)
8. [Problemas frecuentes](#8-problemas-frecuentes)

---

## 1. App de escritorio y web en la nube

El sistema se puede usar de dos formas: la **app de escritorio** instalada en
la PC de caja y la **web** que se abre en el navegador. Las dos trabajan sobre
**los mismos datos y al mismo tiempo**: una venta hecha en la app aparece en la
web al instante, y un producto editado en la web ya está en la caja.

| | App de escritorio | Web en la nube |
|---|---|---|
| Dónde | PC de caja de la botica | Cualquier laptop, tablet o celular |
| Cómo se abre | Icono **Boticas San Juan POS** en el Escritorio o en el Menú Inicio | `https://botica-san-juan.vercel.app` en el navegador |
| Impresión | Directa a la ticketera POS-80C, sin ventanas, con corte de papel | Por la ventana de impresión del navegador |
| Lector de códigos | Pistola USB y cámara | Cámara del equipo (y pistola USB si se conecta) |

### Cuándo usar la app de escritorio

Es la forma normal de trabajar en el mostrador:

- Vender todo el día en la PC de caja.
- Leer códigos de barras con la pistola USB: el producto entra al carrito sin
  tocar el mouse.
- Imprimir el ticket directo en la ticketera **POS-80C** (cola de Windows
  **F_ELECT METRITO**): sale rápido, con el QR nítido y cortado.

### Cuándo usar la web

- **La PC de caja no está disponible:** se apagó a la hora de almuerzo, falló
  el disco o Windows, o está en mantenimiento. Abra la web en una laptop o
  celular, entre con su usuario y siga vendiendo. Todo queda en la misma base.
- **Supervisión del dueño:** ver ventas, caja, stock y alertas desde casa.
- **Fotos de productos:** tomar la foto con el celular desde la ficha del
  producto.
- **Reportes para el contador:** descargar el Excel o el paquete del mes desde
  cualquier lugar.

---

## 2. Entrar, moverse y salir

### Abrir la app de escritorio (PC de caja)

El programa se llama **Boticas San Juan POS**.

1. En el Escritorio de Windows, haga doble clic en el icono
   **Boticas San Juan POS**.
2. Si no lo ve, pulse la tecla **Windows**, escriba `Boticas San Juan POS` y
   pulse **Enter**. También está en **Inicio → Todas las aplicaciones**.
3. Se abre la ventana de la botica con la tienda. Siga con **Entrar**.

### Abrir la web (cualquier equipo)

1. Abra Chrome, Edge o el navegador del celular.
2. Escriba la dirección `https://botica-san-juan.vercel.app`.
3. Para ir directo a la pantalla de ingreso use
   `https://botica-san-juan.vercel.app/login`.

### Entrar

1. Pulse **Iniciar Sesión**, arriba a la derecha de la tienda.
2. Escriba su correo y su contraseña y pulse **Iniciar sesión**.
3. Si su cuenta tiene doble factor, escriba el código que le llega.
4. El personal entra solo al **Panel administrativo** y ve primero el
   **Tablero** (`/admin/home`). Los clientes entran a su **Portal**
   (`/client/home`), donde ven sus pedidos y comprobantes.
5. Si ya inició sesión y está en la tienda, pulse su nombre arriba a la
   derecha y elija **Panel administrativo**, o escriba
   `https://botica-san-juan.vercel.app/admin`.

### Moverse por el panel

El menú de la izquierda tiene tres grupos:

- **Operación:** Punto de venta, Control de caja, Tablero, Indicadores,
  Productos, Inventario y Facturación.
- **Gestión:** Clientes, Abastecimiento (proveedores, órdenes de compra y
  catálogo DIGEMID) y Reportes.
- **Sistema:** Bitácora y Configuración.

Arriba a la derecha están la **campanita** de notificaciones, el indicador
**En línea / Sin conexión** y su nombre.

### Salir

1. Pulse su nombre arriba a la derecha.
2. Elija **Cerrar sesión**.

Cierre sesión siempre que deje la caja a otra persona: cada venta y cada
movimiento de caja queda registrado con el usuario que lo hizo.

---

## 3. Control de caja

Menú **Control de caja**. Sin un turno abierto, el Punto de venta no cobra en
efectivo.

### Abrir el turno

1. Cuente el sencillo que deja en la gaveta.
2. Escriba ese importe en **Monto inicial (S/)**.
3. Si quiere, anote algo en **Observación de apertura**.
4. Pulse **Abrir caja**.

### Registrar ingresos y egresos manuales

Para dinero que entra o sale de la gaveta sin ser una venta (por ejemplo, pago
a un proveedor o cambio que trae el dueño):

1. En **Registrar movimiento manual**, elija **Ingreso** o **Egreso**.
2. Escriba el **Monto (S/)** y el **Motivo** (obligatorio).
3. Pulse **Registrar movimiento**.

### Corregir el monto inicial

Si se equivocó al escribir el monto de apertura:

1. Pulse **Corregir monto inicial**.
2. Escriba el **Nuevo monto inicial (S/)**.
3. Explique el error en **Motivo (obligatorio)**.
4. Pulse **Guardar**. El cambio queda registrado con su usuario y el motivo.

### Anular una apertura vacía

Si abrió la caja por error y todavía no hay ventas ni movimientos:

1. Pulse **Anular apertura**.
2. Escriba el motivo y confirme.

Si el turno ya tiene ventas, no se puede anular: ciérrelo normalmente.

### Cerrar el turno (arqueo)

1. Cuente todo el efectivo de la gaveta.
2. En **Arqueo y cierre de turno**, escriba el importe en **Efectivo contado
   en gaveta (S/)**.
3. El sistema muestra lo **Esperado** (monto inicial + ventas en efectivo +
   ingresos − egresos) y la **Diferencia**.
4. Si hay diferencia, explíquela en **Observación de cierre**.
5. Pulse **Cerrar caja**.
6. Pulse **Imprimir cierre térmico** para sacar el resumen en la ticketera.

Durante el día puede imprimir un **cierre térmico parcial** sin cerrar el turno.
Los turnos anteriores están en **Historial**.

---

## 4. Punto de venta

Menú **Punto de venta**.

### Buscar productos

Use la forma que le sea más rápida:

- **Pistola USB:** apunte al código de barras. El producto entra solo al
  carrito.
- **Cámara:** pulse **Escanear con cámara** y acerque el código.
- **Por nombre o principio activo:** escriba en el buscador, por ejemplo
  `paracetamol` o `amoxicilina 500`. Cada resultado muestra la foto del
  producto; si no tiene foto, aparece el dibujo de una caja. Sin internet el
  buscador sigue funcionando, y la foto aparece cuando vuelve la conexión.

Para cada producto, el sistema toma primero el lote que **vence antes** (FEFO).
Si ese lote está por vencer, aparece un aviso con los días que le quedan. No
hace falta elegir el lote a mano.

Debajo de cada resultado se ve lo que necesita para atender sin ir al anaquel:
el **lote** que va a salir y su **fecha de vencimiento**, el **principio
activo** y las **indicaciones o dosis** si están cargadas en la ficha.

### Vender por unidad o por caja

Los productos que se venden sueltos o en caja (por ejemplo, **MAGNESOL NARANJA
5G X33**: el sobre a S/ 1.00 o la caja de 33 a S/ 33.00) muestran los dos
botones en el buscador. En el carrito, cada renglón tiene los botones
**Unidad** y **Caja ×N** para cambiar la presentación sin borrar la línea; la
cantidad se mantiene.

### Cambiar el precio de una línea

Haga clic en el **P.U.** del renglón, o seleccione el renglón y pulse **F11**.
Escriba el precio y pulse **Enter** (**Esc** lo deja como estaba). El importe y
el total se recalculan al momento. Un precio cambiado se ve resaltado y, al
pasar el mouse, muestra el precio de la ficha. Para volver al de la ficha,
escriba ese mismo precio.

### Atajos de teclado

Pulse **F1** en el Punto de venta para ver u ocultar esta lista en pantalla.

**Mientras arma la venta**

| Tecla | Qué hace |
|---|---|
| **F1** | Muestra u oculta la lista de atajos |
| **F2** | Lleva el cursor al buscador |
| **↑ ↓** | Se mueve por los resultados de la búsqueda |
| **Enter** | Agrega al carrito el producto marcado |
| **1 2 3** | Agrega el producto marcado en la presentación 1, 2 o 3 (unidad, blíster o caja, según el producto) |
| **F4** | Abre el cobro |
| **F8** | Abre o cierra los datos del cliente |
| **F11** | Cambia el precio unitario de la línea seleccionada |
| **Supr** | Quita del carrito la línea seleccionada |
| **Esc** | Cierra el panel abierto o limpia la búsqueda |

**En la pantalla de cobro**

| Tecla | Qué hace |
|---|---|
| **1** | Efectivo |
| **2** | Tarjeta |
| **3** | Yape |
| **4** | Plin |
| **5** | Transferencia |
| **Enter** | Confirma el cobro |
| **Esc** | Cancela y vuelve al buscador |

**Con el ticket de contingencia en pantalla (venta sin internet)**

| Tecla | Qué hace |
|---|---|
| **F2** | Imprime el ticket |
| **Enter** o **Esc** | Cierra el ticket |

Después de agregar un producto, el cursor vuelve solo al buscador: escriba,
Enter, escriba, Enter, sin tocar el mouse.

### Cobrar

1. Revise el carrito y las cantidades.
2. Pulse **Cobrar** (o **F4**).
3. Elija el **Comprobante**:
   - **Boleta** (código 03): es la opción por defecto.
   - **Factura** (código 01): solo con un RUC de 11 dígitos y la razón social
     del cliente.
   - **Nota de venta**: documento interno, para el cliente que no necesita
     boleta. Ver [Nota de venta](#nota-de-venta).
4. Elija el **Medio de pago**: **Efectivo**, **Tarjeta**, **Yape**, **Plin**
   o **Transferencia**. Las teclas 1 a 5 los eligen en ese orden.
5. En efectivo, escriba lo **Recibido** para ver el vuelto. Déjelo vacío si
   el cliente paga con el importe exacto.
6. Si el cliente paga con dos medios, use **El cliente divide el pago**.
7. Confirme con **Enter**. **Esc** cancela.

### Datos del cliente: DNI y RUC

Pulse **F8** (o el nombre del cliente, a la derecha). Escriba el **DNI** (8
dígitos) o el **RUC** (11 dígitos): al completar los dígitos el sistema consulta
solo a RENIEC o a SUNAT y llena el nombre o la razón social; con RUC también la
dirección, el distrito, la provincia y el departamento. El botón **RENIEC /
SUNAT** repite la consulta. Pulse **Guardar y asignar** para dejar el cliente
registrado y puesto en la venta en un solo paso; la próxima vez aparece al
escribir su nombre o su documento, sin consultar de nuevo.

Si la consulta no responde (sin internet, por ejemplo), el sistema lo dice y
usted escribe los datos a mano: la venta nunca se bloquea por esto.

Los clientes guardados se ven y se corrigen en **Clientes → Clientes de
mostrador**, donde también hay un botón **Nuevo cliente** con la misma consulta.

### Nota de venta

La **Nota de venta** está siempre disponible en el cobro, junto a Boleta y
Factura, con o sin internet.

- **Qué hace igual que una boleta:** descuenta el stock de los lotes (primero
  el que vence antes) y suma el importe a la caja abierta.
- **Qué no hace:** **no se envía a la SUNAT**. No tiene XML ni CDR, y no
  aparece en **Facturación** como pendiente. No es un comprobante de pago.
- **Número:** lleva su propio correlativo, **NV01-0000001**, **NV01-0000002**,
  y así. No gasta números de la serie de boletas B001.
- **Ticket:** sale en la POS-80C con el encabezado de la botica y el título
  **NOTA DE VENTA**, sin código QR, con la leyenda «Documento interno. No es
  comprobante de pago». Para reimprimirlo, pulse el botón de la impresora en el
  aviso de la última venta.
- **Cierre de caja:** el ticket de cierre lista el rango de notas del turno
  (por ejemplo, NV01-0000001 a NV01-0000004) aparte de las boletas.
- **Para el contador:** no entran en el Excel oficial. Aparecen en el
  **Excel interno (con Notas de Venta)**, que es solo para el control de la
  botica (ver el capítulo 7).

Si el cliente pide comprobante o la venta pasa de S/ 700 con su documento,
emita **Boleta** o **Factura**.

### Impresión del ticket

- **En la app de escritorio**, el ticket sale solo en la POS-80C.
- **En la web**, se abre la ventana de impresión del navegador.
- **Si la ticketera está apagada o sin papel**, la venta **no se pierde**: ya
  quedó guardada. Encienda la impresora y pulse **Imprimir ticket** en el
  aviso de la última venta. Para una venta anterior, entre a **Facturación →
  Comprobantes** y pulse **Descargar PDF**: el PDF se imprime en cualquier
  impresora.

### Venta sin internet

Si se cae el internet, el Punto de venta sigue vendiendo con el catálogo
guardado en la caja. Verá el aviso **Stock sin verificar**.

- Al cliente se le imprime un **ticket de contingencia** (NV-000127, por
  ejemplo) con el mensaje «La boleta se emitirá cuando vuelva la red».
- Cuando vuelve la conexión, la venta se sube sola y se emite la boleta.

Ese ticket de contingencia no es la [Nota de venta](#nota-de-venta) del
cobro: se convierte en boleta al volver la red. Si eligió **Nota de venta** sin
internet, al volver la red recibe su número NV01 y no va a la SUNAT.

### Si no hay stock suficiente

El sistema avisa **No hay stock para todo**. Puede **Cobrar lo disponible**:
la venta se registra solo por lo que el cliente se lleva.

---

## 5. Productos, inventario y escáner

### Crear o editar un producto

1. Menú **Productos → Nuevo producto**, o en **Catálogo** pulse el producto
   que quiere editar.
2. Complete nombre, presentación, laboratorio, categoría, precio y stock
   mínimo. La **concentración** es opcional: déjela vacía en jabones, pañales,
   cremas y demás productos que no la tienen.
3. **Principio activo:** al escribir, el sistema sugiere los que ya existen;
   elija uno para que no quede escrito de dos maneras. En **Indicaciones /
   dosis rápida** escriba lo que se le dice al cliente (por ejemplo «1 tableta
   cada 8 horas»): aparece en el Punto de venta al buscar el producto.
   **Utilidad %:** debajo del precio verá el **Costo unitario** (el del último
   lote, o el del lote inicial al crear) y la utilidad. Si cambia la utilidad,
   el precio se recalcula; si cambia el precio, la utilidad también.
   **Venta por unidad y caja:** marque la venta fraccionada y escriba cuántas
   unidades trae la caja. Deje **Unidades por blíster** en 1 si el producto no
   tiene blíster.
4. **Afectación IGV:** **Gravado (18 %)** es lo normal. Elija **Exonerado** o
   **Inafecto** solo si el contador lo confirmó, porque cambia el IGV de la
   boleta.
5. **Código de barras:** escríbalo, léalo con la pistola o pulse **Escanear
   código del producto**. Si el código es conocido, el sistema sugiere el
   nombre y la marca. Dos productos no pueden tener el mismo código.
6. **Solo al crear: Lote y vencimiento inicial.** Si escribe un **Stock**
   mayor que 0, llene debajo el **N° Lote**, la **Fecha de vencimiento** y el
   **Costo unitario** tal como vienen en la caja. Ese stock entra en ese lote y
   queda en el historial como «Stock inicial al crear el producto». Si deja
   vacío el número, el lote se llama **LOTE-INICIAL**. Con stock 0 no se crea
   ningún lote.
7. Pulse **Guardar**.

El stock **no** se cambia desde esta ficha cuando el producto tiene lotes: se
ajusta desde **Inventario** (ver abajo), para que quede registrado.

### Ajustar el stock

1. Menú **Inventario**. En la fila del producto, los botones **−** y **+**
   restan o suman una unidad (quedan con el motivo «Ajuste rápido desde
   Inventario»). El botón de los **controles deslizantes** abre **Ajustar
   stock** para indicar otra cantidad.
2. En **Ajustar stock**, escriba la cantidad: **positiva suma, negativa descuenta**.
3. Escriba el **Motivo** (por ejemplo, «conteo físico», «producto dañado»,
   «devolución»). Es obligatorio.
4. Pulse **Guardar movimiento**.

Lo que se descuenta sale primero del lote que vence antes; lo que se suma
entra al lote que vence más tarde. Cada ajuste queda en el historial del
producto con su motivo y quién lo hizo. Un producto sin lotes no se puede
ajustar aquí: registre el ingreso como compra, con su lote y vencimiento.

### Ver lotes y movimientos (Kardex)

1. En **Inventario → Existencias** o en **Control de stock**, pulse el botón
   del **ojo** (con el aviso **Ver lotes y movimientos (Kardex)**), ubicado
   junto a **−**, **+** y **Ajustar stock**.
2. Se abre la ventana **Lotes y Kardex del producto** con dos pestañas:
   - **Lotes actuales:** muestra el **N° Lote**, la **Fecha de vencimiento**,
     el **Stock disponible**, el **Costo unitario** y el **Estado** (`Vigente`,
     `Próximo a vencer` o `Vencido`), ordenados del lote que vence primero al
     que vence después. Si necesita ver lotes sin stock, marque **Incluir lotes
     agotados**.
   - **Historial de movimientos (Kardex):** muestra cada entrada, salida y
     ajuste con la fecha y hora de Lima (`-05:00`), tipo de movimiento, lote,
     cantidad (`+` o `−`), referencia o motivo (por ejemplo, `Factura F002-...`
     o `Boleta B001-...`) y el usuario que lo registró.

### Proveedores y compras

Menú **Abastecimiento**:

- **Proveedores:** crear, editar y buscar por nombre, RUC o contacto. Puede
  filtrar por **Estado** (Todos, Activos, Inactivos) y por **Condición de
  crédito** (Todos, Con crédito, Sin crédito), y limpiar los filtros cuando
  termine. El listado muestra 10 proveedores por página; abajo puede elegir
  **25** o **50** y pasar de página con **Anterior** y **Siguiente**. El RUC no
  se puede repetir.
- **Órdenes de compra:** el registro de las facturas de los proveedores (ver
  los pasos abajo).
- Un proveedor **con compras no se puede eliminar**: el sistema lo impide para
  conservar el historial. Desactívelo en su lugar.

#### Buscar una compra

El listado muestra 10 compras por página; abajo puede elegir **25** o **50** y
pasar de página con **Anterior** y **Siguiente**. Arriba puede filtrar por
**proveedor**, **estado** (Borrador, Recibida, Anulada) y **fechas**, y buscar
por **N° de orden**, **N° de factura** o **guía de remisión**.

El botón del **ojo** abre el detalle. Las compras traídas de SYSVGES no tienen
renglones: el detalle muestra los lotes que entraron con ellas.

#### Registrar una factura de compra

1. Pulse **Nueva compra**.
2. **Cabecera**, tal como dice la factura:
    - **Tipo de documento:** Factura, Liquidación, Boleta de compra o Guía de
      remisión.
    - **Proveedor**, **N° factura** (por ejemplo `F002-00018744`) y **Guía de
      remisión** (por ejemplo `T002-00020763`).
    - **Fecha de emisión**, **Ingreso de mercadería** (el día que llegó, si es
      otro) y **Vencimiento del pago**.
    - **Condición de pago:** Contra entrega, Contado o Crédito.
    - **Los costos vienen Con IGV o Sin IGV:** mire si los precios de la factura
      ya incluyen el IGV. Si elige **Sin IGV**, el sistema le suma el 18 %. Los
      productos exonerados o inafectos nunca llevan IGV.
3. **Productos:** en **Agregar producto** escriba el nombre, el código interno
   o lea el código de barras, y elija el producto. Por cada renglón llene:
    - **Cant.:** cuántas cajas (o unidades) dice la factura.
    - **Und/caja:** cuántas unidades trae cada caja. Por ejemplo, 1 caja × 28 =
      **28 unidades** que entran al inventario. Debajo se ve el total («= 28
      und»). Si compra por unidad, deje 1.
    - **N° lote** y **Vence**, como vienen impresos en la caja.
    - **Costo** de cada caja y **Dto %** si hay descuento. El sistema calcula el
      **Importe** del renglón y el costo de cada unidad.
    - **P. venta:** debajo se ve el precio actual. Cámbielo solo si el precio
      al público sube o baja con esta compra.
    - **Utilidad %:** la ganancia del P. venta sobre el costo de cada unidad.
      Si escribe otra utilidad, el P. venta se recalcula.

   Si el producto aún no existe, pulse **Nuevo producto**: se abre la ficha
   encima de la compra, y al guardarla el producto entra como renglón sin
   perder lo que ya escribió.
4. Abajo, junto al total, complete lo que traiga la factura:
    - **Descuento** global, en **%** o en **S/**.
    - **Percepción %:** el sistema muestra el monto.
    - **Flete S/.**

   El descuento y el flete también se reparten en el costo de cada unidad que
   entra al inventario. Revise que el **Total** coincida con el de la factura.
5. Elija cómo guardar:
    - **Guardar borrador:** no toca el inventario. Sirve para completarla
      después; se puede editar.
    - **Guardar y recibir:** los productos **entran al inventario** en su lote
      con su vencimiento, queda el movimiento con el número de factura y se
      actualiza el precio de venta si lo cambió.

Un borrador se recibe después con el botón **Marcar como recibida** (la caja
con el visto). Si el lote ya existe, las unidades se suman a ese lote.

Una compra **recibida** ya no se puede editar ni eliminar, porque sus productos
ya están en el inventario. Si fue un error, corrija el stock con **Ajustar
stock**. Un borrador equivocado se **anula** o se **elimina**.

### Fotos de productos

1. En la ficha del producto, arrastre una imagen al recuadro de la foto o
   pulse **Capturar foto del producto** para usar la cámara (el celular sirve
   muy bien para esto).
2. El sistema la convierte sola a **WebP de 600 × 600** sobre fondo blanco.
3. Si la foto tiene un fondo que estorba, pulse **Quitar fondo**. Si no le
   gusta el resultado, pulse **Restaurar fondo**.

Las fotos se ven igual tanto en la **app de escritorio** como en la **web**
(catálogo, punto de venta, carrito e inventario). Si un producto no tiene foto
o la imagen no logra cargar, el sistema muestra un ícono limpio en su lugar,
sin recuadros rotos.

### Stock mínimo y vencimientos

- Menú **Inventario → Alertas de vencimiento** (o **Alertas**): productos por
  debajo de su stock mínimo y lotes por vencer.
- Los lotes se agrupan en **vencidos**, **vencen en 30 días o menos**,
  **en 60 o menos** y **en 90 o menos**. Para un plazo más corto, pregúntele al
  Asistente, por ejemplo: «¿Qué lotes vencen en 15 días?».
- En **Alertas de vencimiento** puede usar el **buscador** para encontrar lotes
  por nombre del producto, código o número de lote. El listado muestra 10 lotes
  por página; abajo puede cambiar a **25** o **50** y moverse con **Anterior**
  y **Siguiente**.
- **Reportes → Inventario** muestra el mismo detalle con filtros y una
  descarga en CSV.
- **Inventario → Conteo por ciclos** sirve para contar físicamente una parte
  del almacén y ajustar diferencias.

Revise las alertas una vez al día, de preferencia al abrir.

---

## 6. Notificaciones y Asistente

### La campanita

La campanita de arriba muestra un número cuando hay avisos sin leer:

- pedidos web nuevos y recetas por revisar,
- comprobantes que la SUNAT rechazó o que siguen pendientes,
- productos con stock bajo o lotes por vencer,
- avisos de caja.

Pulse la campanita y luego cada aviso para ir a la pantalla que corresponde.
**Marcar todas como leídas** las limpia.

### El Asistente de Botica

Es el botón de ayuda que aparece en el panel. Responde preguntas en lenguaje
normal. Por ejemplo:

- «¿Tienen paracetamol 500 mg disponible?»
- «¿Qué productos están agotados o bajo stock mínimo?»
- «¿Qué lotes vencen en los próximos 30 días?» (también en 15 o 60 días)
- «¿Cómo están los envíos a SUNAT?»
- «¿Cómo hago el cierre de caja?» o «¿Cómo edito el monto inicial?»
- «¿Paracetamol requiere receta médica?»
- «¿Hay interacción entre ibuprofeno y omeprazol?»

Sus respuestas son una ayuda. En dudas de salud manda el criterio del químico
farmacéutico.

---

## 7. Facturación SUNAT y reportes para el contador

### Revisar el estado de los comprobantes

Menú **Facturación → Comprobantes** (o **Envíos SUNAT**). Arriba puede buscar
comprobantes y filtrar por **tipo**, **estado** y rango de fechas (**Desde** /
**Hasta**), además de limpiar los filtros en un clic. El listado muestra 10
comprobantes por página; abajo puede elegir **25** o **50** y pasar de página
con **Anterior** y **Siguiente**. Cada comprobante tiene un estado:

| Estado | Qué significa | Qué hacer |
|---|---|---|
| **Aceptada** | La SUNAT lo recibió y lo aprobó | Nada |
| **Pendiente** | Todavía no se envió o se cortó el internet | Pulsar **Enviar a SUNAT** |
| **Rechazada** | La SUNAT encontró un error | Revisar el mensaje y avisar al encargado |

Si hubo un corte de internet:

1. Filtre por **Pendientes**.
2. Pulse **Enviar a SUNAT** en cada comprobante. Volver a enviarlo es seguro:
   el sistema no lo duplica.
3. Pulse **Actualizar documentos** y confirme que pasaron a **Aceptada**.

En cada comprobante puede descargar su **PDF** y su **XML**, y ver su
**código QR**. Las constancias de la SUNAT (**CDR**) se descargan todas juntas
en el paquete contable del mes (siguiente apartado).

### Registro de ventas y paquete para el contador

Está en **Reportes** y también al final de **Facturación → Comprobantes**,
en el bloque **Registro de ventas para el contador**.

1. En **Periodo**, elija **Mes** (por defecto aparece el **mes actual** en hora
   de Lima) o **Rango de fechas**.
2. Pulse **Revisar** para ver los totales y los avisos antes de descargar.
3. Descargue lo que necesite:
   - **Excel (.xlsx):** el registro de ventas **oficial**, el que va al
     contador. Se llama `Registro_Ventas_AAAA-MM.xlsx`, por ejemplo
     `Registro_Ventas_2026-11.xlsx`.
   - **Excel interno (con Notas de Venta):** el mismo registro más las ventas
     de mostrador sin comprobante electrónico. Es para el control de la
     botica, **no se manda al contador**. Se llama
     `Registro_Ventas_Interno_AAAA-MM.xlsx`.
   - **CSV:** el registro oficial, para otros programas
     (`Registro_Ventas_AAAA-MM.csv`).
   - **Descargar paquete contable (ZIP):** el Excel, el CSV, todos los XML
     firmados y las constancias CDR del periodo, más un archivo **LEEME.txt**
     que dice si falta algún archivo y por qué
     (`Paquete_Contable_AAAA-MM.zip`).

La casilla **Incluir notas de venta** viene **desmarcada**: así el Excel, el
CSV y el paquete salen como los necesita el contador. Para el control propio
use el botón **Excel interno**. Si elige un rango que no es un mes completo,
el nombre lleva las dos fechas, por ejemplo
`Registro_Ventas_2026-11-01_al_2026-11-15.xlsx`.

#### Dónde quedan los archivos

- **En la web:** en la carpeta **Descargas** del navegador.
- **En la app de escritorio (PC de caja):** se guardan ordenados por año y
  mes en **Documentos\Botica San Juan\Contabilidad\2026\11-Noviembre**.
  Al terminar aparece un aviso con la ruta y el botón **Abrir carpeta**, que
  abre el Explorador de Windows con el archivo ya seleccionado. El botón
  **Abrir carpeta contable** de la barra abre la carpeta del mes elegido en
  cualquier momento.

Debajo de los botones se ve **la fecha y hora de la última exportación** del
mes elegido, para saber si ese mes ya se generó. En la web solo cuenta lo
descargado desde ese mismo equipo y navegador.

#### Mandar el registro al contador por WhatsApp (el 1ro de cada mes)

1. Elija el mes anterior (por ejemplo, el 1 de diciembre elija noviembre).
2. Pulse **Excel (.xlsx)**. En la app de escritorio pulse **Abrir carpeta** en
   el aviso para tener el archivo a la mano.
3. Pulse **Copiar resumen para WhatsApp**. Se copia un texto como este:

   ```
   *Registro de ventas · Noviembre 2026*
   Botica San Juan

   Comprobantes emitidos: 120
   Base gravada: S/ 8,500.00
   Exonerado: S/ 320.00
   IGV: S/ 1,530.00
   *Total: S/ 10,350.00*
   ```

4. En el chat del contador, adjunte el Excel y pegue el resumen
   (**Ctrl + V**). El resumen siempre es el del registro oficial, aunque
   tenga marcada la casilla de notas de venta.

#### Generación automática el 1ro de cada mes (app de escritorio)

En **Configuración → Contabilidad** hay dos opciones, que se guardan en ese
equipo al cambiarlas:

- **Generar automáticamente el Excel de ventas del mes anterior el 1ro de
  cada mes** (activado por defecto en la app de escritorio). Al iniciar
  sesión un administrador en un mes nuevo, si el archivo
  `Registro_Ventas_AAAA-MM.xlsx` del mes anterior aún no está en la carpeta,
  se descarga y se guarda solo. Aparece un aviso con **Abrir carpeta** y
  **Copiar resumen**: solo falta adjuntarlo en WhatsApp.
- **Carpeta base:** vacía usa **Documentos\Botica San Juan\Contabilidad**.
  Para tener copia en la nube, escriba una ruta completa de OneDrive, por
  ejemplo `C:\Users\Botica\OneDrive\Contabilidad`. El botón **Abrir** la
  muestra en el Explorador.

El registro trae, por cada comprobante: fecha, tipo (01 factura, 03 boleta,
07 nota de crédito, 08 nota de débito), serie, número, tipo y número de
documento del cliente (DNI o RUC), razón social, base gravada, exonerado,
inafecto, IGV, total y estado SUNAT.

Antes de mandar el paquete al contador, lea los avisos de **Revisar**: dicen
si hay comprobantes pendientes o rechazados, facturas sin RUC o boletas de
S/ 700 o más sin documento del cliente.

---

## 8. Problemas frecuentes

### La ticketera no imprime

1. Revise que la POS-80C esté encendida, con papel y con la tapa bien cerrada.
2. Revise el cable USB.
3. En **Configuración → Impresora térmica y ticket**, confirme que la **Cola de
   impresora térmica** diga **F_ELECT METRITO** y el **Ancho del papel** sea
   **80 mm**.
4. Pulse **Imprimir ticket** en la última venta, o use **Descargar PDF** en
   **Facturación → Comprobantes**.

La venta ya está guardada aunque el ticket no haya salido: no la cobre de
nuevo.

### Me equivoqué en el monto de apertura

Use **Control de caja → Corregir monto inicial** y escriba el motivo. Si la caja
no tiene ninguna venta, también puede **Anular apertura** y abrirla otra vez.

### ¿Estoy conectado?

Mire el indicador de arriba:

- **En línea · sincronizado:** todo está al día.
- **En línea:** hay conexión y se están subiendo ventas guardadas.
- **Sin conexión:** puede seguir vendiendo; las ventas se suben solas al
  volver internet.

Si sigue **Sin conexión** por varios minutos, revise el internet del local. Si
la PC de caja no responde, siga vendiendo desde la web en otro equipo
(sección 1).

### Un comprobante quedó pendiente

Vaya a **Facturación**, filtre **Pendientes** y pulse **Enviar a SUNAT**. Si
vuelve a fallar, anote el número y avise al encargado.

### Olvidé mi contraseña

En la pantalla de inicio de sesión pulse **¿Olvidaste tu contraseña?** y siga
el enlace que llega a su correo. Desde **Mi perfil** puede cambiarla cuando
quiera.
