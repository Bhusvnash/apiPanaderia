<?php

declare(strict_types=1);

namespace App\Modules\Productos;

use App\Core\Db;

final class ProductosRepository
{
    /**
     * Lista productos con filtros y paginación.
     *
     * @param array<string, mixed> $filtros
     * @param array{offset: int, por_pagina: int} $pag
     * @return array<int, array<string, mixed>>
     */
    public function listar(array $filtros, array $pag): array
    {
        [$where, $params] = $this->construirWhere($filtros);
        $sql = "SELECT id, nombre, categoria, producto_base_id, precio,
                       unidad, modalidad, tipo_control, stock,
                       disponible, es_preparado, umbral_alerta, activo
                FROM productos
                {$where}
                ORDER BY nombre ASC
                LIMIT :limit OFFSET :offset";

        $pdo  = Db::conectar();
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit',  $pag['por_pagina'], \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pag['offset'],     \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    /**
     * Cuenta los productos que coinciden con los filtros.
     *
     * @param array<string, mixed> $filtros
     */
    public function contarListar(array $filtros): int
    {
        [$where, $params] = $this->construirWhere($filtros);
        $sql = "SELECT COUNT(*) FROM productos {$where}";

        $pdo  = Db::conectar();
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function buscarPorId(int $id): ?array
    {
        $pdo  = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT id, nombre, categoria, producto_base_id, precio,
                    unidad, modalidad, tipo_control, stock,
                    disponible, es_preparado, umbral_alerta, activo
             FROM productos
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return is_array($fila) ? $fila : null;
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function buscarVariosPorIds(array $ids, bool $bloquear = false): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $pdo = Db::conectar();
        $sql = "SELECT id, nombre, categoria, producto_base_id, precio,
                       unidad, modalidad, tipo_control, stock,
                       disponible, es_preparado, umbral_alerta, activo
                FROM productos
                WHERE id IN ({$placeholders})
                ORDER BY id ASC";
        if ($bloquear) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $pdo->prepare($sql);
        foreach (array_values($ids) as $indice => $id) {
            $stmt->bindValue($indice + 1, (int) $id, \PDO::PARAM_INT);
        }
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    /**
     * Inserta un producto nuevo. Devuelve el id generado.
     *
     * @param array<string, mixed> $datos
     */
    public function insertar(array $datos): int
    {
        $pdo  = Db::conectar();
        $stmt = $pdo->prepare(
            'INSERT INTO productos
             (nombre, categoria, producto_base_id, precio, unidad,
              modalidad, tipo_control, es_preparado, umbral_alerta, disponible)
             VALUES
             (:nombre, :categoria, :producto_base_id, :precio, :unidad,
              :modalidad, :tipo_control, :es_preparado, :umbral_alerta, :disponible)'
        );
        $stmt->execute([
            'nombre'           => $datos['nombre'],
            'categoria'        => $datos['categoria'],
            'producto_base_id' => $datos['producto_base_id'] ?? null,
            'precio'           => $datos['precio'],
            'unidad'           => $datos['unidad'],
            'modalidad'        => $datos['modalidad'],
            'tipo_control'     => $datos['tipo_control'],
            'es_preparado'     => (int) ($datos['es_preparado'] ?? 0),
            'umbral_alerta'    => $datos['umbral_alerta'] ?? null,
            'disponible'       => (int) ($datos['disponible'] ?? 1),
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Actualiza solo los campos editables de un producto.
     *
     * @param array<string, mixed> $datos  — campos a actualizar (ya validados)
     */
    public function actualizar(int $id, array $datos): void
    {
        // Lista blanca de columnas editables por PUT
        $columnas = [
            'nombre', 'categoria', 'precio', 'modalidad',
            'umbral_alerta', 'activo', 'producto_base_id',
        ];

        $sets   = [];
        $params = ['id' => $id];
        foreach ($columnas as $col) {
            if (array_key_exists($col, $datos)) {
                $sets[]       = "{$col} = :{$col}";
                $params[$col] = $col === 'activo' ? (int) $datos[$col] : $datos[$col];
            }
        }

        if ($sets === []) {
            return;
        }

        $pdo  = Db::conectar();
        $stmt = $pdo->prepare('UPDATE productos SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $stmt->execute($params);
    }

    /** Cambia el campo `disponible` (solo productos con tipo_control = 'estado'). */
    public function actualizarDisponible(int $id, bool $disponible): void
    {
        $pdo  = Db::conectar();
        $stmt = $pdo->prepare('UPDATE productos SET disponible = :d WHERE id = :id');
        $stmt->execute(['d' => $disponible ? 1 : 0, 'id' => $id]);
    }

    /** Devuelve true si el producto es referenciado como base por al menos otro. */
    public function estaUsadoComoBase(int $id): bool
    {
        $pdo  = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT 1 FROM productos WHERE producto_base_id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);

        return $stmt->fetchColumn() !== false;
    }

    // -------------------------------------------------------------------------
    // Helpers privados
    // -------------------------------------------------------------------------

    /**
     * Construye la cláusula WHERE y los parámetros PDO según los filtros activos.
     *
     * @param array<string, mixed> $filtros
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function construirWhere(array $filtros): array
    {
        $condiciones = [];
        $params      = [];

        // Por defecto solo activos; se puede pedir activo=0 explícitamente
        if (!array_key_exists('activo', $filtros)) {
            $condiciones[] = 'activo = 1';
        } else {
            $condiciones[]    = 'activo = :activo';
            $params[':activo'] = (int) $filtros['activo'];
        }

        // Filtro por categoría (exacto, lista blanca implícita: valor libre)
        if (isset($filtros['categoria']) && $filtros['categoria'] !== '') {
            $condiciones[]       = 'categoria = :categoria';
            $params[':categoria'] = $filtros['categoria'];
        }

        // Filtro por modalidad (exacto)
        if (isset($filtros['modalidad']) && $filtros['modalidad'] !== '') {
            $condiciones[]       = 'modalidad = :modalidad';
            $params[':modalidad'] = $filtros['modalidad'];
        }

        // Búsqueda de texto en nombre
        if (isset($filtros['q']) && trim((string) $filtros['q']) !== '') {
            $condiciones[]  = 'nombre LIKE :q';
            $params[':q']   = '%' . $filtros['q'] . '%';
        }

        // Filtro mesa: 0 → llevar/ambas ; 1-5 → mesa/ambas
        if (isset($filtros['_modalidades_mesa'])) {
            $phs = [];
            foreach ($filtros['_modalidades_mesa'] as $i => $m) {
                $phs[]          = ":mod_{$i}";
                $params[":mod_{$i}"] = $m;
            }
            $condiciones[] = 'modalidad IN (' . implode(',', $phs) . ')';
        }

        $where = $condiciones !== [] ? 'WHERE ' . implode(' AND ', $condiciones) : '';

        return [$where, $params];
    }
}
