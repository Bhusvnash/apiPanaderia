# TAREAS.md · Plan de desarrollo de apiPanaderia

Base: `docs/` (init, RF01–RF07, RN, RNF, CAMBIOS-0.4) y `database/` del 26 nov 2026. Reglas de código: `rules.md`.

## 0. Veredicto

**Sí se puede empezar a desarrollar.** La spec tiene lo necesario para escribir código sin adivinar: 7 módulos, 30 rutas (31 con la decisión 1), 37 reglas de negocio con su código de error, 34 requisitos no funcionales con métrica y un esquema de 9 tablas.

Lo que comprobé:

- Los 3 hashes bcrypt de los usuarios de prueba **coinciden** con `Admin2026*`, `Empleado2026*` y `Panadero2026*` (`password_verify`). `init.md` sección 8 decía que no estaba verificado.
- `datos_prueba.sql` cuadra a mano: ventas pagadas 153.800, efectivo esperado de la caja de ayer 290.600 (200.000 + 5.600 + 5.500 + 9.500 + 70.000), stocks finales Pan 16, Empanada 25, Papa 20, Pandebono 20, Gaseosa 5.
- Rutas contadas en los RF: 5 + 4 + 4 + 4 + 5 + 5 + 3 = 30, más `PATCH /productos/{id}/disponible` = 31. Coincide con `init.md`.
- El esquema tiene 9 tablas y los paréntesis balanceados.

Lo que **no** pude comprobar: cargar el esquema en MySQL/MariaDB (no hay motor en mi entorno). La fe de erratas dice que se probó en MariaDB 10.11; la primera carga real ocurre en T0.2 y en T0.1 contra el motor de alwaysData. Si T0.2 falla, se para y se reporta antes de seguir.

**Una sola puerta que no depende de código:** el Hito 0 (verificar alwaysData) necesita tu cuenta del hosting. Se trabaja en paralelo con las olas 1 y 2, pero **la ola 3 no arranca hasta pasar T1.5** (lo pide `init.md`: «si falla, no se avanza»).

## 1. Hallazgos y defaults adoptados

Ninguno bloquea. Para no frenar a los agentes tomé un default en cada uno; dime si cambias alguno y se ajusta aquí.

**Contradicciones o huecos que encontré en la spec**

| # | Hallazgo | Default adoptado |
|---|---|---|
| H1 | `RF-02.4` no deja editar `disponible` por `PUT` y `RF-02.5` dice que sin la ruta nueva se haría por `PUT`: **hoy nadie podría marcar un pastel como agotado**. | Se adopta la decisión 1: ruta 31 `PATCH /productos/{id}/disponible` para los 3 roles, solo productos con `tipo_control = estado`. |
| H2 | Hay dependencias que la tabla de `init.md` §5 no lista: Cajas ↔ Ventas (arqueo), Ventas ↔ Encargos (RN-37 devuelve el encargo a `listo` al anular) y Stock → Productos (para validar `tipo_control`). | Servicios resueltos con `Contenedor::get()` perezoso; Ventas puede llamar a `EncargosService::liberarPorAnulacion()`. El cierre de caja se separa en su propia tarea (T5.2). |
| H3 | `RN-11` dice 409 `CAJA_CERRADA` al cerrar sin caja; `RF-04.3` dice 404 `CAJA_NO_ABIERTA`. | Gana `RF-04.3`. |
| H4 | Los ejemplos de `RF-05` y `RF-07` usan importes numéricos y `init.md` prohíbe `float`. `RN-14` no define el redondeo. | Importes y cantidades decimales viajan como string (`"45000.00"`). Subtotal redondeado **al peso, mitad hacia arriba**. |
| H5 | Los listados son paginados (RNF-25) pero ningún documento define el formato. | `data = { items, pagina, por_pagina, total }`. |
| H6 | El autoload PSR-4 y `php-jwt` necesitan Composer; no se sabe si alwaysData lo tiene. | Se añade al Hito 0. Si no hay Composer: autoloader manual y `Jwt` propio (HS256, `hash_equals`, `alg` fijo, validar `exp`). |
| H7 | `RN-21` prohíbe que la base tenga base, pero no que un producto que ya es base de otros reciba una. | Se prohíbe también (422 `PRODUCTO_BASE_INVALIDO`). |
| H8 | `Respuesta` «termina la ejecución», lo que impide probar la API en proceso. | En `APP_ENV=testing` devuelve la respuesta en lugar de `exit`. |
| H9 | Reportes necesita unir `ventas`, `detalle_venta`, `pagos` y `productos` en SQL (RNF-26), y la regla de capas lo prohíbe. | Excepción documentada: Reportes hace solo `SELECT` directo. |
| H10 | `init.md` §8 manda aplicar cambios al esquema que `CAMBIOS-0.4.md` dice ya aplicados. | El esquema entregado ya está corregido (no tiene `ventas.origen`); `init.md` §8 está desactualizado. |

**Decisiones abiertas de `init.md` §7 (todas con la propuesta aceptada)**

| # | Decisión | Default |
|---|---|---|
| D1 | Quién marca disponible/agotado | Ruta 31, ver H1. |
| D2 | Anular venta de un día anterior (RN-19) | Aceptada: no se devuelve stock de preparados. |
| D3 | Encargo con saldo cero (RN-30) | Aceptada. |
| D4 | Reportes semana/mes y orden (RN-33, RN-34) | Aceptada. |
| D5 | Último administrador (RN-06) | Aceptada. |
| D6 | JWT con librería o propio | `firebase/php-jwt` envuelto en `Core/Jwt`, salvo que H6 diga lo contrario. |
| D7 | Login sin correo (B-14) | Se mantiene. Sigue sin confirmar con el instructor: **es el único punto donde la entrega puede rechazarse por rúbrica**. El README no lo da por resuelto. |

