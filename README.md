# apiPanaderia

API REST para una panadería, cafetería y pastelería (proyecto ADSO · SENA). Gestiona la operación diaria del establecimiento: venta en mesa y para llevar (mesas 1-5 y para llevar mesa 0), pagos en efectivo, Bre-B, Nequi y Daviplata con pago mixto permitido, stock de productos (preparados y de camión), encargos de repostería con abono informativo, caja con base inicial de COP 200.000 y arqueo al cierre, y reportes de ventas y stock bajo para el administrador.

## Qué es

Es una API REST diseñada para ser consumida desde una URL pública y documentada con Swagger UI. El criterio de aceptación de cada hito es que la API y Swagger respondan desde la URL pública (init.md §1).

## Stack (no negociable)

- **Lenguaje:** PHP puro, sin framework. Estilo PSR-12, `declare(strict_types=1)` en cada archivo.
- **Versión mínima de PHP:** 8.1 (reglas.md §1; `config.platform.php = 8.1.0`). No usar sintaxis exclusiva de 8.2+. La versión exacta de hosting se confirma en `docs/HITO0.md`.
- **Acceso a datos:** PDO (`pdo_mysql`) con sentencias preparadas, sin ORM, sin conexiones persistentes, `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`, `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC`, `PDO::ATTR_EMULATE_PREPARES => false`, `SET NAMES utf8mb4` y `SET time_zone = '-05:00'` en cada conexión.
- **Base de datos:** MySQL 5.7.8+/8.0 o MariaDB 10.2.3+, motor InnoDB, `utf8mb4`. Probado en MariaDB 10.11 (CAMBIOS-0.4.md).
- **Autoload:** Composer con PSR-4 (`App\` → `src/`). `firebase/php-jwt` para JWT HS256 y PHPUnit en desarrollo.
- **Autenticación:** JWT HS256 (`alg` fijado en el código), vigencia de `JWT_TTL_HORAS` (8 h), se consulta el usuario en la base en cada petición protegida (RN-03). Sin correo: login con nombre de usuario y contraseña (supuesto B-14 sin confirmar con el instructor, init.md §7.1).

## Requisitos

| Recurso | Requisito |
|---|---|
| PHP | `>= 8.1` (confirmar versión exacta de hosting en `docs/HITO0.md`) |
| Extensiones PHP | `pdo_mysql`, `mbstring`, `bcmath` (confirmadas en el hito 0) |
| Base de datos | MySQL 5.7.8+/8.0 o MariaDB 10.2.3+, InnoDB, utf8mb4 |
| Composer | 2.x |
| Hosting (despliegue) | alwaysData plan Free: 256 MB de RAM, 1/4 de CPU, base de datos del orden de 100 MB, copias de 3 días (init.md §3) |

## Instalación

Para desplegar en local desde un clon limpio:

1. Clonar el repositorio.
2. Instalar dependencias de Composer:

   ```bash
   composer install
   ```

3. Crear el archivo de entorno:

   ```bash
   cp .env.example .env
   ```

   Luego editar `.env` con las credenciales de la base local y el secreto JWT. **`.env` no se versiona** (está en `.gitignore`).

4. Inicializar la base de datos con el esquema del proyecto:

   ```bash
   scripts/db-reset.sh          # recrea el esquema limpio
   scripts/db-reset.sh --demo   # además carga database/datos_prueba.sql
   ```

   Nota: `scripts/db-reset.sh` es mantenido en `scripts/` y requiere acceso local a MySQL/MariaDB con las credenciales de `.env`.

5. Ejecutar las pruebas:

   ```bash
   composer test
   ```

   PHPUnit corre contra una base de pruebas (`panaderia_test`, configurada en `.env.testing`) que parte del esquema limpio. Las pruebas que necesitan el escenario de `datos_prueba.sql` lo cargan explícitamente con `cargarDatosPrueba()`.

> **Archivos faltantes (reportados):** el repositorio no incluye `.env.example`, `scripts/db-reset.sh` ni `docs/HITO0.md`. No se crearon porque no son archivos propios de esta tarea (ver "Dudas anotadas" más abajo). El README los referencia tal como los define la especificación, pero sus valores reales quedan como "POR COMPLETAR".

## Variables de entorno (.env)

Las variables esperadas por la aplicación son las de `.env.example` (archivo faltante; valores mostrados como referencia desde `docs/init.md` §4 y `.env` local):

| Variable | Descripción | Valor de ejemplo |
|---|---|---|
| `APP_ENV` | Entorno de ejecución: `local`, `testing` o `production` | `local` |
| `DB_HOST` | Servidor de base de datos | `127.0.0.1` |
| `DB_PORT` | Puerto de base de datos | `3306` |
| `DB_NAME` | Nombre de la base de datos | `api_panaderia` |
| `DB_USER` | Usuario de base de datos | `root` |
| `DB_PASS` | Contraseña de base de datos | (secreto, solo en `.env`) |
| `JWT_SECRET` | Secreto JWT, mínimo 32 caracteres aleatorios | (secreto, solo en `.env`) |
| `JWT_TTL_HORAS` | Vigencia del token JWT en horas | `8` |
| `CORS_ORIGIN` | Origen(es) permitidos por CORS (separados por coma) | `http://localhost` |
| `BASE_INICIAL_CAJA` | Base inicial de la caja en COP | `200000` |
| `DIAG_CLAVE` | Clave de acceso temporal a `public/diag.php` | `diag_local_2026` |

> La tabla de variables se completa con los valores definitivos de `.env.example` una vez exista ese archivo (pendiente).

## Despliegue en alwaysData

Sigue `docs/HITO0.md` (documento faltante; ver "Dudas anotadas"). Resumen del flujo definido en `TAREAS.md` (T0.1 y T1.5):

1. Crear el sitio y la base de datos en el panel de alwaysData, apuntando la raíz del sitio (*Document Root*) a la carpeta `public/`; guardar credenciales solo en `.env` (fuera de `public/`).
2. Verificar: versión de PHP elegida en el panel, extensiones (`pdo_mysql`, `mbstring`, `bcmath`) y si la cabecera `Authorization` llega a PHP.
3. Ejecutar `database/esquema_panaderia.sql` en la base del hosting (ya aplicados los cambios de `CAMBIOS-0.4.md`; verifica que los CHECK se apliquen).
4. Desplegar el esqueleto: `POST /auth/login`, `GET /auth/me` y Swagger UI.
5. Confirmar contra la URL pública: login con los 3 usuarios de prueba, `GET /auth/me` con token (200) y sin token (401), Swagger con "Authorize" funcionando, `GET /.env` → 403/404 y HTTPS activo.
6. Borrar cualquier script de diagnóstico (`diag.php`) antes de entregar.

## URL de la API y de Swagger

Con la raíz del sitio apuntando a `public/`, las rutas responden directamente en la raíz del dominio (sin prefijo `/api`, por ejemplo `https://beharry.alwaysdata.net/auth/login`):

| Recurso | URL |
|---|---|
| API base | `https://beharry.alwaysdata.net` |
| Swagger UI | `https://beharry.alwaysdata.net/swagger/index.html` |

## Usuarios de prueba por rol

Tomados de `database/esquema_panaderia.sql` (usuarios de la base de datos; referenciados por `database/datos_prueba.sql` para el escenario de demostración):

| Rol | `nombre_usuario` | Contraseña | Estado |
|---|---|---|---|
| administrador | `admin` | ver `database/esquema_panaderia.sql` (hash bcrypt) | activo |
| empleado | `empleado` | ver `database/esquema_panaderia.sql` (hash bcrypt) | activo |
| panadero | `panadero` | ver `database/esquema_panaderia.sql` (hash bcrypt) | activo |

Los hashes están en `database/esquema_panaderia.sql` (líneas con `INSERT INTO usuarios`). Las contraseñas exactas no se inventan ni se publican; se verifican con `password_verify()` en el hito 1 (init.md §8, notas de verificación). Antes de producción deben cambiarse (CAMBIOS-0.4.md, punto 11).

## Supuestos declarados

Tomados de `init.md`, `CAMBIOS-0.4.md` y la sección 1 de `TAREAS.md`:

1. Plan de alwaysData para uso **no lucrativo** (init.md §3): sirve para la entrega académica; si el negocio opera con la API, ya es uso lucrativo y requiere plan de pago.
2. Recursos limitados del plan Free: 256 MB de RAM, 1/4 de CPU y base de datos del orden de 100 MB (init.md §3).
3. Las copias automáticas del hosting son de solo **3 días rodantes**; se mantiene un `mysqldump` propio guardado fuera del hosting (init.md §3).
4. Nunca Docker, ni Render/TiDB (sustituidos por alwaysData) (init.md §3, CAMBIOS-0.4.md fila 13).
5. Las restricciones CHECK dependen de la versión de MySQL/MariaDB (en MySQL 5.7 se aceptan pero se ignoran); la API valida precios, stock, mesa 0-5 y cantidades por su cuenta (CAMBIOS-0.4.md, notas de esquema).
6. `JWT HS256` con secreto `≥ 32` caracteres solo en `.env` (rules.md §7).
7. `config.platform.php = 8.1.0`; no clases `readonly`, tipos DNF ni constantes tipadas (rules.md §1).
8. Las variantes se enlazan al producto base mediante `producto_base_id`; un solo nivel (CAMBIOS-0.4.md fila 1).
9. El reinicio de preparados solo ocurre en la primera apertura del día o con `reiniciar_preparados = true` (CAMBIOS-0.4.md filas 7, 9, 16).
10. Anular una venta de un día anterior **no** devuelve el stock de los productos preparados (RN-19, CAMBIOS-0.4.md filas 11, 16).
11. Un encargo con saldo cero se reclama sin pagos (RN-30, CAMBIOS-0.4.md fila 16).
12. Las tablas: `usuarios`, `productos`, `ingresos_stock`, `cajas`, `pedidos_encargo`, `ventas`, `detalle_venta`, `pagos`, `movimientos_stock` (9 tablas, esquema congelado).
13. No hay columna `ventas.origen`; `encargo_id IS NOT NULL` indica venta de encargo (CAMBIOS-0.4.md fila 2).
14. No existe ninguna ruta `DELETE`; nada se borra, se desactiva (`activo = 0`) o se anula (RNF-22, rules.md §6).
15. `login` sin correo no confirmado con el instructor (B-14, TAREAS.md §7.3): el único punto donde la entrega puede rechazarse por rúbrica.

## Limitaciones

- **Uso no lucrativo del plan Free:** siempreData permite el plan gratuito solo para uso personal o sin ánimo de lucro (init.md §3).
- **Recursos limitados:** 256 MB de RAM, 1/4 de CPU; listados paginados (máximo 100), consultas con índices y reportes calculados en SQL (init.md §3).
- **Copias de datos:** solo 3 días rodantes en el hosting; se recomienda `mysqldump` propio fuera del hosting (init.md §3, RNF-03).
- **Sin bloqueo de intentos de login:** riesgo aceptado y documentado (RNF-16); no se implementó bloqueo por intentos fallidos (exigiría otra tabla fuera del alcance).
- **Login sin correo:** no confirmado con el instructor (B-14); el sistema usa nombre de usuario y contraseña.

## Códigos de error y respuestas

Toda respuesta es JSON con `Content-Type: application/json; charset=utf-8` y formato uniforme:

```json
{ "ok": true,  "data": { ... } }
{ "ok": false, "error": { "codigo": "CAJA_CERRADA", "mensaje": "No hay una caja abierta.", "detalles": {} } }
```

Códigos HTTP principales (catálogo cerrado, rules.md §4):

| HTTP | Códigos |
|---|---|
| 400 | `JSON_INVALIDO` |
| 401 | `CREDENCIALES_INVALIDAS`, `TOKEN_INVALIDO`, `TOKEN_VENCIDO`, `USUARIO_INACTIVO` |
| 403 | `SIN_PERMISO` |
| 404 | `NO_ENCONTRADO`, `RUTA_NO_ENCONTRADA`, `CAJA_NO_ABIERTA` |
| 405 | `METODO_NO_PERMITIDO` |
| 409 | `USUARIO_DUPLICADO`, `ULTIMO_ADMINISTRADOR`, `PRODUCTO_DUPLICADO`, `CAJA_CERRADA`, `CAJA_YA_ABIERTA`, `VENTAS_PENDIENTES`, `STOCK_INSUFICIENTE`, `PRODUCTO_AGOTADO`, `STOCK_NEGATIVO`, `VENTA_NO_PENDIENTE`, `VENTA_YA_ANULADA`, `TRANSICION_INVALIDA`, `DUPLICADO`, `REFERENCIA_INVALIDA` |
| 413 | `CUERPO_DEMASIADO_GRANDE` |
| 422 | `VALIDACION`, `MESA_INVALIDA`, `MODALIDAD_INCOMPATIBLE`, `PRODUCTO_INACTIVO`, `CANTIDAD_INVALIDA`, `PAGOS_NO_PERMITIDOS`, `PAGO_INCOMPLETO`, `PAGO_INVALIDO`, `MOTIVO_OBLIGATORIO`, `PRODUCTO_BASE_INVALIDO`, `PRODUCTO_SIN_STOCK`, `ABONO_INVALIDO` |
| 500 | `ERROR_INTERNO` |
| 503 | `REINTENTAR` |

Los errores 500 solo devuelven `ERROR_INTERNO`; el detalle va al log (RNF-12). `VALIDACION` lleva `detalles = { campo: mensaje }` (rules.md §4).

## Documentación

- OpenAPI escrito a mano en YAML: `public/swagger/openapi.yaml` más `public/swagger/paths/<modulo>.yaml` (uno por módulo), referenciados con `$ref`.
- Swagger UI servido desde `public/swagger/` (copia local, sin depender de CDN).
- Cada ruta documenta: resumen, roles permitidos, parámetros, cuerpo con ejemplo, respuestas 2xx y todos los códigos de error del RF.

## Estructura de carpetas (resumen)

```
public/                # único directorio accesible desde la web
├── index.php          # front controller
├── .htaccess          # reescritura + cabecera Authorization intacta
└── swagger/           # Swagger UI + openapi.yaml + paths/*.yaml
src/
├── Core/              # Env, Db, Router, Request, Respuesta, HttpError, ErrorHandler, Dinero, Paginacion, Logger, Contenedor
├── Middleware/Auth.php
└── Modules/
    ├── Auth/
    ├── Usuarios/
    ├── Productos/
    ├── Stock/
    ├── Cajas/
    ├── Ventas/
    ├── Encargos/
    └── Reportes/
        ├── routes.php
        ├── XController.php
        ├── XService.php
        └── XRepository.php
database/
└── esquema_panaderia.sql
tests/
├── Auth/, Cajas/, Core/, Encargos/, Productos/, Reportes/, Stock/, Usuarios/, Ventas/
├── Transversal/
└── Soporte/           # TestCase base, Api helper, Fixtures, Concurrencia
docs/                  # init.md, RN.md, RNF.md, RF0x, CAMBIOS-0.4.md, PREGUNTAS.md
.env (no versionado), .env.example, composer.json, phpunit.xml, scripts/
```

Cada módulo posee sus rutas en `routes.php`, su documentación en `public/swagger/paths/<modulo>.yaml` y sus pruebas en `tests/<Modulo>/`. Ningún agente escribe fuera de los archivos que su tarea posee (rules.md §11).

## Dudas anotadas (esta tarea)

1. `docs/HITO0.md` no existe: no se confirmó la versión exacta de PHP, ni `pdo_mysql`/`mbstring`/`bcmath`, ni si `Authorization` llega a PHP, ni el layout de carpetas en alwaysData. Default conservador: PHP ≥ 8.1 (reglas.md), extensión `pdo_mysql` obligatoria.
2. `.env.example` no existe: la tabla de variables de entorno usa valores de referencia de `docs/init.md` §4 y `.env` local; faltan los valores definitivos.
3. `scripts/db-reset.sh` no existe: el README documenta su uso pero el script no se creó.
4. `docs/PREGUNTAS.md` registra un bug conocido de `tests/Encargos` (concurrencia `test_dos_reclamos_simultaneos`), propiedad del módulo T5.3, no de esta tarea.

## Verificación ejecutada para esta tarea

- Rama creada: `feat/T6.3-readme-supuestos`.
- Único archivo modificado: `README.md` (no se tocó código, esquema, RN, RF ni datos).
- Baseline de pruebas antes del cambio: `composer test` → 204 pruebas, 1 fallo conocido (`EncargosTest::test_dos_reclamos_simultaneos_uno_201_y_otro_409`, ya documentado en `docs/PREGUNTAS.md` y propiedad del módulo Encargos/T5.3). El cambio de README no afecta al código ni a las pruebas.
- Linters PHP no aplicables al README.
