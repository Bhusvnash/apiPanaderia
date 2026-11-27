# rules.md · Reglas del proyecto apiPanaderia

Reglas obligatorias para toda persona o agente que escriba código en este repositorio. Son cortas a propósito: lo que no está aquí se decide en `docs/`. Plan de trabajo: `TAREAS.md`.

## 0. Fuentes y quién manda

Orden de lectura antes de tocar código: `docs/init.md` → `docs/RN.md` → el `RF0x` de tu módulo → `docs/RNF.md` → `docs/CAMBIOS-0.4.md` → este archivo.

Si dos fuentes se contradicen, gana la primera de esta lista:

1. `docs/RN.md` (reglas de negocio) y `database/esquema_panaderia.sql`.
2. `docs/RF0x` (rutas, entradas, salidas, aceptación).
3. `docs/CAMBIOS-0.4.md` sobre cualquier texto del Borrador 0.4.
4. `docs/init.md`, `docs/RNF.md`.
5. `TAREAS.md` (defaults adoptados, sección 1).

**No inventes ni «arregles» la spec en silencio.** Si encuentras un hueco o una contradicción, toma el default de `TAREAS.md` (o el más conservador), anótalo en `docs/PREGUNTAS.md` (una línea: fecha, tarea, duda, default tomado) y sigue. No edites `docs/RN.md`, `docs/RF0x` ni el esquema SQL: eso lo decide el dueño del proyecto.

## 1. Stack (no negociable)