También quedan aceptadas las demás reglas marcadas «Propuesta» en `RN.md` (RN-02, 03, 15, 37).

**Para que confirmes (no bloquea):** el esquema y `RN-21` usan `producto_base_id` y la fe de erratas dice que fue decisión tuya. Si lo que querías era variantes como filas completamente independientes, hay que quitar la columna, `RN-21` y el agrupamiento del reporte «más vendido» antes de la ola 2.

## 2. Cómo delegar

- **Una tarea = un agente = una rama `feat/<id>-<tema>` en su propio worktree.** Cada tarea lista los archivos que **posee**; fuera de ellos no se escribe.
- Las rutas se registran en el `routes.php` del módulo y la documentación va en `public/swagger/paths/<modulo>.yaml`. Así dos agentes nunca tocan el mismo archivo.
- Una tarea puede arrancar contra los **contratos de la sección 4** aunque su dependencia aún no esté integrada, usando un doble en `tests/Soporte/`. La prueba con el servicio real se añade cuando la dependencia llega.
- Cada agente recibe: su fila de este documento, `rules.md`, y los RF/RN que cita. La plantilla está en la sección 8.
- Prioridad: **P0** ruta crítica de la entrega · **P1** operación del negocio · **P2** complementario. Tamaño: S (horas), M (medio día), L (un día).
- «Listo» es la lista de `rules.md` sección 12, más los criterios propios de cada tarea.

## 3. Mapa de olas

| Ola | Hito | Tareas | En paralelo | Salida |
|---|---|---|---|---|
| 0 | — | T0.2 · T0.1 | T0.1 (tú) mientras corren las olas 1 y 2 | Repo, esquema cargado en local, `docs/HITO0.md` |
| 1a | 0 | T1.1 · T1.2 | sí | Núcleo de datos y núcleo HTTP |
| 1b | 0 | T1.3 · T1.4 | sí | Login, arnés de pruebas, Swagger base |
| — | 0 | **T1.5** | | **Puerta:** login + endpoint protegido + Swagger en la URL pública |
| 2 | 1 | T2.1 · T2.2 | sí | Usuarios y catálogo |
| 3 | 2 | T3.1 · T3.2 | sí | Stock y apertura de caja |
| 4 | 3 | T4.1 · T4.2 | sí | Ventas y pagos · Reportes (carril libre) |
| 5 | 3–4 | T5.1 · T5.2 · T5.3 | sí | Anulación · cierre de caja · encargos |
| 6 | 5 | T6.1 · T6.2 · T6.3 · T6.4 → T6.5 | T6.1–T6.4 en paralelo | Swagger completo, pruebas transversales, README, auditoría, entrega |

```
T0.2 ─┬─► T1.1 ─┐
      └─► T1.2 ─┴─► T1.3 ─┐
                    T1.4 ─┴─► T1.5 [PUERTA H0, requiere T0.1] ──► ola 3 en adelante
                    T1.3 + T1.4 ─► T2.1, T2.2
                    T2.2 ─► T3.1 ─► T4.1 ─► T5.1, T5.2, T5.3 ─► T6.x
                    T3.2 (con T3.1 en paralelo) ─► T4.1
                    T4.2 Reportes: solo necesita esquema + Auth; puede adelantarse a la ola 2 si hay un agente libre
```

## 4. Contratos entre módulos

Estas firmas son lo que permite trabajar en paralelo. Cambiarlas exige avisar al dueño y editar esta sección.

**Núcleo** (T1.1, T1.2, T1.3)

| Clase | Contrato |
|---|---|
| `Db` | `conectar(): PDO` · `transaccion(callable $fn): mixed` (begin, ejecuta, commit; rollback y relanza ante cualquier excepción) · `enTransaccion(): bool` |
| `Respuesta` | `ok($data, int $status = 200)` · `creado($data)` · `error(int $status, string $codigo, string $mensaje, array $detalles = [])`. En producción envían y terminan; con `APP_ENV=testing` devuelven la respuesta (H8). |
| `HttpError` | `new HttpError(int $status, string $codigo, string $mensaje, array $detalles = [])` |
| `Request` | `metodo()` · `ruta()` · `json(): array` · `query(string $k, $defecto = null)` · `param(string $k)` · `cabecera(string $k)` · `usuario(): ?array` → `{ id, nombre_usuario, rol }` |
| `Router` | `registrar(string $metodo, string $ruta, callable $handler, $acceso)`. `$acceso`: `null` = público · `'*'` = cualquier usuario autenticado · `['administrador','empleado']` = solo esos roles. Rutas con `{id}`. Carga automáticamente todos los `src/Modules/*/routes.php`. |
| `Validador` | `validar(array $datos, array $reglas): array` → datos saneados o `HttpError 422 VALIDACION` con `detalles = { campo: mensaje }`. Rechaza campos no declarados. |
| `Dinero` | `normalizar($v): string` (2 decimales, rechaza más) · `cantidad($v, int $maxDec = 3): string` · `sumar` · `restar` · `multiplicar(string $cantidad, string $precio): string` (al peso, mitad hacia arriba) · `comparar`. Sin `float`. |
| `Paginacion` | `desde(Request): array{pagina, por_pagina, offset}` (20 por defecto, máximo 100) · `envolver(array $items, int $total, array $pag): array` |
| `Contenedor` | `get(string $clase): object`, singleton perezoso. |
| `Auth` (middleware) | Lo invoca el `Router` según `$acceso`. Deja el usuario leído de la base en `Request::usuario()` (RN-03). |

