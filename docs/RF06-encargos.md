# RF06 · Encargos de repostería

Módulo: `src/Modules/Encargos`. Reglas: RN-07, RN-27 a RN-31. Depende de Ventas y Cajas.

## RF-06.1 Registrar un encargo
- `POST /encargos` · administrador y empleado
- Entrada: `{ nombre_cliente, telefono?, producto_id, nota?, entrega_en, precio_total, abono }`
- Reglas: producto activo; `entrega_en` en el futuro; `0 ≤ abono ≤ precio_total` (RN-28). Estado inicial `en_espera`.
- Errores: 422 `ABONO_INVALIDO`, `PRODUCTO_INACTIVO`, `VALIDACION`.
- Aceptación: un abono mayor que el precio total es rechazado; un abono de 0 es válido.

## RF-06.2 Listar encargos
- `GET /encargos` · todos los roles
- Filtros: `estado`, `desde`, `hasta` (sobre `entrega_en`). Orden por `entrega_en` ascendente. El panadero usa esta lista para saber qué preparar (no hay notificaciones, A-4).

## RF-06.3 Consultar un encargo
- `GET /encargos/{id}` · todos los roles. Incluye el id de la venta si ya fue reclamado.

## RF-06.4 Cambiar estado
- `PATCH /encargos/{id}/estado` · entrada `{ "estado": "listo" | "cancelado" }`
- `listo`: administrador y panadero. `cancelado`: administrador y empleado (RN-27, RN-31).
- Errores: 403 si el rol no corresponde a esa transición, 409 `TRANSICION_INVALIDA`.
- Aceptación: el panadero recibe 403 al intentar cancelar; un encargo reclamado no puede cancelarse.

## RF-06.5 Reclamar y cobrar el saldo
- `POST /encargos/{id}/reclamar` · administrador y empleado
- Entrada: `{ "pagos": [ { metodo, monto, recibido?, referencia? } ] }` (vacío si el saldo es 0, RN-30).
- Efecto (transacción con bloqueo del encargo): crea la venta de mesa 0 por el saldo, sin movimiento de stock, con sus pagos; el encargo pasa a `reclamado`.
- Salida 201: la venta creada.
- Errores: 409 `CAJA_CERRADA`, 409 `TRANSICION_INVALIDA`, 422 `PAGO_INCOMPLETO`.
- Aceptación:
  - Encargo de 80000 con abono de 30000 genera una venta de 50000; el arqueo suma solo 50000 si se pagó en efectivo.
  - Reclamarlo dos veces falla.
  - El stock de ningún producto cambia.
