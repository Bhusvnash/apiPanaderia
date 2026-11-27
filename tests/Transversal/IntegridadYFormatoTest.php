<?php

declare(strict_types=1);

namespace Tests\Transversal;

use App\Core\Db;
use App\Core\Env;
use Tests\Soporte\Api;
use Tests\Soporte\Concurrencia;
use Tests\Soporte\Fixtures;
use Tests\Soporte\TestCase;

final class IntegridadYFormatoTest extends TestCase
{
    public function test_RNF18_RNF19_concurrencia_apertura_caja_y_descuento_stock(): void
    {
        $tokenAdmin = Api::tokenPara('admin');

        // 1. Dos aperturas concurrentes de caja: una 201 y otra 409 (RNF-19)
        $scriptAbrir = <<<'PHP'
$token = \Tests\Soporte\Api::tokenPara('admin');
$res = \Tests\Soporte\Api::llamar('POST', '/cajas/abrir', ['base_inicial' => 200000], $token);
echo json_encode(['status' => $res['status'], 'codigo' => $res['body']['error']['codigo'] ?? null]);
PHP;
        $resCajas = Concurrencia::enParalelo([$scriptAbrir, $scriptAbrir]);
        $statusesCajas = array_map(static fn (array $r): int => (int) ($r['json']['status'] ?? 0), $resCajas);
        sort($statusesCajas);
        $this->assertSame(201, $statusesCajas[0]);
        $this->assertContains($statusesCajas[1], [409, 503]);

        $cajasAbiertas = (int) $this->pdo()
            ->query("SELECT COUNT(*) FROM cajas WHERE estado = 'abierta'")
            ->fetchColumn();
        $this->assertSame(1, $cajasAbiertas);

        // 2. Producto con stock = 1 y dos ventas simultáneas: una 201 y otra 409 (RNF-18)
        $productoId = Fixtures::crearProducto([
            'nombre' => 'Producto Concurrencia Transversal',
            'precio' => '2000.00',
            'tipo_control' => 'stock',
            'unidad' => 'und',
            'stock' => 0,
        ]);
        $ingreso = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $productoId,
            'tipo' => 'tanda',
            'cantidad' => 1,
        ], $tokenAdmin);
        $this->assertSame(201, $ingreso['status']);

        $scriptVender = str_replace('__PID__', (string) $productoId, <<<'PHP'
$token = \Tests\Soporte\Api::tokenPara('empleado');
$res = \Tests\Soporte\Api::llamar('POST', '/ventas', [
    'mesa' => 1,
    'items' => [['producto_id' => __PID__, 'cantidad' => 1]],
], $token);
echo json_encode(['status' => $res['status'], 'codigo' => $res['body']['error']['codigo'] ?? null]);
PHP);
        $resVentas = Concurrencia::enParalelo([$scriptVender, $scriptVender]);
        $statusesVentas = array_map(static fn (array $r): int => (int) ($r['json']['status'] ?? 0), $resVentas);
        sort($statusesVentas);
        $this->assertSame([201, 409], $statusesVentas);

        $stockFinal = (int) $this->pdo()
            ->query("SELECT stock FROM productos WHERE id = {$productoId}")
            ->fetchColumn();
        $this->assertSame(0, $stockFinal);
    }

    public function test_RNF21_venta_a_las_2330_colombia_cae_en_dia_local(): void
    {
        $pdo = $this->pdo();
        $tz = (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn();
        $this->assertSame('-05:00', $tz);

        $tokenAdmin = Api::tokenPara('admin');
        $cajaId = Fixtures::abrirCaja(1, '200000.00');
        $prodId = Fixtures::crearProducto([
            'nombre' => 'Café Nocturno',
            'precio' => '3000.00',
            'tipo_control' => 'estado',
        ]);

        // Venta pagada a las 23:30:00 hora local (en UTC sería el día siguiente 04:30:00)
        $stmt = $pdo->prepare(
            "INSERT INTO ventas (mesa, estado, total, caja_id, usuario_id, creado_en, pagado_en)
             VALUES (0, 'pagada', 3000.00, :caja_id, 1, '2026-11-25 23:30:00', '2026-11-25 23:30:00')"
        );
        $stmt->execute(['caja_id' => $cajaId]);
        $ventaId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO detalle_venta (venta_id, producto_id, cantidad, precio_unitario, subtotal)
             VALUES (:venta_id, :producto_id, 1, 3000.00, 3000.00)'
        )->execute(['venta_id' => $ventaId, 'producto_id' => $prodId]);

        $pdo->prepare(
            "INSERT INTO pagos (venta_id, metodo, monto, recibido, vuelto, usuario_id)
             VALUES (:venta_id, 'efectivo', 3000.00, 3000.00, 0.00, 1)"
        )->execute(['venta_id' => $ventaId]);

        $lista25 = Api::llamar('GET', '/ventas', [], $tokenAdmin, [
            'desde' => '2026-11-25',
            'hasta' => '2026-11-25',
        ]);
        $this->assertSame(200, $lista25['status']);
        $this->assertSame(1, $lista25['body']['data']['total']);

        $lista26 = Api::llamar('GET', '/ventas', [], $tokenAdmin, [
            'desde' => '2026-11-26',
            'hasta' => '2026-11-26',
        ]);
        $this->assertSame(200, $lista26['status']);
        $this->assertSame(0, $lista26['body']['data']['total']);

        $reporte = Api::llamar('GET', '/reportes/ventas', [], $tokenAdmin, [
            'periodo' => 'mes',
            'fecha' => '2026-11-25',
        ]);
        $this->assertSame(200, $reporte['status']);
        $this->assertSame(1, $reporte['body']['data']['cantidad_ventas']);
        $fechas = array_column($reporte['body']['data']['por_dia'], 'fecha');
        $this->assertSame(['2026-11-25'], $fechas);
    }

    public function test_RNF17_dos_reclamos_simultaneos_uno_201_y_otro_409(): void
    {
        Fixtures::abrirCaja();
        $encargoId = $this->crearEncargoParaReclamar();

        $script = str_replace('__ID__', (string) $encargoId, <<<'PHP'
$token = \Tests\Soporte\Api::tokenPara('admin');
$res = \Tests\Soporte\Api::llamar('POST', '/encargos/__ID__/reclamar', [
    'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
], $token);
echo json_encode(['status' => $res['status'], 'codigo' => $res['body']['error']['codigo'] ?? null]);
PHP);
        $resReclamos = Concurrencia::enParalelo([$script, $script]);
        $statuses = array_map(static fn (array $r): int => (int) ($r['json']['status'] ?? 0), $resReclamos);
        sort($statuses);
        $this->assertSame([201, 409], $statuses);

        $ventas = (int) $this->pdo()->query('SELECT COUNT(*) FROM ventas')->fetchColumn();
        $this->assertSame(1, $ventas);
        $estado = (string) $this->pdo()->query(
            'SELECT estado FROM pedidos_encargo WHERE id = ' . $encargoId
        )->fetchColumn();
        $this->assertSame('reclamado', $estado);
    }

    public function test_RNF17_fallo_en_ultimo_paso_revierte_reclamo(): void
    {
        Fixtures::abrirCaja();
        $encargoId = $this->crearEncargoParaReclamar();

        $host = (string) Env::get('DB_HOST', '127.0.0.1');
        $port = (string) Env::get('DB_PORT', '3306');
        $dbname = (string) Env::get('DB_NAME', 'panaderia_test');
        $user = (string) Env::get('DB_USER', 'root');
        $pass = (string) Env::get('DB_PASS', '');
        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";

        $pdoFallo = new class($dsn, $user, $pass) extends \PDO {
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_contains($query, 'UPDATE pedidos_encargo SET estado')) {
                    throw new \RuntimeException('Fallo forzado en el último paso');
                }

                return parent::prepare($query, $options);
            }
        };
        $pdoFallo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdoFallo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $pdoFallo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        $pdoFallo->exec("SET time_zone = '-05:00'");
        Db::establecerPdo($pdoFallo);

        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/encargos/' . $encargoId . '/reclamar', [
            'pagos' => [['metodo' => 'efectivo', 'monto' => 50000, 'recibido' => 50000]],
        ], $token);

        $this->assertSame(500, $res['status']);
        $this->assertSame('ERROR_INTERNO', $res['body']['error']['codigo'] ?? null);
        $json = json_encode($res['body'], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Fallo forzado', $json);
        $this->assertStringNotContainsString('pedidos_encargo', $json);

        Db::desconectar();
        $pdo = $this->pdo();
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM ventas')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM detalle_venta')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM pagos')->fetchColumn());
        $estado = (string) $pdo->query(
            'SELECT estado FROM pedidos_encargo WHERE id = ' . $encargoId
        )->fetchColumn();
        $this->assertSame('en_espera', $estado);
    }

    private function crearEncargoParaReclamar(): int
    {
        $productoId = Fixtures::crearProducto([
            'nombre' => 'Torta Reclamo Transversal',
            'tipo_control' => 'estado',
            'precio' => '50000.00',
            'modalidad' => 'encargo',
        ]);
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/encargos', [
            'nombre_cliente' => 'Cliente Transversal',
            'producto_id' => $productoId,
            'entrega_en' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'precio_total' => 50000,
            'abono' => 0,
        ], $token);
        $this->assertSame(201, $res['status'], json_encode($res['body']));

        return (int) $res['body']['data']['id'];
    }

    public function test_RNF23_stock_igual_a_suma_de_movimientos_tras_secuencia_larga(): void
    {
        $tokenAdmin = Api::tokenPara('admin');
        $tokenPanadero = Api::tokenPara('panadero');
        $tokenEmpleado = Api::tokenPara('empleado');

        $abrir = Api::llamar('POST', '/cajas/abrir', ['base_inicial' => 200000], $tokenAdmin);
        $this->assertSame(201, $abrir['status']);

        // Producto 3: Empanada (preparado con stock), Producto 9: Gaseosa (no preparado con stock)
        $this->assertSame(201, Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => 3,
            'tipo' => 'tanda',
            'cantidad' => 40,
        ], $tokenPanadero)['status']);

        $this->assertSame(201, Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => 9,
            'tipo' => 'proveedor',
            'cantidad' => 25,
        ], $tokenEmpleado)['status']);

        $venta1 = Api::llamar('POST', '/ventas', [
            'mesa' => 0,
            'items' => [
                ['producto_id' => 3, 'cantidad' => 10],
                ['producto_id' => 9, 'cantidad' => 5],
            ],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 27500, 'recibido' => 30000]],
        ], $tokenEmpleado);
        $this->assertSame(201, $venta1['status']);
        $venta1Id = (int) $venta1['body']['data']['id'];

        $this->assertSame(201, Api::llamar('POST', '/stock/ajustes', [
            'producto_id' => 3,
            'cantidad' => -4,
            'nota' => 'Merma de prueba transversal',
        ], $tokenPanadero)['status']);

        $this->assertSame(200, Api::llamar('POST', "/ventas/{$venta1Id}/anular", [
            'motivo' => 'Anulación de prueba transversal',
        ], $tokenAdmin)['status']);

        $this->assertSame(200, Api::llamar('POST', '/cajas/cerrar', [
            'efectivo_contado' => 200000,
        ], $tokenAdmin)['status']);

        $this->assertSame(201, Api::llamar('POST', '/cajas/abrir', [
            'base_inicial' => 200000,
            'reiniciar_preparados' => true,
        ], $tokenAdmin)['status']);

        $diferencias = $this->pdo()->query(
            "SELECT p.id, p.stock, COALESCE(SUM(m.cantidad), 0) AS suma_mov
             FROM productos p
             LEFT JOIN movimientos_stock m ON m.producto_id = p.id
             WHERE p.tipo_control = 'stock'
             GROUP BY p.id, p.stock
             HAVING p.stock <> COALESCE(SUM(m.cantidad), 0)"
        )->fetchAll();

        $this->assertSame([], $diferencias);
    }

    public function test_RNF25_ningun_listado_devuelve_mas_de_100(): void
    {
        $tokenAdmin = Api::tokenPara('admin');
        $pdo = $this->pdo();

        $stmt = $pdo->prepare(
            "INSERT INTO productos (nombre, categoria, precio, unidad, modalidad, tipo_control, stock, disponible, es_preparado, activo)
             VALUES (:nombre, 'Panadería', 1000.00, 'und', 'ambas', 'estado', 0, 1, 0, 1)"
        );
        for ($i = 1; $i <= 105; $i++) {
            $stmt->execute(['nombre' => "ProdPaginacion_{$i}"]);
        }

        $rutasListado = [
            '/usuarios',
            '/productos',
            '/stock/ingresos',
            '/stock/movimientos',
            '/cajas',
            '/ventas',
            '/encargos',
        ];

        foreach ($rutasListado as $ruta) {
            $res = Api::llamar('GET', $ruta, [], $tokenAdmin, ['por_pagina' => 500]);
            $this->assertSame(200, $res['status'], "Fallo en {$ruta}");
            $data = $res['body']['data'];
            $this->assertLessThanOrEqual(100, (int) $data['por_pagina'], "por_pagina > 100 en {$ruta}");
            $this->assertLessThanOrEqual(100, count($data['items']), "items > 100 en {$ruta}");
        }
    }

    public function test_RNF34_formato_uniforme_y_content_type(): void
    {
        $tokenAdmin = Api::tokenPara('admin');

        $respuestas = [
            Api::llamar('GET', '/productos', [], $tokenAdmin),
            Api::llamar('GET', '/productos/999999', [], $tokenAdmin),
            Api::llamar('GET', '/ruta-inexistente', [], $tokenAdmin),
            Api::llamar('DELETE', '/productos/1', [], $tokenAdmin),
            Api::llamar('GET', '/usuarios'),
        ];

        foreach ($respuestas as $res) {
            $this->assertSame(
                'application/json; charset=utf-8',
                $res['headers']['Content-Type'] ?? null
            );
            $this->assertArrayHasKey('ok', $res['body']);
            $this->assertIsBool($res['body']['ok']);

            if ($res['body']['ok'] === true) {
                $this->assertArrayHasKey('data', $res['body']);
            } else {
                $this->assertArrayHasKey('error', $res['body']);
                $this->assertArrayHasKey('codigo', $res['body']['error']);
                $this->assertArrayHasKey('mensaje', $res['body']['error']);
                $this->assertArrayHasKey('detalles', $res['body']['error']);
            }
        }
    }
}
