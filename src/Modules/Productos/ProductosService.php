<?php

declare(strict_types=1);

namespace App\Modules\Productos;

use App\Core\Contenedor;
use App\Core\Dinero;
use App\Core\HttpError;
use App\Core\Paginacion;
use App\Core\Request;
use App\Core\Validador;

final class ProductosService
{

    // =========================================================================
    // Contrato público (sección 4 de TAREAS.md)
    // =========================================================================

    /**
     * Devuelve un producto o lanza 404 NO_ENCONTRADO.
     *
     * @return array<string, mixed>
     */
    public function obtener(int $id): array
    {
        $fila = $this->repo()->buscarPorId($id);
        if ($fila === null) {
            throw new HttpError(404, 'NO_ENCONTRADO', 'Producto no encontrado.');
        }

        return $this->formatear($fila);
    }

    /**
     * Devuelve varios productos indexados por id. Ids inexistentes se omiten.
     *
     * @param array<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function obtenerVarios(array $ids, bool $bloquear = false): array
    {
        $idsUnicos = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
        if ($idsUnicos === []) {
            return [];
        }

        $filas = $this->repo()->buscarVariosPorIds($idsUnicos, $bloquear);
        $resultado = [];
        foreach ($filas as $fila) {
            $resultado[(int) $fila['id']] = $this->formatear($fila);
        }

        return $resultado;
    }

    // =========================================================================
    // Operaciones CRUD
    // =========================================================================

    /**
     * Lista paginada con filtros.
     *
     * @return array<string, mixed>
     */
    public function listar(Request $request): array
    {
        $filtros = $this->extraerFiltros($request);
        $pag     = Paginacion::desde($request);
        $repo    = $this->repo();

        $items = $repo->listar($filtros, $pag);
        $total = $repo->contarListar($filtros);

        $formateados = array_map(fn(array $f): array => $this->formatear($f), $items);

        return Paginacion::envolver($formateados, $total, $pag);
    }

    /**
     * Crea un producto. Devuelve el recurso recién creado.
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function crear(array $datos): array
    {
        // stock nunca se acepta en la entrada (RF-02.3)
        if (array_key_exists('stock', $datos)) {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                'stock' => 'El stock inicial no se puede establecer; siempre comienza en 0.',
            ]);
        }

        $validado = Validador::validar($datos, $this->reglasCrear());

        $this->validarReglasCampos($validado);
        $this->validarBase($validado['producto_base_id'] ?? null, null);

        $id = $this->guardarManejandoDuplicado(fn(): int => $this->repo()->insertar($validado));

        return $this->obtener($id);
    }

    /**
     * Actualiza un producto existente. Devuelve el recurso actualizado.
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    public function actualizar(int $id, array $datos): array
    {
        // Verificar que existe
        $repo = $this->repo();
        $actual = $repo->buscarPorId($id);
        if ($actual === null) {
            throw new HttpError(404, 'NO_ENCONTRADO', 'Producto no encontrado.');
        }

        // Campos prohibidos en PUT (RN-22)
        $prohibidos = ['stock', 'es_preparado', 'unidad', 'tipo_control'];
        $encontrados = array_intersect_key($datos, array_flip($prohibidos));
        if ($encontrados !== []) {
            $detalles = [];
            foreach (array_keys($encontrados) as $campo) {
                $detalles[$campo] = 'Este campo no se puede modificar.';
            }
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', $detalles);
        }

        $validado = Validador::validar($datos, $this->reglasActualizar());

        // Validar reglas de campos (precio ≥ 0, umbral_alerta solo con tipo_control = stock)
        // Para PUT el tipo_control viene del producto actual; unir para validar
        $efectivo = array_merge(
            ['tipo_control' => $actual['tipo_control']],
            $validado
        );
        $this->validarReglasCamposActualizar($efectivo);

        // Validar variante si se cambia producto_base_id
        if (array_key_exists('producto_base_id', $validado)) {
            $this->validarBase($validado['producto_base_id'], $id);
        }

        $this->guardarManejandoDuplicado(function () use ($repo, $id, $validado): void {
            $repo->actualizar($id, $validado);
        });

        return $this->obtener($id);
    }

    /**
     * Cambia disponible. Solo para tipo_control = 'estado' (H1 / RF-02.5).
     *
     * @return array<string, mixed>
     */
    public function cambiarDisponible(int $id, bool $disponible): array
    {
        $repo = $this->repo();
        $actual = $repo->buscarPorId($id);
        if ($actual === null) {
            throw new HttpError(404, 'NO_ENCONTRADO', 'Producto no encontrado.');
        }

        if ($actual['tipo_control'] === 'stock') {
            throw new HttpError(
                422,
                'OPERACION_INVALIDA',
                'Los productos con control por stock no pueden marcarse disponible manualmente.'
            );
        }

        $repo->actualizarDisponible($id, $disponible);

        return $this->obtener($id);
    }

