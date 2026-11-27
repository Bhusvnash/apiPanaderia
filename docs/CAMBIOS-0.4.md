# Cambios sobre el Borrador 0.4

Fe de erratas para que el README y el esquema no contradigan lo decidido. Cada fila indica dónde corregir y con qué texto. Si prefieres un Borrador 0.5 completo, se genera a partir de esta lista.

## 1. Correcciones al documento

| # | Dónde | Dice | Debe decir |
|---|---|---|---|
| 1 | B-8, decisión | «Cada variante ... es un producto independiente, sin enlace con las demás» | «Cada variante es un producto propio con su precio y modalidad, enlazado a su producto base mediante `producto_base_id` (nulo si es su propia base). La docena no se modela: se vende cantidad 12.» |
| 2 | B-8, consecuencia | «Los reportes tratan cada variante como un producto aparte» | «Los reportes agrupan las variantes bajo su producto base: café en mesa y café para llevar figuran juntos en el producto más vendido.» |
| 3 | Sección 3, P-1 | «Las variantes son productos independientes (B-8)» | «Las variantes son productos enlazados a un producto base (B-8). No hay lista cerrada: el administrador las carga en el catálogo.» |
| 4 | Sección 6, tabla `productos`, campos | sin `producto_base_id` | agregar `producto_base_id` (opcional) |
| 5 | Sección 6, tabla `productos`, notas | «Los duplicados mesa y llevar y las variantes son filas independientes» | «Los duplicados mesa y llevar y las variantes son filas distintas enlazadas al producto base por `producto_base_id`.» |
| 6 | RM-12 | «agrupan por producto» | «agrupan por producto base» |
| 7 | B-1, decisión | «se reinician a cero al abrir caja» | «se reinician a cero al abrir la primera caja del día, o cuando `POST /cajas/abrir` trae `reiniciar_preparados = true`» (RN-10) |
| 8 | RM-07 | «y se reinicia a cero el stock de los productos preparados» | «y, según RN-10, se reinicia el stock de los productos preparados» |
| 9 | B-9, consecuencia | «La API no impide abrir y cerrar caja varias veces el mismo día» | agregar: «El reinicio de preparados solo ocurre en la primera apertura del día, salvo que se pida explícitamente.» |
| 10 | Sección 8, Caja | `POST /cajas/abrir` | `POST /cajas/abrir` (cuerpo opcional: `base_inicial`, `reiniciar_preparados`) |
| 11 | B-10, consecuencia | — | agregar: «Anular una venta de un día anterior no devuelve el stock de los productos preparados (RN-19).» |
| 12 | Sección 6, tabla `ventas`, notas | «encargo_id vacío indica venta de mostrador» | sin cambio: confirma que no existe columna `origen`. Ver SQL, punto 2 |
| 13 | Sección 3, D-1 (fila de la tabla y párrafo) | Render para la API y TiDB para la base de datos; consecuencias (a) a (e) | «La API y la base de datos se alojan en alwaysData (plan Free). Supuesto: el plan gratuito cumple los requisitos de la entrega; el hito 0 lo verifica. Consecuencias aceptadas: (a) no hay Docker; PHP, extensiones y la cabecera `Authorization` se verifican en el hito 0. (b) Las restricciones CHECK dependen de la versión de MySQL; la API valida por sí misma precios, stock, mesa de 0 a 5 y cantidades. (c) El plan Free es solo para uso no lucrativo, ofrece 256 MB de RAM, 1/4 de CPU y 3 días de copias; se mantiene un `mysqldump` propio y el repositorio completo. (d) PDO no usa conexiones persistentes.» |
| 14 | Sección 9, hito 0 | Dockerfile, TLS a TiDB, Render | «Verificar en alwaysData: versión de PHP, `pdo_mysql`, `bcmath`, `Authorization` llegando a PHP, conexión a la base con credenciales en `.env`, esquema ejecutado. Desplegar un esqueleto con login, un endpoint protegido y Swagger. Si algo falla desde la URL pública, no se avanza.» |
| 15 | Sección 10, acciones | «Avisar en el README que, por el plan gratuito de Render, la primera petición ... tarda cerca de un minuto» | «Documentar en el README que el plan gratuito es de uso no lucrativo, con recursos limitados y copias de solo 3 días, y que existe una copia propia de la base.» |
| 16 | Sección 10, supuestos | lista de 9 | agregar: «10. El reinicio de preparados solo ocurre en la primera apertura del día salvo petición explícita. 11. Anular una venta de un día anterior no devuelve stock de preparados. 12. Un encargo con saldo cero se reclama sin pagos.» (los dos últimos si se aceptan RN-19 y RN-30) |
| 17 | Resumen de estado y balance | conteos de B-8 y D-1 | recalcular: B-8 pasa de «congelada con supuesto» a «congelada» (la decisión del enlace al producto base es tuya), y D-1 cambia de hosting |
| 18 | B-14 | sin cambio | sigue siendo un supuesto sin confirmar con el instructor. No lo des por resuelto en el README |

