# RF03 · Stock

Módulo: `src/Modules/Stock`. Reglas: RN-22 a RN-26, RN-36. Los tres roles pueden usar todas las rutas.

## RF-03.1 Registrar un ingreso
- `POST /stock/ingresos`
- Entrada: `{ producto_id, tipo: "proveedor"|"tanda", cantidad, costo_unitario?, proveedor?, fecha_vencimiento? }`
- Efecto: crea el ingreso, suma `cantidad` al stock y deja un movimiento `ingreso`, todo en una transacción.
- Errores: 404 producto, 422 `PRODUCTO_SIN_STOCK` (el producto es de control por estado), 422 `VALIDACION`.
- Aceptación:
  - Registrar 20 empanadas con stock 5 deja stock 25 y un movimiento `+20`.
  - Los campos de costo, proveedor y vencimiento ausentes no impiden el registro.

## RF-03.2 Consultar ingresos
- `GET /stock/ingresos` · filtros: `producto_id`, `tipo`, `desde`, `hasta`.
- Salida: lista paginada (`pagina`, `por_pagina`), del más reciente al más antiguo.

## RF-03.3 Ajuste manual
- `POST /stock/ajustes`
- Entrada: `{ producto_id, cantidad (con signo, distinta de 0), nota }`
- Errores: 409 `STOCK_NEGATIVO`, 422.
- Aceptación: un ajuste de −3 sobre stock 2 falla y no cambia nada.

## RF-03.4 Consultar movimientos
- `GET /stock/movimientos` · filtros: `producto_id`, `tipo`, `desde`, `hasta`, paginación.
- Salida: movimientos con signo, usuario, venta o ingreso de origen, nota y fecha.
- Aceptación: la suma de los movimientos de un producto desde su creación es igual a su `stock` actual.

## RF-03.5 Reinicio de preparados
No tiene ruta propia: ocurre al abrir caja (RF-04.2, RN-10) y deja movimientos `reinicio`.
