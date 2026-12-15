# RF02 · Catálogo de productos

Módulo: `src/Modules/Productos`. Reglas: RN-20, RN-21, RN-22, RN-26.

## RF-02.1 Listar productos
- `GET /productos` · todos los roles
- Filtros opcionales: `categoria`, `modalidad`, `activo` (por defecto solo activos), `q` (texto en el nombre), `mesa` (0 a 5: devuelve solo lo vendible en esa mesa según su modalidad).
- Salida 200: lista con todos los campos del producto, incluido `producto_base_id`.

## RF-02.2 Consultar un producto
- `GET /productos/{id}` · todos los roles
- Errores: 404.

## RF-02.3 Crear producto
- `POST /productos` · administrador y panadero
- Entrada: `nombre`, `categoria`, `precio`, `unidad` (und|kg|lb), `modalidad` (mesa|llevar|ambas), `tipo_control` (stock|estado) y opcionales `producto_base_id`, `es_preparado`, `umbral_alerta`, `disponible`.
- Reglas:
  - `nombre` único (409 `PRODUCTO_DUPLICADO`).
  - `precio` mayor o igual que cero.
  - `es_preparado` y `umbral_alerta` solo con `tipo_control = stock`.
  - `producto_base_id` válido según RN-21 (422 `PRODUCTO_BASE_INVALIDO`).
  - El `stock` inicial siempre es 0; no se acepta en la entrada.
- Salida 201.

## RF-02.4 Actualizar producto
- `PUT /productos/{id}` · administrador y panadero
- Campos editables: `nombre`, `categoria`, `precio`, `modalidad`, `umbral_alerta`, `activo`, `producto_base_id`. `stock`, `es_preparado`, `unidad` y `tipo_control` se rechazan (RN-22).
- Un cambio de precio no altera ventas ya creadas (RN-14).
- Aceptación: cambiar el precio de un producto y consultar una venta anterior muestra el precio antiguo.

## RF-02.5 Marcar disponible o agotado
- `PATCH /productos/{id}/disponible` · todos los roles (`administrador`, `empleado`, `panadero`).
- Entrada: `{ "disponible": true | false }`. Solo aplica a productos con `tipo_control = estado`; sobre `tipo_control = stock` devuelve `422 OPERACION_INVALIDA`.
