# apiPanaderia

API REST para una panadería, cafetería y pastelería (proyecto ADSO · SENA). Gestiona la operación diaria del establecimiento: venta en mesa y para llevar (mesas 1–5 y para llevar mesa 0), pagos en efectivo, Bre-B, Nequi y Daviplata con pago mixto permitido, stock de productos (preparados y de camión), encargos de repostería con abono informativo, caja con base inicial de COP 200.000 y arqueo al cierre, y reportes de ventas y stock bajo para el administrador.

## Stack y requisitos

- **Lenguaje:** PHP `>= 8.1` puro, sin framework, estilo PSR-12 y `declare(strict_types=1)` en cada archivo (`config.platform.php = 8.1.0`).
- **Extensiones PHP:** `pdo_mysql` y `mbstring` (aritmética monetaria exacta implementada sin depender de `bcmath`).
- **Acceso a datos:** PDO con sentencias preparadas, sin ORM, sin conexiones persistentes, `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES = false`, `SET NAMES utf8mb4` y `SET time_zone = '-05:00'` en cada conexión.
- **Base de datos:** MySQL 5.7.8+/8.0 o MariaDB 10.2.3+, motor InnoDB, `utf8mb4`.
- **Dependencias (Composer 2.x):** `firebase/php-jwt` (JWT HS256 con vigencia configurable de 8 h) y `phpunit/phpunit` en desarrollo.

## Instalación y pruebas

1. Clonar el repositorio e instalar dependencias:

   ```bash
   composer install
   ```

2. Crear el archivo de entorno local a partir de la plantilla:

   ```bash
   cp .env.example .env
   ```

   Editar `.env` con las credenciales de la base local y un `JWT_SECRET` de al menos 32 caracteres aleatorios.

3. Cargar el esquema en la base de datos (y opcionalmente los datos de demostración):

   ```bash
   mysql -u root -p api_panaderia < database/esquema_panaderia.sql
   mysql -u root -p api_panaderia < database/datos_prueba.sql
   ```

4. Inicializar la base de pruebas (`panaderia_test` en `.env.testing`) y ejecutar PHPUnit:

   ```bash
   cp .env.testing.example .env.testing
   bash scripts/test-db.sh
   composer test
   ```

## Variables de entorno (`.env`)

| Variable | Descripción | Valor de ejemplo |
|---|---|---|
| `APP_ENV` | Entorno de ejecución (`local`, `testing` o `production`) | `local` |
| `DB_HOST` | Servidor de base de datos | `127.0.0.1` |
| `DB_PORT` | Puerto de base de datos | `3306` |
| `DB_NAME` | Nombre de la base de datos | `api_panaderia` |
| `DB_USER` | Usuario de base de datos | `root` |
| `DB_PASS` | Contraseña de base de datos | *(secreto en `.env`)* |
| `JWT_SECRET` | Secreto JWT HS256 (mínimo 32 caracteres aleatorios) | *(secreto en `.env`)* |
| `JWT_TTL_HORAS` | Vigencia del token JWT en horas | `8` |
| `CORS_ORIGIN` | Origen(es) permitidos por CORS separados por coma | `http://localhost` |
| `BASE_INICIAL_CAJA` | Base inicial por defecto de la caja en COP | `200000` |

## Despliegue y URLs

- Apuntar la raíz del sitio (*Document Root*) a la carpeta `public/` y mantener `.env` fuera de `public/`.
- Empaquetar para producción excluyendo archivos locales y secretos con `bash realeze/empaquetar.sh` (Linux) o `pwsh realeze/empaquetar.ps1` (Windows).

| Recurso | URL |
|---|---|
| API base | `https://beharry.alwaysdata.net/api` |
| Swagger UI | `https://beharry.alwaysdata.net/swagger/index.html` |

## Usuarios de prueba

Definidos en `database/esquema_panaderia.sql` con hash bcrypt (cambiar o desactivar antes de operar en producción):

| Rol | `nombre_usuario` | Estado |
|---|---|---|
| `administrador` | `admin` | activo |
| `empleado` | `empleado` | activo |
| `panadero` | `panadero` | activo |

