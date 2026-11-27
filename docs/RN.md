# Reglas de negocio (RN)

Catálogo único y numerado. Sustituye a las RM-01 a RM-12 del Borrador 0.4 y a las RN del Borrador 0.2 que no se contradicen aquí.

Convenciones:

- **Origen**: dónde nació la regla (`RM` = Borrador 0.4 sección 7, `B-n` = Anexo B, `Nuevo` = derivada o añadida en esta entrega).
- **Estado**: `Congelada` (decidida), `Propuesta` (la redacto yo y necesita tu aceptación; ver `init.md` sección 7).
- **Error**: código HTTP y `codigo` de la respuesta de error.

---

## Autenticación y usuarios

### RN-01 · Mensaje único de credenciales inválidas
Usuario inexistente, contraseña incorrecta y usuario inactivo devuelven la misma respuesta. No se revela cuál de los tres ocurrió.
Origen: Nuevo · Estado: Congelada · Error: 401 `CREDENCIALES_INVALIDAS`

### RN-02 · Token JWT
HS256, secreto en variable de entorno (mínimo 32 caracteres aleatorios), claims `sub` (id), `rol`, `iat`, `exp`. Vigencia de 8 horas. Se envía como `Authorization: Bearer <token>`.
Origen: Nuevo · Estado: Propuesta (la vigencia es un valor por defecto) · Error: 401 `TOKEN_INVALIDO` / `TOKEN_VENCIDO`

### RN-03 · El rol y el estado se leen de la base, no del token
En cada petición protegida se consulta el usuario por `sub`. Si está inactivo o no existe, 401. El rol que cuenta es el de la base. Así desactivar a alguien surte efecto de inmediato y no cuando venza su token.
Origen: Nuevo · Estado: Propuesta · Error: 401 `USUARIO_INACTIVO`

### RN-04 · Permisos por rol
Se aplica la matriz del Borrador 0.4, sección 5. Sin token válido: 401. Con token pero sin permiso: 403. La verificación ocurre antes de cualquier lectura o escritura.
Origen: B-15, E-6 · Estado: Congelada · Error: 403 `SIN_PERMISO`

### RN-05 · Alta y edición de usuarios
`nombre_usuario` único (3 a 50 caracteres, sin espacios), no editable una vez creado. Contraseña de al menos 8 caracteres, guardada con `password_hash()`. Los usuarios no se borran, se desactivan (`activo = 0`). La respuesta nunca incluye `password_hash`.
Origen: B-14 y Nuevo · Estado: Congelada (el mínimo de 8 y la no edición del nombre son propuestas) · Error: 409 `USUARIO_DUPLICADO`, 422 `VALIDACION`

### RN-06 · Siempre queda un administrador activo
No se puede desactivar ni cambiar de rol al último administrador activo.
Origen: Nuevo · Estado: Propuesta · Error: 409 `ULTIMO_ADMINISTRADOR`

---

## Caja

### RN-07 · Toda venta requiere caja abierta
Crear una venta, pagarla o reclamar un encargo sin caja abierta falla.
Origen: RM-01 · Estado: Congelada · Error: 409 `CAJA_CERRADA`

### RN-08 · Una sola caja abierta a la vez
Abrir caja con otra abierta falla. Puede haber varias cajas el mismo día, una tras otra. La validación se hace dentro de una transacción con bloqueo y, como respaldo, la base lo impide con un índice UNIQUE sobre `cajas.abierta_unica` (columna generada que vale 1 solo con la caja abierta). Si ese índice dispara el error 1062, la API responde 409 `CAJA_YA_ABIERTA`.
Origen: B-9 · Estado: Congelada · Error: 409 `CAJA_YA_ABIERTA`

### RN-09 · Base inicial
La base por defecto es COP 200.000. Se puede digitar otra al abrir (cero o mayor).
Origen: B-9, C-1 · Estado: Congelada · Error: 422 `VALIDACION`

### RN-10 · Reinicio de preparados (corrige RM-07 y B-1)
Los productos con `es_preparado = 1` se reinician a cero **solo si la caja que se abre es la primera del día** (fecha local, zona -05:00) **o si la petición trae `reiniciar_preparados = true`**. Si la petición trae `reiniciar_preparados = false`, no se reinicia aunque sea la primera. Por cada producto reiniciado con stock mayor que cero se guarda un movimiento `reinicio` con cantidad `-stock`. La respuesta de apertura lista los productos reiniciados y las cantidades descartadas.
Motivo: B-9 permite varias cajas al día; sin esta regla, un cambio de turno a mediodía deja el pan y los fritos en cero con producto físico en la vitrina.
Consecuencia aceptada (B-1): una tanda registrada antes de abrir caja se pierde en el reinicio.
Origen: RM-07, B-1, B-9 · Estado: Congelada · Error: 422 `VALIDACION` si el parámetro no es booleano