    // =========================================================================
    // Helpers privados
    // =========================================================================

    /**
     * Reglas de validación para POST.
     *
     * @return array<string, mixed>
     */
    private function reglasCrear(): array
    {
        return [
            'nombre'           => ['tipo' => 'string', 'requerido' => true, 'max' => 100],
            'categoria'        => ['tipo' => 'string', 'requerido' => true, 'max' => 40],
            'precio'           => ['tipo' => 'dinero', 'requerido' => true, 'min' => '0'],
            'unidad'           => ['tipo' => 'enum', 'requerido' => true, 'valores' => ['und', 'kg', 'lb']],
            'modalidad'        => ['tipo' => 'enum', 'requerido' => true, 'valores' => ['mesa', 'llevar', 'ambas']],
            'tipo_control'     => ['tipo' => 'enum', 'requerido' => true, 'valores' => ['stock', 'estado']],
            'producto_base_id' => ['tipo' => 'int', 'nullable' => true, 'min' => 1],
            'es_preparado'     => ['tipo' => 'bool'],
            'umbral_alerta'    => ['tipo' => 'int', 'nullable' => true, 'min' => 0],
            'disponible'       => ['tipo' => 'bool'],
        ];
    }

    /**
     * Reglas de validación para PUT (sin campos prohibidos).
     *
     * @return array<string, mixed>
     */
    private function reglasActualizar(): array
    {
        return [
            'nombre'           => ['tipo' => 'string', 'min' => 1, 'max' => 100],
            'categoria'        => ['tipo' => 'string', 'min' => 1, 'max' => 40],
            'precio'           => ['tipo' => 'dinero', 'min' => '0'],
            'modalidad'        => ['tipo' => 'enum', 'valores' => ['mesa', 'llevar', 'ambas']],
            'umbral_alerta'    => ['tipo' => 'int', 'nullable' => true, 'min' => 0],
            'activo'           => ['tipo' => 'bool'],
            'producto_base_id' => ['tipo' => 'int', 'nullable' => true, 'min' => 1],
        ];
    }

