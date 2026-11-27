# apiPanaderia · init

API REST para una panadería, cafetería y pastelería (proyecto ADSO · SENA). Este archivo es el punto de entrada: contexto, decisiones vigentes, estructura y orden de trabajo.

- Requisitos funcionales: `RF01` a `RF07`
- Reglas de negocio: `RN.md`
- Requisitos no funcionales: `RNF.md`
- Correcciones al Borrador 0.4: `CAMBIOS-0.4.md`

Base: Borrador 0.4 (24 nov 2026) más las decisiones del 26 nov 2026.

---

## 1. Contexto

Tarea del SENA: diseñar y construir una API REST en PHP y MySQL (PDO) para un establecimiento real cercano a la institución, con seguridad JWT por rol, documentación Swagger y despliegue en hosting gratuito.

**Condición de entrega (la que invalida todo):** se entrega URL de la API, URL de Swagger y un usuario de prueba por rol. Si la API no se puede consumir desde la URL entregada, el trabajo no se recibe.

Operación del negocio que la API debe cubrir:

- Venta en mesa (mesas 1 a 5) y para llevar (mesa 0). Cada pedido se paga por separado.
- Pagos en efectivo, Bre-B, Nequi y Daviplata; pago mixto permitido, parcial no.
- Stock de pan y fritos (preparados, se reinician cada día) y de productos de camión. Pasteles y bebidas solo con estado disponible o agotado.
- Encargos de repostería con abono informativo.
- Caja con base de COP 200.000 por defecto y arqueo al cierre.
- Reportes solo para el administrador: ventas por semana y mes, producto más vendido, stock bajo.

Roles: `administrador`, `empleado`, `panadero` (matriz en `RF01` y en el Borrador 0.4, sección 5).

## 2. Decisiones vigentes

| Tema | Decisión |
|---|---|
| Lenguaje | PHP puro, sin framework. Versión exacta según lo que confirme el hito 0 |
| Acceso a datos | PDO con consultas preparadas, sin ORM |
| Base de datos | MySQL/MariaDB de alwaysData, nueve tablas (`esquema_panaderia.sql`, con los cambios de `CAMBIOS-0.4.md`) |
| Hosting | alwaysData (plan Free). Reemplaza serv00 y Render + TiDB del Borrador 0.4 |
| Autenticación | JWT HS256, nombre de usuario y contraseña, sin correo |
| Arquitectura | Modular por feature, con capas Controller → Service → Repository |
| Respuestas y errores | Helpers genéricos (`Respuesta`, `HttpError`, `ErrorHandler`) |
| Documentación | OpenAPI en YAML escrito a mano + Swagger UI estático |
| JavaScript | Solo del lado del cliente y solo si hace falta |
| Alcance | 7 módulos y 30 rutas (31 si se aprueba la decisión abierta 1) |

## 3. Hosting: alwaysData

Lo que encontré (documentación del proveedor, su registro de cambios y reseñas). El plan Free cambió en junio de 2025, así que **confirma cada cifra en tu panel**.

- Plan Free: 1 GB de disco (antes 100 MB), 256 MB de RAM y 1/4 de CPU. El espacio para bases de datos es 1/10 del límite del plan, es decir, del orden de 100 MB.
- Gratuito sin límite de tiempo, pero **solo para uso personal o sin ánimo de lucro**: la documentación dice que no puede usarse con fines lucrativos.
- SSH incluido en todos los planes, HTTPS gratuito, versión de PHP y `php.ini` configurables por sitio desde el panel, OPcache activo por defecto.
- Desde junio de 2025 los errores de PHP se registran solos en `~/admin/logs/php/php.log`.
- Bases de datos MySQL/MariaDB y PostgreSQL, tareas programadas y copias automáticas diarias con **3 días rodantes** en el plan Free.

Lo que **no sé** y debe verificar el hito 0:

1. Motor y versión exactos de la base (MySQL o MariaDB, versión menor) y el host que se usa desde PHP. De ahí depende que los CHECK se apliquen.
2. Versión de PHP que vas a elegir y extensiones: `pdo_mysql`, `mbstring`, `bcmath`.
3. Si la cabecera `Authorization` llega a PHP o hay que reescribirla en `.htaccess` (o en la configuración del sitio).
4. Si existe una política de suspensión o borrado por inactividad en el plan Free. No la encontré, pero tampoco puedo descartarla: lee los términos.
5. Límites de peticiones. Hay una reseña de un usuario al que avisaron por exceder las permitidas; no sé el valor.