**Servicios de módulo** (todos los que escriben se ejecutan dentro de la transacción de quien los llama)

| Servicio | Método | Lo que hace / lanza |
|---|---|---|
| `ProductosService` | `obtener(int $id): array` | 404 `NO_ENCONTRADO` |
| | `obtenerVarios(array $ids): array` | Indexado por id. Campos: id, nombre, precio (string), unidad, modalidad, tipo_control, disponible, es_preparado, umbral_alerta, stock, activo, producto_base_id |
| `StockService` | `descontarPorVenta(int $productoId, int $cantidad, int $ventaId, int $usuarioId): void` | `UPDATE … WHERE stock >= :n` + movimiento `venta` (negativo). 409 `STOCK_INSUFICIENTE` |
| | `devolverPorAnulacion(int $productoId, int $cantidad, int $ventaId, int $usuarioId, string $nota): void` | Movimiento `anulacion` (positivo) |
| | `reiniciarPreparados(int $usuarioId): array` | Pone a 0 los `es_preparado` con stock > 0, un movimiento `reinicio` por producto. Devuelve `[{ producto_id, nombre, cantidad_descartada }]` |
| `CajasService` | `cajaAbierta(): ?array` | |
| | `cajaAbiertaOFallar(bool $bloquear = false): array` | 409 `CAJA_CERRADA`. Con `$bloquear`, `FOR UPDATE` |
| `VentasService` | `resumenParaArqueo(int $cajaId): array` | `{ efectivo_cobrado, por_metodo: [{metodo, total}], ventas_pagadas, ventas_anuladas, pendientes: [{id, mesa, total}] }`. Solo ventas pagadas; efectivo por `monto`, no `recibido` |
| | `crearVentaDeEncargo(array $encargo, string $saldo, array $pagos, array $caja, int $usuarioId): array` | Venta mesa 0 con `encargo_id`, línea única, sin stock; valida pagos (RN-16); saldo 0 → sin pagos (RN-30). Devuelve la venta completa |
| `EncargosService` | `liberarPorAnulacion(int $encargoId): void` | `reclamado` → `listo` (RN-37) |

## 5. Tareas

### Ola 0 · Arranque

