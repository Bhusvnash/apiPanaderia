<?php

declare(strict_types=1);

namespace App\Modules\Usuarios;

use App\Core\Db;

class UsuariosRepository
{
    /**
     * @return array{id: int, nombre_usuario: string, rol: string, activo: int}|null
     */
    public function buscarPorId(int $id): ?array
    {
        $stmt = Db::conectar()->prepare(
            'SELECT id, nombre_usuario, rol, activo
             FROM usuarios
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->execute();

        $fila = $stmt->fetch();
        if (!is_array($fila)) {
            return null;
        }

        return $this->normalizar($fila);
    }

    public function existeNombre(string $nombreUsuario): bool
    {
        $stmt = Db::conectar()->prepare(
            'SELECT 1
             FROM usuarios
             WHERE nombre_usuario = :nombre_usuario
             LIMIT 1'
        );
        $stmt->execute(['nombre_usuario' => $nombreUsuario]);

        return $stmt->fetchColumn() !== false;
    }

    public function insertar(string $nombreUsuario, string $passwordHash, string $rol): int
    {
        $stmt = Db::conectar()->prepare(
            'INSERT INTO usuarios (nombre_usuario, password_hash, rol, activo)
             VALUES (:nombre_usuario, :password_hash, :rol, 1)'
        );
        $stmt->execute([
            'nombre_usuario' => $nombreUsuario,
            'password_hash' => $passwordHash,
            'rol' => $rol,
        ]);

        return (int) Db::conectar()->lastInsertId();
    }

    public function actualizar(int $id, ?string $rol, ?int $activo, ?string $passwordHash): void
    {
        $sets = [];
        $params = ['id' => $id];

        if ($rol !== null) {
            $sets[] = 'rol = :rol';
            $params['rol'] = $rol;
        }

        if ($activo !== null) {
            $sets[] = 'activo = :activo';
            $params['activo'] = $activo;
        }

        if ($passwordHash !== null) {
            $sets[] = 'password_hash = :password_hash';
            $params['password_hash'] = $passwordHash;
        }

        if ($sets === []) {
            return;
        }

        $stmt = Db::conectar()->prepare(
            'UPDATE usuarios SET ' . implode(', ', $sets) . ' WHERE id = :id'
        );
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);

        foreach ($params as $clave => $valor) {
            if ($clave === 'id') {
                continue;
            }
            if ($clave === 'activo') {
                $stmt->bindValue(':' . $clave, $valor, \PDO::PARAM_INT);
                continue;
            }
            $stmt->bindValue(':' . $clave, $valor, \PDO::PARAM_STR);
        }

        $stmt->execute();
    }

    public function bloquearAdministradoresActivos(): void
    {
        Db::conectar()->query(
            "SELECT id FROM usuarios WHERE rol = 'administrador' AND activo = 1 FOR UPDATE"
        )->fetchAll();
    }

    public function contarAdministradoresActivosExcepto(int $id): int
    {
        $stmt = Db::conectar()->prepare(
            "SELECT COUNT(*)
             FROM usuarios
             WHERE rol = 'administrador' AND activo = 1 AND id <> :id"
        );
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{items: array<int, array{id: int, nombre_usuario: string, rol: string, activo: int}>, total: int}
     */
    public function listar(?string $rol, ?int $activo, int $limite, int $offset): array
    {
        if ($limite < 1 || $limite > 100 || $offset < 0) {
            throw new \InvalidArgumentException('Paginación fuera de rango.');
        }

        $where = [];
        $params = [];

        if ($rol !== null) {
            $where[] = 'rol = :rol';
            $params['rol'] = $rol;
        }

        if ($activo !== null) {
            $where[] = 'activo = :activo';
            $params['activo'] = $activo;
        }

        $clausula = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $conteo = Db::conectar()->prepare('SELECT COUNT(*) FROM usuarios' . $clausula);
        $this->enlazarFiltros($conteo, $params);
        $conteo->execute();
        $total = (int) $conteo->fetchColumn();

        // LIMIT/OFFSET ya vienen acotados a enteros; el driver nativo de MySQL no enlaza estos marcadores.
        $stmt = Db::conectar()->prepare(
            'SELECT id, nombre_usuario, rol, activo
             FROM usuarios' . $clausula . '
             ORDER BY id ASC
             LIMIT ' . $limite . ' OFFSET ' . $offset
        );
        $this->enlazarFiltros($stmt, $params);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll() as $fila) {
            if (is_array($fila)) {
                $items[] = $this->normalizar($fila);
            }
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param array<string, int|string> $params
     */
    private function enlazarFiltros(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $clave => $valor) {
            if ($clave === 'activo') {
                $stmt->bindValue(':' . $clave, $valor, \PDO::PARAM_INT);
                continue;
            }
            $stmt->bindValue(':' . $clave, $valor, \PDO::PARAM_STR);
        }
    }

    /**
     * @param array<string, mixed> $fila
     * @return array{id: int, nombre_usuario: string, rol: string, activo: int}
     */
    private function normalizar(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'nombre_usuario' => (string) $fila['nombre_usuario'],
            'rol' => (string) $fila['rol'],
            'activo' => (int) $fila['activo'],
        ];
    }
}
