<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Db;
use App\Core\Env;

$raiz = dirname(__DIR__);
$envFile = is_file($raiz . '/.env.testing') ? $raiz . '/.env.testing' : $raiz . '/.env';
Env::cargar($envFile);
date_default_timezone_set('America/Bogota');

$cantidadVentas = isset($argv[1]) ? max(1, (int) $argv[1]) : 10000;
$pdo = Db::conectar();

$cajaId = (int) $pdo->query("SELECT id FROM cajas ORDER BY id DESC LIMIT 1")->fetchColumn();
if ($cajaId === 0) {
    $pdo->exec(
        "INSERT INTO cajas (estado, base_inicial, usuario_apertura_id, abierta_en, usuario_cierre_id, cerrada_en, efectivo_esperado, efectivo_contado, diferencia)
         VALUES ('cerrada', 200000.00, 1, '2026-10-01 06:00:00', 1, '2026-10-01 20:00:00', 200000.00, 200000.00, 0.00)"
    );
    $cajaId = (int) $pdo->lastInsertId();
}

$productos = $pdo->query('SELECT id, precio FROM productos WHERE activo = 1 ORDER BY id LIMIT 6')->fetchAll();
if ($productos === []) {
    fwrite(STDERR, "No hay productos activos para sembrar ventas.\n");
    exit(1);
}

$inicio = microtime(true);
$lote = 500;
$metodos = ['efectivo', 'nequi', 'daviplata', 'bre_b'];

$pdo->beginTransaction();
try {
    $stmtVenta = $pdo->prepare(
        "INSERT INTO ventas (mesa, estado, total, caja_id, usuario_id, creado_en, pagado_en)
         VALUES (:mesa, 'pagada', :total, :caja_id, :usuario_id, :creado_en, :pagado_en)"
    );
    $stmtDetalle = $pdo->prepare(
        "INSERT INTO detalle_venta (venta_id, producto_id, cantidad, precio_unitario, subtotal)
         VALUES (:venta_id, :producto_id, 1.000, :precio, :subtotal)"
    );
    $stmtPago = $pdo->prepare(
        "INSERT INTO pagos (venta_id, metodo, monto, recibido, vuelto, usuario_id)
         VALUES (:venta_id, :metodo, :monto, :recibido, 0.00, :usuario_id)"
    );

    $baseTs = strtotime('2026-11-01 07:00:00');
    for ($i = 0; $i < $cantidadVentas; $i++) {
        $prod = $productos[$i % count($productos)];
        $precio = (string) $prod['precio'];
        $fecha = date('Y-m-d H:i:s', $baseTs + ($i * 210));
        $mesa = $i % 6;
        $metodo = $metodos[$i % count($metodos)];

        $stmtVenta->execute([
            'mesa' => $mesa,
            'total' => $precio,
            'caja_id' => $cajaId,
            'usuario_id' => ($i % 2) + 1,
            'creado_en' => $fecha,
            'pagado_en' => $fecha,
        ]);
        $ventaId = (int) $pdo->lastInsertId();

        $stmtDetalle->execute([
            'venta_id' => $ventaId,
            'producto_id' => (int) $prod['id'],
            'precio' => $precio,
            'subtotal' => $precio,
        ]);

        $stmtPago->execute([
            'venta_id' => $ventaId,
            'metodo' => $metodo,
            'monto' => $precio,
            'recibido' => $metodo === 'efectivo' ? $precio : null,
            'usuario_id' => ($i % 2) + 1,
        ]);

        if (($i + 1) % $lote === 0 && ($i + 1) < $cantidadVentas) {
            $pdo->commit();
            $pdo->beginTransaction();
        }
    }

    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Error en seed-10k: ' . $e->getMessage() . "\n");
    exit(1);
}

$duracion = round(microtime(true) - $inicio, 2);
echo "Sembradas {$cantidadVentas} ventas en {$duracion} s.\n";