### RN-11 · Cierre y arqueo
La caja no cierra con ventas pendientes. `efectivo_esperado` = `base_inicial` + suma de `pagos.monto` en efectivo de las ventas **pagadas** de esa caja (se usa `monto`, no `recibido`: el vuelto no es ingreso). `diferencia` = `efectivo_contado` − `efectivo_esperado`. Las ventas anuladas no cuentan. Cerrar una caja ya cerrada falla.
Consecuencias aceptadas: el abono de un encargo y su devolución no pasan por caja (RN-28); el pago a proveedores con efectivo de caja se verá como faltante (B-11).
Origen: RM-08, B-2, B-11 · Estado: Congelada · Error: 409 `VENTAS_PENDIENTES`, 409 `CAJA_CERRADA`, 422 `VALIDACION`

---

## Ventas y pagos

### RN-12 · Mesa, modalidad y nacimiento de la venta
La mesa 0 acepta solo productos de modalidad `llevar` o `ambas`. Las mesas 1 a 5 aceptan `mesa` o `ambas`. Otra mesa es inválida. La venta de la mesa 0 se crea ya pagada, con sus pagos en la misma petición. La venta de una mesa 1 a 5 se crea pendiente y **no admite pagos en la petición de creación** (se cobran después con `POST /ventas/{id}/pagos`). Una mesa puede tener varias ventas pendientes (B-13).
Origen: RM-02, B-13 · Estado: Congelada (el rechazo de pagos en la creación de mesa es una precisión mía) · Error: 422 `MESA_INVALIDA`, 422 `MODALIDAD_INCOMPATIBLE`, 422 `PAGOS_NO_PERMITIDOS`

### RN-13 · Stock y estado al vender
Al crear la venta, cada producto con `tipo_control = stock` se descuenta y la venta se rechaza completa si alguno no alcanza. Un producto con `tipo_control = estado` se rechaza si `disponible = 0`. Un producto inactivo no se vende. Cada descuento deja un movimiento `venta` con cantidad negativa.
Origen: RM-03 · Estado: Congelada · Error: 409 `STOCK_INSUFICIENTE`, 409 `PRODUCTO_AGOTADO`, 422 `PRODUCTO_INACTIVO`

### RN-14 · El precio se copia a la línea
`detalle_venta.precio_unitario` toma el precio vigente al crear la venta; un cambio posterior no altera ventas existentes. `subtotal` = `cantidad × precio_unitario`; `total` = suma de subtotales. El cliente nunca envía precios ni totales.
Origen: RM-04 · Estado: Congelada

### RN-15 · Cantidades
Mayor que cero. Para unidad `und` debe ser entera; solo `kg` y `lb` admiten decimales (hasta 3). Debe haber al menos una línea y el mismo producto no se repite en la misma venta.
Origen: B-7, B-8 y Nuevo · Estado: Propuesta · Error: 422 `CANTIDAD_INVALIDA`

### RN-16 · Pagos
La suma de `monto` de los pagos debe igualar exactamente el `total`; el pago parcial se rechaza; el pago mixto se permite. Cada pago lleva método (`efectivo`, `bre_b`, `nequi`, `daviplata`), `monto` mayor que cero, usuario que lo registra y `referencia` opcional. Solo el efectivo usa `recibido` (debe ser mayor o igual que `monto`) y `vuelto` = `recibido − monto`. En los demás métodos `recibido` es nulo y `vuelto` es 0. Una referencia no es obligatoria ni se valida contra la plataforma.
Origen: RM-05, G-2, B-12 · Estado: Congelada · Error: 422 `PAGO_INCOMPLETO`, 422 `PAGO_INVALIDO`

### RN-17 · Una venta se paga una sola vez
Solo una venta `pendiente` recibe pagos. Al quedar cubierta pasa a `pagada` y se fija `pagado_en`. Pagar una venta pagada o anulada falla.
Origen: Nuevo · Estado: Congelada · Error: 409 `VENTA_NO_PENDIENTE`

### RN-18 · Anulación
Solo el administrador, con motivo obligatorio (hasta 200 caracteres), incluso con la caja ya cerrada. La venta se conserva con estado `anulada`, `anulada_por`, `anulada_en` y `motivo_anulacion`. Se excluye de reportes y del arqueo. Una venta anulada no se anula otra vez. Los pagos se conservan como registro. Anular una venta pendiente es válido.
Consecuencia aceptada (B-10): anular después del cierre no modifica el arqueo ya cerrado; la diferencia se concilia a mano.
Origen: RM-06, B-10 · Estado: Congelada · Error: 403 `SIN_PERMISO`, 409 `VENTA_YA_ANULADA`, 422 `MOTIVO_OBLIGATORIO`

