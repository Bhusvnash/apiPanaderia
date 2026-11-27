<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Db;

class AuthRepository
{
    /**
     * @return array{id: int, nombre_usuario: string, password_hash: string, rol: string, activo: int}|null
     */
    public function buscarPorNombreUsuario(string $nombreUsuario): ?array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT id, nombre_usuario, password_hash, rol, activo
             FROM usuarios
             WHERE nombre_usuario = :nombre_usuario
             LIMIT 1'
        );
        $stmt->execute(['nombre_usuario' => $nombreUsuario]);

        $fila = $stmt->fetch();
        return is_array($fila) ? $fila : null;
    }

    /**
     * @return array{id: int, nombre_usuario: string, rol: string, activo: int}|null
     */
    public function buscarPorId(int $id): ?array
    {
        $pdo = Db::conectar();
        $stmt = $pdo->prepare(
            'SELECT id, nombre_usuario, rol, activo
             FROM usuarios
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);

        $fila = $stmt->fetch();
        return is_array($fila) ? $fila : null;
    }
}