Consecuencias frente al Borrador 0.4, sección 3, D-1:

- Se descartan Docker, la validación TLS de TiDB y el apagado por inactividad de Render.
- Recursos pequeños (256 MB, 1/4 de CPU): listados paginados, consultas con índices y reportes calculados en SQL, no en PHP.
- Tres días de copias no bastan para un sistema de caja: se mantiene un `mysqldump` propio guardado fuera del hosting.
- Uso no lucrativo: sirve para la entrega académica. Si el negocio llegara a operar con esta API, ya sería uso lucrativo y requeriría un plan de pago. Déjalo escrito en el README.

## 4. Estructura de carpetas

```
apiPanaderia/
├── public/                    # lo único accesible desde la web
│   ├── index.php              # front controller
│   ├── .htaccess              # reescritura a index.php + Authorization intacta
│   └── swagger/               # index.html (Swagger UI) + openapi.yaml
├── src/
│   ├── Core/
│   │   ├── Env.php            # lee .env
│   │   ├── Db.php             # conexión PDO, time_zone, transaccion()
│   │   ├── Router.php
│   │   ├── Request.php        # método, ruta, JSON, cabeceras, usuario autenticado
│   │   ├── Respuesta.php      # ok(), creado(), error()
│   │   ├── HttpError.php      # excepción con status, código y detalles
│   │   ├── ErrorHandler.php   # traduce PDOException y Throwable a Respuesta
│   │   ├── Jwt.php            # emitir y validar HS256
│   │   └── Validador.php      # reglas de entrada reutilizables
│   ├── Middleware/
│   │   └── Auth.php           # requerirToken(), requerirRol(...)
│   └── Modules/
│       ├── Auth/
│       ├── Usuarios/
│       ├── Productos/
│       ├── Stock/
│       ├── Cajas/
│       ├── Ventas/
│       ├── Encargos/
│       └── Reportes/
│           ├── routes.php         # registra las rutas del módulo
│           ├── XController.php    # HTTP: lee entrada, llama al servicio, responde
│           ├── XService.php       # reglas RN y transacciones
│           └── XRepository.php    # SQL con PDO, nada más
├── database/
│   └── esquema_panaderia.sql
├── docs/                      # estos documentos
├── storage/logs/              # fuera de public, con permisos de escritura
├── tests/
├── .env                       # no se versiona
├── .env.example
├── .gitignore
└── composer.json              # solo autoload PSR-4 (y php-jwt si se decide usarlo)
```

Si alwaysData no permite apuntar el dominio a `public/`, se deja `public/` como contenido de `public_html` y el resto de carpetas un nivel arriba. Eso se confirma en el hito 0.

## 5. Convenciones de código

**Formato de respuesta**

```json
{ "ok": true,  "data": { } }
{ "ok": false, "error": { "codigo": "CAJA_CERRADA", "mensaje": "No hay una caja abierta.", "detalles": { } } }
```

**Códigos HTTP**

| Código | Uso |
|---|---|
| 200 / 201 | Éxito / creado |
| 400 | JSON ilegible |
| 401 | Sin token, token inválido o vencido, usuario inactivo |
| 403 | Rol sin permiso |
| 404 | No existe el recurso |
| 409 | La regla de negocio o el estado actual lo impiden (caja cerrada, stock insuficiente, duplicado) |
| 422 | La entrada no cumple el formato o los rangos |
| 500 | Error interno; el detalle va al log, nunca a la respuesta |

**Helpers**

- `Respuesta::ok($data, 200)`, `Respuesta::creado($data)`, `Respuesta::error($status, $codigo, $mensaje, $detalles = [])`. Siempre envían `Content-Type: application/json; charset=utf-8` y terminan la ejecución.
- `HttpError`: los servicios la lanzan; el front controller la captura y llama a `Respuesta::error`. Los controladores no construyen errores a mano.
- `ErrorHandler::desdePdo(PDOException)`: SQLSTATE 23000 con código 1062 → 409 `DUPLICADO`; 1451 y 1452 (claves foráneas) → 409 `REFERENCIA_INVALIDA`; 1213 y 1205 (interbloqueo, espera de bloqueo) → 503 `REINTENTAR`; cualquier otro → 500 `ERROR_INTERNO` con el mensaje real solo en `storage/logs`.
- `Db::transaccion(callable $fn)`: begin, ejecuta, commit; ante cualquier excepción hace rollback y la relanza.
- `Db::conectar()`: `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES = false`, sin conexión persistente, `SET NAMES utf8mb4` y `SET time_zone = '-05:00'`.

