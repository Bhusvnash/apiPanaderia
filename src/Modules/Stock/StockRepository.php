<?php

declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Db;

final class StockRepository
{
    public function insertarIngreso(
        int $productoId,
        string $tipo,
        int $cantidad,
        ?string $costoUnitario,
        ?string $proveedor,
        ?string $fechaVencimiento,
        int $usuarioId
    ): int {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'INSERT INTO ingresos_stock
                (producto_id, tipo, cantidad, costo_unitario, proveedor, fecha_vencimiento, usuario_id)
             VALUES
                (:producto_id, :tipo, :cantidad, :costo_unitario, :proveedor, :fecha_vencimiento, :usuario_id)'
        );
        $stmt->execute([
            'producto_id' => $productoId,
            'tipo' => $tipo,
            'cantidad' => $cantidad,
            'costo_unitario' => $costoUnitario,
            'proveedor' => $proveedor,
            'fecha_vencimiento' => $fechaVencimiento,
            'usuario_id' => $usuarioId,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function buscarIngresoPorId(int $id): ?array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT i.id, i.producto_id, p.nombre AS producto_nombre,
                    i.tipo, i.cantidad, i.costo_unitario, i.proveedor,
                    i.fecha_vencimiento, i.usuario_id, u.nombre_usuario AS usuario_nombre,
                    i.creado_en
             FROM ingresos_stock i
             INNER JOIN productos p ON p.id = i.producto_id
             INNER JOIN usuarios u ON u.id = i.usuario_id
             WHERE i.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return is_array($fila) ? $fila : null;
    }

    /**
     * @param array<string, mixed> $filtros
     * @param array{offset: int, por_pagina: int} $pag
     * @return array<int, array<string, mixed>>
     */
    public function listarIngresos(array $filtros, array $pag): array
    {
        [$where, $params] = $this->construirWhereIngresos($filtros);
        $sql = "SELECT i.id, i.producto_id, p.nombre AS producto_nombre,
                       i.tipo, i.cantidad, i.costo_unitario, i.proveedor,
                       i.fecha_vencimiento, i.usuario_id, u.nombre_usuario AS usuario_nombre,
                       i.creado_en
                FROM ingresos_stock i
                INNER JOIN productos p ON p.id = i.producto_id
                INNER JOIN usuarios u ON u.id = i.usuario_id
                {$where}
                ORDER BY i.creado_en DESC, i.id DESC
                LIMIT :limit OFFSET :offset";

        $pdo = Db::conectar();
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $pag['por_pagina'], \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pag['offset'], \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    /** @param array<string, mixed> $filtros */
    public function contarIngresos(array $filtros): int
    {
        [$where, $params] = $this->construirWhereIngresos($filtros);
        $sql = "SELECT COUNT(*) FROM ingresos_stock i {$where}";

        $pdo = Db::conectar();
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function sumarStock(int $productoId, int $cantidad): void
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'UPDATE productos SET stock = stock + :cantidad WHERE id = :id'
        );
        $stmt->execute([
            'cantidad' => $cantidad,
            'id' => $productoId,
        ]);
    }

    /**
     * Descuenta stock de forma atómica y condicionada (RN-36).
     * Devuelve false si el stock disponible es menor que la cantidad solicitada.
     */
    public function descontarStockCondicionado(int $productoId, int $cantidad): bool
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'UPDATE productos
             SET stock = stock - :cantidad
             WHERE id = :id AND stock >= :cantidad_min'
        );
        $stmt->execute([
            'cantidad' => $cantidad,
            'id' => $productoId,
            'cantidad_min' => $cantidad,
        ]);

