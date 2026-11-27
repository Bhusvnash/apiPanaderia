<?php

declare(strict_types=1);

namespace Tests\Stock;

use App\Core\Contenedor;
use App\Core\Db;
use App\Core\HttpError;
use App\Modules\Stock\StockService;
use Tests\Soporte\Api;
use Tests\Soporte\Concurrencia;
use Tests\Soporte\Fixtures;
use Tests\Soporte\TestCase;

/**
 * Suite de integración para T3.1 · Stock (RF-03.1 a RF-03.4 y contrato StockService).
 */
final class StockTest extends TestCase
{
    private function assertSumaMovimientosIgualStock(int $productoId): void
    {
        $pdo = $this->pdo();
        $stmtStock = $pdo->prepare('SELECT stock FROM productos WHERE id = :id');
        $stmtStock->execute(['id' => $productoId]);
        $stock = (int) $stmtStock->fetchColumn();

        $stmtMov = $pdo->prepare('SELECT COALESCE(SUM(cantidad), 0) FROM movimientos_stock WHERE producto_id = :id');
        $stmtMov->execute(['id' => $productoId]);
        $suma = (int) $stmtMov->fetchColumn();

        $this->assertSame($stock, $suma, 'RNF-23: la suma de movimientos debe coincidir con productos.stock');
    }

    // =========================================================================
    // Autenticación y permisos (RF03: los tres roles pueden usar todas las rutas)
    // =========================================================================

    public function test_RNF09_rutas_stock_sin_token_dan_401(): void
    {
        $rutas = [
            ['POST', '/stock/ingresos'],
            ['GET', '/stock/ingresos'],
            ['POST', '/stock/ajustes'],
            ['GET', '/stock/movimientos'],
        ];

        foreach ($rutas as [$metodo, $ruta]) {
            $res = Api::llamar($metodo, $ruta);
            $this->assertSame(401, $res['status'], "{$metodo} {$ruta} debe exigir token");
        }
    }

    public function test_RF03_los_tres_roles_pueden_consultar_y_operar_stock(): void
    {
        $productoId = Fixtures::crearProducto(['nombre' => 'Pan Rollo', 'tipo_control' => 'stock']);

        foreach (['admin', 'empleado', 'panadero'] as $rol) {
            $token = Api::tokenPara($rol);

            $resIng = Api::llamar('POST', '/stock/ingresos', [
                'producto_id' => $productoId,
                'tipo' => 'tanda',
                'cantidad' => 2,
            ], $token);
            $this->assertSame(201, $resIng['status'], "Rol {$rol} debe poder registrar ingreso");

            $resListIng = Api::llamar('GET', '/stock/ingresos', [], $token);
            $this->assertSame(200, $resListIng['status']);

            $resAj = Api::llamar('POST', '/stock/ajustes', [
                'producto_id' => $productoId,
                'cantidad' => -1,
                'nota' => "Prueba rol {$rol}",
            ], $token);
            $this->assertSame(201, $resAj['status'], "Rol {$rol} debe poder registrar ajuste");

            $resListMov = Api::llamar('GET', '/stock/movimientos', [], $token);
            $this->assertSame(200, $resListMov['status']);
        }

        $this->assertSumaMovimientosIgualStock($productoId);
    }

    // =========================================================================
    // RF-03.1 Registrar un ingreso
    // =========================================================================