### RN-19 · Anulación y stock (corrige un hueco de RM-06)
Anular devuelve el stock de los productos con `tipo_control = stock` mediante movimientos `anulacion` positivos. **Excepción propuesta:** si el producto es preparado (`es_preparado = 1`) y la venta es de un día anterior al actual, no se devuelve su stock, porque ya fue reiniciado y devolverlo crearía pan o fritos que no existen. Los productos no preparados siempre se devuelven. Una venta de encargo (RN-29) nunca devuelve stock porque nunca lo descontó.
Origen: RM-06, B-1 · Estado: Propuesta

---

## Catálogo y stock

### RN-20 · Productos
`nombre` único, `precio` mayor o igual que cero, unidad (`und`, `kg`, `lb`), modalidad (`mesa`, `llevar`, `ambas`), tipo de control (`stock`, `estado`). No se borran: se desactivan. Un producto inactivo no aparece en ventas ni en encargos nuevos pero se conserva en el historial. `es_preparado` y `umbral_alerta` solo aplican a `tipo_control = stock`. Un producto con control por stock debe tener unidad `und` (el inventario es de unidades enteras; lo que se vende por `kg` o `lb` se controla por estado, B-7). Pan y fritos usan `stock`; pasteles y bebidas, `estado`.
Origen: B-3, B-7, B-8, S-2 · Estado: Congelada · Error: 409 `PRODUCTO_DUPLICADO`, 422 `VALIDACION`

### RN-21 · Variantes y producto base
`producto_base_id` nulo significa que el producto es su propia base. Las variantes (café para llevar, pastel por libra) apuntan a su producto base. El producto base debe existir, no puede ser el mismo producto y no puede tener a su vez un producto base (un solo nivel). Los reportes agrupan por `COALESCE(producto_base_id, id)`. La docena no se modela: se vende cantidad 12. La modalidad impide vender una variante en el lugar equivocado.
Origen: ronda 2 (decisión del usuario), B-8 corregida · Estado: Congelada · Error: 422 `PRODUCTO_BASE_INVALIDO`

### RN-22 · Dos formas de control
`stock` y `es_preparado` no se editan con `PUT /productos`; el stock solo cambia por ingresos, ajustes, ventas, anulaciones y reinicios. Los ingresos y ajustes solo aplican a productos con `tipo_control = stock`. Un producto con `tipo_control = estado` solo cambia su campo `disponible`; no tiene alerta de stock bajo.
Origen: B-7 y Nuevo · Estado: Propuesta · Error: 422 `PRODUCTO_SIN_STOCK`

### RN-23 · Ingreso de stock
Un ingreso (`proveedor` o `tanda`) suma la cantidad (entero mayor que cero) al stock y deja un movimiento `ingreso`. `costo_unitario`, `proveedor` y `fecha_vencimiento` son opcionales e informativos: no bloquean ventas, no descuentan lotes y no alimentan reportes. El pago al proveedor no sale de caja.
Origen: RM-11, B-4, B-11 · Estado: Congelada · Error: 422 `VALIDACION`

### RN-24 · Ajuste manual
Suma o resta con signo; el stock resultante no puede ser negativo. Deja un movimiento `ajuste` con el usuario y una nota. Es el único remedio para el stock de unidades vencidas ya descartadas (B-4).
Origen: B-4, B-15 · Estado: Congelada (nota obligatoria propuesta) · Error: 409 `STOCK_NEGATIVO`, 422 `VALIDACION`

### RN-25 · El stock es el acumulado de sus movimientos
Todo cambio de `productos.stock` ocurre en la misma transacción que su fila de `movimientos_stock`, con el usuario y, cuando aplica, la venta o el ingreso de origen. La merma no se registra: el movimiento `reinicio` es el único rastro del sobrante.
Origen: Borrador 0.4 sección 6 · Estado: Congelada

### RN-26 · Alerta de stock bajo
Aparece un producto activo con `tipo_control = stock`, `umbral_alerta` no nulo y `stock` menor o igual que el umbral. Sin umbral no hay alerta (fritos y pasteles).
Origen: RM-10, S-2 · Estado: Congelada

---

## Encargos

### RN-27 · Estados y transiciones
Estados: `en_espera`, `listo`, `reclamado`, `cancelado`. Transiciones permitidas:

| De | A | Quién |
|---|---|---|
| en_espera | listo | administrador, panadero |
| en_espera, listo | reclamado | administrador, empleado |
| en_espera, listo | cancelado | administrador, empleado |