    /**
     * Valida reglas de negocio que dependen de combinaciones de campos (POST).
     *
     * @param array<string, mixed> $datos
     */
    private function validarReglasCampos(array $datos): void
    {
        $tipoControl = $datos['tipo_control'] ?? '';
        $unidad      = $datos['unidad']       ?? 'und';

        // tipo_control=stock solo con unidad=und (ck_productos_stock_und)
        if ($tipoControl === 'stock' && $unidad !== 'und') {
            throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                'unidad' => 'Los productos con control por stock deben tener unidad "und".',
            ]);
        }

        // es_preparado y umbral_alerta solo con tipo_control=stock (RN-20)
        if ($tipoControl !== 'stock') {
            if (!empty($datos['es_preparado'])) {
                throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                    'es_preparado' => 'Solo aplica a productos con tipo_control "stock".',
                ]);
            }
            if (array_key_exists('umbral_alerta', $datos) && $datos['umbral_alerta'] !== null) {
                throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                    'umbral_alerta' => 'Solo aplica a productos con tipo_control "stock".',
                ]);
            }
        }
    }

    /**
     * Valida reglas de negocio para PUT (el tipo_control es el del producto actual).
     *
     * @param array<string, mixed> $efectivo  — merge de actual + validado
     */
    private function validarReglasCamposActualizar(array $efectivo): void
    {
        $tipoControl = $efectivo['tipo_control'] ?? '';

        // umbral_alerta solo con tipo_control=stock
        if ($tipoControl !== 'stock') {
            if (array_key_exists('umbral_alerta', $efectivo) && $efectivo['umbral_alerta'] !== null) {
                throw new HttpError(422, 'VALIDACION', 'Datos de entrada inválidos.', [
                    'umbral_alerta' => 'Solo aplica a productos con tipo_control "stock".',
                ]);
            }
        }
    }

    /**
     * Valida las reglas RN-21 para producto_base_id.
     *
     * @param int|null $baseId   — id propuesto como base (null = sin variante)
     * @param int|null $propioId — id del producto que se edita (null en creación)
     */
    private function validarBase(?int $baseId, ?int $propioId): void
    {
        if ($baseId === null) {
            return;
        }

        // No puede ser el mismo producto
        if ($propioId !== null && $baseId === $propioId) {
            throw new HttpError(422, 'PRODUCTO_BASE_INVALIDO', 'El producto base no puede ser el mismo producto.');
        }

        $repo = $this->repo();

        // La base debe existir
        $base = $repo->buscarPorId($baseId);
        if ($base === null) {
            throw new HttpError(422, 'PRODUCTO_BASE_INVALIDO', 'El producto base no existe.');
        }

        // La base no puede tener base propia (un solo nivel)
        if ($base['producto_base_id'] !== null) {
            throw new HttpError(422, 'PRODUCTO_BASE_INVALIDO', 'El producto base no puede ser a su vez una variante.');
        }

        // No se puede dar base a un producto que ya es base de otros
        if ($propioId !== null && $repo->estaUsadoComoBase($propioId)) {
            throw new HttpError(422, 'PRODUCTO_BASE_INVALIDO', 'Este producto ya es base de otras variantes y no puede convertirse en variante.');
        }
    }

    private function repo(): ProductosRepository
    {
        /** @var ProductosRepository */
        return Contenedor::get(ProductosRepository::class);
    }

    /**
     * Ejecuta una operación de escritura y traduce error 1062 a 409 PRODUCTO_DUPLICADO.
     *
     * @template T
     * @param callable(): T $operacion
     * @return T
     */
    private function guardarManejandoDuplicado(callable $operacion): mixed
    {
        try {
            return $operacion();
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new HttpError(409, 'PRODUCTO_DUPLICADO', 'Ya existe un producto con ese nombre.');
            }
            throw $e;
        }
    }

    /**
     * Extrae y normaliza los filtros de la petición.
     *
     * @return array<string, mixed>
     */
    private function extraerFiltros(Request $request): array
    {
        $filtros = [];
        $errores = [];

        $categoria = $request->query('categoria');
        if ($categoria !== null && $categoria !== '') {
            if (!is_string($categoria) || mb_strlen($categoria, 'UTF-8') > 40) {
                $errores['categoria'] = 'No puede superar 40 caracteres.';
            } else {
                $filtros['categoria'] = $categoria;
            }
        }

        $modalidad = $request->query('modalidad');
        if ($modalidad !== null && $modalidad !== '') {
            if (!is_string($modalidad) || !in_array($modalidad, ['mesa', 'llevar', 'ambas'], true)) {
                $errores['modalidad'] = 'Valor inválido. Permitidos: mesa, llevar, ambas.';
            } else {
                $filtros['modalidad'] = $modalidad;
            }
        }

        $q = $request->query('q');
        if ($q !== null) {
            if (!is_string($q)) {
                $errores['q'] = 'Debe ser una cadena de texto.';
            } elseif (trim($q) !== '') {
                $filtros['q'] = trim($q);
            }
        }

        $activoRaw = $request->query('activo');
        if ($activoRaw !== null && $activoRaw !== '') {
            if ($activoRaw === 1 || $activoRaw === '1' || $activoRaw === true) {
                $filtros['activo'] = 1;
            } elseif ($activoRaw === 0 || $activoRaw === '0' || $activoRaw === false) {
                $filtros['activo'] = 0;
            } else {
                $errores['activo'] = 'Debe ser 0 o 1.';
            }
        }

        // Filtro mesa: 0 → llevar/ambas ; 1-5 → mesa/ambas ; fuera de rango → 422
        $mesaRaw = $request->query('mesa');
        if ($mesaRaw !== null && $mesaRaw !== '') {
            $mesaStr = is_int($mesaRaw) || is_string($mesaRaw) ? (string) $mesaRaw : '';
            if (preg_match('/^[0-5]$/', $mesaStr) !== 1) {
                $errores['mesa'] = 'Debe ser un entero entre 0 y 5.';
            } else {
                $mesa = (int) $mesaStr;
                $filtros['_modalidades_mesa'] = $mesa === 0
                    ? ['llevar', 'ambas']
                    : ['mesa', 'ambas'];
            }
        }

        if ($errores !== []) {
            throw new HttpError(422, 'VALIDACION', 'Filtros de consulta inválidos.', $errores);
        }

        return $filtros;
    }

    /**
     * Convierte una fila de base de datos al formato de respuesta público.
     *
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    private function formatear(array $fila): array
    {
        return [
            'id'               => (int) $fila['id'],
            'nombre'           => (string) $fila['nombre'],
            'categoria'        => (string) $fila['categoria'],
            'precio'           => Dinero::normalizar($fila['precio']),
            'unidad'           => (string) $fila['unidad'],
            'modalidad'        => (string) $fila['modalidad'],
            'tipo_control'     => (string) $fila['tipo_control'],
            'stock'            => (int) $fila['stock'],
            'disponible'       => (bool) $fila['disponible'],
            'es_preparado'     => (bool) $fila['es_preparado'],
            'umbral_alerta'    => $fila['umbral_alerta'] !== null ? (int) $fila['umbral_alerta'] : null,
            'activo'           => (bool) $fila['activo'],
            'producto_base_id' => $fila['producto_base_id'] !== null ? (int) $fila['producto_base_id'] : null,
        ];
    }
}
