<?php

declare(strict_types=1);

namespace Tests\Soporte;

use App\Core\Db;

final class Fixtures
{
    /**
     * @param array<string, mixed> $datos
     */
    public static function crearProducto(array $datos = []): int
    {
        $pdo = Db::conectar();
        $nombre = (string) ($datos['nombre'] ?? ('Producto_' . uniqid('', true)));

        $stmt = $pdo->prepare(
            'INSERT INTO productos
                (nombre, categoria, producto_base_id, precio, unidad, modalidad, tipo_control, stock, disponible, es_preparado, umbral_alerta, activo)
             VALUES
                (:nombre, :categoria, :producto_base_id, :precio, :unidad, :modalidad, :tipo_control, :stock, :disponible, :es_preparado, :umbral_alerta, :activo)'
        );

        $stmt->execute([
            'nombre' => $nombre,
            'categoria' => $datos['categoria'] ?? 'Panadería',
            'producto_base_id' => $datos['producto_base_id'] ?? null,
            'precio' => $datos['precio'] ?? '1000.00',
            'unidad' => $datos['unidad'] ?? 'und',
            'modalidad' => $datos['modalidad'] ?? 'ambas',
            'tipo_control' => $datos['tipo_control'] ?? 'stock',
            'stock' => $datos['stock'] ?? 0,
            'disponible' => $datos['disponible'] ?? 1,
            'es_preparado' => $datos['es_preparado'] ?? 0,
            'umbral_alerta' => $datos['umbral_alerta'] ?? null,
            'activo' => $datos['activo'] ?? 1,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public static function abrirCaja(int $usuarioId = 2, string $baseInicial = '200000.00'): int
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

    /**
     * @param array<string, mixed> $datos
     */
    public static function crearVenta(array $datos = []): int
    {
        $pdo = Db::conectar();
        $cajaId = isset($datos['caja_id']) ? (int) $datos['caja_id'] : self::abrirCaja();

        $stmt = $pdo->prepare(
            'INSERT INTO ventas
                (caja_id, mesa, encargo_id, total, estado, usuario_id, creado_en, pagado_en)
             VALUES
                (:caja_id, :mesa, :encargo_id, :total, :estado, :usuario_id, NOW(), :pagado_en)'
        );
        $stmt->execute([
            'caja_id' => $cajaId,
            'mesa' => $datos['mesa'] ?? 1,
            'encargo_id' => $datos['encargo_id'] ?? null,
            'total' => $datos['total'] ?? '5000.00',
            'estado' => $datos['estado'] ?? 'pendiente',
            'usuario_id' => $datos['usuario_id'] ?? 2,
            'pagado_en' => $datos['pagado_en'] ?? null,
        ]);

        return (int) $pdo->lastInsertId();
    }
}
