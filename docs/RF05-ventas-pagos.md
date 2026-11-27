# RF05 · Ventas y pagos

Módulo: `src/Modules/Ventas`. Reglas: RN-07, RN-12 a RN-19, RN-36. Roles: administrador y empleado; anular, solo administrador.

## RF-05.1 Crear una venta
- `POST /ventas`
- Entrada:
  ```json
  {
    "mesa": 3,
    "items": [ { "producto_id": 5, "cantidad": 4 }, { "producto_id": 1, "cantidad": 2 } ],
    "pagos": [ { "metodo": "efectivo", "monto": 5000, "recibido": 10000 } ]
  }
  ```
  `pagos` es obligatorio con `mesa = 0` y se rechaza con mesa 1 a 5 (RN-12).
- Efecto (una transacción): valida caja abierta, mesa, modalidad, productos activos y disponibles; copia precios; calcula total; descuenta stock con movimientos `venta`; si es mesa 0 registra los pagos y deja la venta `pagada`.
- Salida 201: la venta completa (cabecera, líneas, pagos y vuelto). Es el «comprobante» del MVP (G-3).
- Errores: 409 `CAJA_CERRADA`, 409 `STOCK_INSUFICIENTE`, 409 `PRODUCTO_AGOTADO`, 422 `MESA_INVALIDA`, `MODALIDAD_INCOMPATIBLE`, `PRODUCTO_INACTIVO`, `CANTIDAD_INVALIDA`, `PAGOS_NO_PERMITIDOS`, `PAGO_INCOMPLETO`.
- Aceptación:
  - Una venta de mesa 2 con café para llevar es rechazada.
  - Una venta con dos líneas donde la segunda no tiene stock no descuenta la primera (todo o nada).
  - El cliente no puede alterar el total enviando un precio.

## RF-05.2 Listar ventas
- `GET /ventas` · filtros: `estado`, `mesa`, `caja_id`, `desde`, `hasta`, paginación.
- Uso típico: `?estado=pendiente&mesa=3` para ver lo pendiente de una mesa.

## RF-05.3 Consultar una venta
- `GET /ventas/{id}` · cabecera, líneas con producto, pagos, usuario y datos de anulación si los hay.

## RF-05.4 Cobrar una venta pendiente
- `POST /ventas/{id}/pagos`
- Entrada: `{ "pagos": [ { metodo, monto, recibido?, referencia? } ] }`
- Efecto: valida RN-16; la venta pasa a `pagada` con `pagado_en`.
- Errores: 404, 409 `VENTA_NO_PENDIENTE`, 409 `CAJA_CERRADA`, 422 `PAGO_INCOMPLETO`, `PAGO_INVALIDO`.
- Aceptación:
  - Total 12000 con efectivo 5000 + Nequi 7000 es válido (pago mixto).
  - Total 12000 con efectivo 5000 + Nequi 6000 es rechazado y la venta sigue pendiente.
  - Efectivo con `recibido` 20000 y `monto` 12000 devuelve vuelto 8000.

## RF-05.5 Anular una venta
- `POST /ventas/{id}/anular` · solo administrador
- Entrada: `{ "motivo": "..." }` obligatorio.
- Efecto (transacción): estado `anulada`, usuario, fecha y motivo; devuelve stock según RN-19.
- Errores: 403, 404, 409 `VENTA_YA_ANULADA`, 422 `MOTIVO_OBLIGATORIO`.
- Aceptación:
  - Una venta anulada desaparece de reportes y del efectivo esperado de la caja abierta.
  - Anular una venta de ayer con pan no devuelve pan al stock de hoy.
