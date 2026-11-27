# Preguntas y defaults

- 2026-11-26 · T2.1 · El filtro `activo` en query llega como texto: se aceptan `0` y `1` (también el entero equivalente). En el cuerpo JSON, `activo` es booleano. Un valor distinto responde 422 `VALIDACION`.
- 2026-11-26 · T2.1 · `por_pagina` por encima de 100 se recorta a 100 con `Paginacion` del núcleo (no 422). Esta tarea no posee `Paginacion`.
- 2026-11-26 · T2.1 · La unicidad de `nombre_usuario` sigue el collation `utf8mb4_unicode_ci` del esquema (no distingue mayúsculas). El choque responde 409 `USUARIO_DUPLICADO`, no `DUPLICADO`.
- 2026-11-26 · T2.1 · `PUT` sin campos es válido (todos son opcionales) y devuelve el usuario sin cambios. `nombre_usuario`, aunque sea el mismo, responde 422.
- 2026-11-26 · T2.1 · No hay `GET /usuarios/{id}` ni `DELETE`. `DELETE /usuarios/{id}` responde 405 `METODO_NO_PERMITIDO`. `PUT /usuarios/0` no coincide con el parámetro entero y responde 404 `RUTA_NO_ENCONTRADA`.
- 2026-11-27 · T6.2 · `tests/Encargos/EncargosTest.php::test_dos_reclamos_simultaneos_uno_201_y_otro_409` genera un script PHP en `sys_get_temp_dir()` pero usa `__DIR__` (y la ruta absoluta `c:\xampp\php\php.exe`), por lo que el script falla antes de ejecutar la petición real (devuelve status 0). El helper transversal `Tests\Soporte\Concurrencia::enParalelo` sí arma rutas absolutas y barrera correcta. Se documenta como bug del módulo Encargos (T5.3); T6.2 no arregla módulos ajenos.
