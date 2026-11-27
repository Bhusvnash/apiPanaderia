# RF04 · Caja

Módulo: `src/Modules/Cajas`. Reglas: RN-07 a RN-11, RN-35, RN-36. Roles: administrador y empleado.

## RF-04.1 Consultar la caja abierta
- `GET /cajas/actual`
- Salida 200: la caja abierta con base, quién y cuándo la abrió, y el efectivo esperado hasta el momento.
- Error: 404 `CAJA_NO_ABIERTA` si no hay ninguna.

## RF-04.2 Abrir caja
- `POST /cajas/abrir`
- Entrada (todo opcional): `{ base_inicial, reiniciar_preparados }`
  - `base_inicial`: por defecto 200000.
  - `reiniciar_preparados`: si se omite, se reinicia solo si es la primera caja del día; `true` fuerza el reinicio; `false` lo impide (RN-10).
- Efecto (transacción con bloqueo): verifica que no haya otra abierta, crea la caja y, según RN-10, reinicia los preparados con sus movimientos.
- Salida 201: la caja y `preparados_reiniciados: [{ producto_id, nombre, cantidad_descartada }]`.
- Errores: 409 `CAJA_YA_ABIERTA`, 422 `VALIDACION`.
- Aceptación:
  - La primera apertura del día con stock de pan 12 deja el pan en 0 y registra un movimiento `reinicio` de −12.
  - Cerrar y abrir otra caja el mismo día no toca el stock.
  - Con `reiniciar_preparados: true` en esa segunda apertura sí lo reinicia.

## RF-04.3 Cerrar caja
- `POST /cajas/cerrar`
- Entrada: `{ efectivo_contado }`
- Efecto: calcula `efectivo_esperado` y `diferencia` (RN-11) y cierra.
- Salida 200: base, efectivo esperado, contado, diferencia, totales por método de pago y cantidad de ventas pagadas y anuladas.
- Errores: 404 `CAJA_NO_ABIERTA`, 409 `VENTAS_PENDIENTES` (con la lista de ventas pendientes en `detalles`).
- Aceptación: base 200000 + efectivo cobrado 35000 + contado 235000 da diferencia 0.

## RF-04.4 Listar cajas
- `GET /cajas` · filtros: `estado`, `desde`, `hasta`; paginación.
