<?php

declare(strict_types=1);

namespace App\Modules\Ventas;

use App\Core\Db;

class VentasRepository
{
    public function insertarVenta(
        int $mesa,
        string $estado,
        string $total,
        ?int $encargoId,
        int $cajaId,
        int $usuarioId,
        bool $pagada
    ): int {
        $pdo = Db::conectar();
        $sql = $pagada
            ? 'INSERT INTO ventas (mesa, estado, total, encargo_id, caja_id, usuario_id, creado_en, pagado_en)
               VALUES (:mesa, :estado, :total, :encargo_id, :caja_id, :usuario_id, NOW(), NOW())'
            : 'INSERT INTO ventas (mesa, estado, total, encargo_id, caja_id, usuario_id, creado_en, pagado_en)
               VALUES (:mesa, :estado, :total, :encargo_id, :caja_id, :usuario_id, NOW(), NULL)';

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            'mesa' => $mesa,
            'estado' => $estado,
            'total' => $total,
            'encargo_id' => $encargoId,
            'caja_id' => $cajaId,
            'usuario_id' => $usuarioId,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public function insertarDetalle(
        int $ventaId,
        int $productoId,
        string $cantidad,
        string $precioUnitario,
        string $subtotal
    ): int {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'INSERT INTO detalle_venta (venta_id, producto_id, cantidad, precio_unitario, subtotal)
             VALUES (:venta_id, :producto_id, :cantidad, :precio_unitario, :subtotal)'
        );
        $stmt->execute([
            'venta_id' => $ventaId,
            'producto_id' => $productoId,
            'cantidad' => $cantidad,
            'precio_unitario' => $precioUnitario,
            'subtotal' => $subtotal,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public function insertarPago(
        int $ventaId,
        string $metodo,
        string $monto,
        ?string $recibido,
        string $vuelto,
        ?string $referencia,
        int $usuarioId
    ): int {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'INSERT INTO pagos (venta_id, metodo, monto, recibido, vuelto, referencia, usuario_id)
             VALUES (:venta_id, :metodo, :monto, :recibido, :vuelto, :referencia, :usuario_id)'
        );
        $stmt->execute([
            'venta_id' => $ventaId,
            'metodo' => $metodo,
            'monto' => $monto,
            'recibido' => $recibido,
            'vuelto' => $vuelto,
            'referencia' => $referencia,
            'usuario_id' => $usuarioId,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public function marcarPagada(int $ventaId): void
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "UPDATE ventas
             SET estado = 'pagada', pagado_en = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $ventaId]);
    }

    /**
     * @return ?array<string, mixed>
     */
    public function buscarPorId(int $id, bool $bloquear = false): ?array
    {
        $pdo = Db::conectar();
        $sql = 'SELECT v.id, v.mesa, v.estado, v.total, v.encargo_id, v.caja_id,
                       v.usuario_id, u.nombre_usuario AS usuario_nombre,
                       v.creado_en, v.pagado_en, v.anulada_por, v.anulada_en, v.motivo_anulacion
                FROM ventas v
                INNER JOIN usuarios u ON u.id = v.usuario_id
                WHERE v.id = :id';
        if ($bloquear) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function obtenerDetalles(int $ventaId): array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT dv.id, dv.producto_id, p.nombre AS producto_nombre, p.unidad,
                    dv.cantidad, dv.precio_unitario, dv.subtotal
             FROM detalle_venta dv
             INNER JOIN productos p ON p.id = dv.producto_id
             WHERE dv.venta_id = :venta_id
             ORDER BY dv.id ASC'
        );
        $stmt->execute(['venta_id' => $ventaId]);

        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function obtenerPagos(int $ventaId): array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT id, metodo, monto, recibido, vuelto, referencia, usuario_id
             FROM pagos
             WHERE venta_id = :venta_id
             ORDER BY id ASC'
        );
        $stmt->execute(['venta_id' => $ventaId]);

        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $filtros
     * @param array{pagina: int, por_pagina: int, offset: int} $pag
     * @return array<int, array<string, mixed>>
     */
    public function listar(array $filtros, array $pag): array
    {
        $pdo = Db::conectar();
        [$where, $params] = $this->construirWhere($filtros);

        $sql = "SELECT v.id, v.mesa, v.estado, v.total, v.encargo_id, v.caja_id,
                       v.usuario_id, u.nombre_usuario AS usuario_nombre,
                       v.creado_en, v.pagado_en, v.anulada_por, v.anulada_en, v.motivo_anulacion
                FROM ventas v
                INNER JOIN usuarios u ON u.id = v.usuario_id
                {$where}
                ORDER BY v.creado_en DESC, v.id DESC
                LIMIT :limite OFFSET :offset";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $clave => $valor) {
            $stmt->bindValue(':' . $clave, $valor);
        }
        $stmt->bindValue(':limite', $pag['por_pagina'], \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pag['offset'], \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $filtros
     */
    public function contar(array $filtros): int
    {
        $pdo = Db::conectar();
        [$where, $params] = $this->construirWhere($filtros);

        $sql = "SELECT COUNT(*) FROM ventas v {$where}";
        $stmt = $pdo->prepare($sql);
        foreach ($params as $clave => $valor) {
            $stmt->bindValue(':' . $clave, $valor);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{ventas_pagadas: int, ventas_anuladas: int}
     */
    public function contarEstadosPorCaja(int $cajaId): array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN estado = 'pagada' THEN 1 ELSE 0 END) AS ventas_pagadas,
                SUM(CASE WHEN estado = 'anulada' THEN 1 ELSE 0 END) AS ventas_anuladas
             FROM ventas
             WHERE caja_id = :caja_id"
        );
        $stmt->execute(['caja_id' => $cajaId]);
        $fila = $stmt->fetch() ?: [];

        return [
            'ventas_pagadas' => (int) ($fila['ventas_pagadas'] ?? 0),
            'ventas_anuladas' => (int) ($fila['ventas_anuladas'] ?? 0),
        ];
    }

    /**
     * Suma de pagos.monto agrupados por método solo para ventas pagadas de la caja.
     *
     * @return array<int, array{metodo: string, total: string}>
     */
    public function totalesPorMetodoEnCaja(int $cajaId): array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "SELECT p.metodo, COALESCE(SUM(p.monto), 0) AS total
             FROM pagos p
             INNER JOIN ventas v ON v.id = p.venta_id
             WHERE v.caja_id = :caja_id AND v.estado = 'pagada'
             GROUP BY p.metodo
             ORDER BY p.metodo ASC"
        );
        $stmt->execute(['caja_id' => $cajaId]);

        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array{id: int, mesa: int, total: string}>
     */
    public function pendientesPorCaja(int $cajaId): array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "SELECT id, mesa, total
             FROM ventas
             WHERE caja_id = :caja_id AND estado = 'pendiente'
             ORDER BY id ASC"
        );
        $stmt->execute(['caja_id' => $cajaId]);

        return $stmt->fetchAll();
    }

    /**
     * Marca la venta como anulada (estado, anulada_por, anulada_en, motivo_anulacion).
     */
    public function anularVenta(int $id, int $usuarioId, string $motivo): void
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "UPDATE ventas
             SET estado = 'anulada', anulada_por = :usuario_id, anulada_en = NOW(), motivo_anulacion = :motivo
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'usuario_id' => $usuarioId, 'motivo' => $motivo]);
    }

    /**
     * Retorna los items de una venta cuyo producto tiene tipo_control = 'stock'.
     *
     * @return array<int, array{producto_id: int, cantidad: int, es_preparado: int}>
     */
    public function obtenerItemsConStock(int $ventaId): array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "SELECT dv.producto_id, CAST(dv.cantidad AS UNSIGNED) AS cantidad, p.es_preparado
             FROM detalle_venta dv
             INNER JOIN productos p ON p.id = dv.producto_id
             WHERE dv.venta_id = :venta_id AND p.tipo_control = 'stock'"
        );
        $stmt->execute(['venta_id' => $ventaId]);

        return array_map(static fn(array $f): array => [
            'producto_id' => (int) $f['producto_id'],
            'cantidad'    => (int) $f['cantidad'],
            'es_preparado' => (int) $f['es_preparado'],
        ], $stmt->fetchAll());
    }

    /**
     * @param array<string, mixed> $filtros
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function construirWhere(array $filtros): array
    {
        $condiciones = [];
        $params = [];

        if (isset($filtros['estado'])) {
            $condiciones[] = 'v.estado = :estado';
            $params['estado'] = $filtros['estado'];
        }

        if (isset($filtros['mesa'])) {
            $condiciones[] = 'v.mesa = :mesa';
            $params['mesa'] = (int) $filtros['mesa'];
        }

        if (isset($filtros['caja_id'])) {
            $condiciones[] = 'v.caja_id = :caja_id';
            $params['caja_id'] = (int) $filtros['caja_id'];
        }

        if (isset($filtros['desde'])) {
            $condiciones[] = 'v.creado_en >= :desde';
            $params['desde'] = $filtros['desde'] . ' 00:00:00';
        }

        if (isset($filtros['hasta'])) {
            $condiciones[] = 'v.creado_en <= :hasta';
            $params['hasta'] = $filtros['hasta'] . ' 23:59:59';
        }

        $where = $condiciones === [] ? '' : ('WHERE ' . implode(' AND ', $condiciones));

        return [$where, $params];
    }
}