    public function test_RF03_1_registrar_20_empanadas_con_stock_5_deja_25_y_movimiento_20(): void
    {
        $empanadaId = 3; // Empanada del esquema base (tipo_control = stock, stock inicial = 0)
        $token = Api::tokenPara('panadero');

        $resInicial = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $empanadaId,
            'tipo' => 'tanda',
            'cantidad' => 5,
        ], $token);
        $this->assertSame(201, $resInicial['status']);

        $res = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $empanadaId,
            'tipo' => 'tanda',
            'cantidad' => 20,
        ], $token);

        $this->assertSame(201, $res['status']);
        $this->assertTrue($res['body']['ok']);
        $this->assertSame(20, $res['body']['data']['cantidad']);
        $this->assertNull($res['body']['data']['costo_unitario']);
        $this->assertNull($res['body']['data']['proveedor']);
        $this->assertNull($res['body']['data']['fecha_vencimiento']);

        $resProd = Api::llamar('GET', "/productos/{$empanadaId}", [], $token);
        $this->assertSame(25, $resProd['body']['data']['stock']);

        $resMov = Api::llamar('GET', '/stock/movimientos', [], $token, [
            'producto_id' => (string) $empanadaId,
            'tipo' => 'ingreso',
        ]);
        $this->assertSame(200, $resMov['status']);
        $this->assertSame(20, $resMov['body']['data']['items'][0]['cantidad']);

        $this->assertSumaMovimientosIgualStock($empanadaId);
    }

    public function test_RF03_1_ingreso_con_campos_opcionales_completos(): void
    {
        $gaseosaId = 9; // Gaseosa (stock)
        $token = Api::tokenPara('admin');

        $res = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $gaseosaId,
            'tipo' => 'proveedor',
            'cantidad' => 12,
            'costo_unitario' => '1800.50',
            'proveedor' => 'Distribuidora Central',
            'fecha_vencimiento' => '2027-06-30',
        ], $token);

        $this->assertSame(201, $res['status']);
        $this->assertSame('1800.50', $res['body']['data']['costo_unitario']);
        $this->assertSame('Distribuidora Central', $res['body']['data']['proveedor']);
        $this->assertSame('2027-06-30', $res['body']['data']['fecha_vencimiento']);
        $this->assertSumaMovimientosIgualStock($gaseosaId);
    }

    public function test_RF03_1_RN22_ingreso_a_producto_por_estado_da_422_PRODUCTO_SIN_STOCK(): void
    {
        $cafeId = 1; // Café en mesa (tipo_control = estado)
        $token = Api::tokenPara('admin');

        $res = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $cafeId,
            'tipo' => 'proveedor',
            'cantidad' => 10,
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('PRODUCTO_SIN_STOCK', $res['body']['error']['codigo']);
    }

    public function test_RF03_1_ingreso_producto_inexistente_da_404(): void
    {
        $token = Api::tokenPara('admin');

        $res = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => 99999,
            'tipo' => 'tanda',
            'cantidad' => 5,
        ], $token);

        $this->assertSame(404, $res['status']);
        $this->assertSame('NO_ENCONTRADO', $res['body']['error']['codigo']);
    }

    public function test_RF03_1_validacion_campos_invalidos_da_422(): void
    {
        $token = Api::tokenPara('admin');

        $res = Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => 3,
            'tipo' => 'invalido',
            'cantidad' => 0,
            'costo_unitario' => -10,
            'fecha_vencimiento' => '2026-02-30',
            'campo_extra' => 'no',
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('VALIDACION', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // RF-03.2 Consultar ingresos
    // =========================================================================

    public function test_RF03_2_listar_ingresos_paginados_orden_y_filtros(): void
    {
        $token = Api::tokenPara('admin');
        $prodA = Fixtures::crearProducto(['nombre' => 'Prod Ing A', 'tipo_control' => 'stock']);
        $prodB = Fixtures::crearProducto(['nombre' => 'Prod Ing B', 'tipo_control' => 'stock']);

        $r1 = Api::llamar('POST', '/stock/ingresos', ['producto_id' => $prodA, 'tipo' => 'tanda', 'cantidad' => 5], $token);
        $r2 = Api::llamar('POST', '/stock/ingresos', ['producto_id' => $prodB, 'tipo' => 'proveedor', 'cantidad' => 8], $token);
        $r3 = Api::llamar('POST', '/stock/ingresos', ['producto_id' => $prodA, 'tipo' => 'proveedor', 'cantidad' => 10], $token);

        $id1 = $r1['body']['data']['id'];
        $id2 = $r2['body']['data']['id'];
        $id3 = $r3['body']['data']['id'];

        $pdo = $this->pdo();
        $pdo->prepare("UPDATE ingresos_stock SET creado_en = '2026-11-20 08:00:00' WHERE id = :id")->execute(['id' => $id1]);
        $pdo->prepare("UPDATE ingresos_stock SET creado_en = '2026-11-22 09:00:00' WHERE id = :id")->execute(['id' => $id2]);
        $pdo->prepare("UPDATE ingresos_stock SET creado_en = '2026-11-25 10:00:00' WHERE id = :id")->execute(['id' => $id3]);

        // Orden más reciente al más antiguo y paginación
        $resPag = Api::llamar('GET', '/stock/ingresos', [], $token, ['pagina' => '1', 'por_pagina' => '2']);
        $this->assertSame(200, $resPag['status']);
        $this->assertSame(3, $resPag['body']['data']['total']);
        $this->assertCount(2, $resPag['body']['data']['items']);
        $this->assertSame($id3, $resPag['body']['data']['items'][0]['id']);
        $this->assertSame($id2, $resPag['body']['data']['items'][1]['id']);

        // Filtros combinados
        $resFiltro = Api::llamar('GET', '/stock/ingresos', [], $token, [
            'producto_id' => (string) $prodA,
            'tipo' => 'proveedor',
            'desde' => '2026-11-24',
            'hasta' => '2026-11-26',
        ]);
        $this->assertSame(200, $resFiltro['status']);
        $this->assertSame(1, $resFiltro['body']['data']['total']);
        $this->assertSame($id3, $resFiltro['body']['data']['items'][0]['id']);

        // Filtro inválido -> 422
        $resInvalido = Api::llamar('GET', '/stock/ingresos', [], $token, ['tipo' => 'otro']);
        $this->assertSame(422, $resInvalido['status']);
    }

    // =========================================================================
    // RF-03.3 Ajuste manual
    // =========================================================================

    public function test_RF03_3_RN24_ajuste_menos_3_con_stock_2_da_409_STOCK_NEGATIVO_y_no_cambia_nada(): void
    {
        $token = Api::tokenPara('admin');
        $prodId = Fixtures::crearProducto(['nombre' => 'Croissant Ajuste', 'tipo_control' => 'stock']);

        Api::llamar('POST', '/stock/ingresos', [
            'producto_id' => $prodId,
            'tipo' => 'tanda',
            'cantidad' => 2,
        ], $token);

        $res = Api::llamar('POST', '/stock/ajustes', [
            'producto_id' => $prodId,
            'cantidad' => -3,
            'nota' => 'Descarte vencidos',
        ], $token);

        $this->assertSame(409, $res['status']);
        $this->assertSame('STOCK_NEGATIVO', $res['body']['error']['codigo']);

        $resProd = Api::llamar('GET', "/productos/{$prodId}", [], $token);
        $this->assertSame(2, $resProd['body']['data']['stock']);
        $this->assertSumaMovimientosIgualStock($prodId);
    }

    public function test_RF03_3_RN24_ajuste_exige_nota_y_cantidad_no_cero(): void
    {
        $token = Api::tokenPara('admin');
        $prodId = Fixtures::crearProducto(['nombre' => 'Pan Nota', 'tipo_control' => 'stock']);

        $resSinNota = Api::llamar('POST', '/stock/ajustes', [
            'producto_id' => $prodId,
            'cantidad' => 5,
            'nota' => '   ',
        ], $token);
        $this->assertSame(422, $resSinNota['status']);
        $this->assertSame('VALIDACION', $resSinNota['body']['error']['codigo']);

        $resCero = Api::llamar('POST', '/stock/ajustes', [
            'producto_id' => $prodId,
            'cantidad' => 0,
            'nota' => 'Ajuste cero',
        ], $token);
        $this->assertSame(422, $resCero['status']);
        $this->assertSame('VALIDACION', $resCero['body']['error']['codigo']);
    }

    public function test_RF03_3_RN22_ajuste_a_producto_por_estado_da_422_PRODUCTO_SIN_STOCK(): void
    {
        $token = Api::tokenPara('admin');
        $res = Api::llamar('POST', '/stock/ajustes', [
            'producto_id' => 1,
            'cantidad' => 1,
            'nota' => 'No aplica',
        ], $token);

        $this->assertSame(422, $res['status']);
        $this->assertSame('PRODUCTO_SIN_STOCK', $res['body']['error']['codigo']);
    }

    // =========================================================================
    // RF-03.4 Consultar movimientos y RNF-23
    // =========================================================================

    public function test_RF03_4_listar_movimientos_paginados_orden_y_filtros(): void
    {
        $token = Api::tokenPara('admin');
        $prodId = Fixtures::crearProducto(['nombre' => 'Pan Movimientos', 'tipo_control' => 'stock']);

        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $prodId, 'tipo' => 'tanda', 'cantidad' => 10], $token);
        $rAj = Api::llamar('POST', '/stock/ajustes', ['producto_id' => $prodId, 'cantidad' => -4, 'nota' => 'Merma'], $token);

        $res = Api::llamar('GET', '/stock/movimientos', [], $token, [
            'producto_id' => (string) $prodId,
            'tipo' => 'ajuste',
        ]);

        $this->assertSame(200, $res['status']);
        $this->assertSame(1, $res['body']['data']['total']);
        $mov = $res['body']['data']['items'][0];
        $this->assertSame($rAj['body']['data']['id'], $mov['id']);
        $this->assertSame(-4, $mov['cantidad']);
        $this->assertSame('Merma', $mov['nota']);
        $this->assertSame('admin', $mov['usuario_nombre']);

        $resTodos = Api::llamar('GET', '/stock/movimientos', [], $token, [
            'producto_id' => (string) $prodId,
            'desde' => date('Y-m-d'),
            'hasta' => date('Y-m-d'),
        ]);
        $this->assertSame(200, $resTodos['status']);
        $this->assertSame(2, $resTodos['body']['data']['total']);
        $this->assertSame('ajuste', $resTodos['body']['data']['items'][0]['tipo']);
        $this->assertSame('ingreso', $resTodos['body']['data']['items'][1]['tipo']);

        $this->assertSumaMovimientosIgualStock($prodId);
    }

    // =========================================================================
    // Contrato StockService: descontarPorVenta, devolverPorAnulacion, reiniciarPreparados
    // =========================================================================

    public function test_RN36_RNF18_descontarPorVenta_concurrencia_sobre_stock_1(): void
    {
        $token = Api::tokenPara('admin');
        $prodId = Fixtures::crearProducto(['nombre' => 'Empanada Concurrente', 'tipo_control' => 'stock']);
        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $prodId, 'tipo' => 'tanda', 'cantidad' => 1], $token);

        $cajaId = Fixtures::abrirCaja(2);
        $venta1 = Fixtures::crearVenta(['caja_id' => $cajaId, 'usuario_id' => 2]);
        $venta2 = Fixtures::crearVenta(['caja_id' => $cajaId, 'usuario_id' => 2]);

        $crearScript = static function (int $ventaId, int $productoId): string {
            return <<<PHP
try {
    \\App\\Core\\Db::transaccion(static function () use (&\$ok): void {
        /** @var \\App\\Modules\\Stock\\StockService \$svc */
        \$svc = \\App\\Core\\Contenedor::get(\\App\\Modules\\Stock\\StockService::class);
        \$svc->descontarPorVenta({$ventaId}, [['producto_id' => {$productoId}, 'cantidad' => 1]], 2);
    });
    echo json_encode(['status' => 200, 'codigo' => 'OK']);
} catch (\\App\\Core\\HttpError \$e) {
    echo json_encode(['status' => \$e->status(), 'codigo' => \$e->codigo()]);
}
PHP;
        };

        $resultados = Concurrencia::enParalelo([
            $crearScript($venta1, $prodId),
            $crearScript($venta2, $prodId),
        ]);

        $codigos = array_map(static fn(array $r): string => (string) ($r['json']['codigo'] ?? ''), $resultados);
        sort($codigos);

        $this->assertSame(['OK', 'STOCK_INSUFICIENTE'], $codigos, 'Uno debe tener éxito y el otro 409 STOCK_INSUFICIENTE');

        $resProd = Api::llamar('GET', "/productos/{$prodId}", [], $token);
        $this->assertSame(0, $resProd['body']['data']['stock']);
        $this->assertSumaMovimientosIgualStock($prodId);
    }

    public function test_RNF17_descontarPorVenta_rollback_si_segunda_linea_no_alcanza(): void
    {
        $token = Api::tokenPara('admin');
        $prodA = Fixtures::crearProducto(['nombre' => 'Linea A', 'tipo_control' => 'stock']);
        $prodB = Fixtures::crearProducto(['nombre' => 'Linea B', 'tipo_control' => 'stock']);

        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $prodA, 'tipo' => 'tanda', 'cantidad' => 5], $token);
        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $prodB, 'tipo' => 'tanda', 'cantidad' => 1], $token);

        $ventaId = Fixtures::crearVenta();

        try {
            Db::transaccion(static function () use ($ventaId, $prodA, $prodB): void {
                /** @var StockService $svc */
                $svc = Contenedor::get(StockService::class);
                $svc->descontarPorVenta($ventaId, [
                    ['producto_id' => $prodA, 'cantidad' => 3],
                    ['producto_id' => $prodB, 'cantidad' => 2],
                ], 2);
            });
            $this->fail('Debió lanzar HttpError 409 STOCK_INSUFICIENTE');
        } catch (HttpError $e) {
            $this->assertSame(409, $e->status());
            $this->assertSame('STOCK_INSUFICIENTE', $e->codigo());
        }

        $resA = Api::llamar('GET', "/productos/{$prodA}", [], $token);
        $resB = Api::llamar('GET', "/productos/{$prodB}", [], $token);
        $this->assertSame(5, $resA['body']['data']['stock']);
        $this->assertSame(1, $resB['body']['data']['stock']);
        $this->assertSumaMovimientosIgualStock($prodA);
        $this->assertSumaMovimientosIgualStock($prodB);
    }

    public function test_RN19_devolverPorAnulacion_hoy_y_dia_anterior(): void
    {
        $token = Api::tokenPara('admin');
        $preparadoId = Fixtures::crearProducto(['nombre' => 'Pan Anulacion', 'tipo_control' => 'stock', 'es_preparado' => 1]);
        $camionId = Fixtures::crearProducto(['nombre' => 'Gaseosa Anulacion', 'tipo_control' => 'stock', 'es_preparado' => 0]);

        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $preparadoId, 'tipo' => 'tanda', 'cantidad' => 10], $token);
        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $camionId, 'tipo' => 'proveedor', 'cantidad' => 10], $token);

        $cajaId = Fixtures::abrirCaja(1);
        $ventaHoy = Fixtures::crearVenta(['caja_id' => $cajaId, 'usuario_id' => 1]);
        $ventaAyer = Fixtures::crearVenta(['caja_id' => $cajaId, 'usuario_id' => 1]);

        Db::transaccion(static function () use ($ventaHoy, $ventaAyer, $preparadoId, $camionId): void {
            /** @var StockService $svc */
            $svc = Contenedor::get(StockService::class);
            $items = [
                ['producto_id' => $preparadoId, 'cantidad' => 3],
                ['producto_id' => $camionId, 'cantidad' => 2],
            ];
            $svc->descontarPorVenta($ventaHoy, $items, 1);
            $svc->descontarPorVenta($ventaAyer, $items, 1);

            // Anular venta de ayer: no devuelve preparado, sí devuelve camión
            $svc->devolverPorAnulacion($ventaAyer, $items, 1, false);
            // Anular venta de hoy: devuelve ambos
            $svc->devolverPorAnulacion($ventaHoy, $items, 1, true);
        });

        $resPrep = Api::llamar('GET', "/productos/{$preparadoId}", [], $token);
        $resCam = Api::llamar('GET', "/productos/{$camionId}", [], $token);

        $this->assertSame(7, $resPrep['body']['data']['stock'], 'Preparado de ayer no se devuelve (RN-19)');
        $this->assertSame(10, $resCam['body']['data']['stock'], 'No preparado siempre se devuelve');
        $this->assertSumaMovimientosIgualStock($preparadoId);
        $this->assertSumaMovimientosIgualStock($camionId);
    }

    public function test_RN10_reiniciarPreparados_deja_preparados_en_cero_y_registra_movimiento(): void
    {
        $token = Api::tokenPara('admin');
        $panId = 5; // Pan (es_preparado = 1)
        $gaseosaId = 9; // Gaseosa (es_preparado = 0)

        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $panId, 'tipo' => 'tanda', 'cantidad' => 12], $token);
        Api::llamar('POST', '/stock/ingresos', ['producto_id' => $gaseosaId, 'tipo' => 'proveedor', 'cantidad' => 8], $token);

        $reiniciados = Db::transaccion(static function (): array {
            /** @var StockService $svc */
            $svc = Contenedor::get(StockService::class);
            return $svc->reiniciarPreparados(1);
        });

        $this->assertCount(1, $reiniciados);
        $this->assertSame($panId, $reiniciados[0]['producto_id']);
        $this->assertSame(12, $reiniciados[0]['cantidad_descartada']);

        $resPan = Api::llamar('GET', "/productos/{$panId}", [], $token);
        $resGas = Api::llamar('GET', "/productos/{$gaseosaId}", [], $token);
        $this->assertSame(0, $resPan['body']['data']['stock']);
        $this->assertSame(8, $resGas['body']['data']['stock']);

        $this->assertSumaMovimientosIgualStock($panId);
        $this->assertSumaMovimientosIgualStock($gaseosaId);
    }
}
