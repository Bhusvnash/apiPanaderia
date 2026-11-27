# Rendimiento y capacidad (T6.2 · RNF-24, RNF-26, RNF-28)

Mediciones locales ejecutadas el **2026-11-26** tras poblar **10.000 ventas pagadas** (con sus líneas en `detalle_venta` y `pagos`) mediante `scripts/seed-10k.php` sobre MariaDB/MySQL local (`panaderia_test`, PHP 8.4.27).

> **Nota:** conforme a `T6.2` y `T6.5`, la medición con la API desplegada y «caliente» contra la URL pública (RNF-01, RNF-24) se repetirá en la tarea **T6.5**.

---

## 1. Tamaño de la base de datos (RNF-28)

| Métrica | Valor medido | Límite RNF-28 (< 50 % de ~100 MB) |
|---|---|---|
| Filas en `ventas` | 10.000 | — |
| Tamaño total (`data_length + index_length`) | **6.031 MB** | Cumple (~6,0 % del plan Free) |

---

## 2. Latencia p50 / p95 / máx. con 10.000 ventas (RNF-24)

Muestreo de **30 ejecuciones por operación** en proceso a través del `Router` (sin latencia de red pública):

| Operación | p50 (ms) | p95 (ms) | Máx (ms) | Umbral RNF-24 |
|---|---:|---:|---:|---|
| `GET /productos` | 1.43 | 3.41 | 7.60 | < 1.000 ms |
| `GET /ventas` | 12.55 | 17.71 | 18.85 | < 1.000 ms |
| `POST /ventas` | 4.18 | 4.94 | 7.67 | < 1.000 ms |
| `GET /reportes/ventas?periodo=mes&fecha=2026-11-15` | 31.65 | 54.13 | 56.45 | < 2.000 ms |
| `GET /reportes/producto-mas-vendido?periodo=mes&fecha=2026-11-15` | 16.51 | 22.43 | 23.11 | < 2.000 ms |
| `GET /reportes/stock-bajo` | 1.18 | 2.51 | 7.25 | < 2.000 ms |

---

## 3. Análisis `EXPLAIN` de los reportes (RNF-26)

| Consulta (`ReportesRepository`) | Tabla principal | Tipo de acceso (`type`) | Índice usado (`key`) | Filas estimadas | Observación |
|---|---|---|---|---:|---|
| `resumenVentas` | `ventas v` | `ref` | `idx_ventas_estado_mesa` | 5.071 | Sin full table scan (`Using index condition; Using where`). |
| `ventasPorDia` | `ventas v` | `ref` | `idx_ventas_estado_mesa` | 5.071 | Sin full table scan; `Using temporary; Using filesort` sobre el subconjunto filtrado. |
| `ventasPorMetodo` | `ventas v` → `pagos pg` | `ref` → `ref` | `idx_ventas_estado_mesa` / `idx_pagos_venta` | 5.071 / 1 | Join indexado por `venta_id`. |
| `masVendidosPorUnidad` | `productos p` → `detalle_venta dv` → `ventas v` | `ALL` (11 filas) → `ref` → `eq_ref` | `PRIMARY` / `idx_detalle_producto` / `PRIMARY` | 11 / 1 / 1 | Sin full table scan en `detalle_venta` ni en `ventas`. |
| `stockBajo` | `productos` | `ALL` | `NULL` | 11 | Tabla maestra pequeña (catálogo). |
