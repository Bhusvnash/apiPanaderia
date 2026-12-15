# RF07 · Reportes

Módulo: `src/Modules/Reportes`. Reglas: RN-26, RN-32, RN-33, RN-34, RN-35. Solo administrador. Solo lectura.

## RF-07.1 Ventas por período
- `GET /reportes/ventas?periodo=semana|mes&fecha=AAAA-MM-DD`
- Salida 200:
  ```json
  {
    "periodo": "semana", "desde": "2026-11-23", "hasta": "2026-11-29",
    "total": "1250000.00", "cantidad_ventas": 84,
    "por_dia": [ { "fecha": "2026-11-23", "total": "180000.00", "ventas": 12 } ],
    "por_metodo": [ { "metodo": "efectivo", "total": "700000.00" } ]
  }
  ```
- Considera solo ventas pagadas; las de encargo aportan el saldo (RN-32).
- Errores: 422 si `periodo` no es `semana` ni `mes` o la fecha es inválida.
- Aceptación: anular una venta pagada reduce el total del reporte en su valor.

## RF-07.2 Producto más vendido
- `GET /reportes/producto-mas-vendido?periodo=semana|mes&fecha=...&limite=5`
- Salida: por unidad (`und`, `kg`, `lb`), lista de `{ producto_base_id, nombre, unidades, valor }` ordenada por unidades descendente (RN-34).
- Aceptación: café en mesa y café para llevar suman bajo el mismo producto base.

## RF-07.3 Stock bajo
- `GET /reportes/stock-bajo`
- Salida: productos activos con control por stock, umbral definido y `stock <= umbral_alerta`, con `stock` y `umbral_alerta` (RN-26).
- Aceptación: pan con umbral 15 y stock 15 aparece; con 16 no; empanada sin umbral nunca aparece.