`reclamado` y `cancelado` son finales, con una sola excepción: anular la venta de un encargo lo devuelve a `listo` (RN-37). Un encargo puede reclamarse sin pasar por `listo`. El panadero no reclama ni cancela.
Origen: RM-09, B-5 · Estado: Congelada · Error: 409 `TRANSICION_INVALIDA`

### RN-28 · Abono
Se digita en cada encargo: mayor o igual que cero y no mayor que `precio_total`. Es informativo: no se registra como pago y no pasa por caja. Su devolución (por cancelación o por no reclamo) se hace fuera del sistema y por eso puede generar diferencia en el arqueo.
Origen: B-2, B-6 · Estado: Congelada · Error: 422 `ABONO_INVALIDO`

### RN-29 · Reclamar un encargo
Exige caja abierta (RN-07) y pagos que cubran el saldo (`precio_total − abono`). En una sola transacción: se crea una venta con mesa 0, `encargo_id`, estado `pagada`, una línea con el producto del encargo, cantidad 1 y el saldo como precio, con sus pagos (RN-16); y el encargo pasa a `reclamado`. **No hay movimiento de stock.** Un encargo no puede tener dos ventas vigentes (no anuladas): lo garantiza el UNIQUE sobre `ventas.encargo_vigente_id`. Una venta con `encargo_id` nulo es de mostrador; no existe columna `origen`.
Origen: RM-09, B-2 (opción A) · Estado: Congelada · Error: 409 `CAJA_CERRADA`, 409 `TRANSICION_INVALIDA`, 422 `PAGO_INCOMPLETO`

### RN-30 · Encargo con saldo cero
Si `precio_total − abono = 0`, reclamar no exige pagos: la venta nace pagada, con total 0 y sin filas en `pagos` (la tabla exige monto mayor que cero). Sigue exigiendo caja abierta.
Origen: Nuevo · Estado: Propuesta

### RN-31 · Cancelar un encargo
Desde `en_espera` o `listo`, por administrador o empleado. No toca caja ni stock.
Origen: RM-09 · Estado: Congelada

### RN-37 · Anular la venta de un encargo lo libera
Al anular una venta con `encargo_id`, en la misma transacción el encargo vuelve de `reclamado` a `listo`, de modo que pueda reclamarse otra vez y cobrarse el saldo. Sin esta regla el encargo quedaría `reclamado` para siempre sin una venta vigente que lo respalde, y su valor desaparecería de los reportes sin remedio. La base ya permite la segunda venta (UNIQUE condicionado a que la anterior no esté anulada).
Origen: Nuevo · Estado: Propuesta · Error: ninguno (efecto automático)

---

## Reportes

### RN-32 · Base de los reportes
Solo ventas `pagadas`; las anuladas y pendientes no cuentan. Visibles solo para el administrador. Las ventas de encargo aportan el **saldo**, no el precio total, y cuentan una unidad del producto.
Origen: RM-12, B-2 · Estado: Congelada

### RN-33 · Ventas por período
`GET /reportes/ventas?periodo=semana|mes&fecha=AAAA-MM-DD`. La fecha es opcional (por defecto hoy, hora local) y selecciona el período que la contiene. Semana de lunes a domingo; mes calendario. La respuesta trae el total del período, el desglose por día y el desglose por método de pago.
Origen: Nuevo (el Borrador 0.4 no define qué es «por semana») · Estado: Propuesta

### RN-34 · Producto más vendido
`GET /reportes/producto-mas-vendido?periodo=semana|mes&fecha=...&limite=5`. Agrupa por producto base (RN-21), ordena por unidades vendidas y devuelve también el valor vendido. Las unidades `kg` y `lb` no se suman con `und`: la respuesta incluye la unidad y el ranking se hace dentro de cada unidad. Los encargos distorsionan el ranking (siempre cuentan 1); se acepta como limitación.
Origen: Nuevo · Estado: Propuesta

---

## Transversales

### RN-35 · Fechas y zona horaria
Todas las fechas son `DATETIME` en hora de Colombia. Cada conexión ejecuta `SET time_zone = '-05:00'`. «Primer apertura del día» (RN-10) y los períodos de reportes (RN-33) usan esa hora local.
Origen: Borrador 0.4, esquema SQL · Estado: Congelada

### RN-36 · Concurrencia
El descuento de stock es una sola sentencia condicionada: `UPDATE productos SET stock = stock - :n WHERE id = :id AND stock >= :n`, y si no afecta ninguna fila se rechaza con 409. La apertura de caja y el reclamo de un encargo toman un bloqueo (`SELECT ... FOR UPDATE`) sobre la fila que protegen. No se confía en los CHECK de la base como única defensa.
Origen: Nuevo · Estado: Congelada
