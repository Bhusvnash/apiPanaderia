# Requisitos no funcionales (RNF)

Cada requisito tiene una métrica y una forma de verificarlo. La columna **Verificación** es la base de las pruebas: `T` = prueba automática, `M` = prueba manual contra la URL pública, `D` = revisión de documento o configuración.

Entorno: alwaysData, plan Free (256 MB de RAM, 1/4 de CPU, base de datos del orden de 100 MB, copias de 3 días). Las cifras del hosting se confirman en el hito 0 (`init.md` sección 3).

## Entrega y disponibilidad

| ID | Requisito | Métrica | Verif. |
|---|---|---|---|
| RNF-01 | La API y Swagger responden desde la URL pública. Es el criterio de aceptación de cada hito. | Tras cada hito, el recorrido de demostración se ejecuta contra la URL pública, no contra localhost. | M |
| RNF-02 | El servicio funciona con la configuración real del hosting: versión de PHP elegida en el panel, extensiones y cabecera `Authorization`. | Hito 0 aprobado: login, endpoint protegido y Swagger funcionan en público. | M |
| RNF-03 | Hay una copia propia de la base, independiente de las copias de 3 días del hosting. | Archivo `mysqldump` con fecha, guardado fuera del hosting, al cerrar cada hito y justo antes de la entrega. Restauración probada una vez en local. | M |
| RNF-04 | Todo el proyecto está en un repositorio Git, sin secretos. | `.env` en `.gitignore`; `.env.example` completo; un clon limpio se despliega siguiendo el README. | D |
| RNF-05 | El README declara el límite de uso del hosting. | Texto sobre uso no lucrativo, recursos limitados y copias de 3 días. | D |

## Seguridad

| ID | Requisito | Métrica | Verif. |
|---|---|---|---|
| RNF-06 | Contraseñas con `password_hash()` (bcrypt) y `password_verify()`. | Ninguna contraseña en claro en base, logs ni respuestas; mínimo 8 caracteres (RN-05). | T |
| RNF-07 | Secreto JWT y credenciales de la base solo en `.env`, fuera de `public/`. | Secreto de al menos 32 caracteres aleatorios; `GET /.env` desde la URL pública da 403 o 404. | M |
| RNF-08 | Todas las consultas usan sentencias preparadas con `EMULATE_PREPARES = false`. | Revisión: ninguna entrada concatenada en SQL. Prueba con `' OR 1=1 --` en login y filtros: sin efecto. | T, D |
| RNF-09 | Autenticación y autorización en cada ruta protegida, antes de leer o escribir. | Sin token: 401. Rol sin permiso: 403. Un caso por cada fila de la matriz de `RF01`. | T |
| RNF-10 | El JWT se valida por completo. | Se rechazan firma alterada, `alg` distinto de HS256 (incluido `none`), token vencido y usuario inactivo. | T |
| RNF-11 | HTTPS obligatorio. | Una petición por HTTP termina en HTTPS o se rechaza. | M |
| RNF-12 | Los errores 500 no exponen SQL, rutas ni trazas. | Con la base caída o una excepción forzada, la respuesta solo trae `ERROR_INTERNO`; el detalle va al log. | T |
| RNF-13 | Validación de entrada en la API: tipo, rango y longitud de cada campo. | Cada campo de cada ruta de escritura tiene prueba de valor inválido (422); no se depende de los CHECK de la base. | T |
| RNF-14 | Mensajes de autenticación que no filtran información. | Usuario inexistente, contraseña errónea y usuario inactivo devuelven cuerpos idénticos (RN-01). | T |
| RNF-15 | CORS restringido si hay cliente JS en otro origen. | Nunca `*` junto con credenciales; el origen permitido sale de `.env`. | D |
| RNF-16 | **Riesgo aceptado:** no hay bloqueo por intentos fallidos de login (exigiría otra tabla fuera del alcance). | Documentado en el README como limitación. | D |

## Integridad de datos

| ID | Requisito | Métrica | Verif. |
|---|---|---|---|
| RNF-17 | Las operaciones que tocan varias tablas son una sola transacción: crear venta, pagar, anular, abrir caja, reclamar encargo. | Si falla cualquier paso, no queda ningún cambio (prueba forzando el fallo en el último paso). | T |
| RNF-18 | Stock sin condiciones de carrera. | Dos descuentos simultáneos sobre stock 1: uno tiene éxito y el otro devuelve 409, nunca stock negativo (RN-36). | T |
| RNF-19 | Una sola caja abierta, incluso con aperturas simultáneas. | Dos `POST /cajas/abrir` concurrentes: una 201 y otra 409 (RN-08). | T |
| RNF-20 | Importes sin `float`. | Totales de ventas con cantidades decimales (0,5 kg × 60.000) exactos al peso; sin errores de redondeo en sumas. | T |
| RNF-21 | Zona horaria de Colombia. | Cada conexión ejecuta `SET time_zone = '-05:00'`; una venta creada a las 23:30 locales cae en el día local y no en el siguiente (RN-35). | T |
| RNF-22 | Nada se borra. | No existe ninguna ruta `DELETE`; usuarios y productos se desactivan; ventas se anulan. | D |
| RNF-23 | `productos.stock` coincide con la suma de sus movimientos. | Tras cualquier secuencia de pruebas, la diferencia es 0 (RN-25). | T |

## Rendimiento y recursos

| ID | Requisito | Métrica | Verif. |
|---|---|---|---|
| RNF-24 | Respuesta ágil con el volumen de un local pequeño en el plan Free. | Operaciones normales con p95 menor que 1 s; reportes menores que 2 s con 10.000 ventas de prueba. Se mide con la API ya desplegada y «caliente». | M |
| RNF-25 | Los listados son paginados. | `por_pagina` por defecto 20 y máximo 100; ninguna ruta devuelve tablas completas. | T |
| RNF-26 | Los reportes se calculan en SQL con índices. | Revisión de `EXPLAIN` de las consultas de reportes: sin recorrido completo de `ventas` por filtro de fecha (existe `idx_ventas_creado_en`). | D |
| RNF-27 | Cuerpo de petición limitado. | Un JSON de más de 1 MB se rechaza con 400/413. | T |
| RNF-28 | La base cabe en el límite del plan. | Tamaño con datos de prueba menor que el 50 % del espacio de base de datos del plan. | M |

## Mantenibilidad, documentación y observabilidad

| ID | Requisito | Métrica | Verif. |
|---|---|---|---|
| RNF-29 | Estructura modular por feature con capas Controller, Service y Repository. | Cero SQL fuera de los repositorios y cero reglas de negocio en controladores (revisión de código). | D |
| RNF-30 | Contrato OpenAPI completo, servido con Swagger UI. | Cada ruta documentada con roles, cuerpo, respuestas y códigos de error; el login funciona desde el botón «Authorize» de Swagger. | M |
| RNF-31 | README completo. | Instalación, variables de entorno, usuarios de prueba, supuestos declarados (`init.md`, `CAMBIOS-0.4.md`) y limitaciones. | D |
| RNF-32 | Registro de errores sin datos sensibles. | `storage/logs` con fecha, ruta, id de usuario y excepción; nunca contraseñas ni tokens. Los errores de PHP salen además en `~/admin/logs/php/php.log`. | D |
| RNF-33 | Compatibilidad con el entorno. | El código usa solo funciones de la versión de PHP elegida en el hito 0. | D |
| RNF-34 | Respuestas con formato uniforme. | Toda respuesta cumple `{ ok, data }` o `{ ok, error: { codigo, mensaje, detalles } }` con `Content-Type: application/json; charset=utf-8`. | T |
