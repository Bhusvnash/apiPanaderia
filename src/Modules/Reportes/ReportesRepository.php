<?php

declare(strict_types=1);

namespace App\Modules\Reportes;

use App\Core\Db;

final class ReportesRepository
{
    /**
     * RF-07.1 · Resumen de ventas pagadas en el rango [desde, hasta] (hora Colombia).
     *
     * @return array{total: string, cantidad_ventas: int}
     */
    public function resumenVentas(string $desdeDt, string $hastaDt): array
    {
        $sql = "SELECT COALESCE(SUM(v.total), 0) AS total,
                       COUNT(*) AS cantidad_ventas
                FROM ventas v
                WHERE v.estado = 'pagada'
                  AND v.pagado_en >= :desde
                  AND v.pagado_en <= :hasta";

        $stmt = Db::conectar()->prepare($sql);
        $stmt->execute([
            ':desde' => $desdeDt,
            ':hasta' => $hastaDt,
        ]);

        $fila = $stmt->fetch();

        return [
            'total' => (string) ($fila['total'] ?? '0'),
            'cantidad_ventas' => (int) ($fila['cantidad_ventas'] ?? 0),
        ];
    }

    /**
     * RF-07.1 · Ventas pagadas agrupadas por día.
     *
     * @return list<array{fecha: string, total: string, ventas: int}>
     */
    public function ventasPorDia(string $desdeDt, string $hastaDt): array
    {
        $sql = "SELECT DATE(v.pagado_en) AS fecha,
                       COALESCE(SUM(v.total), 0) AS total,
                       COUNT(*) AS ventas
                FROM ventas v
                WHERE v.estado = 'pagada'
                  AND v.pagado_en >= :desde
                  AND v.pagado_en <= :hasta
                GROUP BY DATE(v.pagado_en)
                ORDER BY fecha ASC";

        $stmt = Db::conectar()->prepare($sql);
        $stmt->execute([
            ':desde' => $desdeDt,
            ':hasta' => $hastaDt,
        ]);

        return $stmt->fetchAll();
    }

    /**
     * RF-07.1 · Totales por método de pago de ventas pagadas.
     *
     * @return list<array{metodo: string, total: string}>
     */
    public function ventasPorMetodo(string $desdeDt, string $hastaDt): array
    {
        $sql = "SELECT pg.metodo,
                       COALESCE(SUM(pg.monto), 0) AS total
                FROM pagos pg
                INNER JOIN ventas v ON v.id = pg.venta_id
                WHERE v.estado = 'pagada'
                  AND v.pagado_en >= :desde
                  AND v.pagado_en <= :hasta
                GROUP BY pg.metodo
                ORDER BY total DESC, pg.metodo ASC";

        $stmt = Db::conectar()->prepare($sql);
        $stmt->execute([
            ':desde' => $desdeDt,
            ':hasta' => $hastaDt,
        ]);

        return $stmt->fetchAll();
    }

    /**
     * RF-07.2 · Productos más vendidos por unidad en el rango [desde, hasta].
     * Agrupa por COALESCE(p.producto_base_id, p.id) sin mezclar unidades.
     *
     * @return list<array{producto_base_id: int, nombre: string, unidades: string, valor: string}>
     */
    public function masVendidosPorUnidad(string $desdeDt, string $hastaDt, string $unidad, int $limite): array
    {
        $sql = "SELECT COALESCE(p.producto_base_id, p.id) AS producto_base_id,
                       COALESCE(pb.nombre, p.nombre) AS nombre,
                       SUM(dv.cantidad) AS unidades,
                       SUM(dv.subtotal) AS valor
                FROM detalle_venta dv
                INNER JOIN ventas v ON v.id = dv.venta_id
                INNER JOIN productos p ON p.id = dv.producto_id
                LEFT JOIN productos pb ON pb.id = p.producto_base_id
                WHERE v.estado = 'pagada'
                  AND v.pagado_en >= :desde
                  AND v.pagado_en <= :hasta
                  AND p.unidad = :unidad
                GROUP BY COALESCE(p.producto_base_id, p.id), COALESCE(pb.nombre, p.nombre)
                ORDER BY unidades DESC, valor DESC, producto_base_id ASC
                LIMIT :limite";

        $stmt = Db::conectar()->prepare($sql);
        $stmt->bindValue(':desde', $desdeDt, \PDO::PARAM_STR);
        $stmt->bindValue(':hasta', $hastaDt, \PDO::PARAM_STR);
        $stmt->bindValue(':unidad', $unidad, \PDO::PARAM_STR);
        $stmt->bindValue(':limite', $limite, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * RF-07.3 · Productos activos con control por stock, umbral definido y stock <= umbral_alerta.
     *
     * @return list<array<string, mixed>>
     */
    public function stockBajo(): array
    {
        $sql = "SELECT id, nombre, categoria, stock, umbral_alerta
                FROM productos
                WHERE activo = 1
                  AND tipo_control = 'stock'
                  AND umbral_alerta IS NOT NULL
                  AND stock <= umbral_alerta
                ORDER BY (umbral_alerta - stock) DESC, nombre ASC";

        $stmt = Db::conectar()->prepare($sql);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
