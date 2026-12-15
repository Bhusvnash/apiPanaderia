<?php

declare(strict_types=1);

namespace App\Modules\Cajas;

use App\Core\Db;

final class CajasRepository
{
    /**
     * @return ?array<string, mixed>
     */
    public function buscarAbierta(bool $bloquear = false): ?array
    {
        $pdo = Db::conectar();
        $sql = "SELECT c.*, ua.nombre_usuario AS usuario_apertura_nombre,
                       uc.nombre_usuario AS usuario_cierre_nombre
                FROM cajas c
                INNER JOIN usuarios ua ON ua.id = c.usuario_apertura_id
                LEFT JOIN usuarios uc ON uc.id = c.usuario_cierre_id
                WHERE c.estado = 'abierta'
                LIMIT 1";
        if ($bloquear) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $pdo->query($sql);
        $fila = $stmt === false ? false : $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function buscarPorId(int $id): ?array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT c.*, ua.nombre_usuario AS usuario_apertura_nombre,
                    uc.nombre_usuario AS usuario_cierre_nombre
             FROM cajas c
             INNER JOIN usuarios ua ON ua.id = c.usuario_apertura_id
             LEFT JOIN usuarios uc ON uc.id = c.usuario_cierre_id
             WHERE c.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    public function contarAbiertasHoy(): int
    {
        $pdo = Db::conectar();
        // La conexión fija time_zone = '-05:00' (RN-35), por lo que CURDATE() y abierta_en están en hora de Colombia.
        $stmt = $pdo->query(
            'SELECT COUNT(*) FROM cajas WHERE abierta_en >= CURDATE() AND abierta_en < CURDATE() + INTERVAL 1 DAY'
        );

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    public function insertarApertura(string $baseInicial, int $usuarioId): int
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "INSERT INTO cajas (estado, base_inicial, usuario_apertura_id, abierta_en)
             VALUES ('abierta', :base_inicial, :usuario_id, NOW())"
        );
        $stmt->execute([
            'base_inicial' => $baseInicial,
            'usuario_id' => $usuarioId,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public function cerrarCaja(
        int $id,
        int $usuarioId,
        string $efectivoEsperado,
        string $efectivoContado,
        string $diferencia
    ): void {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            "UPDATE cajas
             SET estado = 'cerrada',
                 usuario_cierre_id = :usuario_id,
                 cerrada_en = NOW(),
                 efectivo_esperado = :efectivo_esperado,
                 efectivo_contado = :efectivo_contado,
                 diferencia = :diferencia
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'usuario_id' => $usuarioId,
            'efectivo_esperado' => $efectivoEsperado,
            'efectivo_contado' => $efectivoContado,
            'diferencia' => $diferencia,
        ]);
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

        $sql = "SELECT c.*, ua.nombre_usuario AS usuario_apertura_nombre,
                       uc.nombre_usuario AS usuario_cierre_nombre
                FROM cajas c
                INNER JOIN usuarios ua ON ua.id = c.usuario_apertura_id
                LEFT JOIN usuarios uc ON uc.id = c.usuario_cierre_id
                {$where}
                ORDER BY c.abierta_en DESC, c.id DESC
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

        $sql = "SELECT COUNT(*) FROM cajas c {$where}";
        $stmt = $pdo->prepare($sql);
        foreach ($params as $clave => $valor) {
            $stmt->bindValue(':' . $clave, $valor);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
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
            $condiciones[] = 'c.estado = :estado';
            $params['estado'] = $filtros['estado'];
        }

        if (isset($filtros['desde'])) {
            $condiciones[] = 'c.abierta_en >= :desde';
            $params['desde'] = $filtros['desde'] . ' 00:00:00';
        }

        if (isset($filtros['hasta'])) {
            $condiciones[] = 'c.abierta_en <= :hasta';
            $params['hasta'] = $filtros['hasta'] . ' 23:59:59';
        }

        $where = $condiciones === [] ? '' : ('WHERE ' . implode(' AND ', $condiciones));

        return [$where, $params];
    }
}
