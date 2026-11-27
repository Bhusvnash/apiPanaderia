# RF01 · Autenticación y usuarios

Módulos: `src/Modules/Auth`, `src/Modules/Usuarios`. Reglas: RN-01 a RN-06. Formato de respuesta y códigos: `init.md` sección 5.

## Matriz de permisos (aplica a toda la API)

| Acción | Administrador | Empleado | Panadero |
|---|:-:|:-:|:-:|
| Gestionar usuarios | Sí | No | No |
| Consultar productos | Sí | Sí | Sí |
| Crear productos y cambiar precios | Sí | No | Sí |
| Consultar stock; registrar ingresos, tandas y ajustes | Sí | Sí | Sí |
| Abrir y cerrar caja | Sí | Sí | No |
| Crear ventas, cobrar y consultar ventas | Sí | Sí | No |
| Anular ventas | Sí | No | No |
| Registrar, reclamar y cancelar encargos | Sí | Sí | No |
| Consultar encargos | Sí | Sí | Sí |
| Marcar un encargo como «listo» | Sí | No | Sí |
| Ver reportes | Sí | No | No |

## RF-01.1 Iniciar sesión
- `POST /auth/login` · público
- Entrada: `{ "nombre_usuario": "admin", "password": "..." }`
- Salida 200: `{ token, tipo: "Bearer", expira_en, usuario: { id, nombre_usuario, rol } }`
- Errores: 401 `CREDENCIALES_INVALIDAS` (RN-01), 422 `VALIDACION` si falta un campo.
- Aceptación:
  - Con las credenciales de prueba de cada rol devuelve un token válido.
  - Usuario inactivo, inexistente y contraseña errónea devuelven exactamente el mismo cuerpo.

## RF-01.2 Consultar la sesión
- `GET /auth/me` · todos los roles
- Salida 200: `{ id, nombre_usuario, rol }` (leído de la base, RN-03).
- Errores: 401 `TOKEN_INVALIDO`, `TOKEN_VENCIDO`, `USUARIO_INACTIVO`.

## RF-01.3 Listar usuarios
- `GET /usuarios` · administrador
- Filtros opcionales: `rol`, `activo`.
- Salida 200: lista de `{ id, nombre_usuario, rol, activo }`. Nunca `password_hash`.

## RF-01.4 Crear usuario
- `POST /usuarios` · administrador
- Entrada: `{ nombre_usuario, password, rol }`
- Salida 201: el usuario creado (sin hash).
- Errores: 409 `USUARIO_DUPLICADO`, 422 `VALIDACION` (RN-05).

## RF-01.5 Actualizar usuario
- `PUT /usuarios/{id}` · administrador
- Entrada (todo opcional): `{ rol, activo, password }`. `nombre_usuario` no es editable.
- Errores: 404, 409 `ULTIMO_ADMINISTRADOR` (RN-06), 422.
- Aceptación: tras desactivar a un usuario, su token existente recibe 401 en la siguiente petición (RN-03).

## Criterios transversales
- Cualquier ruta protegida sin cabecera `Authorization` devuelve 401; con rol insuficiente, 403.
- Cada rol de prueba (`admin`, `empleado`, `panadero`) ve solo lo que la matriz permite.
