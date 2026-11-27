# Auditoría independiente (T6.4)

Fecha: **2026-11-27**  
Alcance: revisión estática y de pruebas sobre `src/`, `tests/`, `public/` y `docs/` conforme a `.agents/rules.md` y `.agents/task/TAREAS.md` (T6.4).

---

## 1. Resumen ejecutivo

- **Hallazgos P0 (bloqueantes):** 0
- **Hallazgos P1 (importantes):** 2 (ambos en pruebas de concurrencia de módulos: `EncargosTest` y `CajasTest`)
- **Hallazgos P2 (menores / mejoras):** 3

El código de producción (`src/`) cumple estrictamente las reglas de arquitectura, seguridad, dinero sin `float`, ausencia de rutas/sentencias `DELETE`, `declare(strict_types=1);` y compatibilidad con PHP 8.1.

---

## 2. Verificación de reglas y prohibiciones (`rules.md` §13 y T6.4)

| Criterio | Resultado | Evidencia |
|---|---|---|
| Sin `float` en dinero | **Cumple** | `is_float()` solo aparece en `src/Core/Dinero.php:51` y `src/Core/Validador.php:170` para validar/normalizar entradas, nunca en cálculos. |
| Sin SQL en controladores | **Cumple** | 0 coincidencias de `Db::`, `prepare()`, `query()`, `exec()` o SQL en `src/Modules/*/*Controller.php`. |
| Sin rutas ni sentencias `DELETE` (RNF-22) | **Cumple** | 0 rutas `DELETE` y 0 `DELETE FROM` en `src/`. |
| Sin secretos en código | **Cumple** | `JWT_SECRET` se lee vía `Env::requerir()` (`src/Core/Jwt.php:103`); `Logger.php` redacta `password_hash`. |
| Capas y dependencias (`rules.md` §3) | **Cumple** | Todos los `*Service.php` llaman solo a su propio repositorio y a servicios autorizados vía `Contenedor::get()`. |
| Compatibilidad PHP 8.1 (RNF-33) | **Cumple** | 0 usos de `readonly class` u otra sintaxis exclusiva de 8.2+; 100 % de archivos en `src/` declaran `declare(strict_types=1);`. |

---

## 3. Matriz RN → Pruebas (37 reglas)

- **Reglas con cobertura explícita en nombres/comentarios de pruebas:** `RN-01` a `RN-22`, `RN-24`, `RN-26` a `RN-30`, `RN-32`, `RN-34` a `RN-37`.
- **Reglas cubiertas funcionalmente sin etiqueta literal en el nombre del método:**
  - `RN-23` / `RN-25`: verificadas en `tests/Transversal/IntegridadYFormatoTest.php::test_RNF23_stock_igual_a_suma_de_movimientos_tras_secuencia_larga`, `tests/Stock/StockTest.php` y `tests/Ventas/VentasTest.php`.
  - `RN-31`, `RN-33`: cubiertas en `tests/Reportes/ReportesTest.php`.

---

## 4. Hallazgos detallados

### P1 (para corrección por el dueño del módulo)
1. **`tests/Encargos/EncargosTest.php:509` (`test_dos_reclamos_simultaneos_uno_201_y_otro_409`)**  
   - **Problema:** falla devolviendo `[0, 0]` en lugar de `[201, 409]` porque el script temporal en `sys_get_temp_dir()` usa `__DIR__` y ruta fija.  
   - **Dueño:** T5.3 (Encargos).
2. **`tests/Cajas/CajasTest.php:209` (`test_RNF19_dos_aperturas_simultaneas_uno_201_y_otro_409`)**  
   - **Problema:** bajo contención real de InnoDB en `POST /cajas/abrir`, una transacción puede recibir deadlock/lock-wait (`1213`/`1205`) traducido a `503 REINTENTAR` (`[201, 503]`). La invariante de una sola caja abierta se mantiene.  
   - **Dueño:** T3.2 (Cajas).

### P2 (menores)
1. **Andamio T5.1 en `VentasService::liberarEncargo` y `EncargosService::liberarPorAnulacion`:** `VentasService` aún conserva la comprobación defensiva si `EncargosService` no estuviera registrado, y `liberarPorAnulacion` pasa a `listo` sin verificar que el estado previo fuera `reclamado`.
2. **Archivos de entorno/documentación referenciados en `README.md`:** faltan `.env.example`, `scripts/db-reset.sh` y `docs/HITO0.md`.
3. **Advertencias menores en OpenAPI:** 6 warnings en Redocly CLI (`operationId` en `auth.yaml`/`usuarios.yaml` y `license.url` en `openapi.yaml`), sin errores de esquema.