## 2. Cambios al script `esquema_panaderia.sql`

Ya aplicados en `database/esquema_panaderia.sql` y probados en MariaDB 10.11 (40 comprobaciones de rechazo y aceptación). Se listan para el README y para actualizar la sección 6 del Borrador.

1. **Encabezado:** motor MySQL 5.7.8+/8.0 o MariaDB 10.2.3+; se eliminan las notas de TiDB.
2. **Columna `ventas.origen` eliminada.** Basta `encargo_id IS NOT NULL`.
3. **`pedidos_encargo.creado_en`** (fecha de registro, automática). Corrige la sección 6, que decía que solo ventas, ingresos y movimientos guardan fecha de creación.
4. **Unicidad condicionada con columnas generadas virtuales:**
   - `cajas.abierta_unica` + `UNIQUE`: dos cajas abiertas a la vez fallan con 1062 (RN-08).
   - `ventas.encargo_vigente_id` + `UNIQUE` (reemplaza `uq_ventas_encargo`): un encargo no puede tener dos ventas no anuladas, pero sí volver a cobrarse tras anular la anterior (RN-37). Se añadió `idx_ventas_encargo` para la clave foránea.
5. **Booleanos:** `activo`, `disponible` y `es_preparado` solo admiten 0 o 1.
6. **No negativos:** costo unitario, subtotal, efectivo esperado y contado; además, `recibido ≥ monto` y `vuelto = recibido − monto` en pagos (en métodos distintos de efectivo, `recibido` es nulo y `vuelto` 0).
7. **Coherencia de cajas:** abierta ⇒ sin datos de cierre; cerrada ⇒ usuario, fecha (no anterior a la apertura), esperado, contado y diferencia, con `diferencia = contado − esperado`.
8. **Coherencia de ventas:** anulada ⇒ usuario, fecha y motivo no vacío; cualquier otro estado ⇒ esos tres nulos. Además, pagada ⇒ `pagado_en` lleno y pendiente ⇒ `pagado_en` nulo (anulada admite ambos).
9. **Coherencia de movimientos:** cantidad distinta de 0; venta y anulación exigen `venta_id`; ingreso exige `ingreso_id`; ajuste y reinicio no llevan ninguno; signo negativo en venta y reinicio, positivo en ingreso y anulación.
10. **Inventario solo en unidades enteras:** `ck_productos_stock_und` impide control por stock en productos `kg` o `lb`. Por eso `stock` y las cantidades de stock siguen siendo enteros y no se pasaron a `DECIMAL(10,3)`.
11. **Datos de prueba:** antes de producción cambiar las contraseñas (los hashes ya están verificados).

**Limitaciones que siguen:** `ventas.total` contra la suma de sus líneas, `productos.stock` contra la suma de movimientos, y la regla de mesa contra modalidad no se pueden expresar como CHECK de una sola tabla; los cubren la API y las pruebas. En MySQL 5.7 los CHECK se aceptan pero se ignoran; las dos columnas generadas con UNIQUE sí funcionan.