#### T0.2 · Repo base y diagnóstico · P0 · M
- **Depende de:** nada · **Bloquea:** todo
- **Posee:** raíz del repo (`composer.json`, `.gitignore`, `.env.example`, `README.md` esqueleto), `scripts/`, `storage/`, `public/diag.php` (temporal), carpetas vacías con `.gitkeep`
- **Hacer:**
  - `git init` en `main`; copiar `docs/`, `database/`, `rules.md`, `TAREAS.md`; crear el árbol de `init.md` §4.
  - `composer.json`: PSR-4 `App\` → `src/`, `firebase/php-jwt`, `phpunit` en dev, `config.platform.php = 8.1.0`, script `test`.
  - `.env.example` con todas las variables: `APP_ENV`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `JWT_SECRET`, `JWT_TTL_HORAS=8`, `CORS_ORIGIN`, `BASE_INICIAL_CAJA=200000`, `DIAG_CLAVE`. `.gitignore` con `.env`, `.env.testing`, `vendor/`, `storage/logs/*`, `backups/`.
  - `scripts/db-reset.sh` (recrea el esquema; con `--demo` carga `datos_prueba.sql`) y `scripts/dump.sh` (`mysqldump` con fecha a `backups/`).
  - `public/diag.php`, protegido con `?clave=` igual a `DIAG_CLAVE`: versión de PHP, extensiones (`pdo_mysql`, `mbstring`, `bcmath`, `sodium`), si llega la cabecera `Authorization`, `SELECT VERSION()`, `@@time_zone`, y si un `INSERT` con precio −1 falla (prueba de que los CHECK se aplican).
- **Listo cuando:** un clon limpio + `composer install` + `scripts/db-reset.sh --demo` deja una base local con 3 usuarios, 11 productos y la caja de ayer; `composer test` corre en verde (aún sin pruebas). **Si el esquema no carga, se detiene todo y se reporta el error exacto.**

#### T0.1 · Hito 0 parte A: verificar alwaysData · P0 · M · **humano**
- **Depende de:** T0.2 (para tener `diag.php`) · **Bloquea:** T1.5
- **Hacer (tú, en el panel y por SSH), y anotar todo en `docs/HITO0.md`:**
  1. Crear el sitio y la base de datos; guardar credenciales solo en `.env`.
  2. Subir `diag.php` y anotar: motor y versión de la base (MySQL o MariaDB, versión menor), host, versión de PHP elegida, extensiones, y si `Authorization` llega.
  3. Comprobar si hay Composer por SSH (`composer -V`) y si se puede apuntar el sitio a `public/` (si no, layout alterno de `init.md` §4).
  4. Leer los términos: política de inactividad o borrado del plan Free, límites de peticiones, uso no lucrativo.
  5. Ejecutar `esquema_panaderia.sql` en la base del hosting y confirmar que los CHECK se aplican.
  6. Borrar `diag.php`.
- **Decide:** piso de PHP (reemplaza el 8.1 provisional), `bcmath` o enteros escalados, `php-jwt` o `Jwt` propio, y el layout de carpetas.

### Ola 1 · Núcleo

#### T1.1 · Núcleo de datos · P0 · M
- **Depende de:** T0.2 · **Bloquea:** T1.3, T1.4 y todos los módulos
- **Posee:** `src/Core/{Env,Db,Respuesta,HttpError,ErrorHandler,Dinero,Paginacion,Logger,Contenedor}.php`, `tests/Core/**`
- **Hacer:** los contratos de la sección 4 y `Logger` (`storage/logs/`, sin contraseñas ni tokens, RNF-32). `Db::conectar()` fija `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES = false`, sin conexión persistente, `SET NAMES utf8mb4` y `SET time_zone = '-05:00'`. `ErrorHandler::desdePdo`: 1062 → 409 `DUPLICADO`; 1451/1452 → 409 `REFERENCIA_INVALIDA`; 1213/1205 → 503 `REINTENTAR`; resto → 500 `ERROR_INTERNO` con el detalle solo al log.
- **Listo cuando (pruebas unitarias):**
  - `Dinero`: 0,5 × 60000 = `"30000.00"`; `0.1 + 0.2 = "0.30"`; rechaza 3 decimales en dinero; `multiplicar` redondea al peso.
  - `Db::transaccion` hace rollback y relanza; `enTransaccion()` es fiel.
  - `ErrorHandler` mapea los cuatro casos PDO y un 500 no filtra SQL ni rutas (RNF-12).
  - Respuesta: formato `{ ok, data }` / `{ ok, error }` (RNF-34).
- **Refs:** RNF-12, 20, 21, 25, 32, 34 · RN-35

#### T1.2 · Núcleo HTTP · P0 · M
- **Depende de:** T0.2 (contratos de T1.1) · **Bloquea:** T1.3, T1.4
- **Posee:** `src/Core/{Request,Router,Validador}.php`, `public/index.php`, `public/.htaccess`, `tests/Core/**` (los suyos)
- **Hacer:**
  - `Router` por método con parámetros `{id}`, `$acceso` por ruta, carga automática de `src/Modules/*/routes.php`, 404 `RUTA_NO_ENCONTRADA` y 405 `METODO_NO_PERMITIDO`, y un `despachar(Request)` que se pueda invocar en proceso desde las pruebas.
  - `Request`: cuerpo máximo 1 MB (413 `CUERPO_DEMASIADO_GRANDE`), 400 `JSON_INVALIDO`, lectura de `Authorization` desde `getallheaders()`, `HTTP_AUTHORIZATION` y `REDIRECT_HTTP_AUTHORIZATION`.
  - `.htaccess`: reescritura a `index.php`, `Authorization` intacta, bloqueo de dotfiles, redirección a HTTPS.
  - CORS con origen de `.env`, nunca `*` (RNF-15), y respuesta a `OPTIONS`.
  - `Validador` con tipos estrictos y rechazo de campos desconocidos.
- **Listo cuando:** pruebas del router (404, 405, parámetros, acceso público/autenticado/por rol), cuerpo de 1,1 MB → 413, JSON roto → 400, `GET /.env` → 403/404.
- **Refs:** RNF-11, 15, 27

#### T1.3 · JWT y módulo Auth · P0 · M
- **Depende de:** T1.1, T1.2 · **Bloquea:** T2.1, T2.2 y todo lo protegido
- **Posee:** `src/Core/Jwt.php`, `src/Middleware/Auth.php`, `src/Modules/Auth/**`, `tests/Auth/**`, `public/swagger/paths/auth.yaml`
- **Hacer:** RF-01.1 y RF-01.2. `Jwt` fija HS256 en el código, valida firma y `exp`, vigencia de `JWT_TTL_HORAS`. El middleware consulta el usuario en la base en cada petición (RN-03) y deja `Request::usuario()`.
- **Listo cuando:**
  - Los 3 usuarios de prueba inician sesión y reciben `{ token, tipo, expira_en, usuario }`.
  - Usuario inexistente, contraseña errónea e inactivo devuelven **el mismo cuerpo, byte a byte** (RN-01, RNF-14).
  - Se rechazan: firma alterada, `alg: none`, otro algoritmo, token vencido, usuario desactivado tras emitir el token (RNF-10).
  - Sin cabecera → 401; con rol insuficiente → 403.
- **Refs:** RF-01.1, 01.2 · RN-01 a 04 · RNF-06, 09, 10, 14

#### T1.4 · Arnés de pruebas y Swagger base · P0 · M
- **Depende de:** T1.1, T1.2 · **Bloquea:** T2.x en adelante
- **Posee:** `tests/Soporte/**`, `phpunit.xml`, `.env.testing.example`, `scripts/test-db.sh`, `public/swagger/index.html`, `public/swagger/openapi.yaml`, `public/swagger/paths/comunes.yaml`
- **Hacer:**
  - Arnés: `TestCase` base que recrea el esquema limpio (con `cargarDatosPrueba()` para las pruebas que necesiten el escenario de `datos_prueba.sql`; la siguiente prueba vuelve a partir de cero), `Api::llamar($metodo, $ruta, $cuerpo, $token)` en proceso, `Api::tokenPara('admin'|'empleado'|'panadero')`, fixtures (`crearProducto`, `abrirCaja`, `crearVenta`…) y `Concurrencia::enParalelo()` con dos procesos PHP contra la misma base.
  - OpenAPI raíz: `bearerAuth`, esquemas `Error`, `Paginado`, `Dinero`, `Cantidad`, parámetros `pagina` y `por_pagina`, respuestas reutilizables 401/403/404/422, y un `$ref` por módulo a `paths/<modulo>.yaml` (archivos vacíos para que los módulos los llenen).
  - Swagger UI con copia local de `swagger-ui-dist` (versión fija) para no depender de un CDN.
- **Listo cuando:** `composer test` ejecuta una prueba de ejemplo contra la base real; un test de concurrencia de ejemplo prueba que el arnés de dos procesos funciona; Swagger UI abre en local, resuelve los `$ref` entre archivos y «Authorize» funciona con el token de `/auth/login`; el YAML pasa un linter (`@redocly/cli` o `swagger-cli`).
- **Refs:** RNF-30, 18, 19

#### T1.5 · Hito 0 parte B: primer despliegue · P0 · S · **humano + agente**
- **Depende de:** T1.3, T1.4, T0.1 · **Bloquea:** ola 3
- **Posee:** `docs/HITO0.md`, etiqueta git `hito-0`
- **Hacer:** desplegar el esqueleto (`POST /auth/login`, `GET /auth/me`, Swagger) en alwaysData siguiendo el README y las decisiones de T0.1.
- **Listo cuando, contra la **URL pública** (no localhost):**
  - Login con los 3 usuarios.
  - `GET /auth/me` con token responde y sin token da 401.
  - Swagger carga y «Authorize» funciona.
  - `GET /.env` da 403/404 y HTTP termina en HTTPS.
  - `docs/HITO0.md` queda completo.
- **Refs:** RNF-01, 02, 07, 11

### Ola 2 · Usuarios y catálogo (Hito 1)

#### T2.1 · Usuarios · P1 · M
- **Depende de:** T1.3, T1.4 · **Bloquea:** —
- **Posee:** `src/Modules/Usuarios/**`, `tests/Usuarios/**`, `public/swagger/paths/usuarios.yaml`
- **Hacer:** RF-01.3, 01.4, 01.5. `nombre_usuario` de 3 a 50 caracteres sin espacios, único y no editable (si llega en el `PUT`, 422); contraseña de al menos 8 caracteres con `password_hash()`; los usuarios se desactivan, no se borran; la respuesta nunca incluye el hash.
- **Listo cuando:**
  - Crear un duplicado da 409 `USUARIO_DUPLICADO`.
  - Desactivar a un usuario hace que su token existente reciba 401 en la siguiente petición.
  - Desactivar o cambiar de rol al último administrador da 409 `ULTIMO_ADMINISTRADOR`.
  - El filtro por `rol` y `activo` funciona y el listado es paginado.
  - Solo el administrador entra (empleado y panadero reciben 403).
- **Refs:** RF-01.3–01.5 · RN-05, 06 · RNF-06, 09, 13

#### T2.2 · Catálogo de productos · P0 · M
- **Depende de:** T1.3, T1.4 · **Bloquea:** T3.1, T4.1, T5.3
- **Posee:** `src/Modules/Productos/**`, `tests/Productos/**`, `public/swagger/paths/productos.yaml`
- **Hacer:** RF-02.1 a 02.4 y la ruta 31 `PATCH /productos/{id}/disponible` (H1). Expone `ProductosService::obtener` y `obtenerVarios` (sección 4).
- **Listo cuando:**
  - Crear exige `nombre`, `categoria`, `precio`, `unidad`, `modalidad`, `tipo_control`; el `stock` inicial es 0 y si llega en la entrada se rechaza con 422.
  - `PUT` rechaza `stock`, `es_preparado`, `unidad` y `tipo_control`.
  - Un producto con `tipo_control = stock` y unidad distinta de `und` da 422.
  - `es_preparado` y `umbral_alerta` solo con control por stock.
  - Variantes (RN-21 y H7): la base debe existir, no puede ser el mismo producto, no puede tener base, y no se puede dar base a un producto que ya es base de otros → 422 `PRODUCTO_BASE_INVALIDO`.
  - El filtro `mesa=0` devuelve solo `llevar` y `ambas`; `mesa=1..5`, solo `mesa` y `ambas`; por defecto solo activos.
  - `PATCH disponible`: los 3 roles, solo productos por estado (sobre uno de stock da 422).
  - Crear y editar: solo administrador y panadero; el empleado recibe 403.
- **Refs:** RF02 · RN-20 a 22 · RNF-09, 13

### Ola 3 · Stock y apertura de caja (Hito 2)

#### T3.1 · Stock · P0 · M
- **Depende de:** T2.2 · **Bloquea:** T4.1
- **Posee:** `src/Modules/Stock/**`, `tests/Stock/**`, `public/swagger/paths/stock.yaml`
- **Hacer:** RF-03.1 a 03.4 y el contrato `StockService` completo (sección 4), incluidos `descontarPorVenta`, `devolverPorAnulacion` y `reiniciarPreparados` aunque aún no tengan ruta propia.
- **Listo cuando:**
  - Registrar 20 empanadas con stock 5 deja 25 y un movimiento `+20`; costo, proveedor y vencimiento ausentes no impiden el registro.
  - Ingreso a un producto por estado da 422 `PRODUCTO_SIN_STOCK`.
  - Ajuste de −3 con stock 2 da 409 `STOCK_NEGATIVO` y no cambia nada; el ajuste exige nota.
  - La suma de los movimientos de un producto es igual a su `stock` (RNF-23).
  - `descontarPorVenta` con dos procesos simultáneos sobre stock 1: uno tiene éxito y el otro da 409, nunca stock negativo (RN-36, RNF-18).
  - Listados paginados, del más reciente al más antiguo, con todos los filtros del RF.
- **Refs:** RF03 · RN-22 a 26, 36 · RNF-17, 18, 23

#### T3.2 · Apertura de caja · P0 · M
- **Depende de:** T1.3, T1.4; se integra con T3.1 (`reiniciarPreparados`) · **Bloquea:** T4.1, T5.2
- **Posee:** `src/Modules/Cajas/**`, `tests/Cajas/**`, `public/swagger/paths/cajas.yaml`
- **Hacer:** RF-04.1 (sin el `efectivo_esperado`, que completa T5.2), RF-04.2, RF-04.4 y `CajasService::cajaAbierta` / `cajaAbiertaOFallar`. Apertura en una transacción con `SELECT … FOR UPDATE`. `base_inicial` por defecto `BASE_INICIAL_CAJA` (200000).
- **Listo cuando:**
  - Primera apertura del día con pan en 12 → pan en 0 y un movimiento `reinicio` de −12.
  - Cerrar y abrir otra caja el mismo día no toca el stock; con `reiniciar_preparados: true` sí; con `false` no, aunque sea la primera (RN-10).
  - «Primera del día» se calcula en hora de Colombia.
  - `reiniciar_preparados` no booleano → 422; la respuesta lista `preparados_reiniciados`.
  - Dos `POST /cajas/abrir` simultáneos: uno 201 y el otro 409 `CAJA_YA_ABIERTA` (RNF-19).
  - `GET /cajas/actual` sin caja → 404 `CAJA_NO_ABIERTA`.
  - Empleado y administrador entran; el panadero recibe 403.
- **Refs:** RF-04.1, 04.2, 04.4 · RN-07 a 10, 35, 36 · RNF-19

### Ola 4 · Ventas y reportes (Hito 3)

#### T4.1 · Ventas y pagos · P0 · L · **ruta crítica**
- **Depende de:** T2.2, T3.1, T3.2 · **Bloquea:** T5.1, T5.2, T5.3
- **Posee:** `src/Modules/Ventas/**`, `tests/Ventas/**`, `public/swagger/paths/ventas.yaml`
- **Hacer, en este orden:** (1) `crear` con descuento de stock; (2) pagos: validación RN-16, registro, estado y `pagado_en`; (3) `POST /ventas/{id}/pagos`; (4) `GET /ventas` y `GET /ventas/{id}`; (5) `resumenParaArqueo` y `crearVentaDeEncargo` del contrato. La anulación **no** va aquí (T5.1).
- **Listo cuando (RF-05.1 a 05.4):**
  - El cliente no puede enviar precio ni total: si llegan, 422. El precio se copia a la línea y un cambio posterior del catálogo no altera la venta (prueba cruzada con T2.2).
  - Mesa 2 con café para llevar → 422 `MODALIDAD_INCOMPATIBLE`; mesa fuera de 0–5 → 422 `MESA_INVALIDA`.
  - Mesa 0 exige pagos y nace `pagada`; mesas 1–5 nacen `pendiente` y rechazan pagos en la creación (`PAGOS_NO_PERMITIDOS`). Se permiten varias pendientes por mesa.
  - Todo o nada: dos líneas donde la segunda no tiene stock no descuentan la primera. Se prueba además forzando un fallo en el último paso (RNF-17).
  - Producto por estado agotado → 409 `PRODUCTO_AGOTADO`; inactivo → 422 `PRODUCTO_INACTIVO`; sin caja abierta → 409 `CAJA_CERRADA`.
  - Cantidades: mayor que cero, entera para `und`, decimal solo para `kg` y `lb`, sin productos repetidos en la venta.
  - Pagos: 12000 = efectivo 5000 + Nequi 7000 es válido; 5000 + 6000 es 422 `PAGO_INCOMPLETO` y la venta sigue pendiente; efectivo con `recibido` 20000 y `monto` 12000 da vuelto 8000; pagar una venta que no está pendiente da 409 `VENTA_NO_PENDIENTE`.
  - Una venta de 0,5 kg × 60000 suma exacto (RNF-20).
  - `resumenParaArqueo(1)` sobre `datos_prueba.sql` devuelve efectivo cobrado 90.600, 6 pagadas y 1 anulada.
  - Solo administrador y empleado; el panadero recibe 403.
- **Refs:** RF-05.1–05.4 · RN-07, 12 a 17, 36 · RNF-17, 18, 20

#### T4.2 · Reportes · P2 · M · **carril libre**
- **Depende de:** T1.3, T1.4 (no necesita T4.1: se prueba con `datos_prueba.sql`) · **Bloquea:** T6.2
- **Posee:** `src/Modules/Reportes/**`, `tests/Reportes/**`, `public/swagger/paths/reportes.yaml`
- **Hacer:** RF-07.1 a 07.3, todo en SQL con índices (RNF-26). Solo administrador. Solo `SELECT`.
- **Listo cuando:**
  - Cuentan solo ventas pagadas; las de encargo aportan el saldo.
  - Semana de lunes a domingo y mes calendario, en hora local.
  - «Más vendido» agrupa por `COALESCE(producto_base_id, id)` y rankea por unidad (`und`, `kg`, `lb`) sin mezclarlas.
  - Stock bajo: pan con umbral 15 y stock 15 aparece, con 16 no; empanada sin umbral nunca.
  - `periodo` o fecha inválidos → 422.
  - Empleado y panadero reciben 403.
- **Refs:** RF07 · RN-26, 32 a 35 · RNF-26

### Ola 5 · Anulación, cierre y encargos (Hitos 3 y 4)

#### T5.1 · Anular venta · P1 · M
- **Depende de:** T4.1 (se integra con T5.3 para RN-37) · **Bloquea:** T6.2
- **Posee:** las adiciones de anulación en `src/Modules/Ventas/` (`VentasService::anular`, ruta y controlador de anulación), `tests/Ventas/Anulacion*`
- **Hacer:** RF-05.5. Una transacción: estado `anulada`, usuario, fecha y motivo (obligatorio, hasta 200 caracteres), devolución de stock por `StockService::devolverPorAnulacion`, y si la venta tiene `encargo_id`, llama a `EncargosService::liberarPorAnulacion` (con un doble hasta que llegue T5.3).
- **Listo cuando:**
  - Solo administrador (403 para los demás); sin motivo → 422 `MOTIVO_OBLIGATORIO`; ya anulada → 409 `VENTA_YA_ANULADA`.
  - Se puede anular una pendiente y con la caja ya cerrada.
  - Productos no preparados siempre devuelven stock; preparados de una venta de un día anterior **no** (RN-19).
  - Una venta de encargo no devuelve stock porque nunca lo descontó.
  - Una venta anulada desaparece de reportes y del efectivo esperado de la caja abierta.
- **Refs:** RF-05.5 · RN-18, 19, 37

#### T5.2 · Cierre de caja y arqueo · P1 · M
- **Depende de:** T3.2, T4.1 · **Bloquea:** T6.2
- **Posee:** las adiciones de cierre en `src/Modules/Cajas/` (`cerrar`, ruta y controlador, `efectivo_esperado` en `GET /cajas/actual`), `tests/Cajas/Cierre*`
- **Hacer:** RF-04.3 y completar RF-04.1 con el efectivo esperado hasta el momento, usando `VentasService::resumenParaArqueo`.
- **Listo cuando:**
  - Base 200000 + efectivo cobrado 35000 + contado 235000 → diferencia 0.
  - Con ventas pendientes → 409 `VENTAS_PENDIENTES` con la lista en `detalles`.
  - Sin caja abierta → 404 `CAJA_NO_ABIERTA` (H3).
  - El esperado usa `monto` y no `recibido`; las anuladas no cuentan; el abono de un encargo no cuenta.
  - La respuesta trae base, esperado, contado, diferencia, totales por método y cantidad de pagadas y anuladas.
  - Solo cierra una caja abierta; tras cerrar se puede abrir otra.
- **Refs:** RF-04.1, 04.3 · RN-11

#### T5.3 · Encargos · P1 · L
- **Depende de:** T4.1 (`crearVentaDeEncargo`), T2.2 · **Bloquea:** T6.2
- **Posee:** `src/Modules/Encargos/**`, `tests/Encargos/**`, `public/swagger/paths/encargos.yaml`
- **Hacer:** RF-06.1 a 06.5, `EncargosService::liberarPorAnulacion` y la tabla de transiciones de RN-27. Reclamar en una transacción con bloqueo del encargo.
- **Listo cuando:**
  - Abono mayor que el total → 422 `ABONO_INVALIDO`; abono 0 es válido; `entrega_en` en el futuro; producto activo.
  - El panadero marca `listo` pero recibe 403 al cancelar; un encargo `reclamado` no se puede cancelar (409 `TRANSICION_INVALIDA`).
  - Encargo de 80000 con abono 30000 genera una venta de 50000 y el arqueo suma solo 50000 si se pagó en efectivo. Reclamarlo dos veces falla y **ningún stock cambia**.
  - Saldo cero: reclama sin pagos (RN-30); sin caja abierta → 409 `CAJA_CERRADA`.
  - Dos reclamos simultáneos: uno 201 y el otro 409.
  - Integración con T5.1: anular la venta de un encargo lo devuelve a `listo`, y puede reclamarse de nuevo (RN-37).
  - Listado ordenado por `entrega_en` ascendente, visible para los 3 roles; registrar, reclamar y cancelar solo administrador y empleado.
- **Refs:** RF06 · RN-27 a 31, 37 · RNF-17

### Ola 6 · Integración y entrega (Hito 5)

#### T6.1 · OpenAPI completo · P0 · M
- **Depende de:** olas 2 a 5 · **Posee:** `public/swagger/openapi.yaml`, `paths/comunes.yaml`
- **Hacer:** unir y revisar los YAML de todos los módulos; verificar que las 30/31 rutas están documentadas con roles, cuerpo con ejemplo, respuestas y todos los códigos de error del RF.
- **Listo cuando:** el linter pasa, hay una prueba que compara las rutas del `Router` con las del YAML (ninguna falta, ninguna sobra) y el recorrido completo se puede ejecutar desde Swagger en la URL pública (RNF-30).

#### T6.2 · Pruebas transversales · P1 · L
- **Depende de:** olas 2 a 5 · **Posee:** `tests/Transversal/**`, `scripts/seed-10k.php`
- **Hacer:** las pruebas de RNF que ningún módulo cubre por sí solo:
  - RNF-08: `' OR 1=1 --` en login y filtros.
  - RNF-09: una prueba generada desde la matriz de `RF01` (cada rol × cada ruta).
  - RNF-12: base caída o excepción forzada → solo `ERROR_INTERNO`.
  - RNF-17/18/19: concurrencia y atomicidad extremo a extremo.
  - RNF-21: venta a las 23:30 locales cae en el día local.
  - RNF-23: stock = suma de movimientos tras una secuencia larga de operaciones.
  - RNF-25: ningún listado devuelve más de 100.
  - RNF-34: toda respuesta cumple el formato.
  - RNF-24, 26 y 28: 10.000 ventas de prueba, p95, `EXPLAIN` de los reportes y tamaño de la base (la medición con la API caliente en la URL pública se repite en T6.5).
- **Listo cuando:** `composer test` pasa y las cifras de rendimiento quedan en `docs/RENDIMIENTO.md`.

#### T6.3 · README y supuestos · P0 · S
- **Depende de:** T1.5 · **Posee:** `README.md`
- **Hacer:** instalación, variables de entorno, usuarios de prueba por rol, supuestos declarados (`init.md`, `CAMBIOS-0.4.md`, esta sección 1), y limitaciones: uso no lucrativo del plan Free, recursos limitados, copias de solo 3 días con `mysqldump` propio, sin bloqueo de intentos de login (RNF-16), login sin correo no confirmado con el instructor (B-14).
- **Listo cuando:** un clon limpio se despliega siguiendo solo el README (RNF-04, 05, 31).

#### T6.4 · Auditoría independiente · P1 · M
- **Depende de:** olas 2 a 5 · **Posee:** `docs/AUDITORIA.md` (solo lectura sobre el resto)
- **Debe hacerla un agente que no escribió el código.** Entrega un informe con hallazgos P0/P1/P2; las correcciones vuelven a los dueños de cada tarea.
- **Revisa:**
  - Matriz RN → prueba que la cubre (37 reglas).
  - Búsquedas en el código: `float` o `(float)` en dinero, SQL en controladores, `DELETE`, entradas concatenadas en SQL, secretos.
  - Capas y dependencias entre módulos según `rules.md` sección 3.
  - Que no exista ninguna ruta `DELETE`.
  - Que el código use solo funciones de la versión de PHP elegida (RNF-33).

#### T6.5 · Entrega · P0 · M · **humano + agente**
- **Depende de:** T6.1 a T6.4
- **Hacer:** `scripts/dump.sh` y guardar el volcado fuera del hosting; probar la restauración en local una vez (RNF-03); desplegar desde un clon limpio; borrar `diag.php`; cambiar las contraseñas de prueba si se van a mantener.
- **Listo cuando, contra la URL pública, con cada usuario de prueba:**
  - Abrir caja → venta en mesa con pago mixto → venta para llevar → anulación → encargo con abono y reclamo → cierre con arqueo → los 3 reportes.
  - Tienes anotados: URL de la API, URL de Swagger y un usuario por rol.
  - Confirmaste B-14 con el instructor.

## 6. Trazabilidad

Cada requisito tiene al menos una tarea dueña. Si un agente termina y esto no se cumple, la tarea no está lista.

| Requisito | Tarea(s) |
|---|---|
| RF-01.1, 01.2 | T1.3 |
| RF-01.3 a 01.5 | T2.1 |
| RF-02 (+ ruta 31) | T2.2 |
| RF-03 | T3.1 |
| RF-04.1, 04.2, 04.4 | T3.2 (04.1 se completa en T5.2) |
| RF-04.3 | T5.2 |
| RF-05.1 a 05.4 | T4.1 |
| RF-05.5 | T5.1 |
| RF-06 | T5.3 |
| RF-07 | T4.2 |
| RN-01 a 04 | T1.3 (RN-04 en cada módulo) |
| RN-05, 06 | T2.1 |
| RN-07 | T3.2, T4.1 |
| RN-08 a 10 | T3.2 |
| RN-11 | T5.2 |
| RN-12 a 17 | T4.1 |
| RN-18, 19 | T5.1 |
| RN-20 a 22 | T2.2 |
| RN-23 a 25 | T3.1 |
| RN-26 | T4.2 |
| RN-27 a 31 | T5.3 |
| RN-32 a 34 | T4.2 |
| RN-35 | T1.1 |
| RN-36 | T3.1, T3.2, T4.1, T5.3, T6.2 |
| RN-37 | T5.1, T5.3 |
| RNF-01, 02, 07, 11 | T1.5, T6.5 |
| RNF-03 | T0.2, T6.5 |
| RNF-04, 05, 16, 31 | T0.2, T6.3 |
| RNF-06, 10, 14 | T1.3 |
| RNF-08, 09, 12, 21, 23, 24, 25, 26, 28, 34 | T6.2 (más lo que cubra cada módulo) |
| RNF-13 | cada módulo |
| RNF-15, 27 | T1.2 |
| RNF-17, 18, 19 | T3.1, T3.2, T4.1, T5.3, T6.2 |
| RNF-20 | T1.1, T4.1 |
| RNF-22, 29, 33 | T6.4 |
| RNF-30 | T1.4, T6.1 |
| RNF-32 | T1.1 |

## 7. Lo que queda en tus manos

1. **T0.1 y T1.5:** el Hito 0 en alwaysData (necesita tu cuenta). Es lo primero que conviene hacer, porque decide PHP, Composer, `bcmath` y la estructura de carpetas.
2. Responder la duda de `producto_base_id` (sección 1, «Para que confirmes»).
3. Confirmar con el instructor el inicio de sesión sin correo (B-14).
4. Aceptar o cambiar los defaults H1 a H10 y D1 a D7.
5. Al final (T6.5): conservar el volcado fuera del hosting y entregar URL de la API, URL de Swagger y un usuario por rol.

## 8. Plantilla para delegar una tarea

Pega esto a cada agente cambiando el ID. Debe correr en su propio worktree.

```
Eres responsable de la tarea <ID> del proyecto apiPanaderia.

Lee, en este orden: rules.md, docs/init.md, la fila de <ID> en TAREAS.md
(sección 5), los RF y RN que cita, y los contratos de TAREAS.md sección 4.

Trabaja en la rama feat/<ID>-<tema>. Escribe solo en los archivos que la
tarea "posee". Si necesitas algo de otro módulo, usa su contrato de la
sección 4 con un doble en tests/Soporte/.

No modifiques docs/RN.md, docs/RF0x ni database/esquema_panaderia.sql.
Si encuentras un hueco o una contradicción, toma el default de TAREAS.md
sección 1 (o el más conservador) y anótalo en docs/PREGUNTAS.md.

Termina cuando se cumplan los criterios "Listo cuando" de la tarea y la
lista de rules.md sección 12. Responde con: qué quedó hecho, archivos
creados, pruebas ejecutadas y su resultado, y las dudas anotadas.
```
