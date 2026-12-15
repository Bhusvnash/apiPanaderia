<?php

declare(strict_types=1);

namespace App\Modules\Encargos;

use App\Core\Db;

final class EncargosRepository
{
    /**
     * Inserta un nuevo pedido de encargo y devuelve su id.
     *
     * @param array<string, mixed> $datos
     */
    public function insertar(array $datos, int $usuarioId): int
    {
        $pdo  = Db::conectar();
        $stmt = $pdo->prepare(
            "INSERT INTO pedidos_encargo
                (nombre_cliente, telefono, producto_id, nota, entrega_en,
                 precio_total, abono, estado, usuario_id)
             VALUES
                (:nombre_cliente, :telefono, :producto_id, :nota, :entrega_en,
                 :precio_total, :abono, 'en_espera', :usuario_id)"
        );
        $stmt->execute([
            'nombre_cliente' => $datos['nombre_cliente'],
            'telefono'       => $datos['telefono'] ?? null,
            'producto_id'    => $datos['producto_id'],
            'nota'           => $datos['nota'] ?? null,
            'entrega_en'     => $datos['entrega_en'],
            'precio_total'   => $datos['precio_total'],
            'abono'          => $datos['abono'],
            'usuario_id'     => $usuarioId,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Busca un encargo por id. Con $bloquear = true emite SELECT … FOR UPDATE.
     *
     * @return ?array<string, mixed>
     */
    public function buscarPorId(int $id, bool $bloquear = false): ?array
    {
        $pdo = Db::conectar();
        $sql = "SELECT e.*,
                       u.nombre_usuario,
                       p.nombre AS producto_nombre,
                       (SELECT v.id
                        FROM ventas v
                        WHERE v.encargo_id = e.id
                          AND v.estado <> 'anulada'
                        LIMIT 1) AS venta_id
                FROM pedidos_encargo e
                INNER JOIN usuarios u ON u.id = e.usuario_id
                INNER JOIN productos p ON p.id = e.producto_id
                WHERE e.id = :id";

        if ($bloquear) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * Lista encargos con filtros y paginación, ordenados por entrega_en ASC.
     *
     * @param array<string, mixed>              $filtros
     * @param array{pagina: int, por_pagina: int, offset: int} $pag
     * @return array<int, array<string, mixed>>
     */
    public function listar(array $filtros, array $pag): array
    {
        $pdo    = Db::conectar();
        [$where, $params] = $this->construirWhere($filtros);

        $params['limit']  = $pag['por_pagina'];
        $params['offset'] = $pag['offset'];

        $stmt = $pdo->prepare(
            "SELECT e.*,
                    u.nombre_usuario,
                    p.nombre AS producto_nombre,
                    (SELECT v.id
                     FROM ventas v
                     WHERE v.encargo_id = e.id
                       AND v.estado <> 'anulada'
                     LIMIT 1) AS venta_id
             FROM pedidos_encargo e
             INNER JOIN usuarios u ON u.id = e.usuario_id
             INNER JOIN productos p ON p.id = e.producto_id
             {$where}
             ORDER BY e.entrega_en ASC
             LIMIT :limit OFFSET :offset"
        );

        // PDO requiere bindValue para LIMIT/OFFSET con emulación desactivada.
        foreach ($params as $clave => $valor) {
            if ($clave === 'limit' || $clave === 'offset') {
                $stmt->bindValue($clave, $valor, \PDO::PARAM_INT);
            } else {
                $stmt->bindValue($clave, $valor);
            }
        }

        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    /**
     * Cuenta encargos para la misma condición de filtros (sin paginación).
     *
     * @param array<string, mixed> $filtros
     */
    public function contar(array $filtros): int
    {
        $pdo = Db::conectar();
        [$where, $params] = $this->construirWhere($filtros);

        $stmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM pedidos_encargo e
             {$where}"
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Actualiza el estado del encargo.
     */
    public function actualizarEstado(int $id, string $estado): void
    {
        $pdo  = Db::conectar();
        $stmt = $pdo->prepare(
            'UPDATE pedidos_encargo SET estado = :estado WHERE id = :id'
        );
        $stmt->execute(['estado' => $estado, 'id' => $id]);
    }

    // =========================================================================
    // Helpers privados
    // =========================================================================

    /**
     * Construye la cláusula WHERE y el array de parámetros para los filtros.
     *
     * @param array<string, mixed> $filtros
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function construirWhere(array $filtros): array
    {
        $condiciones = [];
        $params      = [];

        if (isset($filtros['estado'])) {
            $condiciones[] = 'e.estado = :estado';
            $params['estado'] = $filtros['estado'];
        }

        if (isset($filtros['desde'])) {
            $condiciones[] = 'e.entrega_en >= :desde';
            $params['desde'] = $filtros['desde'] . ' 00:00:00';
        }

        if (isset($filtros['hasta'])) {
            $condiciones[] = 'e.entrega_en <= :hasta';
            $params['hasta'] = $filtros['hasta'] . ' 23:59:59';
        }

        $where = $condiciones !== [] ? 'WHERE ' . implode(' AND ', $condiciones) : '';

        return [$where, $params];
    }
}