        return $stmt->rowCount() === 1;
    }

    public function insertarMovimiento(
        int $productoId,
        string $tipo,
        int $cantidad,
        ?int $ventaId,
        ?int $ingresoId,
        int $usuarioId,
        ?string $nota
    ): int {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'INSERT INTO movimientos_stock
                (producto_id, tipo, cantidad, venta_id, ingreso_id, usuario_id, nota)
             VALUES
                (:producto_id, :tipo, :cantidad, :venta_id, :ingreso_id, :usuario_id, :nota)'
        );
        $stmt->execute([
            'producto_id' => $productoId,
            'tipo' => $tipo,
            'cantidad' => $cantidad,
            'venta_id' => $ventaId,
            'ingreso_id' => $ingresoId,
            'usuario_id' => $usuarioId,
            'nota' => $nota,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function buscarMovimientoPorId(int $id): ?array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT m.id, m.producto_id, p.nombre AS producto_nombre,
                    m.tipo, m.cantidad, m.venta_id, m.ingreso_id,
                    m.usuario_id, u.nombre_usuario AS usuario_nombre,
                    m.nota, m.creado_en
             FROM movimientos_stock m
             INNER JOIN productos p ON p.id = m.producto_id
             INNER JOIN usuarios u ON u.id = m.usuario_id
             WHERE m.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return is_array($fila) ? $fila : null;
    }

    /**
     * @param array<string, mixed> $filtros
     * @param array{offset: int, por_pagina: int} $pag
     * @return array<int, array<string, mixed>>
     */
    public function listarMovimientos(array $filtros, array $pag): array
    {
        [$where, $params] = $this->construirWhereMovimientos($filtros);
        $sql = "SELECT m.id, m.producto_id, p.nombre AS producto_nombre,
                       m.tipo, m.cantidad, m.venta_id, m.ingreso_id,
                       m.usuario_id, u.nombre_usuario AS usuario_nombre,
                       m.nota, m.creado_en
                FROM movimientos_stock m
                INNER JOIN productos p ON p.id = m.producto_id
                INNER JOIN usuarios u ON u.id = m.usuario_id
                {$where}
                ORDER BY m.creado_en DESC, m.id DESC
                LIMIT :limit OFFSET :offset";

        $pdo = Db::conectar();
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $pag['por_pagina'], \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pag['offset'], \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    /** @param array<string, mixed> $filtros */
    public function contarMovimientos(array $filtros): int
    {
        [$where, $params] = $this->construirWhereMovimientos($filtros);
        $sql = "SELECT COUNT(*) FROM movimientos_stock m {$where}";

        $pdo = Db::conectar();
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * Bloquea en orden ascendente de id los preparados con stock > 0 para reinicio (RN-10).
     *
     * @return array<int, array<string, mixed>>
     */
    public function obtenerPreparadosConStockParaReinicio(): array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->query(
            "SELECT id, nombre, stock
             FROM productos
             WHERE es_preparado = 1 AND tipo_control = 'stock' AND stock > 0
             ORDER BY id ASC
             FOR UPDATE"
        );

        return $stmt->fetchAll() ?: [];
    }

    public function reiniciarStockACero(int $productoId): void
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare('UPDATE productos SET stock = 0 WHERE id = :id');
        $stmt->execute(['id' => $productoId]);
    }

    /**
     * @param array<string, mixed> $filtros
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function construirWhereIngresos(array $filtros): array
    {
        $condiciones = [];
        $params = [];

        if (isset($filtros['producto_id'])) {
            $condiciones[] = 'i.producto_id = :producto_id';
            $params[':producto_id'] = (int) $filtros['producto_id'];
        }

        if (isset($filtros['tipo'])) {
            $condiciones[] = 'i.tipo = :tipo';
            $params[':tipo'] = (string) $filtros['tipo'];
        }

        if (isset($filtros['desde'])) {
            $condiciones[] = 'i.creado_en >= :desde';
            $params[':desde'] = $filtros['desde'] . ' 00:00:00';
        }

        if (isset($filtros['hasta'])) {
            $condiciones[] = 'i.creado_en <= :hasta';
            $params[':hasta'] = $filtros['hasta'] . ' 23:59:59';
        }

        $where = $condiciones === [] ? '' : 'WHERE ' . implode(' AND ', $condiciones);

        return [$where, $params];
    }

    /**
     * @param array<string, mixed> $filtros
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function construirWhereMovimientos(array $filtros): array
    {
        $condiciones = [];
        $params = [];

        if (isset($filtros['producto_id'])) {
            $condiciones[] = 'm.producto_id = :producto_id';
            $params[':producto_id'] = (int) $filtros['producto_id'];
        }

        if (isset($filtros['tipo'])) {
            $condiciones[] = 'm.tipo = :tipo';
            $params[':tipo'] = (string) $filtros['tipo'];
        }

        if (isset($filtros['desde'])) {
            $condiciones[] = 'm.creado_en >= :desde';
            $params[':desde'] = $filtros['desde'] . ' 00:00:00';
        }

        if (isset($filtros['hasta'])) {
            $condiciones[] = 'm.creado_en <= :hasta';
            $params[':hasta'] = $filtros['hasta'] . ' 23:59:59';
        }

        $where = $condiciones === [] ? '' : 'WHERE ' . implode(' AND ', $condiciones);

        return [$where, $params];
    }
}