- PHP puro, sin framework. PDO con sentencias preparadas, sin ORM. MySQL/MariaDB, InnoDB, utf8mb4.
- Composer solo para autoload PSR-4 (`App\` → `src/`), `firebase/php-jwt` y, en desarrollo, PHPUnit.
- **Versión mínima de PHP: 8.1** hasta que el Hito 0 confirme la del hosting. No uses sintaxis exclusiva de 8.2+ (clases `readonly`, tipos DNF, constantes tipadas). `composer.json` fija `config.platform.php = 8.1.0`.
- Cada archivo PHP empieza con `declare(strict_types=1);`. Estilo PSR-12.
- JavaScript solo del lado del cliente y solo si hace falta (Swagger UI no cuenta).

## 2. Idioma y nombres

- Identificadores de dominio en español, igual que la spec: `ProductosService`, `cajaAbiertaOFallar()`, `nombre_usuario`. Comentarios y mensajes de error al usuario, en español. Código técnico genérico (`Router`, `Request`, `Db`) puede quedar en su nombre natural.
- JSON: claves en `snake_case`. Clases `PascalCase`, métodos y variables `camelCase`, constantes `MAYUSCULAS`.
- Rutas, estructura de carpetas y nombres de módulo exactamente como `docs/init.md` sección 4.

## 3. Arquitectura y capas

```
Controller  → lee la entrada, llama a UN servicio, responde. Sin SQL, sin reglas.
Service     → reglas RN, validación de negocio, abre las transacciones.
Repository  → SQL con PDO y nada más. Sin reglas, sin transacciones.
```

- Cada módulo vive en `src/Modules/<Modulo>/` con `routes.php`, `XController.php`, `XService.php`, `XRepository.php`.
- **Un servicio llama a otro servicio, nunca al repositorio de otro módulo.** Los servicios se obtienen con `Contenedor::get(X::class)` en el momento de usarlos (no en el constructor), para que las dependencias circulares autorizadas no rompan.
- Dependencias autorizadas entre módulos:

| Módulo | Puede llamar a |
|---|---|
| Auth, Usuarios, Productos | ninguno |
| Stock | Productos |
| Cajas | Stock (reinicio), Ventas (arqueo) |
| Ventas | Productos, Stock, Cajas, Encargos (solo `liberarPorAnulacion`, RN-37) |
| Encargos | Ventas, Cajas, Productos |
| Reportes | lectura SQL directa (única excepción a la regla de repositorios; solo `SELECT`) |

- Los contratos públicos entre servicios están en `TAREAS.md` sección 4. Cambiarlos exige avisar al dueño del módulo y actualizar ese documento.
- Las rutas se registran en el `routes.php` de cada módulo; `public/index.php` los carga solo. **Nadie edita `index.php` ni el `Router` para añadir una ruta.**

## 4. Respuestas, errores y HTTP

Formato único (RNF-34), siempre `Content-Type: application/json; charset=utf-8`:

```json
{ "ok": true,  "data": { } }
{ "ok": false, "error": { "codigo": "CAJA_CERRADA", "mensaje": "No hay una caja abierta.", "detalles": { } } }
```

- Listados (todos paginados, RNF-25): `data = { "items": [...], "pagina": 1, "por_pagina": 20, "total": 134 }`. `por_pagina` por defecto 20, máximo 100.
- Los controladores no construyen errores a mano: los servicios lanzan `HttpError` y el front controller responde. `ErrorHandler` traduce `PDOException` (1062 → 409 `DUPLICADO`, 1451/1452 → 409 `REFERENCIA_INVALIDA`, 1213/1205 → 503 `REINTENTAR`, resto → 500) y nunca filtra SQL, rutas ni trazas.
- Estados: 200/201 éxito · 400 JSON ilegible · 401 sin token, token inválido/vencido o usuario inactivo · 403 rol sin permiso · 404 no existe · 409 la regla o el estado lo impiden · 413 cuerpo > 1 MB · 422 entrada con formato o rango inválido · 500 interno (detalle solo al log) · 503 reintentar.

**Catálogo de códigos de error.** Es la lista cerrada; un código nuevo se añade aquí en el mismo cambio que lo usa.

| HTTP | Códigos |
|---|---|
| 400 | `JSON_INVALIDO` |
| 401 | `CREDENCIALES_INVALIDAS`, `TOKEN_INVALIDO` (también cuando falta la cabecera), `TOKEN_VENCIDO`, `USUARIO_INACTIVO` |
| 403 | `SIN_PERMISO` |
| 404 | `NO_ENCONTRADO`, `RUTA_NO_ENCONTRADA`, `CAJA_NO_ABIERTA` |
| 405 | `METODO_NO_PERMITIDO` |
| 409 | `USUARIO_DUPLICADO`, `ULTIMO_ADMINISTRADOR`, `PRODUCTO_DUPLICADO`, `CAJA_CERRADA`, `CAJA_YA_ABIERTA`, `VENTAS_PENDIENTES`, `STOCK_INSUFICIENTE`, `PRODUCTO_AGOTADO`, `STOCK_NEGATIVO`, `VENTA_NO_PENDIENTE`, `VENTA_YA_ANULADA`, `TRANSICION_INVALIDA`, `DUPLICADO`, `REFERENCIA_INVALIDA` |
| 413 | `CUERPO_DEMASIADO_GRANDE` |
| 422 | `VALIDACION`, `MESA_INVALIDA`, `MODALIDAD_INCOMPATIBLE`, `PRODUCTO_INACTIVO`, `CANTIDAD_INVALIDA`, `PAGOS_NO_PERMITIDOS`, `PAGO_INCOMPLETO`, `PAGO_INVALIDO`, `MOTIVO_OBLIGATORIO`, `PRODUCTO_BASE_INVALIDO`, `PRODUCTO_SIN_STOCK`, `ABONO_INVALIDO` |
| 500 / 503 | `ERROR_INTERNO` / `REINTENTAR` |

`VALIDACION` lleva en `detalles` un objeto `{ campo: mensaje }`.

## 5. Dinero, cantidades y fechas

- **Nunca `float` para dinero ni cantidades decimales.** Importes y cantidades decimales viajan como **string** decimal en las respuestas (`"45000.00"`, `"1.500"`); la entrada acepta número o string numérico, con un máximo de 2 decimales en dinero y 3 en cantidades, y se convierte con `Dinero::normalizar()` antes de cualquier cálculo. Ids, stock, contadores y booleanos son números y `true/false`.
- Todo cálculo monetario pasa por `Dinero` (bcmath si el Hito 0 lo confirma; si no, enteros escalados). `subtotal = cantidad × precio_unitario`, redondeado **al peso, mitad hacia arriba**.
- Cantidad de unidad `und`: entera. Solo `kg` y `lb` admiten decimales (RN-15). Stock siempre entero.
- Fechas: `DATETIME` en hora de Colombia; en JSON `"AAAA-MM-DD HH:MM:SS"` y las fechas puras `"AAAA-MM-DD"`. Cada conexión ejecuta `SET time_zone = '-05:00'` y PHP usa `America/Bogota`. «Hoy», «primera apertura del día» y los períodos de reportes se calculan en esa hora (RN-35).

## 6. Base de datos y transacciones

- `Db::conectar()`: `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES = false`, sin conexión persistente, `SET NAMES utf8mb4`.
- Prohibido concatenar entradas en SQL. Los nombres de columna para ordenar o filtrar vienen de una lista blanca fija.
- **La transacción la abre el servicio que orquesta**, con `Db::transaccion()`. Los repositorios y los servicios llamados desde otro servicio no abren la suya (usan `Db::enTransaccion()` para verificarlo).
- Todo cambio de `productos.stock` va en la misma transacción que su fila de `movimientos_stock`, con usuario y origen (RN-25). Nada más modifica `stock`.
- Descuento de stock: `UPDATE productos SET stock = stock - :n WHERE id = :id AND stock >= :n`; si afecta 0 filas, 409 (RN-36). No leer-y-luego-escribir.
- Orden de bloqueos para evitar interbloqueos: **caja → encargo → venta → productos en orden ascendente de id**. `SELECT ... FOR UPDATE` en apertura de caja y reclamo de encargo.
- Nada se borra: no existe ninguna ruta `DELETE` ni `DELETE FROM` en el código (RNF-22). Se desactiva (`activo = 0`) o se anula.
- **El esquema está congelado.** No se modifica `database/esquema_panaderia.sql` sin autorización del dueño del proyecto. Tampoco se crean tablas ni columnas «porque hacen falta»: se registra en `docs/PREGUNTAS.md`.
- Los CHECK de la base son la segunda defensa; la API valida siempre por su cuenta.

## 7. Seguridad

- Contraseñas solo con `password_hash()` / `password_verify()`. Nunca en claro en base, logs ni respuestas; `password_hash` nunca sale en una respuesta.
- JWT HS256 con `alg` fijado en el código (rechazar `none` y cualquier otro), validar firma y `exp`, vigencia 8 h. Secreto de ≥ 32 caracteres aleatorios solo en `.env`.
- En cada petición protegida se consulta el usuario por `sub`; el rol y el estado que cuentan son los de la base, no los del token (RN-03).
- Autenticación y rol se verifican **antes** de leer o escribir nada (RN-04). Sin token → 401; rol insuficiente → 403.
- Credenciales inválidas, usuario inexistente y usuario inactivo devuelven el mismo cuerpo exacto (RN-01).
- Secretos solo en `.env` (fuera de `public/`, en `.gitignore`); `.env.example` siempre completo y sin valores reales. Prohibido imprimir secretos, tokens o contraseñas en logs.
- Logs en `storage/logs/` con fecha, ruta, id de usuario y excepción. Los errores 500 devuelven solo `ERROR_INTERNO`.
- HTTPS obligatorio. CORS: nunca `*` junto con credenciales; el origen permitido sale de `.env`.
- `public/` es lo único accesible desde la web. Los scripts de diagnóstico son temporales y se borran antes de cerrar el hito.

## 8. Validación de entrada

- Cada campo de cada ruta de escritura se valida en el servicio con `Validador`: tipo estricto (un `"5"` no es un entero salvo en filtros de query), rango y longitud acordes con la columna (`nombre_usuario` 3–50 sin espacios, `nombre` de producto ≤ 100, `categoria` ≤ 40, `motivo` ≤ 200, `referencia` ≤ 50, etc.).
- Campos desconocidos o prohibidos (por ejemplo `stock` en `POST /productos`, `precio` o `total` en una venta) se rechazan con 422, no se ignoran en silencio.
- Los ids de ruta son enteros positivos; si no, 404.
- Filtros de listados: valores fuera del conjunto permitido → 422.

## 9. Pruebas

- PHPUnit. Pruebas contra una base real de pruebas (`panaderia_test`, configurada en `.env.testing`) que parte del esquema limpio **sin** `datos_prueba.sql`. La prueba que necesite ese escenario lo carga de forma explícita con `cargarDatosPrueba()`, y las de reportes preparan sus propios datos.
- Cada prueba llama a la API por el `Router` (en proceso, sin red) con el helper de `tests/Soporte/`. Nada de mocks de la base: el valor de estas pruebas es el SQL real.
- Mínimo por ruta: sin token (401), cada rol que no debe pasar (403), cuerpo inválido (422), camino feliz, y un caso por cada RN que la ruta toque. Nombra la prueba con la regla: `test_RN13_venta_rechazada_completa_si_una_linea_no_tiene_stock`.
- Toda operación de varias tablas tiene una prueba que fuerza el fallo en el último paso y comprueba que no quedó nada (RNF-17).
- Tras cualquier prueba que mueva stock, `productos.stock` = suma de sus movimientos (RNF-23).
- `composer test` debe pasar completo antes de integrar. Un cambio que rompe pruebas de otro módulo se corrige hablando con su dueño, no borrando la prueba.

## 10. Documentación OpenAPI

- La documentación se escribe a mano en YAML. Cada módulo posee `public/swagger/paths/<modulo>.yaml` (rutas y esquemas propios, referenciados con `$ref` desde `public/swagger/openapi.yaml`). Nadie edita el YAML de otro módulo.
- Cada ruta documenta: resumen, **roles permitidos**, parámetros, cuerpo con ejemplo, respuestas 2xx y **todos** los códigos de error de su RF con su `codigo`. Los ejemplos salen de los criterios de aceptación del RF.
- La ruta no se considera terminada hasta que su YAML existe y se puede probar con «Authorize» en Swagger UI.

## 11. Flujo de trabajo (humanos y agentes)

- Una tarea = una rama `feat/<id>-<tema>` (por ejemplo `feat/T2.2-productos`) = un worktree. Un agente solo modifica los archivos que su tarea posee (`TAREAS.md`); para tocar otros, pide el cambio a su dueño.
- Commits pequeños, mensaje `T2.2: lo que cambió` en español. Sin secretos, sin `vendor/`, sin `.env`, sin volcados de datos reales.
- Se integra a `main` con `git rebase main`, `composer test` en verde y la definición de «listo» cumplida (sección 12). Nunca `push --force` a `main`.
- Si una tarea necesita algo de otra que aún no está integrada, se programa contra el contrato de `TAREAS.md` sección 4 y se prueba con un doble de ese servicio en `tests/Soporte/`; la prueba de integración real se añade cuando la dependencia llegue.
- Ante la duda, un default conservador y una línea en `docs/PREGUNTAS.md`. Preguntar al dueño del proyecto solo cuando el default pueda ser irreversible o rechazable en la entrega.

## 12. Definición de «listo» (toda tarea)

- [ ] Cumple los criterios de aceptación del RF y las RN citadas en la tarea.
- [ ] Pruebas del módulo en verde (`composer test`) y nombradas por regla.
- [ ] Validación de entrada y verificación de rol en cada ruta.
- [ ] YAML OpenAPI del módulo completo.
- [ ] Sin SQL fuera de repositorios, sin reglas en controladores, sin `float` en dinero.
- [ ] Sin secretos ni datos reales; `.env.example` al día si se añadió una variable.
- [ ] Nada fuera de los archivos que la tarea posee.
- [ ] Dudas y defaults registrados en `docs/PREGUNTAS.md`.

## 13. Prohibido

`float` en dinero · SQL concatenado · SQL en controladores · reglas de negocio en repositorios · rutas `DELETE` · editar el esquema o los `RN`/`RF` sin autorización · cambiar `stock` sin movimiento · confiar en el rol del token · devolver `password_hash` · mensajes de error con detalles internos · secretos en el repositorio · `*` en CORS con credenciales · dejar scripts de diagnóstico en producción · declarar un hito cumplido sin probarlo contra la URL pública (RNF-01).