## Respuestas y códigos de error

Toda respuesta usa `Content-Type: application/json; charset=utf-8` y estructura uniforme:

```json
{ "ok": true,  "data": { } }
{ "ok": false, "error": { "codigo": "CAJA_CERRADA", "mensaje": "No hay una caja abierta.", "detalles": { } } }
```

Los listados devuelven `{ "items": [...], "pagina": 1, "por_pagina": 20, "total": 0 }` (máximo 100 elementos por página).

| HTTP | Códigos |
|---|---|
| 400 | `JSON_INVALIDO` |
| 401 | `CREDENCIALES_INVALIDAS`, `TOKEN_INVALIDO`, `TOKEN_VENCIDO`, `USUARIO_INACTIVO` |
| 403 | `SIN_PERMISO` |
| 404 | `NO_ENCONTRADO`, `RUTA_NO_ENCONTRADA`, `CAJA_NO_ABIERTA` |
| 405 | `METODO_NO_PERMITIDO` |
| 409 | `USUARIO_DUPLICADO`, `ULTIMO_ADMINISTRADOR`, `PRODUCTO_DUPLICADO`, `CAJA_CERRADA`, `CAJA_YA_ABIERTA`, `VENTAS_PENDIENTES`, `STOCK_INSUFICIENTE`, `PRODUCTO_AGOTADO`, `STOCK_NEGATIVO`, `VENTA_NO_PENDIENTE`, `VENTA_YA_ANULADA`, `TRANSICION_INVALIDA`, `DUPLICADO`, `REFERENCIA_INVALIDA` |
| 413 | `CUERPO_DEMASIADO_GRANDE` |
| 422 | `VALIDACION`, `MESA_INVALIDA`, `MODALIDAD_INCOMPATIBLE`, `PRODUCTO_INACTIVO`, `CANTIDAD_INVALIDA`, `PAGOS_NO_PERMITIDOS`, `PAGO_INCOMPLETO`, `PAGO_INVALIDO`, `MOTIVO_OBLIGATORIO`, `PRODUCTO_BASE_INVALIDO`, `PRODUCTO_SIN_STOCK`, `OPERACION_INVALIDA`, `ABONO_INVALIDO` |
| 500 | `ERROR_INTERNO` |
| 503 | `REINTENTAR` |

## Documentación OpenAPI

- Especificación escrita a mano en `public/swagger/openapi.yaml` con definiciones modulares en `public/swagger/paths/*.yaml`.
- Swagger UI servido localmente desde `public/swagger/index.html` sin depender de CDN externos.

## Estructura del proyecto

```text
public/                # único directorio accesible desde la web (index.php, .htaccess, swagger/)
src/
├── Core/              # Contenedor, Db, Dinero, Env, ErrorHandler, HttpError, Jwt, Logger, Paginacion, Request, Respuesta, Router, Validador
├── Middleware/        # Auth.php
└── Modules/           # Auth, Usuarios, Productos, Stock, Cajas, Ventas, Encargos, Reportes
database/              # esquema_panaderia.sql y datos_prueba.sql
tests/                 # suites por módulo, Soporte/ y Transversal/
docs/                  # documentación funcional, reglas de negocio y auditoría
scripts/               # utilidades de base de pruebas y semilla
realeze/               # scripts de empaquetado para despliegue
.env.example           # plantilla de variables de entorno local/producción
.env.testing.example   # plantilla de variables de entorno para pruebas
```

## Limitaciones

- **Plan Free de alwaysData:** pensado para uso académico/no lucrativo con 256 MB de RAM, 1/4 de CPU y ~100 MB de base de datos.
- **Copias de respaldo:** el plan gratuito conserva copias rodantes de 3 días; mantener un `mysqldump` propio fuera del hosting.
- **Sin bloqueo por intentos fallidos de login:** riesgo documentado en `docs/RNF.md` (RNF-16).
- **Autenticación por usuario:** inicio de sesión con `nombre_usuario` y contraseña (sin correo).