**Reglas de capas**

- El controlador no contiene SQL ni reglas de negocio.
- El repositorio no contiene reglas ni abre transacciones.
- La transacción la abre el servicio que orquesta. Cualquier cambio de `productos.stock` se hace en la misma transacción que su fila de `movimientos_stock`.
- Un servicio llama a otro servicio, nunca al repositorio de otro módulo.

**Dependencias entre módulos**

| Módulo | Llama a |
|---|---|
| Ventas | Productos, Stock, Cajas |
| Encargos | Ventas, Cajas, Productos |
| Cajas | Stock (reinicio de preparados), Ventas (consulta para el arqueo) |
| Reportes | solo lectura sobre Ventas y Productos |
| Auth, Usuarios, Productos, Stock | ninguno |

**Dinero y cantidades**

Nunca `float`. Los importes son `DECIMAL` en la base y `string` en PHP; los cálculos usan `bcmath` (si el hito 0 lo confirma) o aritmética entera escalada. Cantidades de unidad `und` son enteras; solo `kg` y `lb` admiten decimales.

## 6. Orden de construcción

| Hito | Contenido | Salida verificable |
|---|---|---|
| 0 | Despliegue en alwaysData: PHP, extensiones, `Authorization`, BD, esquema, front controller con `POST /auth/login`, un endpoint protegido y Swagger UI | Los tres desde la URL pública. Si falla, no se avanza |
| 1 | Núcleo (`Core`), Auth, Usuarios, Productos (RF01, RF02) | Los tres usuarios de prueba inician sesión y cada rol ve solo lo suyo |
| 2 | Stock y Caja (RF03, RF04) | Ingreso, tanda, ajuste, apertura con reinicio, cierre con arqueo |
| 3 | Ventas y pagos (RF05) | Venta de mesa y para llevar, pago mixto, anulación |
| 4 | Encargos (RF06) | Registro, estados y reclamo con cobro del saldo |
| 5 | Reportes y entrega (RF07) | Tres reportes, OpenAPI completo, README con supuestos |

## 7. Decisiones abiertas

Ninguna bloquea el hito 0. Las que tienen propuesta están redactadas en `RN.md`; marca cuáles aceptas.

1. **Quién marca un producto disponible o agotado.** La matriz solo permite editar productos al administrador y al panadero, pero el que sabe que se acabó el pastel es quien está en el mostrador. Propuesta: ruta 31 `PATCH /productos/{id}/disponible` para los tres roles. Sin ella, el empleado no puede hacerlo.
2. **Anulación de una venta de un día anterior.** Devolver stock de preparados después del reinicio inventa pan que no existe. Propuesta en RN-19.
3. **Encargo con saldo cero** (abono igual al precio total). Propuesta en RN-30.
4. **Definición de los reportes** (qué es «por semana», con qué criterio se ordena el más vendido). Propuesta en RN-33 y RN-34.
5. **Último administrador.** Propuesta en RN-06.
6. **JWT con librería o propio.** Recomendado `firebase/php-jwt`; uno propio es viable (HS256, `hash_equals`, validar `exp`) pero es la pieza donde un descuido es una falla de seguridad.
7. **Inicio de sesión sin correo (B-14).** Sigue siendo un supuesto: la tarea original pedía correo y nadie lo ha confirmado con el instructor. Es el único punto donde la entrega puede rechazarse por rúbrica y no por código.

## 8. Notas de verificación

- El script SQL trae tres hashes bcrypt de prueba. Verifica en el hito 1 con `password_verify` que corresponden a las contraseñas documentadas; no lo he podido comprobar.
- Antes de ejecutar el esquema en alwaysData aplica los cambios de `CAMBIOS-0.4.md` (quitar `ventas.origen` y los comentarios de TiDB).
